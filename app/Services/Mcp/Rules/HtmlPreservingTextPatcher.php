<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

use App\Models\McpContentProposal;
use DOMAttr;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * HTML5-aware byte-preserving targeted text replacement engine for product content updates.
 *
 * Strictly preserves all original HTML tags, attributes, inline styles, PageBuilder
 * containers, customer dynamic <style>/<div> visibility blocks, HTML entities (&nbsp;),
 * and CRLF/LF formatting outside matched visible text spans, then validates the full
 * resulting document via DOMDocument AST parity and executable-hazard checks.
 */
class HtmlPreservingTextPatcher
{
    private const STATE_DATA = 0;

    private const STATE_TAG_OPEN = 1;

    private const STATE_END_TAG_OPEN = 2;

    private const STATE_TAG_NAME = 3;

    private const STATE_BEFORE_ATTR_NAME = 4;

    private const STATE_ATTR_NAME = 5;

    private const STATE_AFTER_ATTR_NAME = 6;

    private const STATE_BEFORE_ATTR_VALUE = 7;

    private const STATE_ATTR_VALUE_DOUBLE_QUOTED = 8;

    private const STATE_ATTR_VALUE_SINGLE_QUOTED = 9;

    private const STATE_ATTR_VALUE_UNQUOTED = 10;

    private const STATE_SELF_CLOSING_START_TAG = 11;

    private const STATE_COMMENT = 12;

    private const STATE_RAWTEXT = 13;

    /**
     * @var list<string>
     */
    private const RAWTEXT_TAGS = [
        'style', 'script', 'textarea', 'title', 'xmp',
        'iframe', 'noembed', 'noframes', 'svg', 'math',
    ];

    /**
     * @var list<string>
     */
    private const FORBIDDEN_EXECUTABLE_TAGS = [
        'script', 'iframe', 'object', 'embed', 'applet',
        'form', 'input', 'button', 'select', 'textarea',
        'svg', 'math', 'base', 'meta', 'link',
    ];

