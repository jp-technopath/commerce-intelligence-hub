<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\Integration;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Connectors\Magento\MagentoReadOnlyGuard;
use App\Services\Intelligence\CustomerIntelligence\CustomerIntelligenceService;
use App\Services\Intelligence\CustomerIntelligence\MagentoPlatformRuleProvider;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;

/**
 * Resolves the unified 3-layer customer MCP & Shared Customer Intelligence context:
 *   Layer A — Shared Customer Business Intelligence & Knowledge
 *   Layer B — Platform Rules & Security Policies (via MagentoPlatformRuleProvider)
 *   Layer C — Verified Business Performance Intelligence Capability Manifest
 *
 * Strictly excludes internal staff-only Client::$notes, integration secrets, orders, and customer PII.
 */
class McpCustomerContextService
{
    public function __construct(
        protected McpCatalogRuleValidator $validator = new McpCatalogRuleValidator(),
        protected MagentoReadOnlyGuard $readGuard = new MagentoReadOnlyGuard(),
        protected ?CustomerIntelligenceService $intelligenceService = null,
    ) {
        $this->intelligenceService ??= new CustomerIntelligenceService();
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveSharedIntelligenceEnvelope(Client $client, string $platformKey = 'adobe_commerce'): array
    {
        return $this->intelligenceService->resolveEnvelope($client, $platformKey);
    }

    /**
     * @return array{
     *     configuration_version: int|null,
     *     config_hash: string|null,
     *     activated_at: string|null,
     *     customer_intelligence_fingerprint: string,
     *     knowledge: array<string, mixed>,
     *     rules: array<string, mixed>,
     *     policy: array<string, mixed>,
     *     integration_posture: array<string, mixed>,
     *     shared_intelligence_layers: array<string, mixed>
     * }
     */
    public function resolveForClient(Client $client): array
    {
        $envelope = $this->resolveSharedIntelligenceEnvelope($client, 'adobe_commerce');
        $layerA = $envelope['layer_a_shared_business_knowledge'];
        $layerB = $envelope['layer_b_platform_rules_and_policy'];
        $layerC = $envelope['layer_c_performance_intelligence'];

        $knowledge = [
            'shared_business_context' => $layerA['shared_business_context'],
            'shared_business_profile' => $layerA['shared_business_profile'],
            'mcp_catalog_knowledge' => $layerB['platform_knowledge'],
            '_governance_class' => $layerA['_governance_class'],
            '_content_trust' => $layerA['_content_trust'],
            'source_traceability' => $layerA['source_traceability'],
        ];

        $adobe = Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->where('status', IntegrationStatus::Active->value)
            ->orderBy('id')
            ->first(['id', 'integration_type', 'status', 'last_sync_at']);

        return [
            'configuration_version' => $layerB['configuration_version'],
            'config_hash' => $layerB['config_hash'],
            'activated_at' => $layerB['activated_at'],
            'customer_intelligence_fingerprint' => $envelope['customer_intelligence_fingerprint'],
            'knowledge' => $knowledge,
            'rules' => $layerB['rules'],
            'policy' => $layerB['policy'],
            'integration_posture' => [
                'has_active_adobe_commerce' => $adobe !== null,
                'adobe_commerce_integration_id' => $adobe?->id,
                'last_sync_at' => $adobe?->last_sync_at?->toIso8601String(),
            ],
            'shared_intelligence_layers' => [
                'layer_a_fingerprint' => $layerA['layer_a_fingerprint'],
                'layer_b_platform' => $layerB['platform'],
                'layer_b_fingerprint' => $layerB['layer_b_fingerprint'],
                'layer_c_performance_sources' => $layerC['sources'],
                'business_context_graph_manifest' => $layerC['business_context_graph_manifest'],
                'governance_separation' => $envelope['governance_separation'],
            ],
        ];
    }

    public function getActiveConfiguration(Client $client): ?ClientMcpConfiguration
    {
        $provider = $this->intelligenceService->platformProvider('adobe_commerce');
        if ($provider instanceof MagentoPlatformRuleProvider) {
            return $provider->getActiveConfiguration($client);
        }

        return null;
    }

    public function isToolAllowedForClient(Client $client, string $toolName): bool
    {
        if (! (bool) config('mcp.enabled', true)) {
            return false;
        }

        if (! in_array($toolName, McpCatalogRuleValidator::ALL_KNOWN_TOOLS, true)) {
            return false;
        }

        $ctx = $this->resolveForClient($client);
        $allowedTools = $ctx['policy']['allowed_tools'] ?? McpCatalogRuleValidator::READ_TOOLS;

        if (! in_array($toolName, $allowedTools, true)) {
            return false;
        }

        if (in_array($toolName, McpCatalogRuleValidator::WRITE_PROPOSAL_TOOLS, true)) {
            return $client->isMcpProposalsEnabled()
                && (
                    (bool) ($ctx['policy']['proposals_enabled'] ?? false)
                    || (bool) ($ctx['policy']['writes_enabled'] ?? false)
                );
        }

        return true;
    }

    public function resolveEffectiveStoreCode(Client $client, ?string $requestedStoreCode): string
    {
        $ctx = $this->resolveForClient($client);
        $allowedStores = $ctx['policy']['allowed_store_views'] ?? [];
        $defaultStore = $ctx['rules']['store_view_requirements']['default_store_view_code'] ?? null;

        $candidate = ($requestedStoreCode !== null && trim($requestedStoreCode) !== '')
            ? trim($requestedStoreCode)
            : ($defaultStore ?: 'all');

        if ($allowedStores !== [] && $candidate === 'all' && count($allowedStores) === 1) {
            $candidate = $allowedStores[0];
        }

        if ($allowedStores !== [] && $candidate === 'all' && count($allowedStores) > 1) {
            throw new MagentoPolicyViolationException(
                'Customer policy restricts store access; please specify one of the permitted store views: ' . implode(', ', $allowedStores)
            );
        }

        return $this->readGuard->validateStoreCode($candidate, $allowedStores);
    }

    /**
     * Resolve and strictly enforce an explicit non-all/non-admin store view for writes.
     */
    public function resolveWritableStoreCode(Client $client, ?string $requestedStoreCode): string
    {
        $ctx = $this->resolveForClient($client);
        $writableStores = array_values(array_filter(
            array_map('strval', (array) ($ctx['policy']['writable_store_views'] ?? [])),
            static fn (string $s): bool => $s !== '' && ! in_array(strtolower($s), ['all', 'admin', '0'], true),
        ));

        if ($writableStores === []) {
            throw new MagentoPolicyViolationException(
                'No writable storefront views are configured in customer policy (writable_store_views is empty).'
            );
        }

        $candidate = ($requestedStoreCode !== null && trim($requestedStoreCode) !== '')
            ? trim($requestedStoreCode)
            : (count($writableStores) === 1 ? $writableStores[0] : '');

        if ($candidate === '' || in_array(strtolower($candidate), ['all', 'admin', '0'], true)) {
            throw new MagentoPolicyViolationException(
                'Magento writes require an explicit storefront view code (all/admin scope is prohibited). Permitted store views: ' . implode(', ', $writableStores)
            );
        }

        if (preg_match('/^[a-zA-Z0-9_]{1,64}$/', $candidate) !== 1) {
            throw new MagentoPolicyViolationException('Invalid store_code format.');
        }

        if (! in_array($candidate, $writableStores, true)) {
            throw new MagentoPolicyViolationException(
                "Store view [{$candidate}] is not authorized for product content writes. Permitted store views: " . implode(', ', $writableStores)
            );
        }

        return $candidate;
    }
}
