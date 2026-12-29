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
     * Explicit multi-word storefront cross-listing phrases used to separate
     * "other listings" references inside long descriptions from primary fitment copy.
     * Deliberately excludes broad single words or conversational phrases ("another",
     * "if you need", "if you have a") so legitimate copy is never suppressed.
     *
     * @var list<string>
     */
    private const DEFAULT_CROSS_LISTING_PHRASES = [
        'see our other listings',
        'see other listings',
        'view our other listings',
        'check our other listings',
        'in our other listings',
        'sold separately in our store',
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

    public function __construct(
        protected ?HtmlPreservingTextPatcher $htmlInspector = null,
        protected ?LayeredContentQualityScanner $qualityScanner = null,
    ) {
        $this->htmlInspector ??= new HtmlPreservingTextPatcher();
        $this->qualityScanner ??= new LayeredContentQualityScanner();
    }

    /**
     * @return array<string, mixed>
     */
    public function neutralTemplate(): array
    {
        return [
            'schema_version' => '1.2',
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
                    'must_preserve_sku_in_name_advisory' => false,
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
                'dynamic_content_patterns' => [
                    'enabled' => false,
                    'pattern_label' => null,
                    'allowed_wrapper_class_prefixes' => [],
                    'allowed_css_selector_prefixes' => [],
                    'allowed_css_properties' => ['display'],
                    'block_full_field_overwrite' => true,
                ],
                'seo_rules' => [
                    'meta_title_max_length' => 255,
                    'meta_title_recommended_min' => 30,
                    'meta_title_recommended_max' => 60,
                    'meta_description_max_length' => 500,
                    'meta_description_recommended_min' => 70,
                    'meta_description_recommended_max' => 160,
                    'disallowed_seo_terms' => [],
                    'flag_missing_on_visible_products' => true,
                    'require_seo_mandatory' => false,
                ],
                'terminology_rules' => [
                    'forbidden_terms' => [],
                    'preferred_terms' => [],
                    'enforce_preferred_terms_mandatory' => false,
                    'competing_brands' => [],
                ],
                'spelling_and_quality_rules' => [
                    'enabled' => false,
                    'industry_vertical' => null,
                    'approved_brands' => [],
                    'approved_custom_words' => [],
                ],
                'catalog_inconsistency_rules' => [
                    'enabled' => true,
                    'variation_price_spread_ratio_threshold' => 2.0,
                    'check_variation_year_range_mismatch' => false,
                    'check_metadata_year_range_mismatch' => false,
                    'check_child_sku_metadata_mismatch' => true,
                    'resolve_configurable_option_labels' => false,
                    'check_brand_title_description_conflict' => true,
                    'structured_fitment_attributes' => [],
                    'alternative_reference_phrases' => self::DEFAULT_CROSS_LISTING_PHRASES,
                ],
                'technical_fact_rules' => [
                    'block_on_unverified_tokens' => true,
                    'must_preserve_existing_technical_tokens' => false,
                    'allowed_baseline_terms' => [],
                ],
                'inventory_rules' => [
                    'store_default_manage_stock' => null,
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
                'max_bulk_product_skus' => (int) config('mcp.catalog_limits.max_bulk_product_skus', 20),
                'max_configurable_children' => (int) config('mcp.catalog_limits.max_configurable_children', 100),
                'max_inventory_skus' => (int) config('mcp.catalog_limits.max_inventory_skus', 10),
                'allow_shared_magento_token' => false,
            ],
        ];
    }

    /**
     * Evaluate deterministic three-tier catalog rules against a normalized product array during reads:
     *   1. Mandatory failures (populates legacy `violations` + `mandatory_failures`, determines `compliant`)
     *   2. Advisory recommendations (`advisory_recommendations`)
     *   3. Potential catalog inconsistencies (`catalog_inconsistencies`, evidence-only for human review)
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $rules
     * @param  array<int, array<string, mixed>>|null  $configurableChildren
     * @return array<string, mixed>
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
                'mandatory_failure_count' => 0,
                'mandatory_failures' => [],
                'advisory_count' => 0,
                'advisory_recommendations' => [],
                'inconsistency_count' => 0,
                'catalog_inconsistencies' => [],
                'existing_legacy_issue_count' => 0,
                'existing_legacy_content_issues' => [],
                'validation_categories' => [
                    'mandatory_security_violations' => [],
                    'newly_introduced_violations' => [],
                    'existing_legacy_content_issues' => [],
                    'advisory_recommendations' => [],
                    'catalog_inconsistencies' => [],
                ],
                'pagebuilder_detected' => false,
                'dynamic_content_detected' => false,
                'mapped_attributes' => $mapped,
            ];
        }

        $mandatory = [];
        $mandatorySecurity = [];
        $existingLegacyIssues = [];
        $advisories = [];
        $inconsistencies = [];
        $pagebuilderDetected = false;
        $dynamicContentDetected = false;

        $sku = (string) ($product['sku'] ?? '');
        $name = (string) ($product['name'] ?? '');
        $typeId = (string) ($product['type_id'] ?? '');
        $attrSetId = (string) ($product['attribute_set_id'] ?? '');
        $status = isset($product['status']) ? (int) $product['status'] : null;
        $visibility = isset($product['visibility']) ? (int) $product['visibility'] : null;
        $attributes = is_array($product['custom_attributes'] ?? null) ? $product['custom_attributes'] : [];
        $description = (string) ($attributes['description'] ?? $product['description'] ?? '');
        $shortDescription = (string) ($attributes['short_description'] ?? $product['short_description'] ?? '');
        $metaTitle = trim((string) ($attributes['meta_title'] ?? $product['meta_title'] ?? ''));
        $metaDescription = trim((string) ($attributes['meta_description'] ?? $product['meta_description'] ?? ''));

        $naming = is_array($rules['naming_conventions'] ?? null) ? $rules['naming_conventions'] : [];
        if (! empty($naming['sku_regex']) && is_string($naming['sku_regex']) && $sku !== '') {
            if (@preg_match($naming['sku_regex'], $sku) !== 1) {
                $mandatory[] = [
                    'rule' => 'naming_conventions.sku_regex',
                    'field' => 'sku',
                    'message' => "SKU [{$sku}] does not match customer pattern {$naming['sku_regex']}.",
                ];
            }
        }
        if (! empty($naming['name_regex']) && is_string($naming['name_regex']) && $name !== '') {
            if (@preg_match($naming['name_regex'], $name) !== 1) {
                $mandatory[] = [
                    'rule' => 'naming_conventions.name_regex',
                    'field' => 'name',
                    'message' => "Product name does not match customer naming pattern {$naming['name_regex']}.",
                ];
            }
        }
        if (isset($naming['name_min_length']) && is_int($naming['name_min_length']) && mb_strlen($name) < $naming['name_min_length']) {
            $mandatory[] = [
                'rule' => 'naming_conventions.name_min_length',
                'field' => 'name',
                'message' => "Product name length is below minimum ({$naming['name_min_length']}).",
            ];
        }
        if (isset($naming['name_max_length']) && is_int($naming['name_max_length']) && mb_strlen($name) > $naming['name_max_length']) {
            $mandatory[] = [
                'rule' => 'naming_conventions.name_max_length',
                'field' => 'name',
                'message' => "Product name length exceeds maximum ({$naming['name_max_length']}).",
            ];
        }
        foreach ((array) ($naming['disallowed_terms'] ?? []) as $term) {
            if (is_string($term) && $term !== '' && stripos($name, $term) !== false) {
                $mandatory[] = [
                    'rule' => 'naming_conventions.disallowed_terms',
                    'field' => 'name',
                    'message' => "Product name contains disallowed term [{$term}].",
                ];
            }
        }
        if (! empty($naming['must_preserve_sku_in_name_advisory']) && $sku !== '' && $name !== '' && stripos($name, $sku) === false) {
            $advisories[] = [
                'rule' => 'naming_conventions.sku_prefix_convention',
                'field' => 'name',
                'message' => "Product name does not include SKU [{$sku}] (customer convention pending/advisory check).",
            ];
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
                $mandatory[] = [
                    'rule' => 'required_attributes',
                    'field' => $attrCode,
                    'message' => "Required attribute [{$attrCode}] is missing or empty.",
                ];
            }
        }

        // Description & HTML formatting checks across BOTH description and short_description
        // using HTML5 tokenizer + DOMDocument AST + SafeCssBlockInspector for consistent validation.
        $descConfig = is_array($rules['description_formatting'] ?? null) ? $rules['description_formatting'] : [];
        $dynamicPatternConfig = is_array($rules['dynamic_content_patterns'] ?? null) ? $rules['dynamic_content_patterns'] : [];
        $allowedTags = array_values(array_filter(array_map(
            static fn ($t): string => strtolower(trim((string) $t)),
            (array) ($descConfig['allowed_html_tags'] ?? []),
        )));
        $blockingDisallowedTags = ['script', 'iframe', 'object', 'embed', 'form', 'style', 'svg', 'math', 'div', 'base', 'meta', 'link'];

        foreach (['description' => $description, 'short_description' => $shortDescription] as $htmlField => $htmlContent) {
            if ($htmlContent === '') {
                continue;
            }

            foreach ((array) ($descConfig['forbidden_html_patterns'] ?? []) as $pattern) {
                if (is_string($pattern) && $pattern !== '' && stripos($htmlContent, $pattern) !== false) {
                    $entry = [
                        'rule' => 'description_formatting.forbidden_html_patterns',
                        'field' => $htmlField,
                        'message' => ucfirst(str_replace('_', ' ', $htmlField)) . " contains forbidden pattern [{$pattern}].",
                    ];
                    $mandatory[] = $entry;
                    $mandatorySecurity[] = $entry;
                }
            }

            if (array_key_exists('allow_html', $descConfig) && $descConfig['allow_html'] === false && $htmlContent !== strip_tags($htmlContent)) {
                $mandatory[] = [
                    'rule' => 'description_formatting.allow_html',
                    'field' => $htmlField,
                    'message' => ucfirst(str_replace('_', ' ', $htmlField)) . ' contains HTML markup where plain text is required.',
                ];
            }

            $htmlInspection = $this->htmlInspector->inspectHtmlField($htmlContent, $allowedTags, $dynamicPatternConfig);
            if ($htmlInspection['pagebuilder_detected']) {
                $pagebuilderDetected = true;
            }
            if ($htmlInspection['dynamic_content_detected']) {
                $dynamicContentDetected = true;
            }

            foreach ($htmlInspection['security_violations'] as $sec) {
                $secEntry = [
                    'rule' => $sec['rule'],
                    'field' => $htmlField,
                    'message' => ucfirst(str_replace('_', ' ', $htmlField)) . ': ' . $sec['message'],
                ];
                $mandatorySecurity[] = $secEntry;
                $mandatory[] = $secEntry;
            }

            if ($allowedTags !== [] && $htmlInspection['disallowed_legacy_tags'] !== []) {
                $structuralOrUnsafeTags = array_values(array_intersect($htmlInspection['disallowed_legacy_tags'], $blockingDisallowedTags));
                $benignLegacyTags = array_values(array_diff($htmlInspection['disallowed_legacy_tags'], $blockingDisallowedTags));

                if ($structuralOrUnsafeTags !== []) {
                    $entry = [
                        'rule' => 'description_formatting.allowed_html_tags',
                        'field' => $htmlField,
                        'message' => ucfirst(str_replace('_', ' ', $htmlField)) . ' uses disallowed HTML tag(s): ' . implode(', ', $structuralOrUnsafeTags) . '.',
                    ];
                    $mandatory[] = $entry;
                    if (array_intersect($structuralOrUnsafeTags, ['script', 'iframe', 'object', 'embed', 'svg', 'math', 'style']) !== []) {
                        $mandatorySecurity[] = $entry;
                    }
                }

                if ($benignLegacyTags !== []) {
                    $existingLegacyIssues[] = [
                        'rule' => 'description_formatting.legacy_html_tag',
                        'field' => $htmlField,
                        'message' => ucfirst(str_replace('_', ' ', $htmlField)) . ' contains existing legacy HTML formatting tag(s) (' . implode(', ', $benignLegacyTags) . ') outside preferred allowed_html_tags. Targeted text_replacements preserves these safely; full-field proposed_fields replacement would reject or strip them.',
                    ];
                }
            }

            if ($htmlField === 'description') {
                foreach ((array) ($descConfig['required_sections'] ?? []) as $sectionText) {
                    if (is_string($sectionText) && $sectionText !== '' && stripos($htmlContent, $sectionText) === false) {
                        $mandatory[] = [
                            'rule' => 'description_formatting.required_sections',
                            'field' => 'description',
                            'message' => "Description is missing required section [{$sectionText}].",
                        ];
                    }
                }

                if (isset($descConfig['max_description_length']) && is_int($descConfig['max_description_length']) && mb_strlen($htmlContent) > $descConfig['max_description_length']) {
                    $mandatory[] = [
                        'rule' => 'description_formatting.max_description_length',
                        'field' => 'description',
                        'message' => "Description exceeds max length ({$descConfig['max_description_length']}).",
                    ];
                }
            } elseif (isset($descConfig['max_short_description_length']) && is_int($descConfig['max_short_description_length']) && mb_strlen($htmlContent) > $descConfig['max_short_description_length']) {
                $mandatory[] = [
                    'rule' => 'description_formatting.max_short_description_length',
                    'field' => 'short_description',
                    'message' => "Short description exceeds max length ({$descConfig['max_short_description_length']}).",
                ];
            }
        }

        // SEO metadata completeness (visible & indexable products only) and length rules.
        $seoRules = is_array($rules['seo_rules'] ?? null) ? $rules['seo_rules'] : [];
        if ($seoRules !== []) {
            $isEnabled = $status === null || $status === 1;
            $isVisibleIndexable = $visibility === null || in_array($visibility, [2, 3, 4], true);
            $flagMissing = array_key_exists('flag_missing_on_visible_products', $seoRules)
                ? (bool) $seoRules['flag_missing_on_visible_products']
                : true;
            $seoMandatory = ! empty($seoRules['require_seo_mandatory']);

            if ($flagMissing && $isEnabled && $isVisibleIndexable) {
                if ($metaTitle === '') {
                    $entry = [
                        'rule' => 'seo_rules.missing_meta_title',
                        'field' => 'meta_title',
                        'message' => 'Meta title is missing or empty on an enabled, visible product.',
                    ];
                    if ($seoMandatory) {
                        $mandatory[] = $entry;
                    } else {
                        $advisories[] = $entry;
                    }
                }
                if ($metaDescription === '') {
                    $entry = [
                        'rule' => 'seo_rules.missing_meta_description',
                        'field' => 'meta_description',
                        'message' => 'Meta description is missing or empty on an enabled, visible product.',
                    ];
                    if ($seoMandatory) {
                        $mandatory[] = $entry;
                    } else {
                        $advisories[] = $entry;
                    }
                }
            }

            if ($metaTitle !== '') {
                $len = mb_strlen($metaTitle);
                $max = (int) ($seoRules['meta_title_max_length'] ?? 255);
                $recMin = (int) ($seoRules['meta_title_recommended_min'] ?? 30);
                $recMax = (int) ($seoRules['meta_title_recommended_max'] ?? 60);
                if ($len > $max) {
                    $mandatory[] = [
                        'rule' => 'seo_rules.meta_title_max_length',
                        'field' => 'meta_title',
                        'message' => "Meta title exceeds maximum length ({$max} chars).",
                    ];
                } elseif ($len < $recMin || $len > $recMax) {
                    $advisories[] = [
                        'rule' => 'seo_rules.meta_title_recommended_range',
                        'field' => 'meta_title',
                        'message' => "Meta title length ({$len} chars) is outside recommended SEO target ({$recMin}–{$recMax} chars).",
                    ];
                }
                foreach ((array) ($seoRules['disallowed_seo_terms'] ?? []) as $seoTerm) {
                    if (is_string($seoTerm) && $seoTerm !== '' && stripos($metaTitle, $seoTerm) !== false) {
                        $mandatory[] = [
                            'rule' => 'seo_rules.disallowed_seo_terms',
                            'field' => 'meta_title',
                            'message' => "Meta title contains disallowed SEO term [{$seoTerm}].",
                        ];
                    }
                }
            }

            if ($metaDescription !== '') {
                $len = mb_strlen($metaDescription);
                $max = (int) ($seoRules['meta_description_max_length'] ?? 500);
                $recMin = (int) ($seoRules['meta_description_recommended_min'] ?? 70);
                $recMax = (int) ($seoRules['meta_description_recommended_max'] ?? 160);
                if ($len > $max) {
                    $mandatory[] = [
                        'rule' => 'seo_rules.meta_description_max_length',
                        'field' => 'meta_description',
                        'message' => "Meta description exceeds maximum length ({$max} chars).",
                    ];
                } elseif ($len < $recMin || $len > $recMax) {
                    $advisories[] = [
                        'rule' => 'seo_rules.meta_description_recommended_range',
                        'field' => 'meta_description',
                        'message' => "Meta description length ({$len} chars) is outside recommended SEO target ({$recMin}–{$recMax} chars).",
                    ];
                }
                foreach ((array) ($seoRules['disallowed_seo_terms'] ?? []) as $seoTerm) {
                    if (is_string($seoTerm) && $seoTerm !== '' && stripos($metaDescription, $seoTerm) !== false) {
                        $mandatory[] = [
                            'rule' => 'seo_rules.disallowed_seo_terms',
                            'field' => 'meta_description',
                            'message' => "Meta description contains disallowed SEO term [{$seoTerm}].",
                        ];
                    }
                }
            }
        }

        // Terminology & known-spelling checks across product text fields (advisory by default).
        $termRules = is_array($rules['terminology_rules'] ?? null) ? $rules['terminology_rules'] : [];
        if ($termRules !== []) {
            $forbiddenTerms = array_values(array_filter(array_map('strval', (array) ($termRules['forbidden_terms'] ?? []))));
            $preferredTerms = is_array($termRules['preferred_terms'] ?? null) ? $termRules['preferred_terms'] : [];
            $enforcePreferred = ! empty($termRules['enforce_preferred_terms_mandatory']);

            $textFields = [
                'name' => $name,
                'short_description' => trim(strip_tags($shortDescription)),
                'description' => trim(strip_tags($description)),
                'meta_title' => $metaTitle,
                'meta_description' => $metaDescription,
            ];

            foreach ($textFields as $fName => $fText) {
                if ($fText === '') {
                    continue;
                }
                foreach ($forbiddenTerms as $term) {
                    if ($term !== '' && stripos($fText, $term) !== false) {
                        $mandatory[] = [
                            'rule' => 'terminology_rules.forbidden_terms',
                            'field' => $fName,
                            'message' => "Field [{$fName}] contains forbidden term [{$term}].",
                        ];
                    }
                }
                foreach ($preferredTerms as $avoid => $prefer) {
                    if (is_string($avoid) && $avoid !== '' && stripos($fText, $avoid) !== false) {
                        $entry = [
                            'rule' => 'terminology_rules.preferred_terms',
                            'field' => $fName,
                            'message' => "Text in [{$fName}] contains [{$avoid}]; suggested customer terminology/spelling is [{$prefer}].",
                        ];
                        if ($enforcePreferred) {
                            $mandatory[] = $entry;
                        } else {
                            $advisories[] = $entry;
                        }
                    }
                }
            }
        }

        // Layer 6 deterministic spelling & content quality advisories (never blocking, respects SKU/technical/brand/industry layers).
        $childSkus = is_array($configurableChildren)
            ? array_values(array_filter(array_map(static fn (array $c): string => (string) ($c['sku'] ?? ''), $configurableChildren)))
            : [];
        $spellingAdvisories = $this->qualityScanner->scanFields(
            [
                'name' => $name,
                'short_description' => $shortDescription,
                'description' => $description,
                'meta_title' => $metaTitle,
                'meta_description' => $metaDescription,
            ],
            [
                'sku' => $sku,
                'child_skus' => $childSkus,
            ],
            $rules,
        );
        foreach ($spellingAdvisories as $sAdv) {
            $advisories[] = $sAdv;
        }

        if ($typeId === 'configurable' && is_array($configurableChildren) && $configurableChildren !== []) {
            $childSpellingCount = 0;
            foreach ($configurableChildren as $child) {
                if (! is_array($child) || $childSpellingCount >= 15) {
                    continue;
                }
                $cSku = trim((string) ($child['sku'] ?? ''));
                $cAttrs = is_array($child['custom_attributes'] ?? null) ? $child['custom_attributes'] : [];
                $childFieldValues = [
                    'name' => trim((string) ($child['name'] ?? '')),
                    'short_description' => (string) ($cAttrs['short_description'] ?? $child['short_description'] ?? ''),
                    'description' => (string) ($cAttrs['description'] ?? $child['description'] ?? ''),
                    'meta_title' => trim((string) ($cAttrs['meta_title'] ?? $child['meta_title'] ?? '')),
                    'meta_description' => trim((string) ($cAttrs['meta_description'] ?? $child['meta_description'] ?? '')),
                ];

                $childAdvisories = $this->qualityScanner->scanFields(
                    $childFieldValues,
                    [
                        'sku' => $cSku !== '' ? $cSku : $sku,
                        'child_skus' => [$cSku],
                    ],
                    $rules,
                );

                foreach ($childAdvisories as $cAdv) {
                    if ($childSpellingCount >= 15) {
                        break;
                    }
                    $cAdv['child_sku'] = $cSku;
                    $cAdv['field'] = "children[{$cSku}].{$cAdv['field']}";
                    $advisories[] = $cAdv;
                    $childSpellingCount++;
                }
            }
        }

        // Configurable product structure checks.
        $structure = is_array($rules['product_structure'] ?? null) ? $rules['product_structure'] : [];
        if ($typeId !== '' && ! empty($structure['supported_product_types'])) {
            $supported = array_map('strval', (array) $structure['supported_product_types']);
            if (! in_array($typeId, $supported, true)) {
                $mandatory[] = [
                    'rule' => 'product_structure.supported_product_types',
                    'field' => 'type_id',
                    'message' => "Product type [{$typeId}] is outside configured customer supported_product_types.",
                ];
            }
        }

        if ($typeId === 'configurable' && ! empty($structure['configurable_requires_variation_attributes'])) {
            $options = (array) ($product['configurable_product_options'] ?? []);
            if ($options === [] && $configurableChildren === null) {
                $mandatory[] = [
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
                    $mandatory[] = [
                        'rule' => 'product_structure.require_parent_child_sku_prefix_match',
                        'field' => 'children.sku',
                        'message' => "Child SKU [{$childSku}] does not share parent prefix [{$sku}].",
                    ];
                    break;
                }
            }
        }

        // Tier 3: Evidence-based catalog inconsistencies for human review (never alters data or assumes which side is right).
        $inconsistencyCfg = is_array($rules['catalog_inconsistency_rules'] ?? null) ? $rules['catalog_inconsistency_rules'] : [];
        $inconsistencyEnabled = $inconsistencyCfg !== [] ? (bool) ($inconsistencyCfg['enabled'] ?? true) : false;

        if ($inconsistencyEnabled) {
            // 3a. Brand keyword conflict between product name and descriptions.
            $competingBrands = array_values(array_filter(array_map('strval', (array) ($termRules['competing_brands'] ?? []))));
            if (! empty($inconsistencyCfg['check_brand_title_description_conflict']) && $competingBrands !== [] && $name !== '') {
                $titleBrands = $this->extractCompetingBrands($name, $competingBrands);
                $bodyText = trim(strip_tags($shortDescription . ' ' . $description));
                $bodyBrands = $bodyText !== '' ? $this->extractCompetingBrands($bodyText, $competingBrands) : [];
                $undisclosedBodyBrands = array_values(array_diff($bodyBrands, $titleBrands));

                if ($titleBrands !== [] && $undisclosedBodyBrands !== []) {
                    $inconsistencies[] = [
                        'rule' => 'catalog_inconsistency.brand_conflict',
                        'field' => 'name,description',
                        'message' => 'Potential brand mismatch for human review: title references [' . implode(', ', $titleBrands) . '] while description references competing brand(s) [' . implode(', ', $undisclosedBodyBrands) . '].',
                        'evidence' => [
                            'title_brands' => $titleBrands,
                            'description_brands' => $bodyBrands,
                            'conflicting_description_brands' => $undisclosedBodyBrands,
                        ],
                    ];
                }
            }

            $selfYearEvidence = $this->extractFieldSegmentedYearEvidence($product, $rules);

            // 3b. Single-product field-independent title vs short/primary description model-year range mismatch.
            if (! empty($inconsistencyCfg['check_variation_year_range_mismatch']) && $selfYearEvidence['name'] !== []) {
                $nameYears = $selfYearEvidence['name'];
                $shortYears = $selfYearEvidence['short_description'];
                $primaryDescYears = $selfYearEvidence['primary_description'];

                if (
                    $shortYears !== []
                    && ! $this->optionYearRangesMatchChildCopy($nameYears, $shortYears)
                    && ! $this->optionYearRangesMatchChildCopy($shortYears, $nameYears)
                ) {
                    $inconsistencies[] = [
                        'rule' => 'catalog_inconsistency.fitment_year_conflict',
                        'field' => 'name,short_description',
                        'message' => 'Potential fitment year-range mismatch between product name and short description requiring human review.',
                        'evidence' => [
                            'name_year_ranges' => $nameYears,
                            'short_description_year_ranges' => $shortYears,
                            'primary_description_year_ranges' => $primaryDescYears,
                        ],
                    ];
                } elseif ($primaryDescYears !== [] && ! $this->yearRangesOverlap($nameYears, $primaryDescYears)) {
                    $inconsistencies[] = [
                        'rule' => 'catalog_inconsistency.fitment_year_conflict',
                        'field' => 'name,description',
                        'message' => 'Potential fitment year-range mismatch between product name and primary description requiring human review.',
                        'evidence' => [
                            'name_year_ranges' => $nameYears,
                            'description_year_ranges' => $primaryDescYears,
                            'excluded_alternative_reference_ranges' => $selfYearEvidence['alternative_references'],
                        ],
                    ];
                }
            }

            // 3c. Configurable child pricing divergence and option-label vs description year mismatches.
            if ($typeId === 'configurable' && is_array($configurableChildren) && $configurableChildren !== []) {
                $threshold = (float) ($inconsistencyCfg['variation_price_spread_ratio_threshold'] ?? 2.0);
                $priced = [];
                foreach ($configurableChildren as $child) {
                    $childStatus = isset($child['status']) ? (int) $child['status'] : 1;
                    $childPrice = isset($child['price']) ? (float) $child['price'] : 0.0;
                    if ($childStatus === 1 && $childPrice > 0.0) {
                        $priced[] = [
                            'sku' => (string) ($child['sku'] ?? ''),
                            'price' => $childPrice,
                        ];
                    }
                }
                if (count($priced) >= 2) {
                    $prices = array_column($priced, 'price');
                    $minPrice = min($prices);
                    $maxPrice = max($prices);
                    if ($minPrice > 0.0 && ($maxPrice / $minPrice) >= $threshold) {
                        $inconsistencies[] = [
                            'rule' => 'catalog_inconsistency.variation_price_spread',
                            'field' => 'children.price',
                            'message' => sprintf(
                                'Configurable variation price spread (min %.2f vs max %.2f, %.2fx) exceeds %.2fx threshold; flag for human pricing review.',
                                $minPrice,
                                $maxPrice,
                                $maxPrice / $minPrice,
                                $threshold,
                            ),
                            'evidence' => [
                                'min_price' => $minPrice,
                                'max_price' => $maxPrice,
                                'spread_ratio' => round($maxPrice / $minPrice, 2),
                                'threshold' => $threshold,
                                'child_prices' => array_slice($priced, 0, 20),
                            ],
                        ];
                    }
                }

                if (! empty($inconsistencyCfg['check_variation_year_range_mismatch'])) {
                    $optionMismatches = [];
                    $childMetadataYearMismatches = [];
                    $siblingVariantCodes = [];

                    foreach ($configurableChildren as $child) {
                        $cSku = (string) ($child['sku'] ?? '');
                        if (preg_match('/^([A-Za-z0-9_\-]+)\s*\(([A-Za-z0-9_\-]+)\)$/', $cSku, $cSkuM) === 1) {
                            $siblingVariantCodes[] = strtoupper((string) $cSkuM[2]);
                        }
                    }

                    $checkMetadataYears = array_key_exists('check_metadata_year_range_mismatch', $inconsistencyCfg)
                        ? (bool) $inconsistencyCfg['check_metadata_year_range_mismatch']
                        : true;
                    $checkChildSkuMeta = array_key_exists('check_child_sku_metadata_mismatch', $inconsistencyCfg)
                        ? (bool) $inconsistencyCfg['check_child_sku_metadata_mismatch']
                        : true;

                    $childSkuConflicts = [];
                    $allOptionYearRangesByChild = [];

                    foreach ($configurableChildren as $childItem) {
                        $cSkuKey = (string) ($childItem['sku'] ?? '');
                        $cLabels = (array) ($childItem['variation_option_labels'] ?? []);
                        $cOptText = implode(' ', array_map('strval', $cLabels));
                        $allOptionYearRangesByChild[$cSkuKey] = $cOptText !== ''
                            ? array_column($this->extractAutomotiveYearRanges($cOptText), 'normalized')
                            : [];
                    }

                    foreach ($configurableChildren as $child) {
                        $childSku = (string) ($child['sku'] ?? '');
                        $optionLabels = (array) ($child['variation_option_labels'] ?? []);
                        $optText = implode(' ', array_map('strval', $optionLabels));
                        $optYears = $optText !== '' ? $this->extractAutomotiveYearRanges($optText) : [];

                        $childAttrs = is_array($child['custom_attributes'] ?? null) ? $child['custom_attributes'] : [];
                        $childEvidence = $this->extractFieldSegmentedYearEvidence($child, $rules);
                        $childCopyYears = $childEvidence['all_primary'];

                        if ($optYears !== [] && $childCopyYears !== []) {
                            $explicitPrimaryFields = [
                                'name' => $childEvidence['name'],
                                'structured_attributes' => $childEvidence['structured_attributes'],
                                'short_description' => $childEvidence['short_description'],
                            ];

                            $hasExplicitMatch = false;
                            $conflictingFields = [];

                            foreach ($explicitPrimaryFields as $fieldKey => $fieldRanges) {
                                if ($fieldRanges === []) {
                                    continue;
                                }

                                if ($this->optionYearRangesMatchChildCopy($optYears, $fieldRanges)) {
                                    $hasExplicitMatch = true;
                                } else {
                                    $conflictingFields[] = $fieldKey;
                                }
                            }

                            $primaryDescRanges = $childEvidence['primary_description'];
                            $ambiguousContext = $childEvidence['ambiguous_reference_context'];

                            if ($primaryDescRanges !== []) {
                                if (! $this->optionYearRangesMatchChildCopy($optYears, $primaryDescRanges)) {
                                    $parentSeriesEncompasses = $hasExplicitMatch
                                        && $conflictingFields === []
                                        && $this->rangesEncompassAll($primaryDescRanges, $optYears);

                                    if (! $parentSeriesEncompasses) {
                                        $conflictingFields[] = 'description';
                                    }
                                } elseif (! $hasExplicitMatch && $conflictingFields === []) {
                                    // Description is the sole fitment source; flag ambiguity if other sibling options or unconfirmed cross-references remain.
                                    $optNormalized = array_column($optYears, 'normalized');
                                    $primaryDescNormalized = array_column($primaryDescRanges, 'normalized');
                                    $siblingConflict = false;

                                    foreach ($allOptionYearRangesByChild as $otherSku => $otherNorms) {
                                        if ($otherSku === $childSku || $otherNorms === []) {
                                            continue;
                                        }
                                        foreach ($otherNorms as $otherNorm) {
                                            if (! in_array($otherNorm, $optNormalized, true) && in_array($otherNorm, $primaryDescNormalized, true)) {
                                                $siblingConflict = true;
                                                break 2;
                                            }
                                        }
                                    }

                                    if ($ambiguousContext || $siblingConflict) {
                                        $ambiguousContext = true;
                                        $conflictingFields[] = 'description';
                                    }
                                }
                            }

                            if ($conflictingFields !== []) {
                                $optionMismatches[] = [
                                    'child_sku' => $childSku,
                                    'option_labels' => $optionLabels,
                                    'option_year_ranges' => $optYears,
                                    'conflicting_fields' => $conflictingFields,
                                    'field_year_ranges' => [
                                        'name' => $childEvidence['name'],
                                        'structured_attributes' => $childEvidence['structured_attributes'],
                                        'short_description' => $childEvidence['short_description'],
                                        'primary_description' => $childEvidence['primary_description'],
                                    ],
                                    'child_copy_year_ranges' => $childCopyYears,
                                    'excluded_alternative_reference_ranges' => $childEvidence['alternative_references'],
                                    'ambiguous_reference_context' => $ambiguousContext,
                                ];
                            }
                        }

                        if ($checkMetadataYears) {
                            $referenceYears = $childCopyYears !== [] ? $childCopyYears : $optYears;
                            if ($referenceYears !== []) {
                                foreach (['meta_title', 'meta_description'] as $mField) {
                                    $mVal = trim((string) ($childAttrs[$mField] ?? $child[$mField] ?? ''));
                                    if ($mVal === '') {
                                        continue;
                                    }
                                    $metaYears = $this->extractAutomotiveYearRanges($mVal);
                                    if ($metaYears !== [] && ! $this->optionYearRangesMatchChildCopy($metaYears, $referenceYears)) {
                                        $childMetadataYearMismatches[] = [
                                            'child_sku' => $childSku,
                                            'field' => $mField,
                                            'metadata_year_ranges' => $metaYears,
                                            'reference_copy_year_ranges' => $childCopyYears,
                                            'option_year_ranges' => $optYears,
                                        ];
                                    }
                                }
                            }
                        }

                        if ($checkChildSkuMeta && $childSku !== '') {
                            $conflict = $this->detectSkuIdentifierMismatch($childSku, $sku, $child, $siblingVariantCodes);
                            if ($conflict !== null) {
                                $childSkuConflicts[] = $conflict;
                            }
                        }
                    }

                    if ($optionMismatches !== []) {
                        $inconsistencies[] = [
                            'rule' => 'catalog_inconsistency.fitment_year_conflict',
                            'field' => 'children.variation_option_labels',
                            'message' => 'Configurable dropdown option year ranges conflict with child product name/description year ranges on ' . count($optionMismatches) . ' variation(s); flag for human review.',
                            'evidence' => [
                                'mismatched_children' => array_slice($optionMismatches, 0, 15),
                            ],
                        ];
                    }

                    if ($childMetadataYearMismatches !== []) {
                        $inconsistencies[] = [
                            'rule' => 'catalog_inconsistency.metadata_year_conflict',
                            'field' => 'children.meta_title,children.meta_description',
                            'message' => 'Child product SEO metadata year ranges conflict with child copy/option year ranges across ' . count($childMetadataYearMismatches) . ' field(s); flag for human review.',
                            'evidence' => [
                                'mismatched_metadata' => array_slice($childMetadataYearMismatches, 0, 20),
                            ],
                        ];
                    }

                    if ($childSkuConflicts !== []) {
                        $inconsistencies[] = [
                            'rule' => 'catalog_inconsistency.sku_identifier_conflict',
                            'field' => 'children.meta_title,children.name',
                            'message' => 'Child SKU variant identifier conflict detected in product metadata/title (e.g. referencing another variant code); flag for human review.',
                            'evidence' => [
                                'conflicting_children' => array_slice($childSkuConflicts, 0, 15),
                            ],
                        ];
                    }
                }
            }

            // Single-product metadata year & SKU self-consistency check (e.g. child SKU inspected individually).
            if (! empty($inconsistencyCfg['check_metadata_year_range_mismatch'])) {
                $bodyYears = $selfYearEvidence['all_primary'];
                $selfMetaMismatches = [];
                if ($bodyYears !== []) {
                    foreach (['meta_title' => $metaTitle, 'meta_description' => $metaDescription] as $mField => $mVal) {
                        if ($mVal === '') {
                            continue;
                        }
                        $metaYears = $this->extractAutomotiveYearRanges($mVal);
                        if ($metaYears !== [] && ! $this->optionYearRangesMatchChildCopy($metaYears, $bodyYears)) {
                            $selfMetaMismatches[] = [
                                'sku' => $sku,
                                'field' => $mField,
                                'metadata_year_ranges' => $metaYears,
                                'product_copy_year_ranges' => $bodyYears,
                            ];
                        }
                    }
                }
                if ($selfMetaMismatches !== []) {
                    $inconsistencies[] = [
                        'rule' => 'catalog_inconsistency.metadata_year_conflict',
                        'field' => 'meta_title,meta_description',
                        'message' => 'Product SEO metadata year range conflicts with product name/description year range; flag for human review.',
                        'evidence' => [
                            'mismatched_metadata' => $selfMetaMismatches,
                        ],
                    ];
                }
            }

            if (array_key_exists('check_child_sku_metadata_mismatch', $inconsistencyCfg) ? (bool) $inconsistencyCfg['check_child_sku_metadata_mismatch'] : true) {
                $selfSkuConflict = $this->detectSkuIdentifierMismatch($sku, null, $product, []);
                if ($selfSkuConflict !== null) {
                    $inconsistencies[] = [
                        'rule' => 'catalog_inconsistency.sku_identifier_conflict',
                        'field' => $selfSkuConflict['field'],
                        'message' => "Product [{$sku}] {$selfSkuConflict['field']} references unexpected SKU/variant identifier [{$selfSkuConflict['found_identifier']}] instead of [{$selfSkuConflict['expected_identifier']}]; flag for human review.",
                        'evidence' => $selfSkuConflict,
                    ];
                }
            }
        }

        return [
            'rules_configured' => true,
            'compliant' => $mandatory === [],
            'violation_count' => count($mandatory),
            'violations' => $mandatory,
            'mandatory_failure_count' => count($mandatory),
            'mandatory_failures' => $mandatory,
            'advisory_count' => count($advisories),
            'advisory_recommendations' => $advisories,
            'inconsistency_count' => count($inconsistencies),
            'catalog_inconsistencies' => $inconsistencies,
            'existing_legacy_issue_count' => count($existingLegacyIssues),
            'existing_legacy_content_issues' => $existingLegacyIssues,
            'validation_categories' => [
                'mandatory_security_violations' => $mandatorySecurity,
                'newly_introduced_violations' => [],
                'existing_legacy_content_issues' => $existingLegacyIssues,
                'advisory_recommendations' => $advisories,
                'catalog_inconsistencies' => $inconsistencies,
            ],
            'pagebuilder_detected' => $pagebuilderDetected,
            'dynamic_content_detected' => $dynamicContentDetected,
            'mapped_attributes' => $mapped,
        ];
    }

    /**
     * Detect child SKU variant mismatch such as `025903HP_DLX (26160Y)` whose meta_title references `26160A`.
     *
     * @param  array<string, mixed>  $productRow
     * @param  list<string>  $siblingVariantCodes
     * @return array<string, mixed>|null
     */
    private function detectSkuIdentifierMismatch(
        string $sku,
        ?string $parentSku,
        array $productRow,
        array $siblingVariantCodes,
    ): ?array {
        $attrs = is_array($productRow['custom_attributes'] ?? null) ? $productRow['custom_attributes'] : [];
        $checkFields = [
            'meta_title' => trim((string) ($attrs['meta_title'] ?? $productRow['meta_title'] ?? '')),
            'meta_description' => trim((string) ($attrs['meta_description'] ?? $productRow['meta_description'] ?? '')),
            'name' => trim((string) ($productRow['name'] ?? '')),
        ];

        // Pattern A: Configurable child variant format `BASE_SKU (VARIANT_CODE)`, e.g. `025903HP_DLX (26160Y)`.
        if (preg_match('/^([A-Za-z0-9_\-]+)\s*\(([A-Za-z0-9_\-]+)\)$/', trim($sku), $skuParts) === 1) {
            $base = (string) $skuParts[1];
            $expectedVar = (string) $skuParts[2];
            $quotedBase = preg_quote($base, '/');

            foreach ($checkFields as $fName => $fVal) {
                if ($fVal === '') {
                    continue;
                }
                if (preg_match_all('/\b' . $quotedBase . '\s*\(([A-Za-z0-9_\-]+)\)/i', $fVal, $refMatches) > 0) {
                    foreach ($refMatches[1] as $foundVar) {
                        if (strcasecmp($foundVar, $expectedVar) !== 0) {
                            return [
                                'child_sku' => $sku,
                                'field' => $fName,
                                'expected_identifier' => $expectedVar,
                                'found_identifier' => $foundVar,
                                'excerpt' => mb_substr($fVal, 0, 140),
                            ];
                        }
                    }
                }

                // Also check explicit sibling variant code appearing when expected variant code is absent.
                if ($siblingVariantCodes !== [] && stripos($fVal, $expectedVar) === false) {
                    foreach ($siblingVariantCodes as $sibCode) {
                        if (strcasecmp($sibCode, $expectedVar) !== 0
                            && preg_match('/\b' . preg_quote($sibCode, '/') . '\b/i', $fVal) === 1
                        ) {
                            return [
                                'child_sku' => $sku,
                                'field' => $fName,
                                'expected_identifier' => $expectedVar,
                                'found_identifier' => $sibCode,
                                'excerpt' => mb_substr($fVal, 0, 140),
                            ];
                        }
                    }
                }
            }
        }

        // Pattern B: Leading `OTHER_SKU - ` in meta_title differing from own SKU (and parent SKU).
        if ($checkFields['meta_title'] !== '' && preg_match('/^([A-Z0-9][A-Z0-9_\-]{3,})\s+-\s+/', $checkFields['meta_title'], $leadM) === 1) {
            $leadToken = (string) $leadM[1];
            $baseOwn = trim((string) preg_replace('/\s*\([^)]+\)$/', '', $sku));
            if (strcasecmp($leadToken, $sku) !== 0
                && strcasecmp($leadToken, $baseOwn) !== 0
                && ($parentSku === null || strcasecmp($leadToken, $parentSku) !== 0)
                && preg_match('/[0-9]/', $leadToken) === 1
            ) {
                return [
                    'child_sku' => $sku,
                    'field' => 'meta_title',
                    'expected_identifier' => $sku,
                    'found_identifier' => $leadToken,
                    'excerpt' => mb_substr($checkFields['meta_title'], 0, 140),
                ];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $brandList
     * @return list<string>
     */
    private function extractCompetingBrands(string $text, array $brandList): array
    {
        $found = [];
        foreach ($brandList as $brand) {
            $quoted = preg_quote(trim($brand), '/');
            if ($quoted !== '' && preg_match('/(?<![a-z0-9])' . $quoted . '(?![a-z0-9])/i', $text) === 1) {
                $found[] = trim($brand);
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Extract normalized automotive model-year intervals across abbreviated (`70-72`, `'73-'76`),
     * mixed (`1970-72`, `1973-76`, `1974-86`), full (`1970-1972`, `1994 to 2004`), and
     * open-ended (`1974-up`, `74-on`, `1974+`) formats while conservatively excluding mechanical
     * casting numbers (such as `13-52`), ambiguous dates (`MM-DD`), and hardware specs (`10-24`).
     *
     * @return list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>
     */
    private function extractAutomotiveYearRanges(string $text): array
    {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $max4k = ((int) date('Y')) + 2;
        $max2k = ((int) date('y')) + 2;
        $spans = [];
        $rangesByNormalized = [];

        $recordRange = function (
            int $start,
            ?int $end,
            bool $openEnded,
            string $raw,
            int $offset,
            int $length,
        ) use (&$spans, &$rangesByNormalized): void {
            $normalized = $openEnded ? "{$start}-up" : "{$start}-{$end}";
            $spans[] = [$offset, $offset + $length];

            if (! isset($rangesByNormalized[$normalized])) {
                $rangesByNormalized[$normalized] = [
                    'start' => $start,
                    'end' => $end,
                    'open_ended' => $openEnded,
                    'normalized' => $normalized,
                    'raw' => trim($raw),
                ];
            }
        };

        $overlapsExistingSpan = static function (int $offset, int $length) use (&$spans): bool {
            $endOffset = $offset + $length;
            foreach ($spans as [$s, $e]) {
                if ($offset < $e && $endOffset > $s) {
                    return true;
                }
            }

            return false;
        };

        $resolveTwoDigitYear = static function (int $twoDigit) use ($max2k): ?int {
            if ($twoDigit >= 55 && $twoDigit <= 99) {
                return 1900 + $twoDigit;
            }
            if ($twoDigit >= 0 && $twoDigit <= $max2k) {
                return 2000 + $twoDigit;
            }

            return null;
        };

        // 1a. Open-ended automotive year ranges: 1974-up, 1974-on, 1974-present, 1974+, 74-up, '74-on
        if (preg_match_all(
            '/(?<![#\d\/.\-])(\'?)(19[5-9]\d|20[0-2]\d|\d{2})\s*(?:[-–—]\s*(?:up|on|present|later|current)|\+)(?![a-z0-9\/\-]|\.\d)/iu',
            $decoded,
            $openMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        ) > 0) {
            foreach ($openMatches as $m) {
                $full = (string) $m[0][0];
                $offset = (int) $m[0][1];
                $len = strlen($full);
                if ($overlapsExistingSpan($offset, $len)) {
                    continue;
                }

                $yearToken = (string) $m[2][0];
                if (strlen($yearToken) === 4) {
                    $start = (int) $yearToken;
                    if ($start < 1950 || $start > $max4k) {
                        continue;
                    }
                } else {
                    $start = $resolveTwoDigitYear((int) $yearToken);
                    if ($start === null) {
                        continue;
                    }
                }

                $recordRange($start, null, true, $full, $offset, $len);
            }
        }

        // 1b. Full 4-digit to 4-digit year ranges: 1970-1972, 1973-1981, 1994 to 2004
        if (preg_match_all(
            '/(?<![#\d\/.\-])(19[5-9]\d|20[0-2]\d)\s*(?:[-–—]|\bto\b)\s*(19[5-9]\d|20[0-2]\d)(?![\d\/\-]|\.\d)/iu',
            $decoded,
            $fourMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        ) > 0) {
            foreach ($fourMatches as $m) {
                $full = (string) $m[0][0];
                $offset = (int) $m[0][1];
                $len = strlen($full);
                if ($overlapsExistingSpan($offset, $len)) {
                    continue;
                }

                $start = (int) $m[1][0];
                $end = (int) $m[2][0];
                if ($end >= $start && $end <= $max4k && ($end - $start) <= 50) {
                    $recordRange($start, $end, false, $full, $offset, $len);
                }
            }
        }

        // 1c. Mixed 4-digit start to 2-digit end: 1970-72, 1973-76, 1974-86, 1998-02
        if (preg_match_all(
            '/(?<![#\d\/.\-])(19[5-9]\d|20[0-2]\d)\s*[-–—]\s*\'?(\d{2})(?!\s*(?:up|on|present|later|current)\b)(?![\d\/\-]|\.\d)/iu',
            $decoded,
            $mixedMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        ) > 0) {
            foreach ($mixedMatches as $m) {
                $full = (string) $m[0][0];
                $offset = (int) $m[0][1];
                $len = strlen($full);
                if ($overlapsExistingSpan($offset, $len)) {
                    continue;
                }

                $start = (int) $m[1][0];
                $endTwo = (int) $m[2][0];
                $century = intdiv($start, 100) * 100;
                $startTwo = $start % 100;

                if ($endTwo >= $startTwo) {
                    $end = $century + $endTwo;
                } elseif ($century === 1900 && $endTwo <= $max2k) {
                    $end = 2000 + $endTwo;
                } else {
                    continue;
                }

                if ($end >= $start && $end <= $max4k && ($end - $start) <= 45) {
                    $recordRange($start, $end, false, $full, $offset, $len);
                }
            }
        }

        // 1d. Abbreviated 2-digit to 2-digit ranges: 70-72, '73-'76, 81-86, 98-02 (excludes casting 13-52 & MM-DD dates)
        if (preg_match_all(
            '/(?<![#\d\/.\-])(\'?)(\d{2})\s*[-–—]\s*\'?(\d{2})(?!\s*(?:up|on|present|later|current|bolt|thread|unc|unf|spline|speed|tooth|teeth|pin|inch|in|mm|cm|lb|oz|qt|pk|pack|pc|piece)\b)(?![\d\/\-]|\.\d)/iu',
            $decoded,
            $twoMatches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        ) > 0) {
            foreach ($twoMatches as $m) {
                $full = (string) $m[0][0];
                $offset = (int) $m[0][1];
                $len = strlen($full);
                if ($overlapsExistingSpan($offset, $len)) {
                    continue;
                }

                $quote = (string) $m[1][0];
                $a = (int) $m[2][0];
                $b = (int) $m[3][0];

                $start = $resolveTwoDigitYear($a);
                $end = $resolveTwoDigitYear($b);
                if ($start === null || $end === null || $end < $start || ($end - $start) > 35) {
                    continue;
                }

                // Ambiguity guard: reject unquoted 2000s pairs resembling MM-DD or generic fastener sizes.
                if ($quote === '' && $a <= $max2k && $b <= $max2k) {
                    if (($a >= 1 && $a <= 12 && $b >= 13 && $b <= 31) || ($end - $start) > 15) {
                        continue;
                    }
                }

                $recordRange($start, $end, false, $full, $offset, $len);
            }
        }

        return array_values($rangesByNormalized);
    }

    /**
     * Extract normalized model-year intervals independently per field and separate
     * explicit cross-listing blocks inside long descriptions from primary fitment copy.
     *
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $rules
     * @return array{
     *     name: list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>,
     *     structured_attributes: list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>,
     *     short_description: list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>,
     *     primary_description: list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>,
     *     alternative_references: list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>,
     *     all_primary: list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>,
     *     ambiguous_reference_context: bool
     * }
     */
    private function extractFieldSegmentedYearEvidence(array $product, array $rules): array
    {
        $attrs = is_array($product['custom_attributes'] ?? null) ? $product['custom_attributes'] : [];
        $inconsistencyCfg = is_array($rules['catalog_inconsistency_rules'] ?? null)
            ? $rules['catalog_inconsistency_rules']
            : [];

        $nameText = (string) ($product['name'] ?? '');
        $nameRanges = $nameText !== '' ? $this->extractAutomotiveYearRanges($nameText) : [];

        $shortDescText = trim(strip_tags((string) ($attrs['short_description'] ?? $product['short_description'] ?? '')));
        $shortRanges = $shortDescText !== '' ? $this->extractAutomotiveYearRanges($shortDescText) : [];

        // Structured fitment attributes from configuration + canonical mappings (ignore raw option-ID integers).
        $structuredCodes = (array) ($inconsistencyCfg['structured_fitment_attributes'] ?? []);
        $mappings = is_array($rules['attribute_mappings'] ?? null) ? $rules['attribute_mappings'] : [];
        foreach (['fitment_years', 'model_years', 'years'] as $mapKey) {
            if (! empty($mappings[$mapKey]) && is_string($mappings[$mapKey])) {
                $structuredCodes[] = $mappings[$mapKey];
            }
        }
        $structuredCodes = array_values(array_unique(array_filter($structuredCodes, static fn ($c): bool => is_string($c) && $c !== '')));
        $structuredByNorm = [];
        foreach ($structuredCodes as $code) {
            $rawVal = $attrs[$code] ?? ($product[$code] ?? null);
            if (! is_string($rawVal) || trim($rawVal) === '' || ctype_digit(trim($rawVal))) {
                continue;
            }
            foreach ($this->extractAutomotiveYearRanges(strip_tags($rawVal)) as $range) {
                $structuredByNorm[$range['normalized']] ??= $range;
            }
        }
        $structuredRanges = array_values($structuredByNorm);

        $crossListingPhrases = array_key_exists('alternative_reference_phrases', $inconsistencyCfg)
            ? $this->filterSafeCrossListingPhrases((array) $inconsistencyCfg['alternative_reference_phrases'])
            : self::DEFAULT_CROSS_LISTING_PHRASES;

        $descHtml = (string) ($attrs['description'] ?? $product['description'] ?? '');
        $primaryDescByNorm = [];
        $altRefByNorm = [];
        $ambiguousReferenceContext = false;

        if ($descHtml !== '') {
            $rawSegments = preg_split('/<\/(?:p|li|tr|div|h[1-6])>|<br\s*\/?>|\r?\n/i', $descHtml) ?: [$descHtml];
            $segments = [];
            foreach ($rawSegments as $rawSegment) {
                $cleanSegment = trim(html_entity_decode(strip_tags((string) $rawSegment), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($cleanSegment !== '') {
                    $segments[] = $cleanSegment;
                }
            }

            $segmentCount = count($segments);
            $i = 0;
            while ($i < $segmentCount) {
                $segment = $segments[$i];
                $matchedPos = null;

                foreach ($crossListingPhrases as $phrase) {
                    $pos = mb_stripos($segment, $phrase);
                    if ($pos !== false && ($matchedPos === null || $pos < $matchedPos)) {
                        $matchedPos = $pos;
                    }
                }

                if ($matchedPos !== null) {
                    $beforeText = trim(mb_substr($segment, 0, $matchedPos));
                    $afterText = trim(mb_substr($segment, $matchedPos));

                    if ($beforeText !== '') {
                        foreach ($this->extractAutomotiveYearRanges($beforeText) as $range) {
                            $primaryDescByNorm[$range['normalized']] ??= $range;
                        }
                    }
                    if ($afterText !== '') {
                        foreach ($this->extractAutomotiveYearRanges($afterText) as $range) {
                            $altRefByNorm[$range['normalized']] ??= $range;
                        }
                    }

                    // Consume consecutive short enumeration blocks immediately following an explicit cross-listing header (2+ blocks with year ranges).
                    $j = $i + 1;
                    $enumBlocks = [];
                    while ($j < $segmentCount && count($enumBlocks) < 12) {
                        $nextSeg = $segments[$j];
                        $nextRanges = $this->extractAutomotiveYearRanges($nextSeg);
                        if ($nextRanges === [] || mb_strlen($nextSeg) > 160) {
                            break;
                        }
                        $enumBlocks[] = $nextRanges;
                        $j++;
                    }

                    if (count($enumBlocks) >= 2) {
                        foreach ($enumBlocks as $blockRanges) {
                            foreach ($blockRanges as $range) {
                                $altRefByNorm[$range['normalized']] ??= $range;
                            }
                        }
                        $i = $j;
                        continue;
                    }

                    $i++;
                    continue;
                }

                foreach ($this->extractAutomotiveYearRanges($segment) as $range) {
                    $primaryDescByNorm[$range['normalized']] ??= $range;
                }
                $i++;
            }
        }

        // Anti-suppression safeguard: never suppress all fitment data if no other primary field/segment provides ranges.
        if ($altRefByNorm !== [] && $nameRanges === [] && $structuredRanges === [] && $shortRanges === [] && $primaryDescByNorm === []) {
            $primaryDescByNorm = $altRefByNorm;
            $altRefByNorm = [];
            $ambiguousReferenceContext = true;
        }

        $allPrimaryByNorm = [];
        foreach ([$nameRanges, $structuredRanges, $shortRanges, array_values($primaryDescByNorm)] as $group) {
            foreach ($group as $range) {
                $allPrimaryByNorm[$range['normalized']] ??= $range;
            }
        }

        return [
            'name' => $nameRanges,
            'structured_attributes' => $structuredRanges,
            'short_description' => $shortRanges,
            'primary_description' => array_values($primaryDescByNorm),
            'alternative_references' => array_values($altRefByNorm),
            'all_primary' => array_values($allPrimaryByNorm),
            'ambiguous_reference_context' => $ambiguousReferenceContext,
        ];
    }

    /**
     * Filter configured cross-listing phrases to explicit multi-word phrases (>= 8 chars)
     * so broad single words such as "another" can never suppress product copy.
     *
     * @param  array<int, mixed>  $phrases
     * @return list<string>
     */
    private function filterSafeCrossListingPhrases(array $phrases): array
    {
        $clean = [];
        foreach ($phrases as $phrase) {
            if (! is_string($phrase)) {
                continue;
            }
            $trimmed = $this->stripControlChars(trim($phrase));
            if ($trimmed !== '' && mb_strlen($trimmed) >= 8 && str_contains($trimmed, ' ')) {
                $clean[] = mb_substr($trimmed, 0, 120);
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * Check whether container intervals (e.g. parent transmission series 1970-1981)
     * fully encompass every target child interval (e.g. 1970-1972).
     *
     * @param  list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>  $containerRanges
     * @param  list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>  $targetRanges
     */
    private function rangesEncompassAll(array $containerRanges, array $targetRanges): bool
    {
        foreach ($targetRanges as $target) {
            $targetEnd = $target['end'] ?? 9999;
            $covered = false;
            foreach ($containerRanges as $container) {
                $containerEnd = $container['end'] ?? 9999;
                if ($container['start'] <= $target['start'] && $containerEnd >= $targetEnd) {
                    $covered = true;
                    break;
                }
            }
            if (! $covered) {
                return false;
            }
        }

        return true;
    }

    /**
     * Exact interval agreement for configurable dropdown option vs. child description fitment checks.
     * Supports equivalent abbreviated/full/open-ended notations and multiple fitment ranges in copy,
     * while catching overlapping-but-different bounds (e.g. 1973-76 vs 1973-1981 -> MISMATCH).
     *
     * @param  list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>  $optionRanges
     * @param  list<array{start: int, end: int|null, open_ended: bool, normalized: string, raw: string}>  $childCopyRanges
     */
    private function optionYearRangesMatchChildCopy(array $optionRanges, array $childCopyRanges): bool
    {
        $childNormalized = array_column($childCopyRanges, 'normalized');

        foreach ($optionRanges as $optRange) {
            if (! in_array($optRange['normalized'], $childNormalized, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{start: int, end: int|null, open_ended?: bool, normalized?: string, raw: string}>  $a
     * @param  list<array{start: int, end: int|null, open_ended?: bool, normalized?: string, raw: string}>  $b
     */
    private function yearRangesOverlap(array $a, array $b): bool
    {
        foreach ($a as $ra) {
            foreach ($b as $rb) {
                $endA = $ra['end'] ?? 9999;
                $endB = $rb['end'] ?? 9999;
                if (max($ra['start'], $rb['start']) <= min($endA, $endB)) {
                    return true;
                }
            }
        }

        return false;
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
                'must_preserve_sku_in_name_advisory' => (bool) ($nc['must_preserve_sku_in_name_advisory'] ?? false),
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
                'flag_missing_on_visible_products' => array_key_exists('flag_missing_on_visible_products', $seo)
                    ? (bool) $seo['flag_missing_on_visible_products']
                    : true,
                'require_seo_mandatory' => (bool) ($seo['require_seo_mandatory'] ?? false),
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
                'enforce_preferred_terms_mandatory' => (bool) ($tr['enforce_preferred_terms_mandatory'] ?? false),
                'competing_brands' => $this->stringList($tr['competing_brands'] ?? []),
            ];
        }

        if (isset($rules['catalog_inconsistency_rules'])) {
            if (! is_array($rules['catalog_inconsistency_rules'])) {
                throw new InvalidArgumentException('rules.catalog_inconsistency_rules must be an array.');
            }
            $cir = $rules['catalog_inconsistency_rules'];
            $ratio = isset($cir['variation_price_spread_ratio_threshold']) ? (float) $cir['variation_price_spread_ratio_threshold'] : 2.0;
            $cirNorm = [
                'enabled' => array_key_exists('enabled', $cir) ? (bool) $cir['enabled'] : true,
                'variation_price_spread_ratio_threshold' => max(1.1, min($ratio, 100.0)),
                'check_variation_year_range_mismatch' => array_key_exists('check_variation_year_range_mismatch', $cir)
                    ? (bool) $cir['check_variation_year_range_mismatch']
                    : false,
                'check_metadata_year_range_mismatch' => array_key_exists('check_metadata_year_range_mismatch', $cir)
                    ? (bool) $cir['check_metadata_year_range_mismatch']
                    : false,
                'check_child_sku_metadata_mismatch' => array_key_exists('check_child_sku_metadata_mismatch', $cir)
                    ? (bool) $cir['check_child_sku_metadata_mismatch']
                    : true,
                'resolve_configurable_option_labels' => (bool) ($cir['resolve_configurable_option_labels'] ?? false),
                'check_brand_title_description_conflict' => array_key_exists('check_brand_title_description_conflict', $cir)
                    ? (bool) $cir['check_brand_title_description_conflict']
                    : true,
            ];
            if (array_key_exists('structured_fitment_attributes', $cir)) {
                $cirNorm['structured_fitment_attributes'] = $this->codeList($cir['structured_fitment_attributes']);
            }
            if (array_key_exists('alternative_reference_phrases', $cir)) {
                $cirNorm['alternative_reference_phrases'] = $this->filterSafeCrossListingPhrases((array) $cir['alternative_reference_phrases']);
            }
            $normalized['catalog_inconsistency_rules'] = $cirNorm;
        }

        if (isset($rules['dynamic_content_patterns'])) {
            if (! is_array($rules['dynamic_content_patterns'])) {
                throw new InvalidArgumentException('rules.dynamic_content_patterns must be an array.');
            }
            $dcp = $rules['dynamic_content_patterns'];
            $selectorPrefixes = [];
            foreach ((array) ($dcp['allowed_css_selector_prefixes'] ?? []) as $sp) {
                $cleanSp = trim((string) $sp);
                if ($cleanSp !== '') {
                    if (preg_match('/^\.?[a-zA-Z0-9_-]{2,48}$/', $cleanSp) !== 1) {
                        throw new InvalidArgumentException("Invalid CSS selector prefix [{$cleanSp}] in dynamic_content_patterns.");
                    }
                    $selectorPrefixes[] = $cleanSp;
                }
            }
            $normalized['dynamic_content_patterns'] = [
                'enabled' => (bool) ($dcp['enabled'] ?? false),
                'pattern_label' => isset($dcp['pattern_label']) && is_string($dcp['pattern_label'])
                    ? mb_substr($this->stripControlChars(trim($dcp['pattern_label'])), 0, 120)
                    : null,
                'allowed_wrapper_class_prefixes' => array_values(array_unique(array_filter(array_map(
                    static fn ($p): string => preg_match('/^[a-zA-Z0-9_-]{2,48}$/', trim((string) $p)) === 1 ? trim((string) $p) : '',
                    (array) ($dcp['allowed_wrapper_class_prefixes'] ?? []),
                )))),
                'allowed_css_selector_prefixes' => array_values(array_unique($selectorPrefixes)),
                'allowed_css_properties' => ['display'],
                'block_full_field_overwrite' => array_key_exists('block_full_field_overwrite', $dcp)
                    ? (bool) $dcp['block_full_field_overwrite']
                    : true,
            ];
        }

        if (isset($rules['spelling_and_quality_rules'])) {
            if (! is_array($rules['spelling_and_quality_rules'])) {
                throw new InvalidArgumentException('rules.spelling_and_quality_rules must be an array.');
            }
            $sqr = $rules['spelling_and_quality_rules'];
            $normalized['spelling_and_quality_rules'] = [
                'enabled' => (bool) ($sqr['enabled'] ?? false),
                'industry_vertical' => isset($sqr['industry_vertical']) && is_string($sqr['industry_vertical']) && trim($sqr['industry_vertical']) !== ''
                    ? trim($sqr['industry_vertical'])
                    : null,
                'approved_brands' => $this->stringList($sqr['approved_brands'] ?? []),
                'approved_custom_words' => $this->stringList($sqr['approved_custom_words'] ?? []),
            ];
        }

        if (isset($rules['inventory_rules'])) {
            if (! is_array($rules['inventory_rules'])) {
                throw new InvalidArgumentException('rules.inventory_rules must be an array.');
            }
            $ir = $rules['inventory_rules'];
            $normalized['inventory_rules'] = [
                'store_default_manage_stock' => array_key_exists('store_default_manage_stock', $ir) && $ir['store_default_manage_stock'] !== null
                    ? (bool) $ir['store_default_manage_stock']
                    : null,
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
        $globalMaxBulk = max(1, min(20, (int) config('mcp.catalog_limits.max_bulk_product_skus', 20)));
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
        $maxBulk = isset($policy['max_bulk_product_skus']) ? (int) $policy['max_bulk_product_skus'] : $globalMaxBulk;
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
            'max_bulk_product_skus' => max(1, min($maxBulk, $globalMaxBulk)),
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