    /**
     * @var list<string>
     */
    private const VOID_HTML_TAGS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
        'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    public function __construct(
        protected TechnicalFactTokenValidator $factValidator = new TechnicalFactTokenValidator(),
        protected SafeCssBlockInspector $cssInspector = new SafeCssBlockInspector(),
    ) {
    }

    /**
     * Apply targeted plain-text replacements to a single product content field without
     * altering surrounding HTML, CSS, PageBuilder markup, attributes, or entities.
     *
     * @param  list<array<string, mixed>>  $replacements  Operations targeting `$field`
     * @param  array<string, mixed>  $rules
     * @return array{
     *     valid: bool,
     *     patched_value: string,
     *     blocking_errors: list<array{rule: string, field: string, message: string}>,
     *     mandatory_security_violations: list<array{rule: string, field: string, message: string}>,
     *     warnings: list<array{rule: string, field: string, message: string}>,
     *     diff_summary: list<array<string, mixed>>,
     *     pagebuilder_detected: bool,
     *     dynamic_content_detected: bool
     * }
     */
    public function applyReplacements(
        string $field,
        string $originalContent,
        array $replacements,
        array $rules = [],
        bool $confirmMultipleOccurrences = false,
        bool $dryRun = false,
    ): array {
        $blocking = [];
        $securityViolations = [];
        $warnings = [];
        $diffSummary = [];
        $isHtmlField = in_array($field, ['short_description', 'description'], true);
        $dynamicPatternConfig = is_array($rules['dynamic_content_patterns'] ?? null) ? $rules['dynamic_content_patterns'] : [];

        // 1. Scan visible text spans using HTML5 spec state machine (or plain text with directive split).
        $scan = $isHtmlField
            ? $this->scanHtmlDocument($originalContent, $dynamicPatternConfig)
            : $this->scanPlainTextField($originalContent);

        if ($scan['security_violations'] !== []) {
            foreach ($scan['security_violations'] as $sec) {
                $entry = [
                    'rule' => $sec['rule'],
                    'field' => $field,
                    'message' => $sec['message'],
                ];
                $securityViolations[] = $entry;
                $blocking[] = $entry;
            }
        }

        // Collect all intended byte-splice patches across replacements for this field.
        $pendingPatches = [];

        foreach ($replacements as $idx => $op) {
            if (! is_array($op)) {
                $blocking[] = [
                    'rule' => 'text_replacement.invalid_entry',
                    'field' => $field,
                    'message' => "Replacement entry #{$idx} must be an object with find and replace strings.",
                ];
                continue;
            }

            $find = $op['find'] ?? null;
            $replace = $op['replace'] ?? null;
            $occurrence = isset($op['occurrence']) && is_string($op['occurrence'])
                ? strtolower(trim($op['occurrence']))
                : 'single';

            if (! is_string($find) || $find === '' || strlen($find) > 2000) {
                $blocking[] = [
                    'rule' => 'text_replacement.invalid_find',
                    'field' => $field,
                    'message' => "Replacement [find] for field [{$field}] must be a non-empty string under 2000 bytes.",
                ];
                continue;
            }

            if (! is_string($replace) || strlen($replace) > 2000) {
                $blocking[] = [
                    'rule' => 'text_replacement.invalid_replace',
                    'field' => $field,
                    'message' => "Replacement [replace] for field [{$field}] must be a string under 2000 bytes.",
                ];
                continue;
            }

            if (! in_array($occurrence, ['single', 'all'], true)) {
                $blocking[] = [
                    'rule' => 'text_replacement.invalid_occurrence_mode',
                    'field' => $field,
                    'message' => "Replacement [occurrence] must be 'single' or 'all'.",
                ];
                continue;
            }

            if ($find === $replace) {
                $blocking[] = [
                    'rule' => 'text_replacement.noop_replacement',
                    'field' => $field,
                    'message' => "Replacement [find] and [replace] are identical on field [{$field}].",
                ];
                continue;
            }

            if ($this->containsDisallowedSyntaxOrControlChars($find) || $this->containsDisallowedSyntaxOrControlChars($replace)) {
                $entry = [
                    'rule' => 'text_replacement.markup_or_directive_forbidden',
                    'field' => $field,
                    'message' => "Targeted text replacements on [{$field}] cannot contain HTML brackets (<, >), Magento directives ({{, }}), comments, or control characters.",
                ];
                $securityViolations[] = $entry;
                $blocking[] = $entry;
                continue;
            }

            if ($this->altersProtectedTechnicalIdentifiers($find, $replace)) {
                $blocking[] = [
                    'rule' => 'text_replacement.protected_technical_identifier_blocked',
                    'field' => $field,
                    'message' => "Targeted text replacement on [{$field}] cannot alter, remove, or introduce protected SKUs, casting numbers, measurements, or model years ({$find} -> {$replace}). Use full review and verified product attributes for fitment/spec changes.",
                ];
                continue;
            }

            // Locate literal matches strictly inside VISIBLE_TEXT spans.
            $matches = $this->findLiteralMatchesInVisibleSpans($scan['visible_spans'], $find);

            if ($matches === []) {
                $diagnostic = $this->diagnoseUnmatchedTarget($scan, $originalContent, $find);
                $blocking[] = [
                    'rule' => $diagnostic['rule'],
                    'field' => $field,
                    'message' => $diagnostic['message'],
                ];
                continue;
            }

            if ($occurrence === 'single' && count($matches) > 1) {
                $snippets = array_map(
                    static fn (array $m): string => sprintf(
                        '"%s" (%s)',
                        trim($m['before_context'] . $m['match'] . $m['after_context']),
                        $m['container_label'],
                    ),
                    array_slice($matches, 0, 5),
                );
                $blocking[] = [
                    'rule' => 'text_replacement.ambiguous_multiple_occurrences',
                    'field' => $field,
                    'message' => "Found " . count($matches) . " matches for [{$find}] in [{$field}] (" . implode('; ', $snippets) . "). Provide more surrounding context for an unambiguous single match, or set occurrence='all' to preview and confirm all occurrences.",
                ];
                continue;
            }

            $requiresMultiConfirm = $occurrence === 'all' && count($matches) > 1;
            if ($requiresMultiConfirm && ! $dryRun && ! $confirmMultipleOccurrences) {
                $blocking[] = [
                    'rule' => 'text_replacement.multiple_occurrences_confirmation_required',
                    'field' => $field,
                    'message' => "Replacement of [{$find}] matched " . count($matches) . " occurrences in [{$field}]. Preview all occurrences with dry_run=true, obtain explicit user confirmation, and pass confirm_multiple_occurrences=true.",
                ];
                continue;
            }

            if ($requiresMultiConfirm && $dryRun) {
                $warnings[] = [
                    'rule' => 'text_replacement.multiple_occurrences_preview',
                    'field' => $field,
                    'message' => "Multiple-occurrence replacement previews " . count($matches) . " changes for [{$find}] -> [{$replace}]. Explicit user confirmation and confirm_multiple_occurrences=true are required before saving.",
                ];
            }

            $hunks = [];
            foreach ($matches as $mIdx => $m) {
                $pendingPatches[] = [
                    'start' => $m['start'],
                    'end' => $m['end'],
                    'replace' => $replace,
                    'find' => $find,
                    'op_index' => $idx,
                ];
                $hunks[] = [
                    'occurrence_index' => $mIdx + 1,
                    'byte_offset' => $m['start'],
                    'container' => $m['container_label'],
                    'before_snippet' => $m['before_context'] . $m['match'] . $m['after_context'],
                    'after_snippet' => $m['before_context'] . $replace . $m['after_context'],
                ];
            }

            $diffSummary[] = [
                'field' => $field,
                'find' => $find,
                'replace' => $replace,
                'occurrence_mode' => $occurrence,
                'matched_count' => count($matches),
                'outside_bytes_preserved_exact' => true,
                'requires_multiple_occurrence_confirmation' => $requiresMultiConfirm,
                'hunks' => $hunks,
            ];
        }

        if ($blocking !== []) {
            return [
                'valid' => false,
                'patched_value' => $originalContent,
                'blocking_errors' => $blocking,
                'mandatory_security_violations' => $securityViolations,
                'warnings' => $warnings,
                'diff_summary' => $diffSummary,
                'pagebuilder_detected' => $scan['pagebuilder_detected'],
                'dynamic_content_detected' => $scan['dynamic_content_detected'],
            ];
        }

        // Check for overlapping patches across different replacement operations on the same field.
        usort($pendingPatches, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        for ($i = 1; $i < count($pendingPatches); $i++) {
            $prev = $pendingPatches[$i - 1];
            $curr = $pendingPatches[$i];
            if ($curr['start'] < $prev['end']) {
                $blocking[] = [
                    'rule' => 'text_replacement.overlapping_replacements',
                    'field' => $field,
                    'message' => "Replacement [{$curr['find']}] overlaps with [{$prev['find']}] at byte {$curr['start']} in [{$field}]. Supply non-overlapping replacements.",
                ];
                break;
            }
        }

        if ($blocking !== []) {
            return [
                'valid' => false,
                'patched_value' => $originalContent,
                'blocking_errors' => $blocking,
                'mandatory_security_violations' => $securityViolations,
                'warnings' => $warnings,
                'diff_summary' => $diffSummary,
                'pagebuilder_detected' => $scan['pagebuilder_detected'],
                'dynamic_content_detected' => $scan['dynamic_content_detected'],
            ];
        }

        // Splice exact UTF-8 byte spans in descending offset order so untouched bytes remain 100% verbatim.
        $patched = $originalContent;
        $descending = array_reverse($pendingPatches);
        foreach ($descending as $patch) {
            $patched = substr($patched, 0, $patch['start'])
                . $patch['replace']
                . substr($patched, $patch['end']);
        }

        // Complete resulting document DOM AST parity + executable safety verification.
        if ($isHtmlField) {
            $astRes = $this->verifyHtmlDocumentAstAndSafety($field, $originalContent, $patched, $dynamicPatternConfig);
            if ($astRes['blocking_errors'] !== []) {
                $blocking = array_merge($blocking, $astRes['blocking_errors']);
                $securityViolations = array_merge($securityViolations, $astRes['security_violations']);
            }
        }

        return [
            'valid' => $blocking === [],
            'patched_value' => $patched,
            'blocking_errors' => $blocking,
            'mandatory_security_violations' => $securityViolations,
            'warnings' => $warnings,
            'diff_summary' => $diffSummary,
            'pagebuilder_detected' => $scan['pagebuilder_detected'],
            'dynamic_content_detected' => $scan['dynamic_content_detected'],
        ];
    }

    /**
     * Inspect an HTML product field (used both for consistent catalog validation and dynamic pattern detection)
     * using the HTML5 tokenizer + DOMDocument + SafeCssBlockInspector.
     *
     * @param  array<string, mixed>  $dynamicPatternConfig
     * @return array{
     *     pagebuilder_detected: bool,
     *     dynamic_content_detected: bool,
     *     security_violations: list<array{rule: string, message: string}>,
     *     all_tags: list<string>,
     *     disallowed_legacy_tags: list<string>,
     *     style_inspections: list<array<string, mixed>>
     * }
     */
    public function inspectHtmlField(string $html, array $allowedTags, array $dynamicPatternConfig = []): array
    {
        $scan = $this->scanHtmlDocument($html, $dynamicPatternConfig);
        $security = $scan['security_violations'];
        $styleInspections = $this->cssInspector->inspectAllStyleTags($html, $dynamicPatternConfig);
        $pb = $scan['pagebuilder_detected'];
        $dyn = $scan['dynamic_content_detected'];

        foreach ($styleInspections as $st) {
            if (! empty($st['safe_pagebuilder'])) {
                $pb = true;
            }
            if (! empty($st['safe_customer_dynamic'])) {
                $dyn = true;
            }
            if (! empty($st['hazardous']) || (empty($st['safe_pagebuilder']) && empty($st['safe_customer_dynamic']))) {
                $security[] = [
                    'rule' => 'content_sanitizer.unsafe_style_block',
                    'message' => 'Embedded <style> block failed security inspection: ' . implode(' ', (array) ($st['reasons'] ?? [])),
                ];
            }
        }

        // Walk DOM AST to inspect tags, attributes, URIs, comments, and dynamic/PageBuilder structure.
        $astInspect = $this->inspectDomAst($html, $allowedTags, $dynamicPatternConfig);
        foreach ($astInspect['security_violations'] as $sec) {
            $security[] = $sec;
        }
        $pb = $pb || $astInspect['pagebuilder_detected'];
        $dyn = $dyn || $astInspect['dynamic_content_detected'];

        return [
            'pagebuilder_detected' => $pb,
            'dynamic_content_detected' => $dyn,
            'security_violations' => $this->dedupeRuleMessages($security),
            'all_tags' => $astInspect['all_tags'],
            'disallowed_legacy_tags' => $astInspect['disallowed_legacy_tags'],
            'style_inspections' => $styleInspections,
        ];
    }

    /**
     * Verify a rollback payload against its published source proposal and ensure the
     * complete restored document is free of executable XSS hazards while allowing
     * legitimate preserved PageBuilder / dynamic variation markup.
     *
     * @param  list<string>  $changedFields
     * @param  array<string, string|null>  $rollbackValues
     * @param  array<string, mixed>  $dynamicPatternConfig
     * @return array{valid: bool, blocking_errors: list<array{rule: string, field: string, message: string}>}
     */
    public function verifyRollbackSafety(
        array $changedFields,
        array $rollbackValues,
        ?McpContentProposal $publishedSource,
        array $dynamicPatternConfig = [],
    ): array {
        $blocking = [];

        if (! $publishedSource instanceof McpContentProposal) {
            $blocking[] = [
                'rule' => 'rollback.missing_source_proposal',
                'field' => 'rollback_of_proposal_id',
                'message' => 'Rollback requires a linked published source proposal record.',
            ];

            return ['valid' => false, 'blocking_errors' => $blocking];
        }

        $origBefore = is_array($publishedSource->before_values_json) ? $publishedSource->before_values_json : [];
        $origGlobal = is_array($origBefore['_global_values'] ?? null) ? $origBefore['_global_values'] : [];

        foreach ($changedFields as $field) {
            $val = $rollbackValues[$field] ?? null;

            $allowedExactTargets = [];
            if (array_key_exists($field, $origBefore)) {
                $allowedExactTargets[] = $origBefore[$field];
            }
            if ($field === 'name' && array_key_exists('name', $origGlobal)) {
                $allowedExactTargets[] = $origGlobal['name'];
            }
            if (in_array($field, ['short_description', 'description', 'meta_title', 'meta_description'], true)) {
                $allowedExactTargets[] = null; // inheritance restore target
            }

            if (! in_array($val, $allowedExactTargets, true)) {
                $blocking[] = [
                    'rule' => 'rollback.target_mismatch',
                    'field' => $field,
                    'message' => "Rollback value for [{$field}] does not match captured original baseline or inheritance restore target.",
                ];
                continue;
            }

            if (is_string($val) && $val !== '' && in_array($field, ['short_description', 'description'], true)) {
                $inspection = $this->inspectHtmlField($val, [], $dynamicPatternConfig);
                foreach ($inspection['security_violations'] as $sec) {
                    $blocking[] = [
                        'rule' => $sec['rule'],
                        'field' => $field,
                        'message' => "Rollback content for [{$field}] failed DOM security check: {$sec['message']}",
                    ];
                }
            }
        }

        return [
            'valid' => $blocking === [],
            'blocking_errors' => $blocking,
        ];
    }

    /**
     * Re-verify that applying recorded text_replacements to live Magento baseline produces
     * the exact approved proposed values byte-for-byte (plus full DOM AST safety).
     *
     * @param  array<string, string|null>  $approvedValues
     * @param  list<array<string, mixed>>  $recordedReplacements
     * @param  array<string, string|null>  $liveStoreFields
     * @param  array<string, mixed>  $rules
     * @return array{valid: bool, blocking_errors: list<array{rule: string, field: string, message: string}>}
     */
    public function verifyPreApprovedPatchMatchesLive(
        array $approvedValues,
        array $recordedReplacements,
        array $liveStoreFields,
        array $rules = [],
    ): array {
        $blocking = [];
        $grouped = [];

        foreach ($recordedReplacements as $op) {
            if (is_array($op) && isset($op['field']) && is_string($op['field'])) {
                $grouped[$op['field']][] = $op;
            }
        }

        foreach ($approvedValues as $field => $expectedPatched) {
            $ops = $grouped[$field] ?? [];
            $liveOrig = $liveStoreFields[$field] ?? '';
            if ($ops === [] || ! is_string($liveOrig) || ! is_string($expectedPatched)) {
                $blocking[] = [
                    'rule' => 'text_replacement.missing_patch_metadata',
                    'field' => (string) $field,
                    'message' => "Proposal [{$field}] is missing targeted replacement metadata for execution revalidation.",
                ];
                continue;
            }

            $reapplied = $this->applyReplacements(
                field: (string) $field,
                originalContent: $liveOrig,
                replacements: $ops,
                rules: $rules,
                confirmMultipleOccurrences: true,
                dryRun: false,
            );

            if (! $reapplied['valid']) {
                $blocking = array_merge($blocking, $reapplied['blocking_errors']);
                continue;
            }

            if ($reapplied['patched_value'] !== $expectedPatched) {
                $blocking[] = [
                    'rule' => 'text_replacement.approved_diff_mismatch',
                    'field' => (string) $field,
                    'message' => "Re-applying targeted replacements to live [{$field}] did not produce the exact approved content.",
                ];
            }
        }

        return [
            'valid' => $blocking === [],
            'blocking_errors' => $blocking,
        ];
    }

    /**
     * HTML5 spec-compliant byte-offset tokenizer separating visible text nodes
     * from tags, quoted attributes, comments, RAWTEXT (<style>/<script>), and Magento {{...}} directives.
     *
     * @param  array<string, mixed>  $dynamicPatternConfig
     * @return array{
     *     visible_spans: list<array{start: int, end: int, text: string, container_label: string}>,
     *     protected_spans: list<array{kind: string, start: int, end: int, raw: string}>,
     *     pagebuilder_detected: bool,
     *     dynamic_content_detected: bool,
     *     security_violations: list<array{rule: string, message: string}>
     * }
     */
    private function scanHtmlDocument(string $html, array $dynamicPatternConfig): array
    {
        $len = strlen($html);
        $i = 0;
        $state = self::STATE_DATA;
        $dataStart = 0;
        $tokenStart = 0;

        $isEndTag = false;
        $tagName = '';
        $attrName = '';
        $attrValue = '';
        $currentAttrs = [];
        $rawtextCloseTag = '';

        $visibleSpans = [];
        $protectedSpans = [];
        $elementStack = [];
        $pagebuilderDetected = false;
        $dynamicDetected = false;
        $securityViolations = [];

        $dynamicPrefixes = array_values(array_filter(array_map(
            static fn ($p): string => strtolower(trim((string) $p)),
            (array) ($dynamicPatternConfig['allowed_wrapper_class_prefixes'] ?? []),
        ), static fn (string $p): bool => $p !== ''));

        $flushData = function (int $endByte) use (&$dataStart, $html, &$visibleSpans, &$protectedSpans, &$elementStack, &$securityViolations): void {
            if ($endByte <= $dataStart) {
                $dataStart = $endByte;

                return;
            }

            $segment = substr($html, $dataStart, $endByte - $dataStart);
            $containerLabel = $this->formatContainerLabel($elementStack);

            // Split out any Magento {{...}} directives so patches can never touch or span across them.
            if (preg_match_all('/\{\{.*?\}\}/s', $segment, $dirMatches, PREG_OFFSET_CAPTURE) > 0) {
                $cursor = 0;
                foreach ($dirMatches[0] as [$dirRaw, $dirLocalOffset]) {
                    if ($dirLocalOffset > $cursor) {
                        $sub = substr($segment, $cursor, $dirLocalOffset - $cursor);
                        $visibleSpans[] = [
                            'start' => $dataStart + $cursor,
                            'end' => $dataStart + $dirLocalOffset,
                            'text' => $sub,
                            'container_label' => $containerLabel,
                        ];
                    }
                    $absDirStart = $dataStart + $dirLocalOffset;
                    $absDirEnd = $absDirStart + strlen($dirRaw);
                    $protectedSpans[] = [
                        'kind' => 'directive',
                        'start' => $absDirStart,
                        'end' => $absDirEnd,
                        'raw' => $dirRaw,
                    ];
                    $securityViolations[] = [
                        'rule' => 'content_sanitizer.magento_directive_blocked',
                        'message' => 'Contains blocked Magento template directive ({{...}}).',
                    ];
                    $cursor = $dirLocalOffset + strlen($dirRaw);
                }
                if ($cursor < strlen($segment)) {
                    $visibleSpans[] = [
                        'start' => $dataStart + $cursor,
                        'end' => $endByte,
                        'text' => substr($segment, $cursor),
                        'container_label' => $containerLabel,
                    ];
                }
            } else {
                $visibleSpans[] = [
                    'start' => $dataStart,
                    'end' => $endByte,
                    'text' => $segment,
                    'container_label' => $containerLabel,
                ];
            }

            $dataStart = $endByte;
        };

        $finalizeAttr = static function () use (&$attrName, &$attrValue, &$currentAttrs): void {
            if ($attrName !== '') {
                $currentAttrs[strtolower($attrName)] = $attrValue;
                $attrName = '';
                $attrValue = '';
            }
        };

        $commitTag = function (int $tagEndByte, bool $selfClosing) use (
            &$tokenStart,
            $html,
            &$isEndTag,
            &$tagName,
            &$currentAttrs,
            &$elementStack,
            &$protectedSpans,
            &$pagebuilderDetected,
            &$dynamicDetected,
            &$state,
            &$dataStart,
            &$rawtextCloseTag,
            $dynamicPrefixes,
        ): void {
            $lowerTag = strtolower($tagName);
            $protectedSpans[] = [
                'kind' => 'tag',
                'start' => $tokenStart,
                'end' => $tagEndByte,
                'raw' => substr($html, $tokenStart, $tagEndByte - $tokenStart),
            ];

            if (! $isEndTag) {
                foreach (['data-content-type', 'data-pb-style', 'data-appearance', 'data-element'] as $pbAttr) {
                    if (array_key_exists($pbAttr, $currentAttrs)) {
                        $pagebuilderDetected = true;
                        break;
                    }
                }
                $classes = array_values(array_filter(
                    preg_split('/\s+/', strtolower(trim((string) ($currentAttrs['class'] ?? '')))) ?: [],
                ));
                if (! empty($dynamicPatternConfigEnabled = $dynamicPrefixes !== [])) {
                    foreach ($classes as $cls) {
                        foreach ($dynamicPrefixes as $pref) {
                            if (str_starts_with($cls, $pref)) {
                                $dynamicDetected = true;
                                break 2;
                            }
                        }
                    }
                }

                $isVoid = $selfClosing || in_array($lowerTag, self::VOID_HTML_TAGS, true);
                if (! $isVoid && ! in_array($lowerTag, self::RAWTEXT_TAGS, true)) {
                    $elementStack[] = ['tag' => $lowerTag, 'classes' => $classes];
                }

                if (! $selfClosing && in_array($lowerTag, self::RAWTEXT_TAGS, true)) {
                    $rawtextCloseTag = $lowerTag;
                    $state = self::STATE_RAWTEXT;
                    $tokenStart = $tagEndByte;
                    $isEndTag = false;
                    $tagName = '';
                    $currentAttrs = [];

                    return;
                }
            } else {
                for ($s = count($elementStack) - 1; $s >= 0; $s--) {
                    if ($elementStack[$s]['tag'] === $lowerTag) {
                        array_splice($elementStack, $s);
                        break;
                    }
                }
            }

            $isEndTag = false;
            $tagName = '';
            $currentAttrs = [];
            $state = self::STATE_DATA;
            $dataStart = $tagEndByte;
        };

        while ($i < $len) {
            $ch = $html[$i];

            switch ($state) {
                case self::STATE_DATA:
                    if ($ch === '<') {
                        $flushData($i);
                        $tokenStart = $i;
                        $state = self::STATE_TAG_OPEN;
                    }
                    $i++;
                    break;

                case self::STATE_TAG_OPEN:
                    if ($ch === '!') {
                        $state = self::STATE_COMMENT;
                        $i++;
                    } elseif ($ch === '/') {
                        $isEndTag = true;
                        $tagName = '';
                        $currentAttrs = [];
                        $state = self::STATE_END_TAG_OPEN;
                        $i++;
                    } elseif (ctype_alpha($ch)) {
                        $isEndTag = false;
                        $tagName = $ch;
                        $currentAttrs = [];
                        $attrName = '';
                        $attrValue = '';
                        $state = self::STATE_TAG_NAME;
                        $i++;
                    } else {
                        // Stray '<' is literal text in HTML5 data state.
                        $state = self::STATE_DATA;
                        $dataStart = $tokenStart;
                    }
                    break;

                case self::STATE_END_TAG_OPEN:
                    if (ctype_alpha($ch)) {
                        $tagName = $ch;
                        $state = self::STATE_TAG_NAME;
                        $i++;
                    } else {
                        $state = self::STATE_COMMENT;
                        $i++;
                    }
                    break;

                case self::STATE_TAG_NAME:
                    if ($ch === '>') {
                        $i++;
                        $commitTag($i, false);
                    } elseif ($ch === '/') {
                        $state = self::STATE_SELF_CLOSING_START_TAG;
                        $i++;
                    } elseif (ctype_space($ch)) {
                        $state = self::STATE_BEFORE_ATTR_NAME;
                        $i++;
                    } else {
                        $tagName .= $ch;
                        $i++;
                    }
                    break;

                case self::STATE_BEFORE_ATTR_NAME:
                    if ($ch === '>') {
                        $i++;
                        $commitTag($i, false);
                    } elseif ($ch === '/') {
                        $state = self::STATE_SELF_CLOSING_START_TAG;
                        $i++;
                    } elseif (! ctype_space($ch)) {
                        $attrName = $ch;
                        $attrValue = '';
                        $state = self::STATE_ATTR_NAME;
                        $i++;
                    } else {
                        $i++;
                    }
                    break;

                case self::STATE_ATTR_NAME:
                    if ($ch === '=') {
                        $state = self::STATE_BEFORE_ATTR_VALUE;
                        $i++;
                    } elseif ($ch === '>') {
                        $finalizeAttr();
                        $i++;
                        $commitTag($i, false);
                    } elseif ($ch === '/') {
                        $finalizeAttr();
                        $state = self::STATE_SELF_CLOSING_START_TAG;
                        $i++;
                    } elseif (ctype_space($ch)) {
                        $state = self::STATE_AFTER_ATTR_NAME;
                        $i++;
                    } else {
                        $attrName .= $ch;
                        $i++;
                    }
                    break;

                case self::STATE_AFTER_ATTR_NAME:
                    if ($ch === '=') {
                        $state = self::STATE_BEFORE_ATTR_VALUE;
                        $i++;
                    } elseif ($ch === '>') {
                        $finalizeAttr();
                        $i++;
                        $commitTag($i, false);
                    } elseif ($ch === '/') {
                        $finalizeAttr();
                        $state = self::STATE_SELF_CLOSING_START_TAG;
                        $i++;
                    } elseif (! ctype_space($ch)) {
                        $finalizeAttr();
                        $attrName = $ch;
                        $attrValue = '';
                        $state = self::STATE_ATTR_NAME;
                        $i++;
                    } else {
                        $i++;
                    }
                    break;

                case self::STATE_BEFORE_ATTR_VALUE:
                    if ($ch === '"') {
                        $state = self::STATE_ATTR_VALUE_DOUBLE_QUOTED;
                        $i++;
                    } elseif ($ch === "'") {
                        $state = self::STATE_ATTR_VALUE_SINGLE_QUOTED;
                        $i++;
                    } elseif ($ch === '>') {
                        $finalizeAttr();
                        $i++;
                        $commitTag($i, false);
                    } elseif (! ctype_space($ch)) {
                        $attrValue = $ch;
                        $state = self::STATE_ATTR_VALUE_UNQUOTED;
                        $i++;
                    } else {
                        $i++;
                    }
                    break;

                case self::STATE_ATTR_VALUE_DOUBLE_QUOTED:
                    if ($ch === '"') {
                        $finalizeAttr();
                        $state = self::STATE_BEFORE_ATTR_NAME;
                    } else {
                        $attrValue .= $ch;
                    }
                    $i++;
                    break;

                case self::STATE_ATTR_VALUE_SINGLE_QUOTED:
                    if ($ch === "'") {
                        $finalizeAttr();
                        $state = self::STATE_BEFORE_ATTR_NAME;
                    } else {
                        $attrValue .= $ch;
                    }
                    $i++;
                    break;

                case self::STATE_ATTR_VALUE_UNQUOTED:
                    if ($ch === '>') {
                        $finalizeAttr();
                        $i++;
                        $commitTag($i, false);
                    } elseif (ctype_space($ch)) {
                        $finalizeAttr();
                        $state = self::STATE_BEFORE_ATTR_NAME;
                        $i++;
                    } else {
                        $attrValue .= $ch;
                        $i++;
                    }
                    break;

                case self::STATE_SELF_CLOSING_START_TAG:
                    if ($ch === '>') {
                        $i++;
                        $commitTag($i, true);
                    } else {
                        $state = self::STATE_BEFORE_ATTR_NAME;
                    }
                    break;

                case self::STATE_COMMENT:
                    if (substr($html, $tokenStart, 4) === '<!--') {
                        $closePos = strpos($html, '-->', $i);
                        $endByte = $closePos !== false ? $closePos + 3 : $len;
                        $rawComment = substr($html, $tokenStart, $endByte - $tokenStart);
                        $protectedSpans[] = [
                            'kind' => 'comment',
                            'start' => $tokenStart,
                            'end' => $endByte,
                            'raw' => $rawComment,
                        ];
                        if (preg_match('/<!--\s*\/?\s*ko\b/i', $rawComment) === 1) {
                            $pagebuilderDetected = true;
                            $securityViolations[] = [
                                'rule' => 'content_sanitizer.magento_directive_blocked',
                                'message' => 'Contains blocked Knockout template comment (<!-- ko ...).',
                            ];
                        }
                        $i = $endByte;
                        $dataStart = $endByte;
                        $state = self::STATE_DATA;
                    } else {
                        $closePos = strpos($html, '>', $i);
                        $endByte = $closePos !== false ? $closePos + 1 : $len;
                        $protectedSpans[] = [
                            'kind' => 'declaration',
                            'start' => $tokenStart,
                            'end' => $endByte,
                            'raw' => substr($html, $tokenStart, $endByte - $tokenStart),
                        ];
                        $i = $endByte;
                        $dataStart = $endByte;
                        $state = self::STATE_DATA;
                    }
                    break;

                case self::STATE_RAWTEXT:
                    if (preg_match('#</\s*' . preg_quote($rawtextCloseTag, '#') . '\s*>#i', $html, $closeM, PREG_OFFSET_CAPTURE, $i) === 1) {
                        $closeStart = (int) $closeM[0][1];
                        $closeEnd = $closeStart + strlen((string) $closeM[0][0]);
                        $protectedSpans[] = [
                            'kind' => "rawtext:{$rawtextCloseTag}",
                            'start' => $tokenStart,
                            'end' => $closeEnd,
                            'raw' => substr($html, $tokenStart, $closeEnd - $tokenStart),
                        ];
                        $i = $closeEnd;
                        $dataStart = $closeEnd;
                    } else {
                        $protectedSpans[] = [
                            'kind' => "rawtext:{$rawtextCloseTag}",
                            'start' => $tokenStart,
                            'end' => $len,
                            'raw' => substr($html, $tokenStart),
                        ];
                        $i = $len;
                        $dataStart = $len;
                    }
                    $rawtextCloseTag = '';
                    $state = self::STATE_DATA;
                    break;
            }
        }

        if ($state === self::STATE_DATA) {
            $flushData($len);
        } else {
            // Unclosed trailing tag/comment becomes protected non-patchable span.
            $protectedSpans[] = [
                'kind' => 'unclosed_markup',
                'start' => $tokenStart,
                'end' => $len,
                'raw' => substr($html, $tokenStart),
            ];
        }

        return [
            'visible_spans' => $visibleSpans,
            'protected_spans' => $protectedSpans,
            'pagebuilder_detected' => $pagebuilderDetected,
            'dynamic_content_detected' => $dynamicDetected,
            'security_violations' => $securityViolations,
        ];
    }

    /**
     * @return array{
     *     visible_spans: list<array{start: int, end: int, text: string, container_label: string}>,
     *     protected_spans: list<array{kind: string, start: int, end: int, raw: string}>,
     *     pagebuilder_detected: bool,
     *     dynamic_content_detected: bool,
     *     security_violations: list<array{rule: string, message: string}>
     * }
     */
    private function scanPlainTextField(string $text): array
    {
        $securityViolations = [];
        if (preg_match('/<[^>]+>|<!--|-->/', $text) === 1) {
            $securityViolations[] = [
                'rule' => 'content_sanitizer.plain_text_required',
                'message' => 'Plain-text field already contains unexpected HTML markup.',
            ];
        }
        if (preg_match('/\{\{.*?\}\}/s', $text) === 1) {
            $securityViolations[] = [
                'rule' => 'content_sanitizer.magento_directive_blocked',
                'message' => 'Plain-text field contains blocked Magento template directives.',
            ];
        }

        return [
            'visible_spans' => $text === '' ? [] : [[
                'start' => 0,
                'end' => strlen($text),
                'text' => $text,
                'container_label' => 'plain_text',
            ]],
            'protected_spans' => [],
            'pagebuilder_detected' => false,
            'dynamic_content_detected' => false,
            'security_violations' => $securityViolations,
        ];
    }

    /**
     * @param  list<array{tag: string, classes: list<string>}>  $stack
     */
    private function formatContainerLabel(array $stack): string
    {
        if ($stack === []) {
            return 'root';
        }

        $tail = array_slice($stack, -3);

        return implode(' > ', array_map(static function (array $node): string {
            if ($node['classes'] !== []) {
                return $node['tag'] . '.' . implode('.', array_slice($node['classes'], 0, 2));
            }

            return $node['tag'];
        }, $tail));
    }

    private function containsDisallowedSyntaxOrControlChars(string $value): bool
    {
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            return true;
        }

        if (str_contains($value, '<') || str_contains($value, '>') || str_contains($value, '{{') || str_contains($value, '}}') || str_contains($value, '<!--') || str_contains($value, '-->')) {
            return true;
        }

        return false;
    }

    /**
     * Block altering, dropping, or inventing technical tokens, SKUs, measurements,
     * or hyphenated casting/part numbers (such as 13-52) during text_replacements.
     */
    private function altersProtectedTechnicalIdentifiers(string $find, string $replace): bool
    {
        $extractProtected = function (string $s): array {
            $tokens = $this->factValidator->extractTokens($s);
            if (preg_match_all('/\b\d{1,4}[-–—]\d{1,4}\b/u', $s, $hyphenNums) > 0) {
                foreach ($hyphenNums[0] as $hn) {
                    $tokens[] = $hn;
                }
            }
            if (preg_match_all('/\b[A-Z0-9]{2,}[A-Z0-9_\-]*[0-9][A-Z0-9_\-]*\b/', $s, $skuLike) > 0) {
                foreach ($skuLike[0] as $sk) {
                    $tokens[] = strtoupper($sk);
                }
            }
            $tokens = array_values(array_unique($tokens));
            sort($tokens);

            return $tokens;
        };

        return $extractProtected($find) !== $extractProtected($replace);
    }

    /**
     * @param  list<array{start: int, end: int, text: string, container_label: string}>  $visibleSpans
     * @return list<array{start: int, end: int, match: string, before_context: string, after_context: string, container_label: string}>
     */
    private function findLiteralMatchesInVisibleSpans(array $visibleSpans, string $find): array
    {
        $matches = [];
        $findLen = strlen($find);

        foreach ($visibleSpans as $span) {
            $text = $span['text'];
            $offset = 0;

            while (($pos = strpos($text, $find, $offset)) !== false) {
                $offset = $pos + 1;

                // Ensure match does not start/end in the middle of an HTML character entity (&nbsp; / &#160;).
                if ($this->breaksHtmlEntity($text, $pos, $findLen)) {
                    continue;
                }

                $beforeRaw = substr($text, max(0, $pos - 28), min(28, $pos));
                $afterRaw = substr($text, $pos + $findLen, 28);

                $matches[] = [
                    'start' => $span['start'] + $pos,
                    'end' => $span['start'] + $pos + $findLen,
                    'match' => $find,
                    'before_context' => ($pos > 28 ? '...' : '') . $beforeRaw,
                    'after_context' => $afterRaw . ($pos + $findLen + 28 < strlen($text) ? '...' : ''),
                    'container_label' => $span['container_label'],
                ];
            }
        }

        return $matches;
    }

    private function breaksHtmlEntity(string $spanText, int $matchStart, int $matchLen): bool
    {
        $matchEnd = $matchStart + $matchLen;
        if (preg_match_all('/&(?:#\d+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]+);/', $spanText, $ents, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($ents[0] as [$entRaw, $entStart]) {
                $entEnd = $entStart + strlen($entRaw);
                $overlaps = $matchStart < $entEnd && $matchEnd > $entStart;
                $coversWholeEntity = $matchStart <= $entStart && $matchEnd >= $entEnd;
                if ($overlaps && ! $coversWholeEntity) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $scan
     * @return array{rule: string, message: string}
     */
    private function diagnoseUnmatchedTarget(array $scan, string $originalContent, string $find): array
    {
        foreach ($scan['protected_spans'] as $ps) {
            if (str_contains((string) $ps['raw'], $find)) {
                return [
                    'rule' => 'text_replacement.target_inside_protected_markup',
                    'message' => "Target string [{$find}] only appears inside protected HTML markup, attributes, CSS (<style>), or directives ({$ps['kind']}) and cannot be modified by targeted text replacement.",
                ];
            }
        }

        $decodedVisible = html_entity_decode(
            implode(' ', array_column($scan['visible_spans'], 'text')),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        );
        if (str_contains($decodedVisible, $find)) {
            return [
                'rule' => 'text_replacement.entity_or_whitespace_mismatch',
                'message' => "Target string [{$find}] matches decoded visible text across HTML entities (such as &nbsp;). Provide an unambiguous literal substring within a single visible text node or exact entity spelling.",
            ];
        }

        $collapsedPlain = (string) preg_replace('/\s+/u', ' ', trim(strip_tags($originalContent)));
        if (str_contains($collapsedPlain, $find)) {
            return [
                'rule' => 'text_replacement.spans_multiple_html_tags',
                'message' => "Target string [{$find}] spans across HTML tag boundaries. Replace text within each individual HTML text node separately.",
            ];
        }

        return [
            'rule' => 'text_replacement.target_not_found',
            'message' => "Target string [{$find}] was not found in visible text.",
        ];
    }

    /**
     * Verify complete resulting HTML document via DOMDocument:
     * 1) Structural AST skeleton outside XML_TEXT_NODE matches pre-patch document identically.
     * 2) Every element, attribute, URI, comment, and <style> block passes full security audit.
     *
     * @param  array<string, mixed>  $dynamicPatternConfig
     * @return array{
     *     blocking_errors: list<array{rule: string, field: string, message: string}>,
     *     security_violations: list<array{rule: string, field: string, message: string}>
     * }
     */
    private function verifyHtmlDocumentAstAndSafety(
        string $field,
        string $originalHtml,
        string $patchedHtml,
        array $dynamicPatternConfig,
    ): array {
        $blocking = [];
        $security = [];

        $origSkeleton = $this->extractDomSkeleton($originalHtml);
        $patchedAst = $this->inspectDomAst($patchedHtml, [], $dynamicPatternConfig);

        if ($origSkeleton !== $patchedAst['skeleton']) {
            $err = [
                'rule' => 'text_replacement.dom_structure_mutated',
                'field' => $field,
                'message' => "Patched HTML for [{$field}] altered DOM element or attribute structure outside visible text; aborted fail-closed.",
            ];
            $blocking[] = $err;
            $security[] = $err;
        }

        $styleInspections = $this->cssInspector->inspectAllStyleTags($patchedHtml, $dynamicPatternConfig);
        foreach ($styleInspections as $st) {
            if (! empty($st['hazardous']) || (empty($st['safe_pagebuilder']) && empty($st['safe_customer_dynamic']))) {
                $err = [
                    'rule' => 'content_sanitizer.unsafe_style_block',
                    'field' => $field,
                    'message' => "Resulting document [{$field}] contains an unapproved or hazardous <style> block: " . implode(' ', (array) ($st['reasons'] ?? [])),
                ];
                $blocking[] = $err;
                $security[] = $err;
            }
        }

        foreach ($patchedAst['security_violations'] as $sec) {
            $err = [
                'rule' => $sec['rule'],
                'field' => $field,
                'message' => $sec['message'],
            ];
            $blocking[] = $err;
            $security[] = $err;
        }

        return [
            'blocking_errors' => $blocking,
            'security_violations' => $security,
        ];
    }

    /**
     * @param  list<string>  $allowedTags
     * @param  array<string, mixed>  $dynamicPatternConfig
     * @return array{
     *     skeleton: list<string>,
     *     all_tags: list<string>,
     *     disallowed_legacy_tags: list<string>,
     *     pagebuilder_detected: bool,
     *     dynamic_content_detected: bool,
     *     security_violations: list<array{rule: string, message: string}>
     * }
     */
    private function inspectDomAst(string $html, array $allowedTags, array $dynamicPatternConfig): array
    {
        $doc = $this->loadDomDocument($html);
        if (! $doc instanceof DOMDocument) {
            return [
                'skeleton' => ['parse_error'],
                'all_tags' => [],
                'disallowed_legacy_tags' => [],
                'pagebuilder_detected' => false,
                'dynamic_content_detected' => false,
                'security_violations' => [[
                    'rule' => 'content_sanitizer.html_parse_failed',
                    'message' => 'HTML document could not be parsed cleanly by DOMDocument.',
                ]],
            ];
        }

        $root = $doc->getElementById('forge-root');
        if (! $root instanceof DOMElement) {
            return [
                'skeleton' => ['missing_root'],
                'all_tags' => [],
                'disallowed_legacy_tags' => [],
                'pagebuilder_detected' => false,
                'dynamic_content_detected' => false,
                'security_violations' => [],
            ];
        }

        $skeleton = [];
        $allTags = [];
        $disallowedLegacy = [];
        $pb = false;
        $dyn = false;
        $security = [];

        $dynamicEnabled = (bool) ($dynamicPatternConfig['enabled'] ?? false);
        $dynamicPrefixes = array_values(array_filter(array_map(
            static fn ($p): string => strtolower(trim((string) $p)),
            (array) ($dynamicPatternConfig['allowed_wrapper_class_prefixes'] ?? []),
        ), static fn (string $p): bool => $p !== ''));

        $walk = function (DOMNode $node, bool $insidePbOrDynamic) use (
            &$walk,
            &$skeleton,
            &$allTags,
            &$disallowedLegacy,
            &$pb,
            &$dyn,
            &$security,
            $allowedTags,
            $dynamicEnabled,
            $dynamicPrefixes,
        ): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMComment) {
                    $skeleton[] = 'C:' . $child->data;
                    if (preg_match('/^\s*\/?\s*ko\b/i', $child->data) === 1) {
                        $pb = true;
                        $security[] = [
                            'rule' => 'content_sanitizer.magento_directive_blocked',
                            'message' => 'Contains blocked Knockout template comment.',
                        ];
                    }
                    continue;
                }

                if (! $child instanceof DOMElement) {
                    continue;
                }

                $tag = strtolower($child->tagName);
                $allTags[] = $tag;

                $attrPairs = [];
                $isPbEl = false;
                $isDynEl = false;

                /** @var DOMAttr $attr */
                foreach ($child->attributes as $attr) {
                    $aName = strtolower($attr->name);
                    $aVal = (string) $attr->value;
                    $attrPairs[] = "{$aName}={$aVal}";

                    if (in_array($aName, ['data-content-type', 'data-pb-style', 'data-appearance', 'data-element'], true)) {
                        $isPbEl = true;
                        $pb = true;
                    }

                    if ($dynamicEnabled && $aName === 'class') {
                        foreach (preg_split('/\s+/', strtolower($aVal)) ?: [] as $cls) {
                            foreach ($dynamicPrefixes as $pref) {
                                if ($pref !== '' && str_starts_with($cls, $pref)) {
                                    $isDynEl = true;
                                    $dyn = true;
                                    break 2;
                                }
                            }
                        }
                    }

                    if (preg_match('/^on[a-z]+$/', $aName) === 1) {
                        $security[] = [
                            'rule' => 'content_sanitizer.inline_event_handler_blocked',
                            'message' => "Forbidden inline JavaScript event handler [{$aName}=] on <{$tag}>.",
                        ];
                    }

                    if (in_array($aName, ['href', 'src', 'action', 'formaction', 'xlink:href', 'style'], true)) {
                        $normalizedUriVal = (string) preg_replace('/[\x00-\x20]+/', '', strtolower($aVal));
                        if (preg_match('/^(?:javascript|vbscript|data):/i', $normalizedUriVal) === 1
                            || ($aName === 'style' && preg_match('/(?:expression\s*\(|javascript:|vbscript:|behavior\s*:|-moz-binding|url\s*\()/i', $aVal) === 1)
                        ) {
                            $security[] = [
                                'rule' => 'content_sanitizer.unsafe_uri_scheme',
                                'message' => "Unsafe URI scheme or scriptable CSS inside [{$aName}] attribute on <{$tag}>.",
                            ];
                        }
                    }
                }

                sort($attrPairs);
                $styleBody = $tag === 'style' ? (string) $child->textContent : '';
                $skeleton[] = '<' . $tag . ($attrPairs !== [] ? ' ' . implode(' ', $attrPairs) : '') . ($styleBody !== '' ? "|style:{$styleBody}" : '') . '>';

                if (in_array($tag, self::FORBIDDEN_EXECUTABLE_TAGS, true)) {
                    $security[] = [
                        'rule' => 'content_sanitizer.dangerous_html_tag',
                        'message' => "Forbidden executable or active HTML tag <{$tag}> detected.",
                    ];
                }

                $nodeContextSafe = $insidePbOrDynamic || $isPbEl || $isDynEl;
                if ($allowedTags !== [] && $tag !== 'style') {
                    if ($tag === 'div') {
                        if (! $isPbEl && ! $isDynEl && ! $insidePbOrDynamic && ! in_array('div', $allowedTags, true)) {
                            $disallowedLegacy[] = 'div';
                        }
                    } elseif (! in_array($tag, $allowedTags, true)) {
                        $disallowedLegacy[] = $tag;
                    }
                }

                $walk($child, $nodeContextSafe);
                $skeleton[] = "</{$tag}>";
            }
        };

        $walk($root, false);

        return [
            'skeleton' => $skeleton,
            'all_tags' => array_values(array_unique($allTags)),
            'disallowed_legacy_tags' => array_values(array_unique($disallowedLegacy)),
            'pagebuilder_detected' => $pb,
            'dynamic_content_detected' => $dyn,
            'security_violations' => $this->dedupeRuleMessages($security),
        ];
    }

    /**
     * @return list<string>
     */
    private function extractDomSkeleton(string $html): array
    {
        return $this->inspectDomAst($html, [], [])['skeleton'];
    }

    private function loadDomDocument(string $html): ?DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prevUseErrors = libxml_use_internal_errors(true);
        $wrapped = '<!DOCTYPE html><html><body><div id="forge-root">' . $html . '</div></body></html>';
        $loaded = @$doc->loadHTML(
            mb_convert_encoding($wrapped, 'HTML-ENTITIES', 'UTF-8'),
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        return $loaded ? $doc : null;
    }

    /**
     * @param  list<array{rule: string, message: string}>  $items
     * @return list<array{rule: string, message: string}>
     */
    private function dedupeRuleMessages(array $items): array
    {
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            $k = ($item['rule'] ?? '') . '|' . ($item['message'] ?? '');
            if (! isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $item;
            }
        }

        return $out;
    }
}
