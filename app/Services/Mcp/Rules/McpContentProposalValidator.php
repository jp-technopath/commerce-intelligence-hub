<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

/**
 * Deterministic server-side validator for Phase 3 product content proposals.
 *
 * Enforces the strict 5-field allowlist, PageBuilder protection, fail-closed HTML
 * sanitization, title/description/SEO/terminology rules, and verified technical/fitment
 * token checks without relying on AI self-restraint.
 */
class McpContentProposalValidator
{
    public function __construct(
        protected HtmlContentSanitizer $sanitizer = new HtmlContentSanitizer(),
        protected PageBuilderProtectionGuard $pageBuilderGuard = new PageBuilderProtectionGuard(),
        protected TechnicalFactTokenValidator $factValidator = new TechnicalFactTokenValidator(),
    ) {
    }

    /**
     * Validate proposed content fields against live Magento baseline + customer rules + policy.
     *
     * @param  array<string, mixed>  $proposedFields
     * @param  array<string, mixed>  $rawStoreProduct
     * @param  array<string, mixed>  $rawGlobalProduct
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $policy
     * @return array{
     *     valid: bool,
     *     changed_fields: list<string>,
     *     sanitized_proposed_values: array<string, string|null>,
     *     blocking_errors: list<array{rule: string, field: string, message: string}>,
     *     warnings: list<array{rule: string, field: string, message: string}>,
     *     pagebuilder_detected_fields: list<string>,
     *     technical_fact_check: array<string, mixed>
     * }
     */
    public function validate(
        array $proposedFields,
        array $rawStoreProduct,
        array $rawGlobalProduct,
        array $rules,
        array $policy,
        string $storeCode,
    ): array {
        $blocking = [];
        $warnings = [];
        $sanitized = [];

        if ($proposedFields === []) {
            $blocking[] = [
                'rule' => 'write_scope.empty_proposal',
                'field' => 'proposed_fields',
                'message' => 'At least one permitted content field must be supplied.',
            ];
        }

        // 1. Product type / protected SKU checks.
        $sku = (string) ($rawStoreProduct['sku'] ?? $rawGlobalProduct['sku'] ?? '');
        $typeId = (string) ($rawStoreProduct['type_id'] ?? $rawGlobalProduct['type_id'] ?? '');
        $writeProt = is_array($rules['write_protection_rules'] ?? null) ? $rules['write_protection_rules'] : [];
        $protectedSkus = array_map('strtolower', array_map('strval', (array) ($writeProt['protected_skus'] ?? [])));
        if ($sku !== '' && in_array(strtolower($sku), $protectedSkus, true)) {
            $blocking[] = [
                'rule' => 'write_protection_rules.protected_skus',
                'field' => 'sku',
                'message' => "SKU [{$sku}] is locked by customer write_protection_rules.",
            ];
        }

        $protectedTypes = array_map('strval', (array) ($writeProt['protected_product_types'] ?? []));
        if ($typeId !== '' && in_array($typeId, $protectedTypes, true)) {
            $blocking[] = [
                'rule' => 'write_protection_rules.protected_product_types',
                'field' => 'type_id',
                'message' => "Product type [{$typeId}] is locked by customer write_protection_rules.",
            ];
        }

        // 2. Strict 5-field allowlist + policy + locked_content_fields check.
        $allowedByPolicy = array_values(array_intersect(
            McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS,
            array_map('strval', (array) ($policy['allowed_write_fields'] ?? McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS)),
        ));
        $lockedFields = array_map('strval', (array) ($writeProt['locked_content_fields'] ?? []));
        $maxBytes = max(1024, (int) config('mcp.proposals.max_field_bytes', 65535));

        foreach ($proposedFields as $field => $val) {
            $fieldName = (string) $field;

            if (! in_array($fieldName, McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS, true)) {
                $blocking[] = [
                    'rule' => 'write_scope.disallowed_field',
                    'field' => $fieldName,
                    'message' => "Field [{$fieldName}] is protected and outside the Phase 3 content write allowlist.",
                ];

                continue;
            }

            if (! in_array($fieldName, $allowedByPolicy, true)) {
                $blocking[] = [
                    'rule' => 'policy.allowed_write_fields',
                    'field' => $fieldName,
                    'message' => "Field [{$fieldName}] is disabled by customer operational write policy.",
                ];

                continue;
            }

            if (in_array($fieldName, $lockedFields, true)) {
                $blocking[] = [
                    'rule' => 'write_protection_rules.locked_content_fields',
                    'field' => $fieldName,
                    'message' => "Field [{$fieldName}] is locked by customer write_protection_rules.",
                ];

                continue;
            }

            if ($val !== null && ! is_string($val)) {
                $blocking[] = [
                    'rule' => 'write_scope.invalid_field_type',
                    'field' => $fieldName,
                    'message' => "Field [{$fieldName}] must be a string or null.",
                ];

                continue;
            }

            $strVal = $val === null ? null : (string) $val;
            if ($strVal !== null && strlen($strVal) > $maxBytes) {
                $blocking[] = [
                    'rule' => 'write_scope.max_field_bytes',
                    'field' => $fieldName,
                    'message' => "Field [{$fieldName}] exceeds maximum byte size ({$maxBytes}).",
                ];

                continue;
            }

            $sanitized[$fieldName] = $strVal;
        }

        // 3. PageBuilder / directive protection on existing product content.
        $storeValues = $this->extractFields($rawStoreProduct);
        $globalValues = $this->extractFields($rawGlobalProduct);
        $changedFields = array_keys($sanitized);
        $pbCheck = $this->pageBuilderGuard->evaluate($storeValues, $globalValues, $changedFields);
        $blocking = array_merge($blocking, $pbCheck['violations']);

        // 4. Field-level HTML sanitization + customer content/SEO/brand rules.
        $naming = is_array($rules['naming_conventions'] ?? null) ? $rules['naming_conventions'] : [];
        $descRules = is_array($rules['description_formatting'] ?? null) ? $rules['description_formatting'] : [];
        $seoRules = is_array($rules['seo_rules'] ?? null) ? $rules['seo_rules'] : [];
        $termRules = is_array($rules['terminology_rules'] ?? null) ? $rules['terminology_rules'] : [];

        $forbiddenTerms = array_values(array_filter(array_map('strval', (array) ($termRules['forbidden_terms'] ?? []))));
        $preferredTerms = is_array($termRules['preferred_terms'] ?? null) ? $termRules['preferred_terms'] : [];

        foreach ($sanitized as $field => $val) {
            if ($val === null || trim($val) === '') {
                if (in_array($field, ['name'], true)) {
                    $blocking[] = [
                        'rule' => 'naming_conventions.required',
                        'field' => 'name',
                        'message' => 'Product name cannot be empty.',
                    ];
                }

                continue;
            }

            if (in_array($field, ['name', 'meta_title', 'meta_description'], true)) {
                $plainRes = $this->sanitizer->sanitizePlainText($field, $val);
                $sanitized[$field] = $plainRes['sanitized'];
                $blocking = array_merge($blocking, $plainRes['violations']);
            } else {
                $allowHtml = array_key_exists('allow_html', $descRules) ? (bool) $descRules['allow_html'] : true;
                $allowedTags = ! empty($descRules['allowed_html_tags']) ? (array) $descRules['allowed_html_tags'] : null;
                $forbiddenPatterns = array_map('strval', (array) ($descRules['forbidden_html_patterns'] ?? []));
                $htmlRes = $this->sanitizer->sanitizeHtml($field, $val, $allowHtml, $allowedTags, $forbiddenPatterns);
                $sanitized[$field] = $htmlRes['sanitized'];
                $blocking = array_merge($blocking, $htmlRes['violations']);
            }

            $clean = (string) $sanitized[$field];

            // Brand terminology checks.
            foreach ($forbiddenTerms as $term) {
                if ($term !== '' && stripos($clean, $term) !== false) {
                    $blocking[] = [
                        'rule' => 'terminology_rules.forbidden_terms',
                        'field' => $field,
                        'message' => "Field [{$field}] contains forbidden brand term [{$term}].",
                    ];
                }
            }
            foreach ($preferredTerms as $avoid => $prefer) {
                if (is_string($avoid) && $avoid !== '' && stripos($clean, $avoid) !== false) {
                    $entry = [
                        'rule' => 'terminology_rules.preferred_terms',
                        'field' => $field,
                        'message' => "Field [{$field}] uses [{$avoid}]; suggested customer terminology is [{$prefer}].",
                    ];
                    if (! empty($termRules['enforce_preferred_terms_mandatory'])) {
                        $blocking[] = $entry;
                    } else {
                        $warnings[] = $entry;
                    }
                }
            }

            if ($field === 'name') {
                if (! empty($naming['name_regex']) && is_string($naming['name_regex']) && @preg_match($naming['name_regex'], $clean) !== 1) {
                    $blocking[] = [
                        'rule' => 'naming_conventions.name_regex',
                        'field' => 'name',
                        'message' => "Product name does not match pattern {$naming['name_regex']}.",
                    ];
                }
                if (isset($naming['name_min_length']) && is_int($naming['name_min_length']) && mb_strlen($clean) < $naming['name_min_length']) {
                    $blocking[] = [
                        'rule' => 'naming_conventions.name_min_length',
                        'field' => 'name',
                        'message' => "Product name is shorter than minimum ({$naming['name_min_length']} chars).",
                    ];
                }
                if (isset($naming['name_max_length']) && is_int($naming['name_max_length']) && mb_strlen($clean) > $naming['name_max_length']) {
                    $blocking[] = [
                        'rule' => 'naming_conventions.name_max_length',
                        'field' => 'name',
                        'message' => "Product name exceeds maximum ({$naming['name_max_length']} chars).",
                    ];
                }
                if (! empty($naming['must_preserve_sku_in_name']) && $sku !== '' && stripos($clean, $sku) === false) {
                    $blocking[] = [
                        'rule' => 'naming_conventions.must_preserve_sku_in_name',
                        'field' => 'name',
                        'message' => "Product name must retain SKU [{$sku}].",
                    ];
                }
                foreach ((array) ($naming['disallowed_terms'] ?? []) as $dTerm) {
                    if (is_string($dTerm) && $dTerm !== '' && stripos($clean, $dTerm) !== false) {
                        $blocking[] = [
                            'rule' => 'naming_conventions.disallowed_terms',
                            'field' => 'name',
                            'message' => "Product name contains disallowed term [{$dTerm}].",
                        ];
                    }
                }
            }

            if ($field === 'short_description' && isset($descRules['max_short_description_length']) && is_int($descRules['max_short_description_length'])) {
                if (mb_strlen($clean) > $descRules['max_short_description_length']) {
                    $blocking[] = [
                        'rule' => 'description_formatting.max_short_description_length',
                        'field' => 'short_description',
                        'message' => "Short description exceeds maximum ({$descRules['max_short_description_length']} chars).",
                    ];
                }
            }

            if ($field === 'description') {
                foreach ((array) ($descRules['required_sections'] ?? []) as $section) {
                    if (is_string($section) && $section !== '' && stripos($clean, $section) === false) {
                        $blocking[] = [
                            'rule' => 'description_formatting.required_sections',
                            'field' => 'description',
                            'message' => "Description is missing required section [{$section}].",
                        ];
                    }
                }
                if (isset($descRules['max_description_length']) && is_int($descRules['max_description_length']) && mb_strlen($clean) > $descRules['max_description_length']) {
                    $blocking[] = [
                        'rule' => 'description_formatting.max_description_length',
                        'field' => 'description',
                        'message' => "Description exceeds maximum ({$descRules['max_description_length']} chars).",
                    ];
                }
            }

            if ($field === 'meta_title') {
                $len = mb_strlen($clean);
                $max = (int) ($seoRules['meta_title_max_length'] ?? 255);
                $recMin = (int) ($seoRules['meta_title_recommended_min'] ?? 30);
                $recMax = (int) ($seoRules['meta_title_recommended_max'] ?? 60);
                if ($len > $max) {
                    $blocking[] = [
                        'rule' => 'seo_rules.meta_title_max_length',
                        'field' => 'meta_title',
                        'message' => "Meta title exceeds maximum length ({$max} chars).",
                    ];
                } elseif ($len < $recMin || $len > $recMax) {
                    $warnings[] = [
                        'rule' => 'seo_rules.meta_title_recommended_range',
                        'field' => 'meta_title',
                        'message' => "Meta title length ({$len} chars) is outside recommended SEO range ({$recMin}–{$recMax} chars).",
                    ];
                }
                foreach ((array) ($seoRules['disallowed_seo_terms'] ?? []) as $seoTerm) {
                    if (is_string($seoTerm) && $seoTerm !== '' && stripos($clean, $seoTerm) !== false) {
                        $blocking[] = [
                            'rule' => 'seo_rules.disallowed_seo_terms',
                            'field' => 'meta_title',
                            'message' => "Meta title contains disallowed SEO term [{$seoTerm}].",
                        ];
                    }
                }
            }

            if ($field === 'meta_description') {
                $len = mb_strlen($clean);
                $max = (int) ($seoRules['meta_description_max_length'] ?? 500);
                $recMin = (int) ($seoRules['meta_description_recommended_min'] ?? 70);
                $recMax = (int) ($seoRules['meta_description_recommended_max'] ?? 160);
                if ($len > $max) {
                    $blocking[] = [
                        'rule' => 'seo_rules.meta_description_max_length',
                        'field' => 'meta_description',
                        'message' => "Meta description exceeds maximum length ({$max} chars).",
                    ];
                } elseif ($len < $recMin || $len > $recMax) {
                    $warnings[] = [
                        'rule' => 'seo_rules.meta_description_recommended_range',
                        'field' => 'meta_description',
                        'message' => "Meta description length ({$len} chars) is outside recommended SEO range ({$recMin}–{$recMax} chars).",
                    ];
                }
                foreach ((array) ($seoRules['disallowed_seo_terms'] ?? []) as $seoTerm) {
                    if (is_string($seoTerm) && $seoTerm !== '' && stripos($clean, $seoTerm) !== false) {
                        $blocking[] = [
                            'rule' => 'seo_rules.disallowed_seo_terms',
                            'field' => 'meta_description',
                            'message' => "Meta description contains disallowed SEO term [{$seoTerm}].",
                        ];
                    }
                }
            }
        }

        // 5. Required attributes must not be cleared on store-view write if configured required.
        $reqAttrConfig = is_array($rules['required_attributes'] ?? null) ? $rules['required_attributes'] : [];
        $storeReqs = is_array($rules['store_view_requirements'] ?? null) ? $rules['store_view_requirements'] : [];
        $requiredCodes = array_values(array_unique(array_merge(
            (array) ($reqAttrConfig['global'] ?? []),
            (array) ($reqAttrConfig['by_product_type'][$typeId] ?? []),
            (array) ($storeReqs['store_specific_required_attributes'][$storeCode] ?? []),
        )));
        foreach ($sanitized as $field => $val) {
            if (in_array($field, $requiredCodes, true) && ($val === null || trim($val) === '')) {
                $blocking[] = [
                    'rule' => 'required_attributes.cannot_clear',
                    'field' => $field,
                    'message' => "Required attribute [{$field}] cannot be cleared for store view [{$storeCode}].",
                ];
            }
        }

        // 6. Anti-hallucination technical/fitment fact guard.
        $techRules = is_array($rules['technical_fact_rules'] ?? null) ? $rules['technical_fact_rules'] : [];
        $techCheck = $this->factValidator->validateAgainstProduct($rawStoreProduct, $rawGlobalProduct, $sanitized, $techRules);
        $blocking = array_merge($blocking, $techCheck['blocking_violations']);
        $warnings = array_merge($warnings, $techCheck['warnings']);

        return [
            'valid' => $blocking === [],
            'changed_fields' => $changedFields,
            'sanitized_proposed_values' => $sanitized,
            'blocking_errors' => $blocking,
            'warnings' => $warnings,
            'pagebuilder_detected_fields' => $pbCheck['detected_fields'],
            'technical_fact_check' => [
                'verified_corpus_tokens' => $techCheck['verified_corpus_tokens'],
                'proposed_tokens' => $techCheck['proposed_tokens'],
                'unverified_tokens' => $techCheck['unverified_tokens'],
                'dropped_existing_tokens' => $techCheck['dropped_existing_tokens'],
                'disclaimer' => 'Deterministic token matching against existing Magento attributes/text; human review confirms semantic accuracy.',
            ],
        ];
    }

    /**
     * Extract the 5 permitted content fields + per-attribute custom presence flags.
     *
     * @return array<string, mixed>
     */
    public function extractFields(array $rawProduct): array
    {
        $out = [
            'name' => isset($rawProduct['name']) && is_scalar($rawProduct['name']) ? (string) $rawProduct['name'] : null,
            'short_description' => null,
            'description' => null,
            'meta_title' => null,
            'meta_description' => null,
            '_store_custom_attribute_keys' => [],
        ];

        $present = [];
        foreach ((array) ($rawProduct['custom_attributes'] ?? []) as $entry) {
            if (! is_array($entry) || ! isset($entry['attribute_code'])) {
                continue;
            }
            $code = (string) $entry['attribute_code'];
            if (in_array($code, ['short_description', 'description', 'meta_title', 'meta_description'], true)) {
                $out[$code] = isset($entry['value']) && is_scalar($entry['value']) ? (string) $entry['value'] : null;
                $present[] = $code;
            }
        }
        $out['_store_custom_attribute_keys'] = $present;

        return $out;
    }
}
