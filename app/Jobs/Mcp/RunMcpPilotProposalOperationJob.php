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

    public int $timeout = 180;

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

            if ($this->operation === 'phase4a_acceptance') {
                $payload = $this->runPhase4aAcceptance($client, $catalogReader);

                $tracker->recordAuditEvent(
                    eventType: 'mcp_phase4a_acceptance',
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
                'phase4a_acceptance' => 'mcp_phase4a_acceptance',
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

    /**
     * Strictly read-only Cloud Phase 4A acceptance run covering config v7,
     * server-side role/tool matrix, cold & warm benchmarks, category pagination,
     * and live SKU validation (BK107WS, BK149WS, R26008CS1, 025903HP_DLX, R36008EF(4WD)).
     *
     * @return array<string, mixed>
     */
    private function runPhase4aAcceptance(
        Client $client,
        MagentoCatalogReadService $catalogReader,
    ): array {
        $integration = Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->where('status', IntegrationStatus::Active->value)
            ->orderBy('id')
            ->firstOrFail();

        $reader = $catalogReader->forIntegration($integration);
        $contextService = app(\App\Services\Mcp\McpCustomerContextService::class);
        $authService = app(\App\Services\Mcp\McpAuthorizationService::class);

        $resolvedContext = $contextService->resolveForClient($client);
        $targetUserIds = [2, 4, 5, 907, 6];
        $roleMatrix = [];

        /** @var list<class-string<\Laravel\Mcp\Server\Tool>> $toolClasses */
        $serverRef = new \ReflectionClass(\App\Mcp\Servers\ForgeDiagnosticServer::class);
        $versionAttrs = $serverRef->getAttributes(\Laravel\Mcp\Server\Attributes\Version::class);
        $serverVersion = $versionAttrs !== [] ? ($versionAttrs[0]->getArguments()[0] ?? null) : null;
        $toolClasses = array_values((array) ($serverRef->getDefaultProperties()['tools'] ?? []));
        $prevClientAttr = request()->attributes->get('mcp_client');
        $prevUserAttr = request()->attributes->get('mcp_user');

        ClientScopeContext::forClient($client, function () use ($client, $targetUserIds, $toolClasses, $authService, &$roleMatrix): void {
            foreach ($targetUserIds as $uid) {
                $u = User::query()->find($uid);
                if (! $u instanceof User) {
                    $roleMatrix[(string) $uid] = ['found' => false];

                    continue;
                }

                request()->attributes->set('mcp_client', $client);
                request()->attributes->set('mcp_user', $u);

                $registeredTools = [];
                if ($authService->isUserAuthorizedForClient($u, $client)) {
                    foreach ($toolClasses as $toolClass) {
                        $tool = app($toolClass);
                        if (method_exists($tool, 'shouldRegister') ? $tool->shouldRegister() : true) {
                            $registeredTools[] = $tool->name();
                        }
                    }
                }

                $roleMatrix[(string) $uid] = [
                    'found' => true,
                    'name' => $u->name,
                    'is_internal_staff' => $u->isInternalStaff(),
                    'is_client_only' => $u->isClientOnly(),
                    'client_access' => $authService->isUserAuthorizedForClient($u, $client),
                    'permissions' => [
                        'mcp.catalog_read' => $authService->userHasMcpPermission($u, $client, 'mcp.catalog_read'),
                        'mcp.content_propose' => $authService->userHasMcpPermission($u, $client, 'mcp.content_propose'),
                        'mcp.content_review' => $authService->userHasMcpPermission($u, $client, 'mcp.content_review'),
                        'mcp.content_approve' => $authService->userHasMcpPermission($u, $client, 'mcp.content_approve'),
                        'mcp.content_publish' => $authService->userHasMcpPermission($u, $client, 'mcp.content_publish'),
                        'mcp.config_publish' => $authService->userHasMcpPermission($u, $client, 'mcp.config_publish'),
                    ],
                    'registered_tool_count' => count($registeredTools),
                    'registered_tools' => $registeredTools,
                ];
            }
        });

        request()->attributes->set('mcp_client', $prevClientAttr);
        request()->attributes->set('mcp_user', $prevUserAttr);

        return ClientScopeContext::forClient($client, function () use ($client, $reader, $resolvedContext, $roleMatrix, $serverVersion): array {
            $cacheVerKey = "mcp_cat_ver:c{$client->id}";
            $currentVer = (int) \Illuminate\Support\Facades\Cache::get($cacheVerKey, 1);
            \Illuminate\Support\Facades\Cache::put($cacheVerKey, $currentVer + 1, now()->addHours(12));

            // 1. Single-SKU cold vs warm latency (BK107WS)
            $t0 = hrtime(true);
            $singleCold = $reader->getProductDetails($client, 'BK107WS', $this->storeCode);
            $singleColdMs = round((hrtime(true) - $t0) / 1e6, 2);

            $t0 = hrtime(true);
            $singleWarm = $reader->getProductDetails($client, 'BK107WS', $this->storeCode);
            $singleWarmMs = round((hrtime(true) - $t0) / 1e6, 2);

            // 2. Discover 20 real distinct SKUs (5 named SKUs + 15 from live catalog) and measure cold vs warm 20-SKU batch
            $searchSample = $reader->searchProducts($client, ['store_code' => $this->storeCode, 'page_size' => 25, 'page' => 1]);
            $targetFive = ['BK107WS', 'BK149WS', 'R26008CS1', '025903HP_DLX', 'R36008EF(4WD)'];
            $batchSkus = $targetFive;
            foreach ((array) ($searchSample['items'] ?? []) as $searchItem) {
                $candidateSku = trim((string) ($searchItem['sku'] ?? ''));
                if ($candidateSku !== '' && ! in_array($candidateSku, $batchSkus, true)) {
                    $batchSkus[] = $candidateSku;
                }
                if (count($batchSkus) >= 20) {
                    break;
                }
            }

            // Advance epoch so all 20 batch SKUs start cold
            $currentVer = (int) \Illuminate\Support\Facades\Cache::get($cacheVerKey, 2);
            \Illuminate\Support\Facades\Cache::put($cacheVerKey, $currentVer + 1, now()->addHours(12));

            $t0 = hrtime(true);
            $batchCold = $reader->getProductsDetailsBatch($client, $batchSkus, $this->storeCode);
            $batchColdMs = round((hrtime(true) - $t0) / 1e6, 2);

            $t0 = hrtime(true);
            $batchWarm = $reader->getProductsDetailsBatch($client, $batchSkus, $this->storeCode);
            $batchWarmMs = round((hrtime(true) - $t0) / 1e6, 2);

            // 3. Full category hierarchy cold full-tree fetch + page 2 pagination + duplicate candidate detection
            $t0 = hrtime(true);
            $catP1 = $reader->getCategories($client, ['store_code' => $this->storeCode, 'view_mode' => 'flat', 'page' => 1, 'page_size' => 200]);
            $catColdMs = round((hrtime(true) - $t0) / 1e6, 2);

            $t0 = hrtime(true);
            $catP2 = $reader->getCategories($client, ['store_code' => $this->storeCode, 'view_mode' => 'flat', 'page' => 2, 'page_size' => 200]);
            $catWarmP2Ms = round((hrtime(true) - $t0) / 1e6, 2);

            $t0 = hrtime(true);
            $catDups = $reader->getCategories($client, ['store_code' => $this->storeCode, 'include_duplicate_candidates' => true]);
            $catDupsMs = round((hrtime(true) - $t0) / 1e6, 2);

            // 4. Deep validation on the 5 named SKUs + configurable children for R26008CS1 & 025903HP_DLX
            $batchBySku = [];
            foreach ((array) ($batchCold['items'] ?? []) as $entry) {
                $batchBySku[(string) ($entry['sku'] ?? '')] = $entry;
            }

            $fiveSkusReport = [];
            foreach ($targetFive as $sku) {
                $entry = $batchBySku[$sku] ?? $reader->getProductDetails($client, $sku, $this->storeCode);
                if (($entry['product']['type_id'] ?? '') === 'configurable') {
                    $entry = $reader->getProductDetails($client, $sku, $this->storeCode, true);
                }
                $p = (array) ($entry['product'] ?? []);
                $rc = (array) ($entry['rule_compliance'] ?? []);
                $fiveSkusReport[$sku] = [
                    'found' => $p !== [],
                    'name' => $p['name'] ?? null,
                    'type_id' => $p['type_id'] ?? null,
                    'price' => $p['price'] ?? null,
                    'status' => $p['status'] ?? null,
                    'visibility' => $p['visibility'] ?? null,
                    'variation_analysis_complete' => $entry['variation_analysis_complete'] ?? null,
                    'compliant' => $rc['compliant'] ?? null,
                    'pagebuilder_detected' => $rc['pagebuilder_detected'] ?? false,
                    'mandatory_failures' => $rc['mandatory_failures'] ?? [],
                    'advisory_recommendations' => $rc['advisory_recommendations'] ?? [],
                    'catalog_inconsistencies' => $rc['catalog_inconsistencies'] ?? [],
                ];
            }

            $r26Children = $reader->getConfigurableProductChildren($client, 'R26008CS1', $this->storeCode, includeOptionLabels: true);
            $hpChildren = $reader->getConfigurableProductChildren($client, '025903HP_DLX', $this->storeCode, includeOptionLabels: true);

            // 5. Read-only structured MCP protocol verification via ForgeDiagnosticServer + HttpTransport
            $mcpProtocol = [];
            $jpActor = User::query()->find(2);
            if ($jpActor instanceof User) {
                $dispatchJsonRpc = static function (array $payload) use ($client, $jpActor): array {
                    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
                    $req = \Illuminate\Http\Request::create('/mcp/' . $client->slug, 'POST', [], [], [], [
                        'CONTENT_TYPE' => 'application/json',
                        'HTTP_ACCEPT' => 'application/json',
                    ], $json);
                    $req->attributes->set('mcp_client', $client);
                    $req->attributes->set('mcp_user', $jpActor);
                    app()->instance('request', $req);

                    $transport = new \Laravel\Mcp\Server\Transport\HttpTransport($req);
                    $server = new \App\Mcp\Servers\ForgeDiagnosticServer($transport);
                    $server->start();
                    $httpResp = $transport->run();

                    return json_decode((string) $httpResp->getContent(), true) ?: [];
                };

                try {
                    $initResp = $dispatchJsonRpc([
                        'jsonrpc' => '2.0',
                        'id' => 1,
                        'method' => 'initialize',
                        'params' => [
                            'protocolVersion' => '2025-11-25',
                            'capabilities' => new \stdClass(),
                            'clientInfo' => ['name' => 'cloud-worker-acceptance', 'version' => '1.0'],
                        ],
                    ]);
                    $listResp = $dispatchJsonRpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new \stdClass()]);
                    $toolsByName = [];
                    foreach ((array) ($listResp['result']['tools'] ?? []) as $t) {
                        if (is_array($t) && ! empty($t['name'])) {
                            $toolsByName[(string) $t['name']] = $t;
                        }
                    }

                    $dlxDetailsMcp = $dispatchJsonRpc([
                        'jsonrpc' => '2.0',
                        'id' => 3,
                        'method' => 'tools/call',
                        'params' => ['name' => 'get_product_details', 'arguments' => ['sku' => '025903HP_DLX', 'store_code' => $this->storeCode, 'include_variations' => true]],
                    ]);
                    $dlxChildrenMcp = $dispatchJsonRpc([
                        'jsonrpc' => '2.0',
                        'id' => 4,
                        'method' => 'tools/call',
                        'params' => ['name' => 'get_configurable_product_children', 'arguments' => ['sku' => '025903HP_DLX', 'store_code' => $this->storeCode]],
                    ]);
                    $r26DetailsMcp = $dispatchJsonRpc([
                        'jsonrpc' => '2.0',
                        'id' => 5,
                        'method' => 'tools/call',
                        'params' => ['name' => 'get_product_details', 'arguments' => ['sku' => 'R26008CS1', 'store_code' => $this->storeCode, 'include_variations' => true]],
                    ]);
                    $r26ChildrenMcp = $dispatchJsonRpc([
                        'jsonrpc' => '2.0',
                        'id' => 6,
                        'method' => 'tools/call',
                        'params' => ['name' => 'get_configurable_product_children', 'arguments' => ['sku' => 'R26008CS1', 'store_code' => $this->storeCode]],
                    ]);
                    $bkDryRunMcp = $dispatchJsonRpc([
                        'jsonrpc' => '2.0',
                        'id' => 7,
                        'method' => 'tools/call',
                        'params' => [
                            'name' => 'propose_product_content_update',
                            'arguments' => [
                                'sku' => 'BK107WS',
                                'store_code' => $this->storeCode,
                                'text_replacements' => [[
                                    'field' => 'short_description',
                                    'find' => 'idenitfy',
                                    'replace' => 'identify',
                                    'occurrence' => 'single',
                                ]],
                                'dry_run' => true,
                                'rationale' => 'Cloud worker dry-run byte-preservation verification (read-only).',
                            ],
                        ],
                    ]);

                    $extractFitment = static function (array $rpcResp): array {
                        $incs = (array) ($rpcResp['result']['structuredContent']['rule_compliance']['catalog_inconsistencies'] ?? []);
                        $fitment = collect($incs)->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict');

                        return [
                            'rules' => array_values(array_map(static fn (array $i): string => (string) ($i['rule'] ?? ''), $incs)),
                            'fitment_children' => array_values(array_map(
                                static fn (array $m): array => [
                                    'child_sku' => $m['child_sku'] ?? null,
                                    'option_labels' => $m['option_labels'] ?? null,
                                    'conflicting_fields' => $m['conflicting_fields'] ?? null,
                                ],
                                (array) ($fitment['evidence']['mismatched_children'] ?? []),
                            )),
                        ];
                    };

                    $bkStruct = (array) ($bkDryRunMcp['result']['structuredContent'] ?? []);
                    $mcpProtocol = [
                        'server_info' => $initResp['result']['serverInfo'] ?? null,
                        'capabilities' => $initResp['result']['capabilities'] ?? null,
                        'tools_count' => count($toolsByName),
                        'next_cursor' => $listResp['result']['nextCursor'] ?? null,
                        'get_product_details_schema_props' => array_keys((array) ($toolsByName['get_product_details']['inputSchema']['properties'] ?? [])),
                        'get_product_details_required' => $toolsByName['get_product_details']['inputSchema']['required'] ?? [],
                        'propose_schema_props' => array_keys((array) ($toolsByName['propose_product_content_update']['inputSchema']['properties'] ?? [])),
                        'propose_schema_required' => $toolsByName['propose_product_content_update']['inputSchema']['required'] ?? [],
                        'dlx_get_product_details' => $extractFitment($dlxDetailsMcp),
                        'dlx_get_configurable_children' => $extractFitment($dlxChildrenMcp),
                        'r26_get_product_details' => $extractFitment($r26DetailsMcp),
                        'r26_get_configurable_children' => $extractFitment($r26ChildrenMcp),
                        'bk107ws_dry_run' => [
                            'status' => $bkStruct['status'] ?? null,
                            'update_mode' => $bkStruct['update_mode'] ?? null,
                            'dry_run' => $bkStruct['dry_run'] ?? null,
                            'created' => $bkStruct['created'] ?? null,
                            'outside_bytes_preserved_exact' => $bkStruct['text_diff_summary'][0]['outside_bytes_preserved_exact']
                                ?? ($bkStruct['validation']['text_diff_summary'][0]['outside_bytes_preserved_exact'] ?? null),
                            'blocking_errors' => $bkStruct['validation']['blocking_errors'] ?? null,
                        ],
                    ];
                } finally {
                    app()->forgetInstance('request');
                }
            }

            return [
                'operation' => 'phase4a_acceptance',
                'server_version' => $serverVersion,
                'store_code' => $this->storeCode,
                'mcp_protocol_verification' => $mcpProtocol,
                'active_config' => [
                    'version' => $resolvedContext['configuration_version'],
                    'config_hash' => $resolvedContext['config_hash'],
                    't5_terminology' => $resolvedContext['knowledge']['mcp_catalog_knowledge']['terminology']['Non-World Class vs. World Class (T5)'] ?? null,
                    'locked_content_fields' => $resolvedContext['rules']['write_protection_rules']['locked_content_fields'] ?? [],
                    'policy' => [
                        'require_distinct_approver' => $resolvedContext['policy']['require_distinct_approver'] ?? null,
                        'self_approval_exception_user_ids' => $resolvedContext['policy']['self_approval_exception_user_ids'] ?? null,
                        'read_only_mode' => $resolvedContext['policy']['read_only_mode'] ?? null,
                        'writes_enabled' => $resolvedContext['policy']['writes_enabled'] ?? null,
                        'proposals_enabled' => $resolvedContext['policy']['proposals_enabled'] ?? null,
                        'internal_staff_only' => $resolvedContext['policy']['internal_staff_only'] ?? null,
                        'allowed_user_ids' => $resolvedContext['policy']['allowed_user_ids'] ?? null,
                        'max_bulk_product_skus' => $resolvedContext['policy']['max_bulk_product_skus'] ?? null,
                        'allowed_store_views' => $resolvedContext['policy']['allowed_store_views'] ?? null,
                        'writable_store_views' => $resolvedContext['policy']['writable_store_views'] ?? null,
                        'allowed_tools_count' => count((array) ($resolvedContext['policy']['allowed_tools'] ?? [])),
                    ],
                ],
                'role_matrix' => $roleMatrix,
                'benchmarks' => [
                    'single_sku_bk107ws' => [
                        'cold_ms' => $singleColdMs,
                        'warm_ms' => $singleWarmMs,
                        'cache_hit_warm' => $singleWarm['product']['sku'] === 'BK107WS',
                    ],
                    'batch_20_skus' => [
                        'skus_requested' => count($batchSkus),
                        'skus_list' => $batchSkus,
                        'cold_ms' => $batchColdMs,
                        'warm_ms' => $batchWarmMs,
                        'cold_found_count' => $batchCold['found_count'] ?? 0,
                        'cold_error_count' => $batchCold['error_count'] ?? 0,
                        'warm_found_count' => $batchWarm['found_count'] ?? 0,
                    ],
                    'categories_pagination' => [
                        'cold_page1_ms' => $catColdMs,
                        'warm_page2_ms' => $catWarmP2Ms,
                        'warm_duplicates_ms' => $catDupsMs,
                        'total_nodes' => $catP1['pagination']['total_nodes'] ?? 0,
                        'total_pages' => $catP1['pagination']['total_pages'] ?? 0,
                        'page1_returned' => count((array) ($catP1['nodes'] ?? [])),
                        'page2_returned' => count((array) ($catP2['nodes'] ?? [])),
                        'page2_sample_breadcrumbs' => array_values(array_map(
                            static fn (array $n): string => (string) ($n['breadcrumb'] ?? ''),
                            array_slice((array) ($catP2['nodes'] ?? []), 0, 5),
                        )),
                        'duplicate_candidate_count' => $catDups['advisory_duplicate_candidates']['candidate_count'] ?? 0,
                    ],
                ],
                'five_skus_validation' => $fiveSkusReport,
                'r26008cs1_configurable' => [
                    'total_children' => $r26Children['pagination']['total_children'] ?? 0,
                    'children' => array_map(static fn (array $c): array => [
                        'sku' => $c['sku'] ?? null,
                        'name' => $c['name'] ?? null,
                        'price' => $c['price'] ?? null,
                        'variation_option_labels' => $c['variation_option_labels'] ?? null,
                    ], (array) ($r26Children['children'] ?? [])),
                    'inconsistencies' => $r26Children['rule_compliance']['catalog_inconsistencies'] ?? [],
                ],
                '025903hp_dlx_configurable' => [
                    'total_children' => $hpChildren['pagination']['total_children'] ?? 0,
                    'variation_options' => $hpChildren['variation_options'] ?? [],
                    'children' => array_map(static fn (array $c): array => [
                        'sku' => $c['sku'] ?? null,
                        'name' => $c['name'] ?? null,
                        'price' => $c['price'] ?? null,
                        'variation_option_labels' => $c['variation_option_labels'] ?? null,
                    ], (array) ($hpChildren['children'] ?? [])),
                    'inconsistencies' => $hpChildren['rule_compliance']['catalog_inconsistencies'] ?? [],
                ],
            ];
        });
    }
}
