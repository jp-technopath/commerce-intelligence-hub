<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

use App\Models\McpContentProposal;

/**
 * Deterministic server-side validator for product content proposals supporting two
 * mutually exclusive update modes:
 *   1. `text_replacements` — HTML-preserving visible-text patching for safe spelling/copy fixes
 *      inside legacy HTML, inline styles, PageBuilder blocks, and customer dynamic content.
 *   2. `proposed_fields` — Full-field replacement subject to fail-closed HTML sanitization,
 *      PageBuilder protection, and dynamic-content overwrite protection.
 *
 * Always produces the unified 5-category validation breakdown while preserving backward-compatible
 * `blocking_errors` / `warnings` keys.
 */
class McpContentProposalValidator
{
    public function __construct(
        protected HtmlContentSanitizer $sanitizer = new HtmlContentSanitizer(),
        protected PageBuilderProtectionGuard $pageBuilderGuard = new PageBuilderProtectionGuard(),
        protected TechnicalFactTokenValidator $factValidator = new TechnicalFactTokenValidator(),
        protected HtmlPreservingTextPatcher $htmlPatcher = new HtmlPreservingTextPatcher(),
        protected LayeredContentQualityScanner $qualityScanner = new LayeredContentQualityScanner(),
    ) {
    }

    /**
     * Validate a full-field (`proposed_fields`) content proposal.
     *
     * @param  array<string, mixed>  $proposedFields
     * @param  array<string, mixed>  $rawStoreProduct
     * @param  array<string, mixed>  $rawGlobalProduct
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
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
        $mandatorySecurity = [];
        $newlyIntroduced = [];
        $existingLegacyIssues = [];
        $warnings = [];
        $transformationsDisclosed = [];
        $sanitized = [];

        if ($proposedFields === []) {
            $err = [
                'rule' => 'write_scope.empty_proposal',
                'field' => 'proposed_fields',
                'message' => 'At least one permitted content field must be supplied.',
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;
        }

        $sku = (string) ($rawStoreProduct['sku'] ?? $rawGlobalProduct['sku'] ?? '');
        $typeId = (string) ($rawStoreProduct['type_id'] ?? $rawGlobalProduct['type_id'] ?? '');
        $this->checkProductAndTypeWriteProtection($sku, $typeId, $rules, $blocking, $newlyIntroduced);

        $writeProt = is_array($rules['write_protection_rules'] ?? null) ? $rules['write_protection_rules'] : [];
        $allowedByPolicy = array_values(array_intersect(
            McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS,
            array_map('strval', (array) ($policy['allowed_write_fields'] ?? McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS)),
        ));
        $lockedFields = array_map('strval', (array) ($writeProt['locked_content_fields'] ?? []));
        $maxBytes = max(1024, (int) config('mcp.proposals.max_field_bytes', 65535));

        foreach ($proposedFields as $field => $val) {
            $fieldName = (string) $field;

            if (! $this->assertWritableFieldPermitted($fieldName, $val, $allowedByPolicy, $lockedFields, $maxBytes, $blocking, $newlyIntroduced)) {
                continue;
            }

            $sanitized[$fieldName] = $val === null ? null : (string) $val;
        }

        // PageBuilder & customer dynamic content full-overwrite protection.
        $storeValues = $this->extractFields($rawStoreProduct);
        $globalValues = $this->extractFields($rawGlobalProduct);
        $changedFields = array_keys($sanitized);
        $pbCheck = $this->pageBuilderGuard->evaluate($storeValues, $globalValues, $changedFields);
        foreach ($pbCheck['violations'] as $pbErr) {
            $blocking[] = $pbErr;
            $mandatorySecurity[] = $pbErr;
        }

        $dynamicPatternConfig = is_array($rules['dynamic_content_patterns'] ?? null) ? $rules['dynamic_content_patterns'] : [];
        $dynamicDetectedFields = [];
        foreach ($changedFields as $fieldName) {
            if (! in_array($fieldName, ['short_description', 'description'], true)) {
                continue;
            }
            $existingVal = $storeValues[$fieldName] ?? $globalValues[$fieldName] ?? '';
            if (is_string($existingVal) && $existingVal !== '') {
                $existingInsp = $this->htmlPatcher->inspectHtmlField($existingVal, [], $dynamicPatternConfig);
                if ($existingInsp['dynamic_content_detected']) {
                    $dynamicDetectedFields[] = $fieldName;
                    if ($existingInsp['disallowed_legacy_tags'] !== []) {
                        $existingLegacyIssues[] = [
                            'rule' => 'description_formatting.legacy_html_tag',
                            'field' => $fieldName,
                            'message' => "Existing [{$fieldName}] contains customer dynamic content markup.",
                        ];
                    }
                    if (! empty($dynamicPatternConfig['block_full_field_overwrite'] ?? true)) {
                        $dynErr = [
                            'rule' => 'dynamic_content_protection.full_overwrite_blocked',
                            'field' => $fieldName,
                            'message' => "Field [{$fieldName}] contains customer dynamic variation HTML/CSS and cannot be overwritten with full-field proposed_fields. Use text_replacements mode to patch visible text safely while preserving the dynamic structure.",
                        ];
                        $blocking[] = $dynErr;
                        $mandatorySecurity[] = $dynErr;
                    }
                }
            }
        }

        $descRules = is_array($rules['description_formatting'] ?? null) ? $rules['description_formatting'] : [];

        foreach ($sanitized as $field => $val) {
            if ($val === null || trim($val) === '') {
                if ($field === 'name') {
                    $err = [
                        'rule' => 'naming_conventions.required',
                        'field' => 'name',
                        'message' => 'Product name cannot be empty.',
                    ];
                    $blocking[] = $err;
                    $newlyIntroduced[] = $err;
                }

                continue;
            }

            if (in_array($field, ['name', 'meta_title', 'meta_description'], true)) {
                $plainRes = $this->sanitizer->sanitizePlainText($field, $val);
                $sanitized[$field] = $plainRes['sanitized'];
                foreach ($plainRes['violations'] as $v) {
                    $blocking[] = $v;
                    $mandatorySecurity[] = $v;
                }
                $transformationsDisclosed = array_merge($transformationsDisclosed, $plainRes['transformations_disclosed'] ?? []);
            } else {
                $allowHtml = array_key_exists('allow_html', $descRules) ? (bool) $descRules['allow_html'] : true;
                $allowedTags = ! empty($descRules['allowed_html_tags']) ? (array) $descRules['allowed_html_tags'] : null;
                $forbiddenPatterns = array_map('strval', (array) ($descRules['forbidden_html_patterns'] ?? []));
                $htmlRes = $this->sanitizer->sanitizeHtml($field, $val, $allowHtml, $allowedTags, $forbiddenPatterns);
                $sanitized[$field] = $htmlRes['sanitized'];
                foreach ($htmlRes['violations'] as $v) {
                    $blocking[] = $v;
                    if (str_starts_with((string) ($v['rule'] ?? ''), 'content_sanitizer.')) {
                        $mandatorySecurity[] = $v;
                    } else {
                        $newlyIntroduced[] = $v;
                    }
                }
                foreach ($htmlRes['transformations_disclosed'] ?? [] as $tx) {
                    $transformationsDisclosed[] = $tx;
                    $warnings[] = [
                        'rule' => 'content_sanitizer.html_normalized',
                        'field' => $field,
                        'message' => $tx['detail'],
                    ];
                }
            }

            $this->applySharedCustomerContentRules(
                field: $field,
                cleanValue: (string) $sanitized[$field],
                sku: $sku,
                rules: $rules,
                blocking: $blocking,
                newlyIntroduced: $newlyIntroduced,
                warnings: $warnings,
            );
        }

        $this->checkRequiredAttributesNotCleared($sanitized, $typeId, $storeCode, $rules, $blocking, $newlyIntroduced);

        // Anti-hallucination technical/fitment fact guard.
        $techRules = is_array($rules['technical_fact_rules'] ?? null) ? $rules['technical_fact_rules'] : [];
        $techCheck = $this->factValidator->validateAgainstProduct($rawStoreProduct, $rawGlobalProduct, $sanitized, $techRules);
        foreach ($techCheck['blocking_violations'] as $tv) {
            $blocking[] = $tv;
            $newlyIntroduced[] = $tv;
        }
        $warnings = array_merge($warnings, $techCheck['warnings']);

        // Layer 6 spelling advisories on remaining proposed text.
        foreach ($this->qualityScanner->scanFields($sanitized, ['sku' => $sku, 'child_skus' => []], $rules) as $sAdv) {
            $warnings[] = $sAdv;
        }

        $blocking = $this->dedupeEntries($blocking);
        $mandatorySecurity = $this->dedupeEntries($mandatorySecurity);
        $newlyIntroduced = $this->dedupeEntries($newlyIntroduced);
        $existingLegacyIssues = $this->dedupeEntries($existingLegacyIssues);
        $warnings = $this->dedupeEntries($warnings);

        return [
            'valid' => $blocking === [],
            'update_mode' => 'proposed_fields',
            'changed_fields' => $changedFields,
            'sanitized_proposed_values' => $sanitized,
            'transformations_disclosed' => $transformationsDisclosed,
            'blocking_errors' => $blocking,
            'warnings' => $warnings,
            'validation_categories' => [
                'mandatory_security_violations' => $mandatorySecurity,
                'newly_introduced_violations' => $newlyIntroduced,
                'existing_legacy_content_issues' => $existingLegacyIssues,
                'advisory_recommendations' => $warnings,
                'catalog_inconsistencies' => [],
            ],
            'pagebuilder_detected_fields' => $pbCheck['detected_fields'],
            'dynamic_content_detected_fields' => array_values(array_unique($dynamicDetectedFields)),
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
     * Validate targeted HTML-preserving `text_replacements` without destroying PageBuilder,
     * dynamic variation blocks, inline styles, entities, or surrounding formatting.
     *
     * @param  list<array<string, mixed>>  $textReplacements
     * @param  array<string, mixed>  $rawStoreProduct
     * @param  array<string, mixed>  $rawGlobalProduct
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    public function validateTargetedReplacements(
        array $textReplacements,
        array $rawStoreProduct,
        array $rawGlobalProduct,
        array $rules,
        array $policy,
        string $storeCode,
        bool $confirmMultipleOccurrences = false,
        bool $dryRun = false,
    ): array {
        $blocking = [];
        $mandatorySecurity = [];
        $newlyIntroduced = [];
        $existingLegacyIssues = [];
        $warnings = [];
        $diffSummary = [];
        $sanitized = [];
        $pbDetectedFields = [];
        $dynamicDetectedFields = [];

        if ($textReplacements === []) {
            $err = [
                'rule' => 'write_scope.empty_proposal',
                'field' => 'text_replacements',
                'message' => 'At least one targeted text replacement operation must be supplied.',
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;
        }

        $sku = (string) ($rawStoreProduct['sku'] ?? $rawGlobalProduct['sku'] ?? '');
        $typeId = (string) ($rawStoreProduct['type_id'] ?? $rawGlobalProduct['type_id'] ?? '');
        $this->checkProductAndTypeWriteProtection($sku, $typeId, $rules, $blocking, $newlyIntroduced);

        $writeProt = is_array($rules['write_protection_rules'] ?? null) ? $rules['write_protection_rules'] : [];
        $allowedByPolicy = array_values(array_intersect(
            McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS,
            array_map('strval', (array) ($policy['allowed_write_fields'] ?? McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS)),
        ));
        $lockedFields = array_map('strval', (array) ($writeProt['locked_content_fields'] ?? []));
        $maxBytes = max(1024, (int) config('mcp.proposals.max_field_bytes', 65535));

        $opsByField = [];
        $normalizedOps = [];

        foreach ($textReplacements as $idx => $op) {
            if (! is_array($op)) {
                $err = [
                    'rule' => 'text_replacement.invalid_entry',
                    'field' => "text_replacements.{$idx}",
                    'message' => "Replacement entry #{$idx} must be an object with field, find, and replace.",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
                continue;
            }

            $fieldName = is_string($op['field'] ?? null) ? trim($op['field']) : '';
            if (! $this->assertWritableFieldPermitted($fieldName, $op['replace'] ?? '', $allowedByPolicy, $lockedFields, $maxBytes, $blocking, $newlyIntroduced)) {
                continue;
            }

            $opsByField[$fieldName][] = $op;
            $normalizedOps[] = [
                'field' => $fieldName,
                'find' => (string) ($op['find'] ?? ''),
                'replace' => (string) ($op['replace'] ?? ''),
                'occurrence' => is_string($op['occurrence'] ?? null) ? strtolower(trim($op['occurrence'])) : 'single',
            ];
        }

        $storeValues = $this->extractFields($rawStoreProduct);
        $globalValues = $this->extractFields($rawGlobalProduct);
        $descConfig = is_array($rules['description_formatting'] ?? null) ? $rules['description_formatting'] : [];
        $dynamicPatternConfig = is_array($rules['dynamic_content_patterns'] ?? null) ? $rules['dynamic_content_patterns'] : [];
        $allowedTags = array_values(array_filter(array_map(
            static fn ($t): string => strtolower(trim((string) $t)),
            (array) ($descConfig['allowed_html_tags'] ?? []),
        )));

        foreach ($opsByField as $fieldName => $ops) {
            $baseVal = (string) ($storeValues[$fieldName] ?? $globalValues[$fieldName] ?? '');

            // Check existing legacy formatting & PageBuilder/dynamic content consistently without blocking safe text patches.
            if (in_array($fieldName, ['short_description', 'description'], true) && $baseVal !== '') {
                $baseInsp = $this->htmlPatcher->inspectHtmlField($baseVal, $allowedTags, $dynamicPatternConfig);
                if ($baseInsp['pagebuilder_detected']) {
                    $pbDetectedFields[] = $fieldName;
                }
                if ($baseInsp['dynamic_content_detected']) {
                    $dynamicDetectedFields[] = $fieldName;
                }
                if ($allowedTags !== [] && $baseInsp['disallowed_legacy_tags'] !== []) {
                    $existingLegacyIssues[] = [
                        'rule' => 'description_formatting.legacy_html_tag',
                        'field' => $fieldName,
                        'message' => "Existing [{$fieldName}] contains legacy HTML tag(s) (" . implode(', ', $baseInsp['disallowed_legacy_tags']) . '); preserved intact outside targeted visible-text patch.',
                    ];
                }
            }

            $patchRes = $this->htmlPatcher->applyReplacements(
                field: $fieldName,
                originalContent: $baseVal,
                replacements: $ops,
                rules: $rules,
                confirmMultipleOccurrences: $confirmMultipleOccurrences,
                dryRun: $dryRun,
            );

            if ($patchRes['pagebuilder_detected']) {
                $pbDetectedFields[] = $fieldName;
            }
            if ($patchRes['dynamic_content_detected']) {
                $dynamicDetectedFields[] = $fieldName;
            }

            foreach ($patchRes['mandatory_security_violations'] as $secErr) {
                $mandatorySecurity[] = $secErr;
            }
            foreach ($patchRes['blocking_errors'] as $bErr) {
                $blocking[] = $bErr;
                if (! in_array($bErr, $patchRes['mandatory_security_violations'], true)) {
                    $newlyIntroduced[] = $bErr;
                }
            }
            foreach ($patchRes['warnings'] as $pWarn) {
                $warnings[] = $pWarn;
            }
            foreach ($patchRes['diff_summary'] as $ds) {
                $diffSummary[] = $ds;
            }

            if (! $patchRes['valid']) {
                continue;
            }

            $patched = $patchRes['patched_value'];
            if (strlen($patched) > $maxBytes) {
                $err = [
                    'rule' => 'write_scope.max_field_bytes',
                    'field' => $fieldName,
                    'message' => "Patched [{$fieldName}] exceeds maximum byte size ({$maxBytes}).",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
                continue;
            }

            if ($fieldName === 'name' && trim($patched) === '') {
                $err = [
                    'rule' => 'naming_conventions.required',
                    'field' => 'name',
                    'message' => 'Product name cannot become empty after replacement.',
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
                continue;
            }

            $sanitized[$fieldName] = $patched;

            $this->applySharedCustomerContentRules(
                field: $fieldName,
                cleanValue: $patched,
                sku: $sku,
                rules: $rules,
                blocking: $blocking,
                newlyIntroduced: $newlyIntroduced,
                warnings: $warnings,
            );
        }

        $changedFields = array_keys($sanitized);
        $this->checkRequiredAttributesNotCleared($sanitized, $typeId, $storeCode, $rules, $blocking, $newlyIntroduced);

        $techRules = is_array($rules['technical_fact_rules'] ?? null) ? $rules['technical_fact_rules'] : [];
        $techCheck = $this->factValidator->validateAgainstProduct($rawStoreProduct, $rawGlobalProduct, $sanitized, $techRules);
        foreach ($techCheck['blocking_violations'] as $tv) {
            $blocking[] = $tv;
            $newlyIntroduced[] = $tv;
        }
        $warnings = array_merge($warnings, $techCheck['warnings']);

        foreach ($this->qualityScanner->scanFields($sanitized, ['sku' => $sku, 'child_skus' => []], $rules) as $sAdv) {
            $warnings[] = $sAdv;
        }

        $blocking = $this->dedupeEntries($blocking);
        $mandatorySecurity = $this->dedupeEntries($mandatorySecurity);
        $newlyIntroduced = $this->dedupeEntries($newlyIntroduced);
        $existingLegacyIssues = $this->dedupeEntries($existingLegacyIssues);
        $warnings = $this->dedupeEntries($warnings);

        return [
            'valid' => $blocking === [],
            'update_mode' => 'text_replacements',
            'text_replacements' => $normalizedOps,
            'text_diff_summary' => $diffSummary,
            'transformations_disclosed' => [],
            'changed_fields' => $changedFields,
            'sanitized_proposed_values' => $sanitized,
            'blocking_errors' => $blocking,
            'warnings' => $warnings,
            'validation_categories' => [
                'mandatory_security_violations' => $mandatorySecurity,
                'newly_introduced_violations' => $newlyIntroduced,
                'existing_legacy_content_issues' => $existingLegacyIssues,
                'advisory_recommendations' => $warnings,
                'catalog_inconsistencies' => [],
            ],
            'pagebuilder_detected_fields' => array_values(array_unique($pbDetectedFields)),
            'dynamic_content_detected_fields' => array_values(array_unique($dynamicDetectedFields)),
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
     * Mode-aware revalidation used before approval, publication, and config-drift impact analysis.
     *
     * @param  array<string, mixed>  $rawStoreProduct
     * @param  array<string, mixed>  $rawGlobalProduct
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    public function revalidateProposal(
        McpContentProposal $proposal,
        array $rawStoreProduct,
        array $rawGlobalProduct,
        array $rules,
        array $policy,
        string $storeCode,
    ): array {
        $proposedValues = is_array($proposal->proposed_values_json) ? $proposal->proposed_values_json : [];
        $valResult = is_array($proposal->validation_result_json) ? $proposal->validation_result_json : [];
        $updateMode = (string) ($valResult['update_mode'] ?? 'proposed_fields');

        if ($proposal->proposal_type === McpContentProposal::TYPE_ROLLBACK) {
            $changedFields = array_values(array_map('strval', (array) ($proposal->changed_fields_json ?? [])));
            $dynCfg = is_array($rules['dynamic_content_patterns'] ?? null) ? $rules['dynamic_content_patterns'] : [];
            $rbRes = $this->htmlPatcher->verifyRollbackSafety($changedFields, $proposedValues, $proposal->rollbackSource, $dynCfg);

            return [
                'valid' => $rbRes['valid'],
                'update_mode' => 'rollback',
                'changed_fields' => $changedFields,
                'sanitized_proposed_values' => $proposedValues,
                'blocking_errors' => $rbRes['blocking_errors'],
                'warnings' => [],
                'validation_categories' => [
                    'mandatory_security_violations' => $rbRes['blocking_errors'],
                    'newly_introduced_violations' => [],
                    'existing_legacy_content_issues' => [],
                    'advisory_recommendations' => [],
                    'catalog_inconsistencies' => [],
                ],
            ];
        }

        if ($updateMode === 'text_replacements') {
            $recordedOps = is_array($valResult['text_replacements'] ?? null) ? $valResult['text_replacements'] : [];
            $res = $this->validateTargetedReplacements(
                textReplacements: $recordedOps,
                rawStoreProduct: $rawStoreProduct,
                rawGlobalProduct: $rawGlobalProduct,
                rules: $rules,
                policy: $policy,
                storeCode: $storeCode,
                confirmMultipleOccurrences: true,
                dryRun: false,
            );

            if ($res['valid']) {
                $liveFields = $this->extractFields($rawStoreProduct);
                $patchCheck = $this->htmlPatcher->verifyPreApprovedPatchMatchesLive($proposedValues, $recordedOps, $liveFields, $rules);
                if (! $patchCheck['valid']) {
                    $res['valid'] = false;
                    $res['blocking_errors'] = $this->dedupeEntries(array_merge($res['blocking_errors'], $patchCheck['blocking_errors']));
                }
            }

            return $res;
        }

        return $this->validate($proposedValues, $rawStoreProduct, $rawGlobalProduct, $rules, $policy, $storeCode);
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

    /**
     * @param  array<string, mixed>  $rules
     * @param  list<array<string, mixed>>  $blocking
     * @param  list<array<string, mixed>>  $newlyIntroduced
     */
    private function checkProductAndTypeWriteProtection(
        string $sku,
        string $typeId,
        array $rules,
        array &$blocking,
        array &$newlyIntroduced,
    ): void {
        $writeProt = is_array($rules['write_protection_rules'] ?? null) ? $rules['write_protection_rules'] : [];
        $protectedSkus = array_map('strtolower', array_map('strval', (array) ($writeProt['protected_skus'] ?? [])));
        if ($sku !== '' && in_array(strtolower($sku), $protectedSkus, true)) {
            $err = [
                'rule' => 'write_protection_rules.protected_skus',
                'field' => 'sku',
                'message' => "SKU [{$sku}] is locked by customer write_protection_rules.",
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;
        }

        $protectedTypes = array_map('strval', (array) ($writeProt['protected_product_types'] ?? []));
        if ($typeId !== '' && in_array($typeId, $protectedTypes, true)) {
            $err = [
                'rule' => 'write_protection_rules.protected_product_types',
                'field' => 'type_id',
                'message' => "Product type [{$typeId}] is locked by customer write_protection_rules.",
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;
        }
    }

    /**
     * @param  list<string>  $allowedByPolicy
     * @param  list<string>  $lockedFields
     * @param  list<array<string, mixed>>  $blocking
     * @param  list<array<string, mixed>>  $newlyIntroduced
     */
    private function assertWritableFieldPermitted(
        string $fieldName,
        mixed $val,
        array $allowedByPolicy,
        array $lockedFields,
        int $maxBytes,
        array &$blocking,
        array &$newlyIntroduced,
    ): bool {
        if (! in_array($fieldName, McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS, true)) {
            $err = [
                'rule' => 'write_scope.disallowed_field',
                'field' => $fieldName,
                'message' => "Field [{$fieldName}] is protected and outside the Phase 3 content write allowlist.",
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;

            return false;
        }

        if (! in_array($fieldName, $allowedByPolicy, true)) {
            $err = [
                'rule' => 'policy.allowed_write_fields',
                'field' => $fieldName,
                'message' => "Field [{$fieldName}] is disabled by customer operational write policy.",
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;

            return false;
        }

        if (in_array($fieldName, $lockedFields, true)) {
            $err = [
                'rule' => 'write_protection_rules.locked_content_fields',
                'field' => $fieldName,
                'message' => "Field [{$fieldName}] is locked by customer write_protection_rules.",
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;

            return false;
        }

        if ($val !== null && ! is_string($val)) {
            $err = [
                'rule' => 'write_scope.invalid_field_type',
                'field' => $fieldName,
                'message' => "Field [{$fieldName}] must be a string or null.",
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;

            return false;
        }

        if (is_string($val) && strlen($val) > $maxBytes) {
            $err = [
                'rule' => 'write_scope.max_field_bytes',
                'field' => $fieldName,
                'message' => "Field [{$fieldName}] exceeds maximum byte size ({$maxBytes}).",
            ];
            $blocking[] = $err;
            $newlyIntroduced[] = $err;

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  list<array<string, mixed>>  $blocking
     * @param  list<array<string, mixed>>  $newlyIntroduced
     * @param  list<array<string, mixed>>  $warnings
     */
    private function applySharedCustomerContentRules(
        string $field,
        string $cleanValue,
        string $sku,
        array $rules,
        array &$blocking,
        array &$newlyIntroduced,
        array &$warnings,
    ): void {
        if ($cleanValue === '') {
            return;
        }

        $naming = is_array($rules['naming_conventions'] ?? null) ? $rules['naming_conventions'] : [];
        $descRules = is_array($rules['description_formatting'] ?? null) ? $rules['description_formatting'] : [];
        $seoRules = is_array($rules['seo_rules'] ?? null) ? $rules['seo_rules'] : [];
        $termRules = is_array($rules['terminology_rules'] ?? null) ? $rules['terminology_rules'] : [];

        $forbiddenTerms = array_values(array_filter(array_map('strval', (array) ($termRules['forbidden_terms'] ?? []))));
        $preferredTerms = is_array($termRules['preferred_terms'] ?? null) ? $termRules['preferred_terms'] : [];

        foreach ($forbiddenTerms as $term) {
            if ($term !== '' && stripos($cleanValue, $term) !== false) {
                $err = [
                    'rule' => 'terminology_rules.forbidden_terms',
                    'field' => $field,
                    'message' => "Field [{$field}] contains forbidden brand term [{$term}].",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
        }

        foreach ($preferredTerms as $avoid => $prefer) {
            if (is_string($avoid) && $avoid !== '' && stripos($cleanValue, $avoid) !== false) {
                $entry = [
                    'rule' => 'terminology_rules.preferred_terms',
                    'field' => $field,
                    'message' => "Field [{$field}] uses [{$avoid}]; suggested customer terminology is [{$prefer}].",
                ];
                if (! empty($termRules['enforce_preferred_terms_mandatory'])) {
                    $blocking[] = $entry;
                    $newlyIntroduced[] = $entry;
                } else {
                    $warnings[] = $entry;
                }
            }
        }

        if ($field === 'name') {
            if (! empty($naming['name_regex']) && is_string($naming['name_regex']) && @preg_match($naming['name_regex'], $cleanValue) !== 1) {
                $err = [
                    'rule' => 'naming_conventions.name_regex',
                    'field' => 'name',
                    'message' => "Product name does not match pattern {$naming['name_regex']}.",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
            if (isset($naming['name_min_length']) && is_int($naming['name_min_length']) && mb_strlen($cleanValue) < $naming['name_min_length']) {
                $err = [
                    'rule' => 'naming_conventions.name_min_length',
                    'field' => 'name',
                    'message' => "Product name is shorter than minimum ({$naming['name_min_length']} chars).",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
            if (isset($naming['name_max_length']) && is_int($naming['name_max_length']) && mb_strlen($cleanValue) > $naming['name_max_length']) {
                $err = [
                    'rule' => 'naming_conventions.name_max_length',
                    'field' => 'name',
                    'message' => "Product name exceeds maximum ({$naming['name_max_length']} chars).",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
            if (! empty($naming['must_preserve_sku_in_name']) && $sku !== '' && stripos($cleanValue, $sku) === false) {
                $err = [
                    'rule' => 'naming_conventions.must_preserve_sku_in_name',
                    'field' => 'name',
                    'message' => "Product name must retain SKU [{$sku}].",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
            foreach ((array) ($naming['disallowed_terms'] ?? []) as $dTerm) {
                if (is_string($dTerm) && $dTerm !== '' && stripos($cleanValue, $dTerm) !== false) {
                    $err = [
                        'rule' => 'naming_conventions.disallowed_terms',
                        'field' => 'name',
                        'message' => "Product name contains disallowed term [{$dTerm}].",
                    ];
                    $blocking[] = $err;
                    $newlyIntroduced[] = $err;
                }
            }
        }

        if ($field === 'short_description' && isset($descRules['max_short_description_length']) && is_int($descRules['max_short_description_length'])) {
            if (mb_strlen($cleanValue) > $descRules['max_short_description_length']) {
                $err = [
                    'rule' => 'description_formatting.max_short_description_length',
                    'field' => 'short_description',
                    'message' => "Short description exceeds maximum ({$descRules['max_short_description_length']} chars).",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
        }

        if ($field === 'description') {
            foreach ((array) ($descRules['required_sections'] ?? []) as $section) {
                if (is_string($section) && $section !== '' && stripos($cleanValue, $section) === false) {
                    $err = [
                        'rule' => 'description_formatting.required_sections',
                        'field' => 'description',
                        'message' => "Description is missing required section [{$section}].",
                    ];
                    $blocking[] = $err;
                    $newlyIntroduced[] = $err;
                }
            }
            if (isset($descRules['max_description_length']) && is_int($descRules['max_description_length']) && mb_strlen($cleanValue) > $descRules['max_description_length']) {
                $err = [
                    'rule' => 'description_formatting.max_description_length',
                    'field' => 'description',
                    'message' => "Description exceeds maximum ({$descRules['max_description_length']} chars).",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
        }

        if ($field === 'meta_title') {
            $len = mb_strlen($cleanValue);
            $max = (int) ($seoRules['meta_title_max_length'] ?? 255);
            $recMin = (int) ($seoRules['meta_title_recommended_min'] ?? 30);
            $recMax = (int) ($seoRules['meta_title_recommended_max'] ?? 60);
            if ($len > $max) {
                $err = [
                    'rule' => 'seo_rules.meta_title_max_length',
                    'field' => 'meta_title',
                    'message' => "Meta title exceeds maximum length ({$max} chars).",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            } elseif ($len < $recMin || $len > $recMax) {
                $warnings[] = [
                    'rule' => 'seo_rules.meta_title_recommended_range',
                    'field' => 'meta_title',
                    'message' => "Meta title length ({$len} chars) is outside recommended SEO range ({$recMin}–{$recMax} chars).",
                ];
            }
            foreach ((array) ($seoRules['disallowed_seo_terms'] ?? []) as $seoTerm) {
                if (is_string($seoTerm) && $seoTerm !== '' && stripos($cleanValue, $seoTerm) !== false) {
                    $err = [
                        'rule' => 'seo_rules.disallowed_seo_terms',
                        'field' => 'meta_title',
                        'message' => "Meta title contains disallowed SEO term [{$seoTerm}].",
                    ];
                    $blocking[] = $err;
                    $newlyIntroduced[] = $err;
                }
            }
        }

        if ($field === 'meta_description') {
            $len = mb_strlen($cleanValue);
            $max = (int) ($seoRules['meta_description_max_length'] ?? 500);
            $recMin = (int) ($seoRules['meta_description_recommended_min'] ?? 70);
            $recMax = (int) ($seoRules['meta_description_recommended_max'] ?? 160);
            if ($len > $max) {
                $err = [
                    'rule' => 'seo_rules.meta_description_max_length',
                    'field' => 'meta_description',
                    'message' => "Meta description exceeds maximum length ({$max} chars).",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            } elseif ($len < $recMin || $len > $recMax) {
                $warnings[] = [
                    'rule' => 'seo_rules.meta_description_recommended_range',
                    'field' => 'meta_description',
                    'message' => "Meta description length ({$len} chars) is outside recommended SEO range ({$recMin}–{$recMax} chars).",
                ];
            }
            foreach ((array) ($seoRules['disallowed_seo_terms'] ?? []) as $seoTerm) {
                if (is_string($seoTerm) && $seoTerm !== '' && stripos($cleanValue, $seoTerm) !== false) {
                    $err = [
                        'rule' => 'seo_rules.disallowed_seo_terms',
                        'field' => 'meta_description',
                        'message' => "Meta description contains disallowed SEO term [{$seoTerm}].",
                    ];
                    $blocking[] = $err;
                    $newlyIntroduced[] = $err;
                }
            }
        }
    }

    /**
     * @param  array<string, string|null>  $sanitized
     * @param  array<string, mixed>  $rules
     * @param  list<array<string, mixed>>  $blocking
     * @param  list<array<string, mixed>>  $newlyIntroduced
     */
    private function checkRequiredAttributesNotCleared(
        array $sanitized,
        string $typeId,
        string $storeCode,
        array $rules,
        array &$blocking,
        array &$newlyIntroduced,
    ): void {
        $reqAttrConfig = is_array($rules['required_attributes'] ?? null) ? $rules['required_attributes'] : [];
        $storeReqs = is_array($rules['store_view_requirements'] ?? null) ? $rules['store_view_requirements'] : [];
        $requiredCodes = array_values(array_unique(array_merge(
            (array) ($reqAttrConfig['global'] ?? []),
            (array) ($reqAttrConfig['by_product_type'][$typeId] ?? []),
            (array) ($storeReqs['store_specific_required_attributes'][$storeCode] ?? []),
        )));

        foreach ($sanitized as $field => $val) {
            if (in_array($field, $requiredCodes, true) && ($val === null || trim($val) === '')) {
                $err = [
                    'rule' => 'required_attributes.cannot_clear',
                    'field' => $field,
                    'message' => "Required attribute [{$field}] cannot be cleared for store view [{$storeCode}].",
                ];
                $blocking[] = $err;
                $newlyIntroduced[] = $err;
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function dedupeEntries(array $entries): array
    {
        $seen = [];
        $out = [];
        foreach ($entries as $entry) {
            $k = ($entry['rule'] ?? '') . '|' . ($entry['field'] ?? '') . '|' . ($entry['message'] ?? '');
            if (! isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $entry;
            }
        }

        return $out;
    }
}
