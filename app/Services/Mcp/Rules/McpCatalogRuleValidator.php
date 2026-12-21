<?php

namespace App\Services\Mcp\Rules;

use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * Deterministic validation & read-inspection engine for per-customer MCP
 * catalog rules, customer knowledge structure, and operational security floors.
 */
class McpCatalogRuleValidator
{
    /**
     * @var list<string>
     */
    public const WRITABLE_CONTENT_FIELDS = [
        'name',
        'short_description',
        'description',
        'meta_title',
        'meta_description',
    ];

    /**
     * @var list<string>
     */
    public const READ_TOOLS = [
        'ping',
        'who_am_i',
        'connection_diagnostics',
        'get_customer_context_and_rules',
        'get_store_hierarchy',
        'search_products',
        'get_product_details',
        'get_configurable_product_children',
        'get_attributes_and_sets',
        'get_categories',
        'get_product_inventory',
    ];

    /**
     * @var list<string>
     */
    public const WRITE_PROPOSAL_TOOLS = [
        'propose_product_content_update',
        'get_content_proposals',
    ];

    /**
     * @var list<string>
     */
    public const ALL_KNOWN_TOOLS = [
        'ping',
        'who_am_i',
        'connection_diagnostics',
        'get_customer_context_and_rules',
        'get_store_hierarchy',
        'search_products',
        'get_product_details',
        'get_configurable_product_children',
        'get_attributes_and_sets',
        'get_categories',
        'get_product_inventory',
        'propose_product_content_update',
        'get_content_proposals',
    ];

