<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\User;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;

class TranspartsPilotConfigurationBuilder
{
    public function __construct(
        protected McpCatalogRuleValidator $validator = new McpCatalogRuleValidator(),
    ) {
    }

    /**
     * Build the Phase 4A Transparts configuration payload (`v7`) without mutating persisted state.
     *
     * @return array{
     *     knowledge: array<string, mixed>,
     *     rules: array<string, mixed>,
     *     policy: array<string, mixed>,
     *     previous_active_version: int|null,
     *     next_version: int,
     *     change_summary: string
     * }
     */
    public function buildV7Payload(Client $client): array
    {
        $active = ClientMcpConfiguration::query()
            ->forClient($client->id)
            ->active()
            ->orderByDesc('version')
            ->first();

        $base = $this->validator->neutralTemplate();
        $knowledge = is_array($active?->knowledge_json) ? $active->knowledge_json : $base['knowledge'];
        $rules = is_array($active?->rules_json) ? $active->rules_json : $base['rules'];
        $policy = is_array($active?->policy_json) ? $active->policy_json : $base['policy'];

        $terminology = is_array($knowledge['terminology'] ?? null) ? $knowledge['terminology'] : [];
        $terminology['Non-World Class vs. World Class (T5)'] = '[VERIFIED on BK107WS & BK149WS, TPF-51] Both BK107WS (Non-World Class) and BK149WS (World Class) reference T5 transmission casting 13-52; casting 13-52 alone cannot distinguish World Class from Non-World Class versions. Confirm exact kit SKU and catalog attributes rather than inferring version from casting 13-52.';
        $knowledge['terminology'] = $terminology;

        $naming = is_array($rules['naming_conventions'] ?? null) ? $rules['naming_conventions'] : [];
        $naming['must_preserve_sku_in_name'] = true;
        $naming['must_preserve_sku_in_name_advisory'] = true;
        $rules['naming_conventions'] = $naming;

        $seoRules = is_array($rules['seo_rules'] ?? null) ? $rules['seo_rules'] : [];
        $seoRules['flag_missing_on_visible_products'] = true;
        $seoRules['require_seo_mandatory'] = false;
        $rules['seo_rules'] = $seoRules;

        $termRules = is_array($rules['terminology_rules'] ?? null) ? $rules['terminology_rules'] : [];
        $preferred = is_array($termRules['preferred_terms'] ?? null) ? $termRules['preferred_terms'] : [];
        $preferred['idenitfy'] = 'identify';
        $termRules['preferred_terms'] = $preferred;
        $termRules['enforce_preferred_terms_mandatory'] = false;
        $termRules['competing_brands'] = array_values(array_unique(array_merge(
            (array) ($termRules['competing_brands'] ?? []),
            ['Raybestos', 'Alto', 'BorgWarner', 'Sonnax', 'Transtec', 'Superior', 'TransGo', 'Exedy', 'Luk'],
        )));
        $rules['terminology_rules'] = $termRules;

        $rules['catalog_inconsistency_rules'] = [
            'enabled' => true,
            'variation_price_spread_ratio_threshold' => 2.0,
            'check_variation_year_range_mismatch' => true,
            'resolve_configurable_option_labels' => true,
            'check_brand_title_description_conflict' => true,
        ];

        $policy['read_only_mode'] = true;
        $policy['writes_enabled'] = false;
        $policy['proposals_enabled'] = true;
        $policy['internal_staff_only'] = true;
        $policy['require_distinct_approver'] = true;
        $policy['self_approval_exception_user_ids'] = [];
        $policy['max_bulk_product_skus'] = 20;
        if (empty($policy['allowed_user_ids'])) {
            $policy['allowed_user_ids'] = [2, 4];
        }

        $validated = $this->validator->validateConfiguration([
            'knowledge' => $knowledge,
            'rules' => $rules,
            'policy' => $policy,
        ], allowPolicyOverrides: true);

        return [
            'knowledge' => $validated['knowledge'],
            'rules' => $validated['rules'],
            'policy' => $validated['policy'],
            'previous_active_version' => $active?->version,
            'next_version' => ClientMcpConfiguration::nextVersionForClient((int) $client->id),
            'change_summary' => 'Phase 4A (TPF-51): Correct T5 casting 13-52 provenance note (BK107WS & BK149WS), enable 3-tier catalog rules (PageBuilder, SEO, advisory idenitfy->identify, inconsistency detection), keep writes disabled and require_distinct_approver=true.',
        ];
    }

    public function createAndActivate(Client $client, User $actor): ClientMcpConfiguration
    {
        $payload = $this->buildV7Payload($client);

        $config = ClientMcpConfiguration::create([
            'client_id' => $client->id,
            'version' => $payload['next_version'],
            'schema_version' => '1.1',
            'status' => ClientMcpConfiguration::STATUS_DRAFT,
            'knowledge_json' => $payload['knowledge'],
            'rules_json' => $payload['rules'],
            'policy_json' => $payload['policy'],
            'change_summary' => $payload['change_summary'],
            'previous_active_version' => $payload['previous_active_version'],
            'created_by' => $actor->id,
        ]);

        $config->activate($actor);

        return $config->fresh();
    }
}
