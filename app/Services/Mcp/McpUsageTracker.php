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
    public const CATEGORY_PROTOCOL = 'protocol';

    public const CATEGORY_DIAGNOSTIC_TOOL = 'diagnostic_tool';

    public const CATEGORY_COMMERCE_TOOL = 'commerce_tool';

    public const DIAGNOSTIC_TOOLS = [
        'ping',
        'who_am_i',
        'connection_diagnostics',
    ];

    public function __construct(
        protected PayloadRedactor $redactor,
    ) {
    }

    public static function classifyTrafficCategory(?string $toolName, ?string $jsonrpcMethod = null): string
    {
        if ($toolName === null || $toolName === '' || str_starts_with($toolName, 'rpc:')) {
            return self::CATEGORY_PROTOCOL;
        }

        if (in_array($toolName, self::DIAGNOSTIC_TOOLS, true)) {
            return self::CATEGORY_DIAGNOSTIC_TOOL;
        }

        return self::CATEGORY_COMMERCE_TOOL;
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
        int $outboundApiCalls = 0,
        int $cacheHits = 0,
        int $cacheMisses = 0,
    ): void {
        if (! Schema::hasTable('mcp_audit_logs')) {
            return;
        }

        $attributes = [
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
        ];

        if (Schema::hasColumn('mcp_audit_logs', 'traffic_category')) {
            $attributes['traffic_category'] = self::classifyTrafficCategory($toolName, $jsonrpcMethod);
            $attributes['outbound_api_calls'] = max(0, $outboundApiCalls);
            $attributes['cache_hits'] = max(0, $cacheHits);
            $attributes['cache_misses'] = max(0, $cacheMisses);
        }

        McpAuditLog::create($attributes);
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
        int $outboundApiCalls = 0,
        int $cacheHits = 0,
        int $cacheMisses = 0,
    ): void {
        $isRateLimited = ($httpStatus === 429 || $errorCode === 'rate_limited');
        $isGatewayRejected = $isRateLimited || in_array($httpStatus, [401, 403], true);

        $this->recordAuditEvent(
            eventType: $toolName !== null ? 'mcp_tool_call' : 'mcp_rpc_call',
            status: $isRateLimited ? 'rate_limited' : ($succeeded ? 'success' : 'error'),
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
            outboundApiCalls: $outboundApiCalls,
            cacheHits: $cacheHits,
            cacheMisses: $cacheMisses,
        );

        if (! Schema::hasTable('mcp_usage_daily_rollups')) {
            return;
        }

        $effectiveToolName = $toolName ?: ($jsonrpcMethod ? "rpc:{$jsonrpcMethod}" : 'rpc:unknown');
        $trafficCategory = self::classifyTrafficCategory($effectiveToolName, $jsonrpcMethod);
        $hasExtendedColumns = Schema::hasColumn('mcp_usage_daily_rollups', 'traffic_category');
        $hasThrottledColumn = Schema::hasColumn('mcp_usage_daily_rollups', 'throttled_count');
        $today = now()->toDateString();

        $invocationDelta = $isGatewayRejected ? 0 : 1;
        $successDelta = (! $isGatewayRejected && $succeeded) ? 1 : 0;
        $errorDelta = (! $isGatewayRejected && ! $succeeded) ? 1 : 0;
        $throttledDelta = $isRateLimited ? 1 : 0;

        DB::transaction(function () use (
            $today,
            $client,
            $user,
            $effectiveToolName,
            $trafficCategory,
            $hasExtendedColumns,
            $hasThrottledColumn,
            $invocationDelta,
            $successDelta,
            $errorDelta,
            $throttledDelta,
            $durationMs,
            $requestBytes,
            $responseBytes,
            $outboundApiCalls,
            $cacheHits,
            $cacheMisses
        ): void {
            $rollup = McpUsageDailyRollup::query()
                ->whereDate('usage_date', $today)
                ->where('client_id', $client->id)
                ->where('user_id', $user->id)
                ->where('tool_name', $effectiveToolName)
                ->lockForUpdate()
                ->first();

            if (! $rollup) {
                $payload = [
                    'usage_date' => $today,
                    'client_id' => $client->id,
                    'user_id' => $user->id,
                    'tool_name' => $effectiveToolName,
                    'invocation_count' => $invocationDelta,
                    'success_count' => $successDelta,
                    'error_count' => $errorDelta,
                    'total_duration_ms' => max(0, $durationMs),
                    'total_request_bytes' => max(0, $requestBytes),
                    'total_response_bytes' => max(0, $responseBytes),
                    'last_invoked_at' => now(),
                ];

                if ($hasThrottledColumn) {
                    $payload['throttled_count'] = $throttledDelta;
                }

                if ($hasExtendedColumns) {
                    $payload['traffic_category'] = $trafficCategory;
                    $payload['outbound_api_calls'] = max(0, $outboundApiCalls);
                    $payload['cache_hits'] = max(0, $cacheHits);
                    $payload['cache_misses'] = max(0, $cacheMisses);
                }

                McpUsageDailyRollup::create($payload);

                return;
            }

            $increments = [
                'invocation_count' => $invocationDelta,
                'success_count' => $successDelta,
                'error_count' => $errorDelta,
                'total_duration_ms' => max(0, $durationMs),
                'total_request_bytes' => max(0, $requestBytes),
                'total_response_bytes' => max(0, $responseBytes),
            ];

            if ($hasThrottledColumn) {
                $increments['throttled_count'] = $throttledDelta;
            }

            $extra = [
                'last_invoked_at' => now(),
            ];

            if ($hasExtendedColumns) {
                $increments['outbound_api_calls'] = max(0, $outboundApiCalls);
                $increments['cache_hits'] = max(0, $cacheHits);
                $increments['cache_misses'] = max(0, $cacheMisses);
                $extra['traffic_category'] = $trafficCategory;
            }

            $rollup::query()
                ->whereKey($rollup->getKey())
                ->incrementEach($increments, $extra);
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

        $hasAuditExtended = Schema::hasColumn('mcp_audit_logs', 'traffic_category');
        $hasRollupExtended = Schema::hasColumn('mcp_usage_daily_rollups', 'traffic_category');
        $hasThrottledCol = Schema::hasColumn('mcp_usage_daily_rollups', 'throttled_count');

        $columns = [
            'client_id',
            'user_id',
            'tool_name',
            'jsonrpc_method',
            'status',
            'http_status',
            'error_code',
            'duration_ms',
            'request_bytes',
            'response_bytes',
            'created_at',
        ];

        if ($hasAuditExtended) {
            $columns = array_merge($columns, [
                'traffic_category',
                'outbound_api_calls',
                'cache_hits',
                'cache_misses',
            ]);
        }

        $logs = McpAuditLog::query()
            ->whereIn('event_type', ['mcp_tool_call', 'mcp_rpc_call'])
            ->whereNotNull('client_id')
            ->whereNotNull('user_id')
            ->when($client !== null, static fn ($query) => $query->where('client_id', $client->id))
            ->orderBy('id')
            ->get($columns);

        $buckets = [];
        foreach ($logs as $log) {
            $usageDate = $log->created_at?->toDateString() ?? now()->toDateString();
            $effectiveToolName = $log->tool_name ?: ($log->jsonrpc_method ? "rpc:{$log->jsonrpc_method}" : 'rpc:unknown');
            $trafficCategory = self::classifyTrafficCategory($effectiveToolName, $log->jsonrpc_method);
            $key = "{$usageDate}|{$log->client_id}|{$log->user_id}|{$effectiveToolName}";
            $httpCode = (int) ($log->http_status ?? 200);
            $isRateLimited = $log->status === 'rate_limited' || $httpCode === 429 || $log->error_code === 'rate_limited';
            $isGatewayRejected = $isRateLimited || in_array($httpCode, [401, 403], true);
            $succeeded = ! $isGatewayRejected && $log->status === 'success';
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

                if ($hasThrottledCol) {
                    $buckets[$key]['throttled_count'] = 0;
                }

                if ($hasRollupExtended) {
                    $buckets[$key]['traffic_category'] = $trafficCategory;
                    $buckets[$key]['outbound_api_calls'] = 0;
                    $buckets[$key]['cache_hits'] = 0;
                    $buckets[$key]['cache_misses'] = 0;
                }
            }

            if (! $isGatewayRejected) {
                $buckets[$key]['invocation_count'] += 1;
                $buckets[$key]['success_count'] += $succeeded ? 1 : 0;
                $buckets[$key]['error_count'] += $succeeded ? 0 : 1;
            } elseif ($hasThrottledCol && $isRateLimited) {
                $buckets[$key]['throttled_count'] += 1;
            }

            $buckets[$key]['total_duration_ms'] += max(0, (int) ($log->duration_ms ?? 0));
            $buckets[$key]['total_request_bytes'] += max(0, (int) ($log->request_bytes ?? 0));
            $buckets[$key]['total_response_bytes'] += max(0, (int) ($log->response_bytes ?? 0));

            if ($hasRollupExtended) {
                $buckets[$key]['outbound_api_calls'] += max(0, (int) ($log->outbound_api_calls ?? 0));
                $buckets[$key]['cache_hits'] += max(0, (int) ($log->cache_hits ?? 0));
                $buckets[$key]['cache_misses'] += max(0, (int) ($log->cache_misses ?? 0));
            }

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
     * Usage rollup summary scoped to a single customer.
     *
     * Top-level totals count customer-consumable tool calls ONLY (excluding MCP protocol traffic
     * such as initialize/tools_list), while protocol traffic is returned separately for ops telemetry.
     *
     * @return array{
     *     window_days: int,
     *     total_invocations: int,
     *     total_successes: int,
     *     total_errors: int,
     *     total_duration_ms: int,
     *     total_request_bytes: int,
     *     total_response_bytes: int,
     *     consumable_tools: array<string, int>,
     *     protocol_traffic: array<string, mixed>,
     *     upstream_api: array<string, int|float>,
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
                'billable_invocations' => 0,
                'total_successes' => 0,
                'total_errors' => 0,
                'total_throttled' => 0,
                'total_duration_ms' => 0,
                'total_request_bytes' => 0,
                'total_response_bytes' => 0,
                'consumable_tools' => [
                    'invocations' => 0,
                    'billable_invocations' => 0,
                    'commerce_invocations' => 0,
                    'diagnostic_invocations' => 0,
                    'successes' => 0,
                    'errors' => 0,
                    'throttled' => 0,
                    'duration_ms' => 0,
                    'request_bytes' => 0,
                    'response_bytes' => 0,
                    'outbound_api_calls' => 0,
                    'cache_hits' => 0,
                    'cache_misses' => 0,
                ],
                'protocol_traffic' => [
                    'invocations' => 0,
                    'successes' => 0,
                    'errors' => 0,
                    'throttled' => 0,
                    'duration_ms' => 0,
                    'request_bytes' => 0,
                    'response_bytes' => 0,
                    'by_method' => [],
                ],
                'upstream_api' => [
                    'outbound_api_calls' => 0,
                    'cache_hits' => 0,
                    'cache_misses' => 0,
                    'cache_hit_rate' => 0.0,
                ],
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

        $classified = $rows->map(function (McpUsageDailyRollup $row): array {
            $category = is_string($row->traffic_category ?? null) && $row->traffic_category !== ''
                ? $row->traffic_category
                : self::classifyTrafficCategory((string) $row->tool_name);

            return [
                'row' => $row,
                'category' => $category,
            ];
        });

        $consumable = $classified
            ->filter(static fn (array $item): bool => $item['category'] !== self::CATEGORY_PROTOCOL)
            ->pluck('row');

        $protocol = $classified
            ->filter(static fn (array $item): bool => $item['category'] === self::CATEGORY_PROTOCOL)
            ->pluck('row');

        $commerceInvocations = (int) $classified
            ->filter(static fn (array $item): bool => $item['category'] === self::CATEGORY_COMMERCE_TOOL)
            ->sum(static fn (array $item): int => (int) $item['row']->invocation_count);

        $diagnosticInvocations = (int) $classified
            ->filter(static fn (array $item): bool => $item['category'] === self::CATEGORY_DIAGNOSTIC_TOOL)
            ->sum(static fn (array $item): int => (int) $item['row']->invocation_count);

        $byTool = $consumable->groupBy('tool_name')->map(function ($group, string $toolName): array {
            return [
                'tool_name' => $toolName,
                'traffic_category' => self::classifyTrafficCategory($toolName),
                'invocations' => (int) $group->sum('invocation_count'),
                'successes' => (int) $group->sum('success_count'),
                'errors' => (int) $group->sum('error_count'),
                'throttled' => (int) $group->sum('throttled_count'),
                'duration_ms' => (int) $group->sum('total_duration_ms'),
                'request_bytes' => (int) $group->sum('total_request_bytes'),
                'response_bytes' => (int) $group->sum('total_response_bytes'),
                'outbound_api_calls' => (int) $group->sum('outbound_api_calls'),
                'cache_hits' => (int) $group->sum('cache_hits'),
                'cache_misses' => (int) $group->sum('cache_misses'),
            ];
        })->sortByDesc('invocations')->values()->all();

        $protocolByMethod = $protocol->groupBy('tool_name')->map(function ($group, string $toolName): array {
            return [
                'method' => $toolName,
                'invocations' => (int) $group->sum('invocation_count'),
                'successes' => (int) $group->sum('success_count'),
                'errors' => (int) $group->sum('error_count'),
                'throttled' => (int) $group->sum('throttled_count'),
                'duration_ms' => (int) $group->sum('total_duration_ms'),
            ];
        })->sortByDesc('invocations')->values()->all();

        $byUser = $consumable->groupBy('user_id')->map(function ($group, $userId): array {
            $firstUser = $group->first()?->user;

            return [
                'user_id' => (int) $userId,
                'user_name' => $firstUser?->name,
                'invocations' => (int) $group->sum('invocation_count'),
                'successes' => (int) $group->sum('success_count'),
                'errors' => (int) $group->sum('error_count'),
                'throttled' => (int) $group->sum('throttled_count'),
                'outbound_api_calls' => (int) $group->sum('outbound_api_calls'),
            ];
        })->sortByDesc('invocations')->values()->all();

        $outboundCalls = (int) $consumable->sum('outbound_api_calls');
        $cacheHits = (int) $consumable->sum('cache_hits');
        $cacheMisses = (int) $consumable->sum('cache_misses');
        $cacheTotal = $cacheHits + $cacheMisses;

        $totalInvocations = (int) $consumable->sum('invocation_count');
        $totalSuccesses = (int) $consumable->sum('success_count');
        $totalErrors = (int) $consumable->sum('error_count');
        $consumableThrottled = (int) $consumable->sum('throttled_count');
        $protocolThrottled = (int) $protocol->sum('throttled_count');
        $totalThrottled = $consumableThrottled + $protocolThrottled;
        $totalDurationMs = (int) $consumable->sum('total_duration_ms');
        $totalRequestBytes = (int) $consumable->sum('total_request_bytes');
        $totalResponseBytes = (int) $consumable->sum('total_response_bytes');

        return [
            'window_days' => $days,
            'total_invocations' => $totalInvocations,
            'billable_invocations' => $totalSuccesses,
            'total_successes' => $totalSuccesses,
            'total_errors' => $totalErrors,
            'total_throttled' => $totalThrottled,
            'total_duration_ms' => $totalDurationMs,
            'total_request_bytes' => $totalRequestBytes,
            'total_response_bytes' => $totalResponseBytes,
            'consumable_tools' => [
                'invocations' => $totalInvocations,
                'billable_invocations' => $totalSuccesses,
                'commerce_invocations' => $commerceInvocations,
                'diagnostic_invocations' => $diagnosticInvocations,
                'successes' => $totalSuccesses,
                'errors' => $totalErrors,
                'throttled' => $consumableThrottled,
                'duration_ms' => $totalDurationMs,
                'request_bytes' => $totalRequestBytes,
                'response_bytes' => $totalResponseBytes,
                'outbound_api_calls' => $outboundCalls,
                'cache_hits' => $cacheHits,
                'cache_misses' => $cacheMisses,
            ],
            'protocol_traffic' => [
                'invocations' => (int) $protocol->sum('invocation_count'),
                'successes' => (int) $protocol->sum('success_count'),
                'errors' => (int) $protocol->sum('error_count'),
                'throttled' => $protocolThrottled,
                'duration_ms' => (int) $protocol->sum('total_duration_ms'),
                'request_bytes' => (int) $protocol->sum('total_request_bytes'),
                'response_bytes' => (int) $protocol->sum('total_response_bytes'),
                'by_method' => $protocolByMethod,
            ],
            'upstream_api' => [
                'outbound_api_calls' => $outboundCalls,
                'cache_hits' => $cacheHits,
                'cache_misses' => $cacheMisses,
                'cache_hit_rate' => $cacheTotal > 0 ? round($cacheHits / $cacheTotal, 4) : 0.0,
            ],
            'by_tool' => $byTool,
            'by_user' => $byUser,
        ];
    }
}
