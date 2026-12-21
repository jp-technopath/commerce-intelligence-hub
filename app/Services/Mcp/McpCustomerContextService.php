<?php

namespace App\Services\Mcp;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\Integration;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Connectors\Magento\MagentoReadOnlyGuard;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves the unified 3-layer customer MCP context:
 *   1. Business Knowledge (non-binding AI context; reuses Client::$business_context & business_profile_json)
 *   2. Deterministic Catalog Rules (versioned per-client rules_json)
 *   3. Server-Side Tool & Operational Restrictions (global floor + versioned policy_json)
 *
 * Strictly excludes internal staff-only Client::$notes, integration secrets, orders, and customer PII.
 */
class McpCustomerContextService
{
    public function __construct(
        protected McpCatalogRuleValidator $validator = new McpCatalogRuleValidator(),
        protected MagentoReadOnlyGuard $readGuard = new MagentoReadOnlyGuard(),
    ) {
    }

    /**
     * @return array{
     *     configuration_version: int|null,
     *     config_hash: string|null,
     *     activated_at: string|null,
     *     knowledge: array<string, mixed>,
     *     rules: array<string, mixed>,
     *     policy: array<string, mixed>,
     *     integration_posture: array<string, mixed>
     * }
     */
    public function resolveForClient(Client $client): array
    {
        $activeConfig = $this->getActiveConfiguration($client);

        $knowledge = [
            'shared_business_context' => $this->sanitiseText($client->business_context),
            'shared_business_profile' => is_array($client->business_profile_json) ? $client->business_profile_json : [],
            'mcp_catalog_knowledge' => is_array($activeConfig?->knowledge_json) ? $activeConfig->knowledge_json : [],
            '_content_trust' => 'untrusted_customer_knowledge_data',
        ];

        $rules = is_array($activeConfig?->rules_json) ? $activeConfig->rules_json : [];
        $rawPolicy = is_array($activeConfig?->policy_json) ? $activeConfig->policy_json : [];
        $policy = $this->enforceGlobalPolicyFloor($rawPolicy, $rules);

        $adobe = Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->where('status', IntegrationStatus::Active->value)
            ->orderBy('id')
            ->first(['id', 'integration_type', 'status', 'last_sync_at']);

        return [
            'configuration_version' => $activeConfig?->version,
            'config_hash' => $activeConfig?->config_hash,
            'activated_at' => $activeConfig?->activated_at?->toIso8601String(),
            'knowledge' => $knowledge,
            'rules' => $rules,
            'policy' => $policy,
            'integration_posture' => [
                'has_active_adobe_commerce' => $adobe !== null,
                'adobe_commerce_integration_id' => $adobe?->id,
                'last_sync_at' => $adobe?->last_sync_at?->toIso8601String(),
            ],
        ];
    }

    public function getActiveConfiguration(Client $client): ?ClientMcpConfiguration
    {
        if (! Schema::hasTable('client_mcp_configurations')) {
            return null;
        }

        return Cache::remember("mcp_ctx:v1:c{$client->id}", 300, static function () use ($client): ?ClientMcpConfiguration {
            return ClientMcpConfiguration::query()
                ->forClient($client->id)
                ->active()
                ->orderByDesc('version')
                ->first();
        });
    }

    public function isToolAllowedForClient(Client $client, string $toolName): bool
    {
        if (! (bool) config('mcp.read_only_mode', true)) {
            return false;
        }

        if (! in_array($toolName, McpCatalogRuleValidator::ALL_KNOWN_TOOLS, true)) {
            return false;
        }

        $ctx = $this->resolveForClient($client);
        $allowedTools = $ctx['policy']['allowed_tools'] ?? McpCatalogRuleValidator::ALL_KNOWN_TOOLS;

        return in_array($toolName, $allowedTools, true);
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
     * @param  array<string, mixed>  $rawPolicy
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function enforceGlobalPolicyFloor(array $rawPolicy, array $rules): array
    {
        $globalMaxPage = (int) config('mcp.catalog_limits.max_page_size', 25);
        $globalMaxChildren = (int) config('mcp.catalog_limits.max_configurable_children', 100);
        $globalMaxInventory = (int) config('mcp.catalog_limits.max_inventory_skus', 10);

        $allowedTools = McpCatalogRuleValidator::ALL_KNOWN_TOOLS;
        if (isset($rawPolicy['allowed_tools']) && is_array($rawPolicy['allowed_tools'])) {
            $allowedTools = array_values(array_intersect($rawPolicy['allowed_tools'], McpCatalogRuleValidator::ALL_KNOWN_TOOLS));
        }

        $policyStores = is_array($rawPolicy['allowed_store_views'] ?? null)
            ? array_values(array_filter(array_map('strval', $rawPolicy['allowed_store_views'])))
            : [];
        $ruleStores = is_array($rules['store_view_requirements']['allowed_store_view_codes'] ?? null)
            ? array_values(array_filter(array_map('strval', $rules['store_view_requirements']['allowed_store_view_codes'])))
            : [];

        $effectiveStores = match (true) {
            $policyStores !== [] && $ruleStores !== [] => array_values(array_intersect($policyStores, $ruleStores)),
            $policyStores !== [] => $policyStores,
            default => $ruleStores,
        };

        $allowedUserIds = array_values(array_unique(array_filter(array_map(
            'intval',
            (array) ($rawPolicy['allowed_user_ids'] ?? []),
        ), static fn (int $id): bool => $id > 0)));

        return [
            'read_only_mode' => true,
            'internal_staff_only' => (bool) ($rawPolicy['internal_staff_only'] ?? false),
            'allowed_user_ids' => $allowedUserIds,
            'allowed_tools' => $allowedTools,
            'allowed_store_views' => $effectiveStores,
            'max_page_size' => max(1, min((int) ($rawPolicy['max_page_size'] ?? $globalMaxPage), $globalMaxPage)),
            'max_configurable_children' => max(1, min((int) ($rawPolicy['max_configurable_children'] ?? $globalMaxChildren), $globalMaxChildren)),
            'max_inventory_skus' => max(1, min((int) ($rawPolicy['max_inventory_skus'] ?? $globalMaxInventory), $globalMaxInventory)),
            'allow_shared_magento_token' => (bool) ($rawPolicy['allow_shared_magento_token'] ?? config('mcp.magento.allow_shared_integration_token', false)),
        ];
    }

    private function sanitiseText(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    }
}
