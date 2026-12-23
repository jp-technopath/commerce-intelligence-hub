<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\Mcp\RunMcpPilotProposalOperationJob;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\User;
use App\Services\Mcp\Commerce\Magento\MagentoCatalogReadService;
use App\Services\Mcp\Commerce\Magento\MagentoProductContentWriteExecutor;
use App\Services\Mcp\Commerce\McpContentProposalService;
use App\Services\Mcp\McpUsageTracker;
use App\Services\Mcp\Rules\McpContentProposalValidator;
use App\Services\Mcp\Rules\PageBuilderProtectionGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class McpPilotProposalCommand extends Command
{
    protected $signature = 'mcp:pilot-proposal
                            {client : Client ID or slug}
                            {--sku= : Target Magento SKU}
                            {--store=default : Target Magento store view code}
                            {--inspect : Read-only inspection of live product, store views, and attribute scopes}
                            {--phase4a-acceptance : Read-only Phase 4A production acceptance check across 5 target SKUs, 20-SKU batch, category paging, and role matrix}
                            {--propose : Create a validated McpContentProposal without executing any Magento write}
                            {--publish : Publish a single approved proposal via McpContentProposalService::publish()}
                            {--prepare-rollback : Prepare a pending_approval rollback proposal for a published proposal}
                            {--proposal-uuid= : Target McpContentProposal UUID for --publish or --prepare-rollback}
                            {--proposer-id= : User ID of authorized proposer for --propose or --prepare-rollback}
                            {--publisher-id= : User ID of authorized publisher for --publish}
                            {--fields-json= : JSON object of proposed content fields for --propose}
                            {--rationale= : Proposal rationale for --propose}
                            {--dry-run : Validate proposal without persisting}
                            {--idempotency-key= : Optional idempotency key for --propose}
                            {--dispatch : Queue operation inside Laravel Cloud worker (uses Cloud APP_KEY)}
                            {--status : Read operation result from mcp_audit_logs}
                            {--audit-id= : Correlation UUID of a dispatched operation}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Inspect a live Magento SKU or create a validated Phase 3 content proposal (strictly zero Magento writes; runs in Cloud worker with --dispatch).';

    public function handle(
        MagentoCatalogReadService $catalogReader,
        McpContentProposalService $proposalService,
        McpContentProposalValidator $proposalValidator,
        PageBuilderProtectionGuard $pageBuilderGuard,
        McpUsageTracker $tracker,
        MagentoProductContentWriteExecutor $writeExecutor,
    ): int {
        $identifier = (string) $this->argument('client');
        $client = ctype_digit($identifier)
            ? Client::query()->find((int) $identifier)
            : Client::query()->where('slug', $identifier)->first();

        if (! $client instanceof Client) {
            $this->error("Client [{$identifier}] not found.");

            return self::FAILURE;
        }

        if ((bool) $this->option('status')) {
            return $this->handleStatus($client);
        }

        $inspect = (bool) $this->option('inspect');
        $phase4aAcceptance = (bool) $this->option('phase4a-acceptance');
        $propose = (bool) $this->option('propose');
        $publish = (bool) $this->option('publish');
        $prepareRollback = (bool) $this->option('prepare-rollback');
        $selectedCount = ($inspect ? 1 : 0) + ($phase4aAcceptance ? 1 : 0) + ($propose ? 1 : 0) + ($publish ? 1 : 0) + ($prepareRollback ? 1 : 0);

        if ($selectedCount !== 1) {
            $this->error('Specify exactly one of --inspect, --phase4a-acceptance, --propose, --publish, or --prepare-rollback (or use --status).');

            return self::FAILURE;
        }

        $sku = trim((string) ($this->option('sku') ?? ''));
        $storeCode = trim((string) ($this->option('store') ?? 'default')) ?: 'default';
        if (($inspect || $propose) && $sku === '') {
            $this->error('--sku is required for --inspect and --propose.');

            return self::FAILURE;
        }

        $proposerId = $this->option('proposer-id') ? (int) $this->option('proposer-id') : null;
        $publisherId = $this->option('publisher-id') ? (int) $this->option('publisher-id') : null;
        $proposalUuid = $this->option('proposal-uuid') ? trim((string) $this->option('proposal-uuid')) : null;
        $proposedFields = [];
        $actorUserId = $proposerId;

        if ($propose) {
            if (! $proposerId || ! User::query()->whereKey($proposerId)->exists()) {
                $this->error('A valid --proposer-id is required with --propose.');

                return self::FAILURE;
            }
            $rawFields = (string) ($this->option('fields-json') ?? '');
            $decoded = json_decode($rawFields, true);
            if (! is_array($decoded) || $decoded === []) {
                $this->error('--fields-json must be a non-empty JSON object of content fields.');

                return self::FAILURE;
            }
            $proposedFields = $decoded;
        } elseif ($publish) {
            if (! $proposalUuid) {
                $this->error('--proposal-uuid is required with --publish.');

                return self::FAILURE;
            }
            if (! $publisherId || ! User::query()->whereKey($publisherId)->exists()) {
                $this->error('A valid --publisher-id is required with --publish.');

                return self::FAILURE;
            }
            $actorUserId = $publisherId;
        } elseif ($prepareRollback) {
            if (! $proposalUuid) {
                $this->error('--proposal-uuid is required with --prepare-rollback.');

                return self::FAILURE;
            }
            if (! $proposerId || ! User::query()->whereKey($proposerId)->exists()) {
                $this->error('A valid --proposer-id is required with --prepare-rollback.');

                return self::FAILURE;
            }
        }

        $auditId = (string) Str::uuid();
        $operation = match (true) {
            $inspect => 'inspect',
            $phase4aAcceptance => 'phase4a_acceptance',
            $propose => 'propose',
            $publish => 'publish',
            default => 'prepare_rollback',
        };

        $job = new RunMcpPilotProposalOperationJob(
            clientId: (int) $client->id,
            auditId: $auditId,
            operation: $operation,
            sku: $sku,
            storeCode: $storeCode,
            proposerUserId: $proposerId,
            proposedFields: $proposedFields,
            rationale: $this->option('rationale') ? (string) $this->option('rationale') : null,
            dryRun: (bool) $this->option('dry-run'),
            idempotencyKey: $this->option('idempotency-key') ? (string) $this->option('idempotency-key') : null,
            proposalUuid: $proposalUuid,
            actorUserId: $actorUserId,
        );

        if ((bool) $this->option('dispatch')) {
            dispatch($job);

            $payload = [
                'status' => 'dispatched',
                'operation' => $operation,
                'client_slug' => $client->slug,
                'sku' => $sku,
                'store_code' => $storeCode,
                'audit_id' => $auditId,
            ];

            if ((bool) $this->option('json')) {
                $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
            } else {
                $this->info("Dispatched pilot {$operation} job for [{$client->slug}] SKU [{$sku}] store [{$storeCode}] (audit_id={$auditId}).");
            }

            return self::SUCCESS;
        }

        $job->handle($catalogReader, $proposalService, $proposalValidator, $pageBuilderGuard, $tracker, $writeExecutor);

        $expectedEventType = match ($operation) {
            'inspect' => 'mcp_pilot_product_inspection',
            'phase4a_acceptance' => 'mcp_phase4a_acceptance',
            'publish' => 'mcp_pilot_publish_result',
            'prepare_rollback' => 'mcp_pilot_rollback_prepared',
            default => 'mcp_pilot_proposal_result',
        };

        return $this->emitAuditRecord($client, $auditId, $expectedEventType);
    }

    private function handleStatus(Client $client): int
    {
        $auditId = $this->option('audit-id') ? (string) $this->option('audit-id') : null;
        $eventTypes = ['mcp_pilot_product_inspection', 'mcp_phase4a_acceptance', 'mcp_pilot_proposal_result', 'mcp_pilot_publish_result', 'mcp_pilot_rollback_prepared'];

        $log = McpAuditLog::query()
            ->where('client_id', $client->id)
            ->whereIn('event_type', $eventTypes)
            ->when($auditId !== null, static fn ($q) => $q->where('correlation_id', $auditId))
            ->orderByDesc('id')
            ->first();

        if (! $log) {
            $pending = [
                'status' => 'pending_or_not_run',
                'client_slug' => $client->slug,
                'audit_id' => $auditId,
            ];
            $this->line(json_encode($pending, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

            return self::FAILURE;
        }

        return $this->formatAndReturnLog($log);
    }

    private function emitAuditRecord(Client $client, string $auditId, string $eventType): int
    {
        $log = McpAuditLog::query()
            ->where('client_id', $client->id)
            ->where('event_type', $eventType)
            ->where('correlation_id', $auditId)
            ->orderByDesc('id')
            ->first();

        if (! $log) {
            $this->error("No audit record written for correlation ID [{$auditId}].");

            return self::FAILURE;
        }

        return $this->formatAndReturnLog($log);
    }

    private function formatAndReturnLog(McpAuditLog $log): int
    {
        $payload = is_array($log->redacted_params_json) ? $log->redacted_params_json : [];
        $payload['audit_id'] = $log->correlation_id;
        $payload['audit_status'] = $log->status;
        $payload['recorded_at'] = $log->created_at?->toIso8601String();

        if ((bool) $this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info("Pilot operation [{$log->event_type}] status: {$log->status} (audit_id={$log->correlation_id})");
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        }

        return $log->status === 'success' ? self::SUCCESS : self::FAILURE;
    }
}
