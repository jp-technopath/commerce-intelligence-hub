<?php

declare(strict_types=1);

namespace App\Services\Intelligence\CustomerIntelligence;

use App\Enums\CustomerIntelligenceGovernanceClass;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Services\Intelligence\CustomerIntelligence\Contracts\PlatformRuleProviderInterface;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Layer B — Adobe Commerce / Magento 2 Platform Rules & Operational Policy Provider.
 *
 * Keeps Magento-specific structures (product types, EAV attributes, store views,
 * HTML/PageBuilder safety, protected fields) cleanly separated from Layer A
 * shared customer knowledge.
 */
class MagentoPlatformRuleProvider implements PlatformRuleProviderInterface
{
    public function platformKey(): string
    {
        return 'adobe_commerce';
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

    /**
     * @return array{
     *     platform: string,
     *     schema_version: string|null,
     *     configuration_version: int|null,
     *     config_hash: string|null,
     *     activated_at: string|null,
     *     platform_knowledge: array<string, mixed>,
     *     rules: array<string, mixed>,
     *     policy: array<string, mixed>,
     *     governance_classes: array<string, string>,
     *     layer_b_fingerprint: string
     * }
     */
    public function resolvePlatformContext(Client $client): array
    {
        $activeConfig = $this->getActiveConfiguration($client);

        $platformKnowledge = is_array($activeConfig?->knowledge_json) ? $activeConfig->knowledge_json : [];
        $rules = is_array($activeConfig?->rules_json) ? $activeConfig->rules_json : [];
        $rawPolicy = is_array($activeConfig?->policy_json) ? $activeConfig->policy_json : [];
        $policy = $this->enforceGlobalPolicyFloor($rawPolicy, $rules);

        $fingerprint = $activeConfig?->config_hash ?: hash(
            'sha256',
            json_encode([
                'platform' => $this->platformKey(),
                'rules' => $rules,
                'policy' => $policy,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'
        );

        return [
            'platform' => $this->platformKey(),
            'schema_version' => $activeConfig?->schema_version,
            'configuration_version' => $activeConfig?->version,
            'config_hash' => $activeConfig?->config_hash,
            'activated_at' => $activeConfig?->activated_at?->toIso8601String(),
            'platform_knowledge' => $platformKnowledge,
            'rules' => $rules,
            'policy' => $policy,
            'governance_classes' => [
                'platform_knowledge' => CustomerIntelligenceGovernanceClass::AdvisoryBusinessKnowledge->value,
                'rules' => CustomerIntelligenceGovernanceClass::MandatoryBusinessRules->value,
                'policy' => CustomerIntelligenceGovernanceClass::SecurityPoliciesAndPermissions->value,
            ],
            'layer_b_fingerprint' => $fingerprint,
        ];
    }

    /**
     * Enforce server-side global security floors so customer configuration can never
     * widen limits, bypass read-only or single-store rules, or unlock protected endpoints.
     *
     * @param  array<string, mixed>  $rawPolicy
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function enforceGlobalPolicyFloor(array $rawPolicy, array $rules): array
    {
        $globalMaxPage = (int) config('mcp.catalog_limits.max_page_size', 25);
        $globalMaxBulk = max(1, min(20, (int) config('mcp.catalog_limits.max_bulk_product_skus', 20)));
        $globalMaxChildren = (int) config('mcp.catalog_limits.max_configurable_children', 100);
        $globalMaxInventory = (int) config('mcp.catalog_limits.max_inventory_skus', 10);
        $defaultTtl = max(1, (int) config('mcp.proposals.default_ttl_hours', 72));
        $maxTtl = max($defaultTtl, (int) config('mcp.proposals.max_ttl_hours', 168));

        $writesEnabled = app(\App\Services\Mcp\McpAuthorizationService::class)->isGlobalWritesEnabled()
            && (bool) ($rawPolicy['writes_enabled'] ?? false);
        $proposalsEnabled = $writesEnabled || (
            (bool) config('mcp.proposals_enabled', true)
            && (bool) ($rawPolicy['proposals_enabled'] ?? false)
        );

        $readTools = McpCatalogRuleValidator::READ_TOOLS;
        $knownTools = McpCatalogRuleValidator::ALL_KNOWN_TOOLS;

        $allowedTools = $proposalsEnabled ? $knownTools : $readTools;
        if (isset($rawPolicy['allowed_tools']) && is_array($rawPolicy['allowed_tools'])) {
            $allowedTools = array_values(array_intersect($rawPolicy['allowed_tools'], $knownTools));
            if (! $proposalsEnabled) {
                $allowedTools = array_values(array_intersect($allowedTools, $readTools));
            }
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

        $writableStores = array_values(array_filter(
            array_map('strval', (array) ($rawPolicy['writable_store_views'] ?? [])),
            static fn (string $code): bool => $code !== '' && ! in_array(strtolower($code), ['all', 'admin', '0'], true),
        ));
        if ($effectiveStores !== []) {
            $writableStores = array_values(array_intersect($writableStores, $effectiveStores));
        }

        $allowedWriteFields = McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS;
        if (isset($rawPolicy['allowed_write_fields']) && is_array($rawPolicy['allowed_write_fields'])) {
            $allowedWriteFields = array_values(array_intersect(
                array_map('strval', $rawPolicy['allowed_write_fields']),
                McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS,
            ));
        }

        $allowedUserIds = array_values(array_unique(array_filter(array_map(
            'intval',
            (array) ($rawPolicy['allowed_user_ids'] ?? []),
        ), static fn (int $id): bool => $id > 0)));

        $selfApprovalExceptionIds = array_values(array_unique(array_filter(array_map(
            'intval',
            (array) ($rawPolicy['self_approval_exception_user_ids'] ?? []),
        ), static fn (int $id): bool => $id > 0)));

        $ttlHours = isset($rawPolicy['proposal_ttl_hours']) ? (int) $rawPolicy['proposal_ttl_hours'] : $defaultTtl;

        return [
            'read_only_mode' => ! $writesEnabled,
            'proposals_enabled' => $proposalsEnabled,
            'writes_enabled' => $writesEnabled,
            'internal_staff_only' => (bool) ($rawPolicy['internal_staff_only'] ?? false),
            'allowed_user_ids' => $allowedUserIds,
            'allowed_tools' => $allowedTools,
            'allowed_store_views' => $effectiveStores,
            'writable_store_views' => $writableStores,
            'allowed_write_fields' => $allowedWriteFields,
            'proposal_ttl_hours' => max(1, min($ttlHours, $maxTtl)),
            'require_distinct_approver' => array_key_exists('require_distinct_approver', $rawPolicy)
                ? (bool) $rawPolicy['require_distinct_approver']
                : true,
            'self_approval_exception_user_ids' => $selfApprovalExceptionIds,
            'max_page_size' => max(1, min((int) ($rawPolicy['max_page_size'] ?? $globalMaxPage), $globalMaxPage)),
            'max_bulk_product_skus' => max(1, min((int) ($rawPolicy['max_bulk_product_skus'] ?? $globalMaxBulk), $globalMaxBulk)),
            'max_configurable_children' => max(1, min((int) ($rawPolicy['max_configurable_children'] ?? $globalMaxChildren), $globalMaxChildren)),
            'max_inventory_skus' => max(1, min((int) ($rawPolicy['max_inventory_skus'] ?? $globalMaxInventory), $globalMaxInventory)),
            'allow_shared_magento_token' => (bool) ($rawPolicy['allow_shared_magento_token'] ?? config('mcp.magento.allow_shared_integration_token', false)),
        ];
    }
}
