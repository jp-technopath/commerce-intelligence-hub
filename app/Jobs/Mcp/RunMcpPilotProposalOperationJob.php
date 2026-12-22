<?php

declare(strict_types=1);

namespace App\Jobs\Mcp;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\Integration;
use App\Models\McpContentProposal;
use App\Models\User;
use App\Services\Connectors\Magento\MagentoApiTransport;
use App\Services\Connectors\Magento\MagentoMcpHttpClient;
use App\Services\Mcp\Commerce\Magento\MagentoCatalogReadService;
use App\Services\Mcp\Commerce\Magento\MagentoProductContentWriteExecutor;
use App\Services\Mcp\Commerce\McpContentProposalService;
use App\Services\Mcp\McpUsageTracker;
use App\Services\Mcp\Rules\McpContentProposalValidator;
use App\Services\Mcp\Rules\PageBuilderProtectionGuard;
use App\Services\Security\ClientScopeContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs inside Laravel Cloud's queue worker (with Cloud APP_KEY) to execute either:
 *   1) Read-only Magento live product + store view + attribute scope inspection (--inspect)
 *   2) Validated Phase 3 McpContentProposal creation (--propose) WITHOUT any Magento write.
 */
class RunMcpPilotProposalOperationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 90;

    /**
     * @param  array<string, mixed>  $proposedFields
     */
    public function __construct(
        public readonly int $clientId,
        public readonly string $auditId,
        public readonly string $operation,
        public readonly string $sku,
        public readonly string $storeCode = 'default',
        public readonly ?int $proposerUserId = null,
        public readonly array $proposedFields = [],
        public readonly ?string $rationale = null,
        public readonly bool $dryRun = false,
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $proposalUuid = null,
        public readonly ?int $actorUserId = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(
        MagentoCatalogReadService $catalogReader,
        McpContentProposalService $proposalService,
        McpContentProposalValidator $proposalValidator,
        PageBuilderProtectionGuard $pageBuilderGuard,
        McpUsageTracker $tracker,
        ?MagentoProductContentWriteExecutor $writeExecutor = null,
    ): void {
        $writeExecutor ??= app(MagentoProductContentWriteExecutor::class);
        $client = Client::query()->find($this->clientId);
        if (! $client instanceof Client) {
            return;
        }

        try {
            if ($this->operation === 'inspect') {
                $payload = $this->runReadOnlyInspect($client, $catalogReader, $proposalValidator, $pageBuilderGuard, $writeExecutor);

                $tracker->recordAuditEvent(
                    eventType: 'mcp_pilot_product_inspection',
                    status: 'success',
                    httpStatus: 200,
                    client: $client,
                    params: $payload,
                    correlationId: $this->auditId,
                );

                return;
            }

            if ($this->operation === 'propose') {
                $proposer = $this->proposerUserId ? User::query()->find($this->proposerUserId) : null;
                if (! $proposer instanceof User) {
                    throw new \RuntimeException('Valid proposer user_id is required for --propose.');
                }

                $result = $proposalService->propose(
                    client: $client,
                    proposer: $proposer,
                    sku: $this->sku,
                    storeCode: $this->storeCode,
                    proposedFields: $this->proposedFields,
                    rationale: $this->rationale,
                    dryRun: $this->dryRun,
                    idempotencyKey: $this->idempotencyKey,
                    oauthClientId: null,
                );

                $summary = [
                    'operation' => 'propose',
                    'dry_run' => $this->dryRun,
                    'created' => (bool) ($result['created'] ?? false),
                    'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
                    'proposal_status' => $result['status'] ?? 'unknown',
                    'proposal_uuid' => $result['proposal_uuid'] ?? null,
                    'review_url' => $result['review_url'] ?? null,
                    'sku' => $result['sku'] ?? $this->sku,
                    'magento_product_id' => $result['magento_product_id'] ?? null,
                    'store_code' => $result['store_code'] ?? $this->storeCode,
                    'configuration_version' => $result['configuration_version'] ?? null,
                    'changed_fields' => $result['changed_fields'] ?? [],
                    'validation_valid' => (bool) ($result['validation']['valid'] ?? false),
                    'blocking_errors' => $result['validation']['blocking_errors'] ?? [],
                    'warnings' => $result['validation']['warnings'] ?? [],
                    'attribute_scope_snapshot' => $result['attribute_scope_snapshot'] ?? null,
                ];

                $tracker->recordAuditEvent(
                    eventType: 'mcp_pilot_proposal_result',
                    status: ($result['created'] ?? false) || ($result['status'] ?? '') === 'dry_run_valid' ? 'success' : 'failed',
                    httpStatus: ($result['created'] ?? false) || ($result['status'] ?? '') === 'dry_run_valid' ? 200 : 422,
                    client: $client,
                    user: $proposer,
                    params: $summary,
                    errorCode: ($result['created'] ?? false) || ($result['status'] ?? '') === 'dry_run_valid' ? null : (string) ($result['status'] ?? 'proposal_failed'),
                    correlationId: $this->auditId,
                );

                return;
            }

            if ($this->operation === 'publish') {
                $publisher = $this->actorUserId ? User::query()->find($this->actorUserId) : null;
                if (! $publisher instanceof User) {
                    throw new \RuntimeException('Valid publisher user_id is required for --publish.');
                }

                $proposal = McpContentProposal::query()
                    ->forClient($client->id)
                    ->where('uuid', (string) $this->proposalUuid)
                    ->firstOrFail();

                $updated = $proposalService->publish($proposal, $publisher);

                $tracker->recordAuditEvent(
                    eventType: 'mcp_pilot_publish_result',
                    status: $updated->status === McpContentProposal::STATUS_PUBLISHED ? 'success' : 'failed',
                    httpStatus: $updated->status === McpContentProposal::STATUS_PUBLISHED ? 200 : 422,
                    client: $client,
                    user: $publisher,
                    params: [
                        'operation' => 'publish',
                        'proposal_uuid' => $updated->uuid,
                        'proposal_status' => $updated->status,
                        'sku' => $updated->sku,
                        'store_code' => $updated->store_code,
                        'verified_at' => $updated->verified_at?->toIso8601String(),
                        'failure_reason' => $updated->failure_reason,
                        'verification_result' => $updated->verification_result_json,
                    ],
                    errorCode: $updated->status === McpContentProposal::STATUS_PUBLISHED ? null : $updated->status,
                    correlationId: $this->auditId,
                );

                return;
            }

            if ($this->operation === 'prepare_rollback') {
                $proposer = $this->actorUserId ? User::query()->find($this->actorUserId) : null;
                if (! $proposer instanceof User) {
                    throw new \RuntimeException('Valid proposer user_id is required for --prepare-rollback.');
                }

                $published = McpContentProposal::query()
                    ->forClient($client->id)
                    ->where('uuid', (string) $this->proposalUuid)
                    ->firstOrFail();

                $rollback = $proposalService->createRollbackProposal($published, $proposer, $this->rationale);

                $tracker->recordAuditEvent(
                    eventType: 'mcp_pilot_rollback_prepared',
                    status: 'success',
                    httpStatus: 200,
                    client: $client,
                    user: $proposer,
                    params: [
                        'operation' => 'prepare_rollback',
                        'rollback_proposal_uuid' => $rollback->uuid,
                        'rollback_of_uuid' => $published->uuid,
                        'proposal_status' => $rollback->status,
                        'review_url' => url("/admin/mcp-content-proposals/{$rollback->uuid}"),
                        'sku' => $rollback->sku,
                        'store_code' => $rollback->store_code,
                        'manual_use_default_restoration_fields' => $rollback->validation_result_json['manual_use_default_restoration_fields'] ?? [],
                    ],
                    correlationId: $this->auditId,
                );

                return;
            }

            throw new \InvalidArgumentException("Unsupported pilot operation [{$this->operation}].");
        } catch (\Throwable $e) {
            $errorEventType = match ($this->operation) {
                'inspect' => 'mcp_pilot_product_inspection',
                'publish' => 'mcp_pilot_publish_result',
                'prepare_rollback' => 'mcp_pilot_rollback_prepared',
                default => 'mcp_pilot_proposal_result',
            };
            $tracker->recordAuditEvent(
                eventType: $errorEventType,
                status: 'failed',
                httpStatus: 500,
                client: $client,
                params: [
                    'operation' => $this->operation,
                    'sku' => $this->sku,
                    'store_code' => $this->storeCode,
                    'error' => mb_substr($e->getMessage(), 0, 1500),
                ],
                errorCode: 'pilot_operation_failed',
                correlationId: $this->auditId,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runReadOnlyInspect(
        Client $client,
        MagentoCatalogReadService $catalogReader,
        McpContentProposalValidator $proposalValidator,
        PageBuilderProtectionGuard $pageBuilderGuard,
        MagentoProductContentWriteExecutor $writeExecutor,
    ): array {
        $integration = Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->where('status', IntegrationStatus::Active->value)
            ->orderBy('id')
            ->firstOrFail();

        $reader = $catalogReader->forIntegration($integration);
        $transport = new MagentoApiTransport($integration, MagentoApiTransport::MODE_MCP_READ);
        $http = new MagentoMcpHttpClient($transport);

        return ClientScopeContext::forClient($client, function () use ($client, $reader, $http, $proposalValidator, $pageBuilderGuard, $writeExecutor): array {
            $storeViewsRaw = $http->getJson('/rest/all/V1/store/storeViews', [], $client, false, 'pilot_inspect_store_views');
            $storeViews = [];
            $activeNonAdminCodes = [];

            foreach ($storeViewsRaw as $sv) {
                if (! is_array($sv)) {
                    continue;
                }
                $code = trim((string) ($sv['code'] ?? ''));
                $isActive = (bool) ($sv['is_active'] ?? true);
                $storeViews[] = [
                    'id' => (int) ($sv['id'] ?? 0),
                    'code' => $code,
                    'name' => (string) ($sv['name'] ?? ''),
                    'website_id' => (int) ($sv['website_id'] ?? 0),
                    'store_group_id' => (int) ($sv['store_group_id'] ?? 0),
                    'is_active' => $isActive,
                ];
                if ($code !== '' && strtolower($code) !== 'admin' && $isActive) {
                    $activeNonAdminCodes[] = $code;
                }
            }

            $attributeScopes = [];
            foreach (['name', 'short_description', 'description', 'meta_title', 'meta_description'] as $attrCode) {
                try {
                    $attr = $http->getJson('/rest/all/V1/products/attributes/' . rawurlencode($attrCode), [], $client, false, 'pilot_inspect_attr');
                    $rawScope = strtolower(trim((string) ($attr['scope'] ?? '')));
                    if ($rawScope === '' && array_key_exists('is_global', $attr)) {
                        $rawScope = match ((int) $attr['is_global']) {
                            0 => 'store',
                            1 => 'global',
                            2 => 'website',
                            default => 'unknown',
                        };
                    }
                    $attributeScopes[$attrCode] = [
                        'scope' => $rawScope !== '' ? $rawScope : 'unknown',
                        'is_global_raw' => $attr['is_global'] ?? null,
                        'frontend_input' => $attr['frontend_input'] ?? null,
                    ];
                } catch (\Throwable $e) {
                    $attributeScopes[$attrCode] = ['error' => mb_substr($e->getMessage(), 0, 200)];
                }
            }

            $rawStore = $reader->fetchRawProductUncached($client, $this->storeCode, $this->sku);
            $rawGlobal = $reader->fetchRawProductUncached($client, 'all', $this->sku);

            $storeFields = $this->summarizeProductFields($rawStore, $proposalValidator, $pageBuilderGuard);
            $globalFields = $this->summarizeProductFields($rawGlobal, $proposalValidator, $pageBuilderGuard);

            $siblingFields = [];
            foreach ($activeNonAdminCodes as $siblingCode) {
                if ($siblingCode === $this->storeCode) {
                    continue;
                }
                try {
                    $rawSibling = $reader->fetchRawProductUncached($client, $siblingCode, $this->sku);
                    $siblingFields[$siblingCode] = $this->summarizeProductFields($rawSibling, $proposalValidator, $pageBuilderGuard);
                } catch (\Throwable $e) {
                    $siblingFields[$siblingCode] = ['error' => mb_substr($e->getMessage(), 0, 200)];
                }
            }

            return [
                'operation' => 'inspect',
                'sku' => (string) ($rawStore['sku'] ?? $this->sku),
                'magento_product_id' => (int) ($rawStore['id'] ?? $rawGlobal['id'] ?? 0),
                'target_store_code' => $this->storeCode,
                'type_id' => (string) ($rawStore['type_id'] ?? ''),
                'attribute_set_id' => (int) ($rawStore['attribute_set_id'] ?? 0),
                'status' => $rawStore['status'] ?? null,
                'visibility' => $rawStore['visibility'] ?? null,
                'price' => $rawStore['price'] ?? null,
                'updated_at' => $rawStore['updated_at'] ?? null,
                'live_baseline_fingerprint' => $writeExecutor->computeBaselineFingerprint($rawStore, $rawGlobal, $this->storeCode),
                'store_views' => $storeViews,
                'active_non_admin_store_views' => $activeNonAdminCodes,
                'attribute_scopes' => $attributeScopes,
                'store_fields' => $storeFields,
                'global_fields' => $globalFields,
                'sibling_store_fields' => $siblingFields,
                'non_empty_custom_attributes' => $this->extractNonEmptyCustomAttributes($rawStore),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function summarizeProductFields(
        array $raw,
        McpContentProposalValidator $proposalValidator,
        PageBuilderProtectionGuard $pageBuilderGuard,
    ): array {
        $extracted = $proposalValidator->extractFields($raw);
        $desc = (string) ($extracted['description'] ?? '');
        $shortDesc = (string) ($extracted['short_description'] ?? '');

        $pbFields = [];
        foreach (['short_description' => $shortDesc, 'description' => $desc] as $field => $val) {
            if ($val !== '' && $pageBuilderGuard->hasProtectedMarkup($val)) {
                $pbFields[] = $field;
            }
        }

        return [
            'name' => $extracted['name'] ?? null,
            'short_description' => $shortDesc !== '' ? mb_substr($shortDesc, 0, 1500) : null,
            'description_length' => mb_strlen($desc),
            'description_preview' => $desc !== '' ? mb_substr($desc, 0, 1500) : null,
            'meta_title' => $extracted['meta_title'] ?? null,
            'meta_description' => $extracted['meta_description'] ?? null,
            'store_custom_attribute_keys' => $extracted['_store_custom_attribute_keys'] ?? [],
            'pagebuilder_detected_on' => $pbFields,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    private function extractNonEmptyCustomAttributes(array $raw): array
    {
        $out = [];
        foreach ((array) ($raw['custom_attributes'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $code = trim((string) ($item['attribute_code'] ?? ''));
            if ($code === '' || in_array($code, ['short_description', 'description', 'meta_title', 'meta_description'], true)) {
                continue;
            }
            $val = $item['value'] ?? null;
            if ($val === null || $val === '' || $val === []) {
                continue;
            }
            $str = is_scalar($val) ? (string) $val : (json_encode($val, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
            $out[$code] = mb_substr($str, 0, 400);
        }

        return $out;
    }
}