    /**
     * Validate and normalize a 3-layer customer MCP configuration payload.
     *
     * @return array{knowledge: array<string, mixed>, rules: array<string, mixed>, policy: array<string, mixed>}
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function validateConfiguration(
        array $payload,
        bool $allowPolicyOverrides = false,
        ?array $existingActivePolicy = null,
    ): array {
        $knowledge = is_array($payload['knowledge'] ?? null) ? $payload['knowledge'] : [];
        $rules = is_array($payload['rules'] ?? null) ? $payload['rules'] : [];
        $incomingPolicy = $payload['policy'] ?? null;

        if (! $allowPolicyOverrides && is_array($incomingPolicy) && $incomingPolicy !== []) {
            throw new AuthorizationException(
                'Operational security policy cannot be modified by customer proposals (mcp.config_publish required).'
            );
        }

        $normalizedKnowledge = $this->normalizeKnowledge($knowledge);
        $normalizedRules = $this->normalizeRules($rules);

        if ($allowPolicyOverrides) {
            $normalizedPolicy = $this->normalizePolicy(is_array($incomingPolicy) ? $incomingPolicy : []);
        } elseif ($existingActivePolicy !== null && $existingActivePolicy !== []) {
            $normalizedPolicy = $this->normalizePolicy($existingActivePolicy);
        } else {
            $normalizedPolicy = $this->normalizePolicy([]);
        }

        return [
            'knowledge' => $normalizedKnowledge,
            'rules' => $normalizedRules,
            'policy' => $normalizedPolicy,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function neutralTemplate(): array
    {
        return [
            'schema_version' => '1.1',
            'knowledge' => [
                'catalog_summary' => '',
                'terminology' => [],
                'content_guidelines' => [],
                'variation_guidance' => '',
                'fitment_guidance' => '',
            ],
            'rules' => [
                'product_structure' => [
                    'supported_product_types' => ['simple', 'configurable'],
                    'configurable_requires_variation_attributes' => false,
                    'variation_attribute_codes' => [],
                    'require_parent_child_sku_prefix_match' => false,
                ],
                'naming_conventions' => [
                    'sku_regex' => null,
                    'name_regex' => null,
                    'name_min_length' => null,
                    'name_max_length' => null,
                    'disallowed_terms' => [],
                    'must_preserve_sku_in_name' => false,
                ],
                'description_formatting' => [
                    'allow_html' => true,
                    'allowed_html_tags' => ['p', 'ul', 'ol', 'li', 'strong', 'em', 'br'],
                    'forbidden_html_patterns' => ['<script', '<iframe', 'onerror=', 'onload='],
                    'required_sections' => [],
                    'html_template_guidance' => '',
                    'max_short_description_length' => null,
                    'max_description_length' => null,
                ],
                'seo_rules' => [
                    'meta_title_max_length' => 255,
                    'meta_title_recommended_min' => 30,
                    'meta_title_recommended_max' => 60,
                    'meta_description_max_length' => 500,
                    'meta_description_recommended_min' => 70,
                    'meta_description_recommended_max' => 160,
                    'disallowed_seo_terms' => [],
                ],
                'terminology_rules' => [
                    'forbidden_terms' => [],
                    'preferred_terms' => [],
                ],
                'technical_fact_rules' => [
                    'block_on_unverified_tokens' => true,
                    'must_preserve_existing_technical_tokens' => false,
                    'allowed_baseline_terms' => [],
                ],
                'write_protection_rules' => [
                    'locked_content_fields' => [],
                    'protected_skus' => [],
                    'protected_product_types' => [],
                ],
                'required_attributes' => [
                    'global' => [],
                    'by_product_type' => [],
                    'by_attribute_set_id' => [],
                ],
                'attribute_mappings' => [],
                'store_view_requirements' => [
                    'default_store_view_code' => null,
                    'allowed_store_view_codes' => [],
                    'store_specific_required_attributes' => [],
                    'localized_store_views' => [],
                ],
            ],
            'policy' => [
                'read_only_mode' => true,
                'proposals_enabled' => false,
                'writes_enabled' => false,
                'internal_staff_only' => false,
                'allowed_user_ids' => [],
                'allowed_tools' => self::READ_TOOLS,
                'allowed_store_views' => [],
                'writable_store_views' => [],
                'allowed_write_fields' => self::WRITABLE_CONTENT_FIELDS,
                'proposal_ttl_hours' => 72,
                'require_distinct_approver' => true,
                'self_approval_exception_user_ids' => [],
                'max_page_size' => (int) config('mcp.catalog_limits.max_page_size', 25),
                'max_configurable_children' => (int) config('mcp.catalog_limits.max_configurable_children', 100),
                'max_inventory_skus' => (int) config('mcp.catalog_limits.max_inventory_skus', 10),
                'allow_shared_magento_token' => false,
            ],
        ];
    }

    /**
     * Evaluate deterministic catalog rules against a normalized product array during reads.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $rules
     * @param  array<int, array<string, mixed>>|null  $configurableChildren
     * @return array{
     *     rules_configured: bool,
     *     compliant: bool,
     *     violation_count: int,
     *     violations: array<int, array{rule: string, field: string, message: string}>,
     *     mapped_attributes: array<string, mixed>
     * }
     */
    public function evaluateProductCompliance(
        array $product,
        array $rules,
        ?string $storeCode = null,
        ?array $configurableChildren = null,
    ): array {
        $mapped = $this->extractMappedAttributes($product, is_array($rules['attribute_mappings'] ?? null) ? $rules['attribute_mappings'] : []);

        if ($rules === []) {
            return [
                'rules_configured' => false,
                'compliant' => true,
                'violation_count' => 0,
                'violations' => [],
                'mapped_attributes' => $mapped,
            ];
        }

        $violations = [];
        $sku = (string) ($product['sku'] ?? '');
        $name = (string) ($product['name'] ?? '');
        $typeId = (string) ($product['type_id'] ?? '');
        $attrSetId = (string) ($product['attribute_set_id'] ?? '');
        $attributes = is_array($product['custom_attributes'] ?? null) ? $product['custom_attributes'] : [];
        $description = (string) ($attributes['description'] ?? $product['description'] ?? '');

        $naming = is_array($rules['naming_conventions'] ?? null) ? $rules['naming_conventions'] : [];
        if (! empty($naming['sku_regex']) && is_string($naming['sku_regex']) && $sku !== '') {
            if (@preg_match($naming['sku_regex'], $sku) !== 1) {
                $violations[] = [
                    'rule' => 'naming_conventions.sku_regex',
                    'field' => 'sku',
                    'message' => "SKU [{$sku}] does not match customer pattern {$naming['sku_regex']}.",
                ];
            }
        }
        if (! empty($naming['name_regex']) && is_string($naming['name_regex']) && $name !== '') {
            if (@preg_match($naming['name_regex'], $name) !== 1) {
                $violations[] = [
                    'rule' => 'naming_conventions.name_regex',
                    'field' => 'name',
                    'message' => "Product name does not match customer naming pattern {$naming['name_regex']}.",
                ];
            }
        }
        if (isset($naming['name_min_length']) && is_int($naming['name_min_length']) && mb_strlen($name) < $naming['name_min_length']) {
            $violations[] = [
                'rule' => 'naming_conventions.name_min_length',
                'field' => 'name',
                'message' => "Product name length is below minimum ({$naming['name_min_length']}).",
            ];
        }
        if (isset($naming['name_max_length']) && is_int($naming['name_max_length']) && mb_strlen($name) > $naming['name_max_length']) {
            $violations[] = [
                'rule' => 'naming_conventions.name_max_length',
                'field' => 'name',
                'message' => "Product name length exceeds maximum ({$naming['name_max_length']}).",
            ];
        }
        foreach ((array) ($naming['disallowed_terms'] ?? []) as $term) {
            if (is_string($term) && $term !== '' && stripos($name, $term) !== false) {
                $violations[] = [
                    'rule' => 'naming_conventions.disallowed_terms',
                    'field' => 'name',
                    'message' => "Product name contains disallowed term [{$term}].",
                ];
            }
        }

        // Required attributes (global, type, attribute set, store view).
        $reqAttrConfig = is_array($rules['required_attributes'] ?? null) ? $rules['required_attributes'] : [];
        $requiredCodes = array_merge(
            (array) ($reqAttrConfig['global'] ?? []),
            (array) ($reqAttrConfig['by_product_type'][$typeId] ?? []),
            (array) ($reqAttrConfig['by_attribute_set_id'][$attrSetId] ?? []),
        );

        $storeReqs = is_array($rules['store_view_requirements'] ?? null) ? $rules['store_view_requirements'] : [];
        if ($storeCode !== null && $storeCode !== 'all') {
            $requiredCodes = array_merge(
                $requiredCodes,
                (array) ($storeReqs['store_specific_required_attributes'][$storeCode] ?? []),
            );
        }

        $requiredCodes = array_values(array_unique(array_filter($requiredCodes, static fn ($c): bool => is_string($c) && $c !== '')));
        foreach ($requiredCodes as $attrCode) {
            $val = $attributes[$attrCode] ?? ($product[$attrCode] ?? null);
            if ($val === null || $val === '' || $val === []) {
                $violations[] = [
                    'rule' => 'required_attributes',
                    'field' => $attrCode,
                    'message' => "Required attribute [{$attrCode}] is missing or empty.",
                ];
            }
        }

        // Description & HTML formatting checks.
        $descConfig = is_array($rules['description_formatting'] ?? null) ? $rules['description_formatting'] : [];
        if ($description !== '') {
            if (array_key_exists('allow_html', $descConfig) && $descConfig['allow_html'] === false && $description !== strip_tags($description)) {
                $violations[] = [
                    'rule' => 'description_formatting.allow_html',
                    'field' => 'description',
                    'message' => 'HTML markup found in description where plain text is required.',
                ];
            }

            $allowedTags = array_values(array_filter(array_map(
                static fn ($t): string => strtolower(trim((string) $t)),
                (array) ($descConfig['allowed_html_tags'] ?? []),
            )));

            if ($allowedTags !== [] && preg_match_all('/<\/?\s*([a-zA-Z0-9]+)\b/', $description, $tagMatches) > 0) {
                $foundTags = array_values(array_unique(array_map('strtolower', $tagMatches[1])));
                $disallowedFound = array_values(array_diff($foundTags, $allowedTags));
                if ($disallowedFound !== []) {
                    $violations[] = [
                        'rule' => 'description_formatting.allowed_html_tags',
                        'field' => 'description',
                        'message' => 'Description uses disallowed HTML tag(s): ' . implode(', ', $disallowedFound) . '.',
                    ];
                }
            }

            foreach ((array) ($descConfig['forbidden_html_patterns'] ?? []) as $pattern) {
                if (is_string($pattern) && $pattern !== '' && stripos($description, $pattern) !== false) {
                    $violations[] = [
                        'rule' => 'description_formatting.forbidden_html_patterns',
                        'field' => 'description',
                        'message' => "Description contains forbidden pattern [{$pattern}].",
                    ];
                }
            }

            foreach ((array) ($descConfig['required_sections'] ?? []) as $sectionText) {
                if (is_string($sectionText) && $sectionText !== '' && stripos($description, $sectionText) === false) {
                    $violations[] = [
                        'rule' => 'description_formatting.required_sections',
                        'field' => 'description',
                        'message' => "Description is missing required section [{$sectionText}].",
                    ];
                }
            }

            if (isset($descConfig['max_description_length']) && is_int($descConfig['max_description_length']) && mb_strlen($description) > $descConfig['max_description_length']) {
                $violations[] = [
                    'rule' => 'description_formatting.max_description_length',
                    'field' => 'description',
                    'message' => "Description exceeds max length ({$descConfig['max_description_length']}).",
                ];
            }
        }

        // Configurable product structure checks.
        $structure = is_array($rules['product_structure'] ?? null) ? $rules['product_structure'] : [];
        if ($typeId !== '' && ! empty($structure['supported_product_types'])) {
            $supported = array_map('strval', (array) $structure['supported_product_types']);
            if (! in_array($typeId, $supported, true)) {
                $violations[] = [
                    'rule' => 'product_structure.supported_product_types',
                    'field' => 'type_id',
                    'message' => "Product type [{$typeId}] is outside configured customer supported_product_types.",
                ];
            }
        }

        if ($typeId === 'configurable' && ! empty($structure['configurable_requires_variation_attributes'])) {
            $options = (array) ($product['configurable_product_options'] ?? []);
            if ($options === [] && $configurableChildren === null) {
                $violations[] = [
                    'rule' => 'product_structure.configurable_requires_variation_attributes',
                    'field' => 'configurable_product_options',
                    'message' => 'Configurable product has no variation attribute options attached.',
                ];
            }
        }

        if ($typeId === 'configurable' && ! empty($structure['require_parent_child_sku_prefix_match']) && is_array($configurableChildren)) {
            foreach ($configurableChildren as $child) {
                $childSku = (string) ($child['sku'] ?? '');
                if ($sku !== '' && $childSku !== '' && ! str_starts_with($childSku, $sku)) {
                    $violations[] = [
                        'rule' => 'product_structure.require_parent_child_sku_prefix_match',
                        'field' => 'children.sku',
                        'message' => "Child SKU [{$childSku}] does not share parent prefix [{$sku}].",
                    ];
                    break;
                }
            }
        }

        return [
            'rules_configured' => true,
            'compliant' => $violations === [],
            'violation_count' => count($violations),
            'violations' => $violations,
            'mapped_attributes' => $mapped,
        ];
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $mappings
     * @return array<string, mixed>
     */
    private function extractMappedAttributes(array $product, array $mappings): array
    {
        $attributes = is_array($product['custom_attributes'] ?? null) ? $product['custom_attributes'] : [];
        $mapped = [];

        foreach ($mappings as $canonicalKey => $magentoCode) {
            if (! is_string($canonicalKey) || ! is_string($magentoCode) || $magentoCode === '') {
                continue;
            }
            if (array_key_exists($magentoCode, $attributes)) {
                $mapped[$canonicalKey] = $attributes[$magentoCode];
            } elseif (array_key_exists($magentoCode, $product)) {
                $mapped[$canonicalKey] = $product[$magentoCode];
            }
        }

        return $mapped;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeKnowledge(array $knowledge): array
    {
        $clean = [];

        foreach (['catalog_summary', 'variation_guidance', 'fitment_guidance', 'notes_for_ai'] as $textKey) {
            if (isset($knowledge[$textKey])) {
                if (! is_string($knowledge[$textKey])) {
                    throw new InvalidArgumentException("knowledge.{$textKey} must be a string.");
                }
                $clean[$textKey] = mb_substr($this->stripControlChars(trim($knowledge[$textKey])), 0, 4000);
            }
        }

        if (isset($knowledge['terminology'])) {
            if (! is_array($knowledge['terminology'])) {
                throw new InvalidArgumentException('knowledge.terminology must be a key-value map.');
            }
            $terms = [];
            foreach ($knowledge['terminology'] as $term => $def) {
                if (is_string($term) && is_string($def) && trim($term) !== '') {
                    $terms[mb_substr($this->stripControlChars(trim($term)), 0, 100)] = mb_substr($this->stripControlChars(trim($def)), 0, 1000);
                }
            }
            $clean['terminology'] = $terms;
        }

        if (isset($knowledge['content_guidelines'])) {
            if (is_string($knowledge['content_guidelines'])) {
                $clean['content_guidelines'] = [mb_substr($this->stripControlChars(trim($knowledge['content_guidelines'])), 0, 4000)];
            } elseif (is_array($knowledge['content_guidelines'])) {
                $clean['content_guidelines'] = array_values(array_filter(array_map(
                    fn ($v): string => is_string($v) ? mb_substr($this->stripControlChars(trim($v)), 0, 1000) : '',
                    $knowledge['content_guidelines'],
                ), static fn (string $v): bool => $v !== ''));
            } else {
                throw new InvalidArgumentException('knowledge.content_guidelines must be a string or array of strings.');
            }
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeRules(array $rules): array
    {
        $normalized = [];

        if (isset($rules['product_structure'])) {
            if (! is_array($rules['product_structure'])) {
                throw new InvalidArgumentException('rules.product_structure must be an array.');
            }
            $ps = $rules['product_structure'];
            $normalized['product_structure'] = [
                'supported_product_types' => $this->stringList($ps['supported_product_types'] ?? []),
                'configurable_requires_variation_attributes' => (bool) ($ps['configurable_requires_variation_attributes'] ?? false),
                'variation_attribute_codes' => $this->codeList($ps['variation_attribute_codes'] ?? []),
                'require_parent_child_sku_prefix_match' => (bool) ($ps['require_parent_child_sku_prefix_match'] ?? false),
            ];
        }

        if (isset($rules['naming_conventions'])) {
            if (! is_array($rules['naming_conventions'])) {
                throw new InvalidArgumentException('rules.naming_conventions must be an array.');
            }
            $nc = $rules['naming_conventions'];
            $skuRegex = $this->validateRegex($nc['sku_regex'] ?? null, 'rules.naming_conventions.sku_regex');
            $nameRegex = $this->validateRegex($nc['name_regex'] ?? null, 'rules.naming_conventions.name_regex');

            $minLen = isset($nc['name_min_length']) && $nc['name_min_length'] !== '' ? (int) $nc['name_min_length'] : null;
            $maxLen = isset($nc['name_max_length']) && $nc['name_max_length'] !== '' ? (int) $nc['name_max_length'] : null;
            if ($minLen !== null && ($minLen < 0 || $minLen > 500)) {
                throw new InvalidArgumentException('rules.naming_conventions.name_min_length must be between 0 and 500.');
            }
            if ($maxLen !== null && ($maxLen < 1 || $maxLen > 500)) {
                throw new InvalidArgumentException('rules.naming_conventions.name_max_length must be between 1 and 500.');
            }
            if ($minLen !== null && $maxLen !== null && $minLen > $maxLen) {
                throw new InvalidArgumentException('name_min_length cannot exceed name_max_length.');
            }

            $normalized['naming_conventions'] = [
                'sku_regex' => $skuRegex,
                'sku_example' => isset($nc['sku_example']) && is_string($nc['sku_example']) ? mb_substr(trim($nc['sku_example']), 0, 120) : null,
                'name_regex' => $nameRegex,
                'name_min_length' => $minLen,
                'name_max_length' => $maxLen,
                'disallowed_terms' => $this->stringList($nc['disallowed_terms'] ?? []),
                'must_preserve_sku_in_name' => (bool) ($nc['must_preserve_sku_in_name'] ?? false),
            ];
        }

        if (isset($rules['description_formatting'])) {
            if (! is_array($rules['description_formatting'])) {
                throw new InvalidArgumentException('rules.description_formatting must be an array.');
            }
            $df = $rules['description_formatting'];
            $tags = [];
            foreach ((array) ($df['allowed_html_tags'] ?? []) as $tag) {
                $t = strtolower(trim((string) $tag));
                if ($t !== '') {
                    if (preg_match('/^[a-z0-9]+$/', $t) !== 1) {
                        throw new InvalidArgumentException("Invalid HTML tag name [{$t}].");
                    }
                    $tags[] = $t;
                }
            }

            $maxShortLen = isset($df['max_short_description_length']) && $df['max_short_description_length'] !== '' ? (int) $df['max_short_description_length'] : null;
            if ($maxShortLen !== null && ($maxShortLen < 1 || $maxShortLen > 20000)) {
                throw new InvalidArgumentException('rules.description_formatting.max_short_description_length must be between 1 and 20000.');
            }

            $maxDescLen = isset($df['max_description_length']) && $df['max_description_length'] !== '' ? (int) $df['max_description_length'] : null;
            if ($maxDescLen !== null && ($maxDescLen < 1 || $maxDescLen > 100000)) {
                throw new InvalidArgumentException('rules.description_formatting.max_description_length must be between 1 and 100000.');
            }

            $normalized['description_formatting'] = [
                'allow_html' => (bool) ($df['allow_html'] ?? true),
                'allowed_html_tags' => array_values(array_unique($tags)),
                'forbidden_html_patterns' => $this->stringList($df['forbidden_html_patterns'] ?? []),
                'required_sections' => $this->stringList($df['required_sections'] ?? []),
                'html_template_guidance' => isset($df['html_template_guidance']) && is_string($df['html_template_guidance'])
                    ? mb_substr($this->stripControlChars(trim($df['html_template_guidance'])), 0, 2000)
                    : '',
                'max_short_description_length' => $maxShortLen,
                'max_description_length' => $maxDescLen,
            ];
        }

        if (isset($rules['required_attributes'])) {
            if (! is_array($rules['required_attributes'])) {
                throw new InvalidArgumentException('rules.required_attributes must be an array.');
            }
            $ra = $rules['required_attributes'];
            $byType = [];
            foreach ((array) ($ra['by_product_type'] ?? []) as $type => $codes) {
                $byType[trim((string) $type)] = $this->codeList($codes);
            }
            $bySet = [];
            foreach ((array) ($ra['by_attribute_set_id'] ?? []) as $setId => $codes) {
                $bySet[trim((string) $setId)] = $this->codeList($codes);
            }

            $normalized['required_attributes'] = [
                'global' => $this->codeList($ra['global'] ?? []),
                'by_product_type' => $byType,
                'by_attribute_set_id' => $bySet,
            ];
        }

        if (isset($rules['attribute_mappings'])) {
            if (! is_array($rules['attribute_mappings'])) {
                throw new InvalidArgumentException('rules.attribute_mappings must be an associative map.');
            }
            $mappings = [];
            foreach ($rules['attribute_mappings'] as $canonical => $magentoCode) {
                $c = trim((string) $canonical);
                $m = trim((string) $magentoCode);
                if ($c === '' || $m === '') {
                    continue;
                }
                if (preg_match('/^[a-zA-Z0-9_]{1,64}$/', $m) !== 1) {
                    throw new InvalidArgumentException("Invalid mapped Magento attribute code [{$m}].");
                }
                $mappings[mb_substr($c, 0, 64)] = $m;
            }
            $normalized['attribute_mappings'] = $mappings;
        }

        if (isset($rules['store_view_requirements'])) {
            if (! is_array($rules['store_view_requirements'])) {
                throw new InvalidArgumentException('rules.store_view_requirements must be an array.');
            }
            $svr = $rules['store_view_requirements'];
            $defaultStore = isset($svr['default_store_view_code']) && is_string($svr['default_store_view_code']) && trim($svr['default_store_view_code']) !== ''
                ? trim($svr['default_store_view_code'])
                : null;
            if ($defaultStore !== null && preg_match('/^[a-zA-Z0-9_]{1,64}$/', $defaultStore) !== 1) {
                throw new InvalidArgumentException("Invalid default_store_view_code [{$defaultStore}].");
            }

            $storeReqAttrs = [];
            foreach ((array) ($svr['store_specific_required_attributes'] ?? []) as $sCode => $codes) {
                $sc = trim((string) $sCode);
                if (preg_match('/^[a-zA-Z0-9_]{1,64}$/', $sc) !== 1) {
                    throw new InvalidArgumentException("Invalid store code [{$sc}] in store_specific_required_attributes.");
                }
                $storeReqAttrs[$sc] = $this->codeList($codes);
            }

            $normalized['store_view_requirements'] = [
                'default_store_view_code' => $defaultStore,
                'allowed_store_view_codes' => $this->codeList($svr['allowed_store_view_codes'] ?? []),
                'store_specific_required_attributes' => $storeReqAttrs,
                'localized_store_views' => $this->codeList($svr['localized_store_views'] ?? []),
            ];
        }

        if (isset($rules['seo_rules'])) {
            if (! is_array($rules['seo_rules'])) {
                throw new InvalidArgumentException('rules.seo_rules must be an array.');
            }
            $seo = $rules['seo_rules'];
            $metaTitleMax = isset($seo['meta_title_max_length']) ? (int) $seo['meta_title_max_length'] : 255;
            $metaDescMax = isset($seo['meta_description_max_length']) ? (int) $seo['meta_description_max_length'] : 500;
            $normalized['seo_rules'] = [
                'meta_title_max_length' => max(10, min($metaTitleMax, 255)),
                'meta_title_recommended_min' => max(0, min((int) ($seo['meta_title_recommended_min'] ?? 30), 255)),
                'meta_title_recommended_max' => max(10, min((int) ($seo['meta_title_recommended_max'] ?? 60), 255)),
                'meta_description_max_length' => max(20, min($metaDescMax, 2000)),
                'meta_description_recommended_min' => max(0, min((int) ($seo['meta_description_recommended_min'] ?? 70), 2000)),
                'meta_description_recommended_max' => max(20, min((int) ($seo['meta_description_recommended_max'] ?? 160), 2000)),
                'disallowed_seo_terms' => $this->stringList($seo['disallowed_seo_terms'] ?? []),
            ];
        }

        if (isset($rules['terminology_rules'])) {
            if (! is_array($rules['terminology_rules'])) {
                throw new InvalidArgumentException('rules.terminology_rules must be an array.');
            }
            $tr = $rules['terminology_rules'];
            $preferred = [];
            foreach ((array) ($tr['preferred_terms'] ?? []) as $avoid => $prefer) {
                if (is_string($avoid) && is_string($prefer) && trim($avoid) !== '' && trim($prefer) !== '') {
                    $preferred[mb_substr($this->stripControlChars(trim($avoid)), 0, 120)] = mb_substr($this->stripControlChars(trim($prefer)), 0, 120);
                }
            }
            $normalized['terminology_rules'] = [
                'forbidden_terms' => $this->stringList($tr['forbidden_terms'] ?? []),
                'preferred_terms' => $preferred,
            ];
        }

        if (isset($rules['technical_fact_rules'])) {
            if (! is_array($rules['technical_fact_rules'])) {
                throw new InvalidArgumentException('rules.technical_fact_rules must be an array.');
            }
            $tfr = $rules['technical_fact_rules'];
            $normalized['technical_fact_rules'] = [
                'block_on_unverified_tokens' => (bool) ($tfr['block_on_unverified_tokens'] ?? true),
                'must_preserve_existing_technical_tokens' => (bool) ($tfr['must_preserve_existing_technical_tokens'] ?? false),
                'allowed_baseline_terms' => $this->stringList($tfr['allowed_baseline_terms'] ?? []),
            ];
        }

        if (isset($rules['write_protection_rules'])) {
            if (! is_array($rules['write_protection_rules'])) {
                throw new InvalidArgumentException('rules.write_protection_rules must be an array.');
            }
            $wpr = $rules['write_protection_rules'];
            $lockedFields = $this->codeList($wpr['locked_content_fields'] ?? []);
            $invalidLocked = array_values(array_diff($lockedFields, self::WRITABLE_CONTENT_FIELDS));
            if ($invalidLocked !== []) {
                throw new InvalidArgumentException('Unknown field(s) in locked_content_fields: ' . implode(', ', $invalidLocked));
            }
            $normalized['write_protection_rules'] = [
                'locked_content_fields' => $lockedFields,
                'protected_skus' => $this->stringList($wpr['protected_skus'] ?? []),
                'protected_product_types' => $this->codeList($wpr['protected_product_types'] ?? []),
            ];
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePolicy(array $policy): array
    {
        $writesEnabled = (bool) ($policy['writes_enabled'] ?? false);
        $proposalsEnabled = array_key_exists('proposals_enabled', $policy)
            ? (bool) $policy['proposals_enabled']
            : $writesEnabled;
        if ($writesEnabled) {
            $proposalsEnabled = true;
        }
        if (array_key_exists('read_only_mode', $policy) && $policy['read_only_mode'] === false && ! $writesEnabled) {
            throw new InvalidArgumentException('Phase 2 strictly requires read_only_mode=true when writes_enabled is false.');
        }

        $globalMaxPage = (int) config('mcp.catalog_limits.max_page_size', 25);
        $globalMaxChildren = (int) config('mcp.catalog_limits.max_configurable_children', 100);
        $globalMaxInventory = (int) config('mcp.catalog_limits.max_inventory_skus', 10);
        $defaultTtl = max(1, (int) config('mcp.proposals.default_ttl_hours', 72));
        $maxTtl = max($defaultTtl, (int) config('mcp.proposals.max_ttl_hours', 168));

        $allowedTools = ($proposalsEnabled || $writesEnabled) ? self::ALL_KNOWN_TOOLS : self::READ_TOOLS;
        if (isset($policy['allowed_tools'])) {
            $requestedTools = $this->stringList($policy['allowed_tools']);
            $unknown = array_values(array_diff($requestedTools, self::ALL_KNOWN_TOOLS));
            if ($unknown !== []) {
                throw new InvalidArgumentException('Unknown MCP tool(s) in policy.allowed_tools: ' . implode(', ', $unknown));
            }
            $allowedTools = $requestedTools;
        }

        $writableStores = $this->codeList($policy['writable_store_views'] ?? []);
        foreach ($writableStores as $sw) {
            if (in_array(strtolower($sw), ['all', 'admin', '0'], true)) {
                throw new InvalidArgumentException("Store code [{$sw}] is prohibited in policy.writable_store_views.");
            }
        }

        $allowedWriteFields = self::WRITABLE_CONTENT_FIELDS;
        if (isset($policy['allowed_write_fields'])) {
            $requestedWriteFields = $this->codeList($policy['allowed_write_fields']);
            $unknownFields = array_values(array_diff($requestedWriteFields, self::WRITABLE_CONTENT_FIELDS));
            if ($unknownFields !== []) {
                throw new InvalidArgumentException('Unsupported field(s) in policy.allowed_write_fields: ' . implode(', ', $unknownFields));
            }
            $allowedWriteFields = $requestedWriteFields;
        }

        $maxPage = isset($policy['max_page_size']) ? (int) $policy['max_page_size'] : $globalMaxPage;
        $maxChildren = isset($policy['max_configurable_children']) ? (int) $policy['max_configurable_children'] : $globalMaxChildren;
        $maxInventory = isset($policy['max_inventory_skus']) ? (int) $policy['max_inventory_skus'] : $globalMaxInventory;

        $parseIdList = static function (mixed $raw, string $field): array {
            if (! is_array($raw)) {
                throw new InvalidArgumentException("{$field} must be an array of positive integer user IDs.");
            }

            return array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)));
        };

        $allowedUserIds = isset($policy['allowed_user_ids'])
            ? $parseIdList($policy['allowed_user_ids'], 'policy.allowed_user_ids')
            : [];
        $selfApprovalExceptionIds = isset($policy['self_approval_exception_user_ids'])
            ? $parseIdList($policy['self_approval_exception_user_ids'], 'policy.self_approval_exception_user_ids')
            : [];

        $ttlHours = isset($policy['proposal_ttl_hours']) ? (int) $policy['proposal_ttl_hours'] : $defaultTtl;

        return [
            'read_only_mode' => ! $writesEnabled,
            'proposals_enabled' => $proposalsEnabled,
            'writes_enabled' => $writesEnabled,
            'internal_staff_only' => (bool) ($policy['internal_staff_only'] ?? false),
            'allowed_user_ids' => $allowedUserIds,
            'allowed_tools' => $allowedTools,
            'allowed_store_views' => $this->codeList($policy['allowed_store_views'] ?? []),
            'writable_store_views' => $writableStores,
            'allowed_write_fields' => $allowedWriteFields,
            'proposal_ttl_hours' => max(1, min($ttlHours, $maxTtl)),
            'require_distinct_approver' => array_key_exists('require_distinct_approver', $policy)
                ? (bool) $policy['require_distinct_approver']
                : true,
            'self_approval_exception_user_ids' => $selfApprovalExceptionIds,
            'max_page_size' => max(1, min($maxPage, $globalMaxPage)),
            'max_configurable_children' => max(1, min($maxChildren, $globalMaxChildren)),
            'max_inventory_skus' => max(1, min($maxInventory, $globalMaxInventory)),
            'allow_shared_magento_token' => (bool) ($policy['allow_shared_magento_token'] ?? false),
        ];
    }

    private function validateRegex(mixed $pattern, string $field): ?string
    {
        if ($pattern === null || $pattern === '') {
            return null;
        }

        if (! is_string($pattern) || strlen($pattern) > 255) {
            throw new InvalidArgumentException("{$field} must be a regex string under 255 characters.");
        }

        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException("{$field} is not a valid PCRE pattern.");
        }

        return $pattern;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            fn ($v): string => is_string($v) ? mb_substr($this->stripControlChars(trim($v)), 0, 200) : '',
            $items,
        ), static fn (string $v): bool => $v !== '')));
    }

    /**
     * @return list<string>
     */
    private function codeList(mixed $items): array
    {
        $codes = $this->stringList($items);

        foreach ($codes as $code) {
            if (preg_match('/^[a-zA-Z0-9_]{1,64}$/', $code) !== 1) {
                throw new InvalidArgumentException("Invalid identifier code [{$code}].");
            }
        }

        return $codes;
    }

    private function stripControlChars(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    }
}
