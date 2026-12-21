<?php

namespace App\Services\Mcp;

use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\McpUsageDailyRollup;
use App\Models\User;
use App\Services\PayloadRedactor;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class McpUsageTracker
{
    public function __construct(
        protected PayloadRedactor $redactor,
    ) {
    }

    public function recordAuditEvent(
        string $eventType,
        string $status,
        int $httpStatus,
        ?Client $client = null,
        ?User $user = null,
        ?string $oauthClientId = null,
        ?string $tokenId = null,
        ?string $jsonrpcMethod = null,
        ?string $toolName = null,
        array $params = [],
        ?string $errorCode = null,
        int $durationMs = 0,
        int $requestBytes = 0,
        int $responseBytes = 0,
        ?string $ipAddress = null,
        ?string $correlationId = null,
    ): void {
        if (! Schema::hasTable('mcp_audit_logs')) {
            return;
        }

        McpAuditLog::create([
            'correlation_id' => $correlationId ?: (string) Str::uuid(),
            'client_id' => $client?->id,
            'user_id' => $user?->id,
            'oauth_client_id' => $oauthClientId,
            'token_id' => $tokenId,
            'event_type' => $eventType,
            'jsonrpc_method' => $jsonrpcMethod,
            'tool_name' => $toolName,
            'status' => $status,
            'http_status' => $httpStatus,
            'duration_ms' => max(0, $durationMs),
            'request_bytes' => max(0, $requestBytes),
            'response_bytes' => max(0, $responseBytes),
            'redacted_params_json' => $params !== [] ? $this->redactor->redact($params) : null,
            'error_code' => $errorCode,
            'ip_address' => $ipAddress,
        ]);
    }

    public function recordMcpCall(
        Client $client,
        User $user,
        ?string $oauthClientId,
        ?string $tokenId,
        ?string $jsonrpcMethod,
        ?string $toolName,
        bool $succeeded,
        int $httpStatus,
        int $durationMs,
        int $requestBytes,
        int $responseBytes,
        array $params = [],
        ?string $errorCode = null,
        ?string $ipAddress = null,
        ?string $correlationId = null,
    ): void {
        $this->recordAuditEvent(
            eventType: $toolName !== null ? 'mcp_tool_call' : 'mcp_rpc_call',
            status: $succeeded ? 'success' : 'error',
            httpStatus: $httpStatus,
            client: $client,
            user: $user,
            oauthClientId: $oauthClientId,
            tokenId: $tokenId,
            jsonrpcMethod: $jsonrpcMethod,
            toolName: $toolName,
            params: $params,
            errorCode: $errorCode,
            durationMs: $durationMs,
            requestBytes: $requestBytes,
            responseBytes: $responseBytes,
            ipAddress: $ipAddress,
            correlationId: $correlationId,
        );

        if (! Schema::hasTable('mcp_usage_daily_rollups')) {
            return;
        }

        $effectiveToolName = $toolName ?: ($jsonrpcMethod ? "rpc:{$jsonrpcMethod}" : 'rpc:unknown');
        $today = now()->toDateString();

        DB::transaction(function () use (
            $today,
            $client,
            $user,
            $effectiveToolName,
            $succeeded,
            $durationMs,
            $requestBytes,
            $responseBytes
        ): void {
            $rollup = McpUsageDailyRollup::query()
                ->whereDate('usage_date', $today)
                ->where('client_id', $client->id)
                ->where('user_id', $user->id)
                ->where('tool_name', $effectiveToolName)
                ->lockForUpdate()
                ->first();

            if (! $rollup) {
                McpUsageDailyRollup::create([
                    'usage_date' => $today,
                    'client_id' => $client->id,
                    'user_id' => $user->id,
                    'tool_name' => $effectiveToolName,
                    'invocation_count' => 1,
                    'success_count' => $succeeded ? 1 : 0,
                    'error_count' => $succeeded ? 0 : 1,
                    'total_duration_ms' => max(0, $durationMs),
                    'total_request_bytes' => max(0, $requestBytes),
                    'total_response_bytes' => max(0, $responseBytes),
                    'last_invoked_at' => now(),
                ]);

                return;
            }

            $rollup::query()
                ->whereKey($rollup->getKey())
                ->incrementEach([
                    'invocation_count' => 1,
                    'success_count' => $succeeded ? 1 : 0,
                    'error_count' => $succeeded ? 0 : 1,
                    'total_duration_ms' => max(0, $durationMs),
                    'total_request_bytes' => max(0, $requestBytes),
                    'total_response_bytes' => max(0, $responseBytes),
                ], [
                    'last_invoked_at' => now(),
                ]);
        });
    }

    /**
     * Rebuild daily usage rollups deterministically from immutable MCP audit logs.
     */
    public function reconcileRollupsFromAuditLogs(?Client $client = null): int
    {
        if (! Schema::hasTable('mcp_usage_daily_rollups') || ! Schema::hasTable('mcp_audit_logs')) {
            return 0;
        }

        $logs = McpAuditLog::query()
            ->whereIn('event_type', ['mcp_tool_call', 'mcp_rpc_call'])
            ->whereNotNull('client_id')
            ->whereNotNull('user_id')
            ->when($client !== null, static fn ($query) => $query->where('client_id', $client->id))
            ->orderBy('id')
            ->get([
                'client_id',
                'user_id',
                'tool_name',
                'jsonrpc_method',
                'status',
                'duration_ms',
                'request_bytes',
                'response_bytes',
                'created_at',
            ]);

        $buckets = [];
        foreach ($logs as $log) {
            $usageDate = $log->created_at?->toDateString() ?? now()->toDateString();
            $effectiveToolName = $log->tool_name ?: ($log->jsonrpc_method ? "rpc:{$log->jsonrpc_method}" : 'rpc:unknown');
            $key = "{$usageDate}|{$log->client_id}|{$log->user_id}|{$effectiveToolName}";
            $succeeded = $log->status === 'success';
            $invokedAt = $log->created_at ?? now();

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'usage_date' => $usageDate,
                    'client_id' => (int) $log->client_id,
                    'user_id' => (int) $log->user_id,
                    'tool_name' => $effectiveToolName,
                    'invocation_count' => 0,
                    'success_count' => 0,
                    'error_count' => 0,
                    'total_duration_ms' => 0,
                    'total_request_bytes' => 0,
                    'total_response_bytes' => 0,
                    'last_invoked_at' => $invokedAt,
                ];
            }

            $buckets[$key]['invocation_count'] += 1;
            $buckets[$key]['success_count'] += $succeeded ? 1 : 0;
            $buckets[$key]['error_count'] += $succeeded ? 0 : 1;
            $buckets[$key]['total_duration_ms'] += max(0, (int) ($log->duration_ms ?? 0));
            $buckets[$key]['total_request_bytes'] += max(0, (int) ($log->request_bytes ?? 0));
            $buckets[$key]['total_response_bytes'] += max(0, (int) ($log->response_bytes ?? 0));

            if ($invokedAt->greaterThan($buckets[$key]['last_invoked_at'])) {
                $buckets[$key]['last_invoked_at'] = $invokedAt;
            }
        }

        DB::transaction(function () use ($client, $buckets): void {
            McpUsageDailyRollup::query()
                ->when($client !== null, static fn ($query) => $query->where('client_id', $client->id))
                ->delete();

            foreach ($buckets as $bucket) {
                McpUsageDailyRollup::query()->create($bucket);
            }
        });

        return count($buckets);
    }

    /**
     * Lightweight usage rollup summary strictly scoped to a single customer.
     *
     * @return array{
     *     window_days: int,
     *     total_invocations: int,
     *     total_successes: int,
     *     total_errors: int,
     *     total_duration_ms: int,
     *     total_request_bytes: int,
     *     total_response_bytes: int,
     *     by_tool: array<int, array<string, int|string>>,
     *     by_user: array<int, array<string, int|string|null>>
     * }
     */
    public function summarizeForClient(Client $client, int $days = 30, ?CarbonInterface $now = null): array
    {
        if (! Schema::hasTable('mcp_usage_daily_rollups')) {
            return [
                'window_days' => $days,
                'total_invocations' => 0,
                'total_successes' => 0,
                'total_errors' => 0,
                'total_duration_ms' => 0,
                'total_request_bytes' => 0,
                'total_response_bytes' => 0,
                'by_tool' => [],
                'by_user' => [],
            ];
        }

        $since = ($now ?? now())->copy()->subDays(max(1, $days) - 1)->toDateString();

        $rows = McpUsageDailyRollup::query()
            ->where('client_id', $client->id)
            ->whereDate('usage_date', '>=', $since)
            ->with('user:id,name,email')
            ->get();

        $byTool = $rows->groupBy('tool_name')->map(function ($group, string $toolName): array {
            return [
                'tool_name' => $toolName,
                'invocations' => (int) $group->sum('invocation_count'),
                'successes' => (int) $group->sum('success_count'),
                'errors' => (int) $group->sum('error_count'),
                'duration_ms' => (int) $group->sum('total_duration_ms'),
            ];
        })->sortByDesc('invocations')->values()->all();

        $byUser = $rows->groupBy('user_id')->map(function ($group, $userId): array {
            $firstUser = $group->first()?->user;

            return [
                'user_id' => (int) $userId,
                'user_name' => $firstUser?->name,
                'invocations' => (int) $group->sum('invocation_count'),
                'successes' => (int) $group->sum('success_count'),
                'errors' => (int) $group->sum('error_count'),
            ];
        })->sortByDesc('invocations')->values()->all();

        return [
            'window_days' => $days,
            'total_invocations' => (int) $rows->sum('invocation_count'),
            'total_successes' => (int) $rows->sum('success_count'),
            'total_errors' => (int) $rows->sum('error_count'),
            'total_duration_ms' => (int) $rows->sum('total_duration_ms'),
            'total_request_bytes' => (int) $rows->sum('total_request_bytes'),
            'total_response_bytes' => (int) $rows->sum('total_response_bytes'),
            'by_tool' => $byTool,
            'by_user' => $byUser,
        ];
    }
}
