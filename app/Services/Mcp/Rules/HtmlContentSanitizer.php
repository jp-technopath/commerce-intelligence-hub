<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Deterministic fail-closed HTML & plain-text sanitizer for Phase 3
 * product content proposals and safe Forge Admin previews.
 */
class HtmlContentSanitizer
{
    /**
     * @var list<string>
     */
    public const DEFAULT_ALLOWED_TAGS = [
        'p', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'br',
        'h2', 'h3', 'h4', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a',
    ];

    /**
     * @var list<string>
     */
    private const FORBIDDEN_TAGS = [
        'script', 'iframe', 'object', 'embed', 'form', 'input', 'textarea',
        'button', 'select', 'option', 'style', 'link', 'meta', 'base', 'svg', 'math',
    ];

    /**
     * Validate and normalize plain-text fields (name, meta_title, meta_description).
     *
     * @return array{sanitized: string, violations: list<array{rule: string, field: string, message: string}>}
     */
    public function sanitizePlainText(string $field, string $value): array
    {
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', trim($value));
        $violations = [];

        if (preg_match('/<[^>]+>|<!--|-->/', $clean) === 1) {
            $violations[] = [
                'rule' => 'content_sanitizer.plain_text_required',
                'field' => $field,
                'message' => "Field [{$field}] does not permit HTML tags or markup.",
            ];
        }

        if (preg_match('/\{\{.*?\}\}/s', $clean) === 1) {
            $violations[] = [
                'rule' => 'content_sanitizer.magento_directive_blocked',
                'field' => $field,
                'message' => "Field [{$field}] cannot contain Magento template directives.",
            ];
        }

        return [
            'sanitized' => $clean,
            'violations' => $violations,
        ];
    }

    /**
     * Validate and sanitize rich HTML descriptions (short_description, description).
     * Blocks dangerous tags, event handlers, scriptable URIs, inline CSS, and Magento directives.
     *
     * @param  list<string>|null  $allowedTags
     * @param  list<string>  $forbiddenPatterns
     * @return array{sanitized: string, violations: list<array{rule: string, field: string, message: string}>}
     */
    public function sanitizeHtml(
        string $field,
        string $html,
        bool $allowHtml = true,
        ?array $allowedTags = null,
        array $forbiddenPatterns = [],
    ): array {
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', trim($html));
        $violations = [];

        if (preg_match('/\{\{.*?\}\}/s', $clean) === 1 || preg_match('/<!--\s*\/?\s*ko\b/i', $clean) === 1) {
            $violations[] = [
                'rule' => 'content_sanitizer.magento_directive_blocked',
                'field' => $field,
                'message' => "Field [{$field}] contains blocked Magento directive or Knockout markup.",
            ];
        }

        foreach (['/<script\b/i', '/<iframe\b/i', '/<object\b/i', '/<embed\b/i', '/<form\b/i', '/<style\b/i', '/<svg\b/i', '/<math\b/i'] as $pattern) {
            if (preg_match($pattern, $clean) === 1) {
                $violations[] = [
                    'rule' => 'content_sanitizer.dangerous_html_tag',
                    'field' => $field,
                    'message' => "Field [{$field}] contains a forbidden executable or active HTML tag.",
                ];
                break;
            }
        }

        if (preg_match('/\bon[a-z]+\s*=/i', $clean) === 1) {
            $violations[] = [
                'rule' => 'content_sanitizer.inline_event_handler_blocked',
                'field' => $field,
                'message' => "Field [{$field}] contains a forbidden inline JavaScript event handler.",
            ];
        }

        if (preg_match('/(?:javascript|vbscript|data)\s*:/i', $clean) === 1) {
            $violations[] = [
                'rule' => 'content_sanitizer.unsafe_uri_scheme',
                'field' => $field,
                'message' => "Field [{$field}] contains an unsafe URI scheme (javascript:, vbscript:, or data:).",
            ];
        }

        if (! $allowHtml && $clean !== strip_tags($clean)) {
            $violations[] = [
                'rule' => 'description_formatting.allow_html',
                'field' => $field,
                'message' => "HTML markup found in [{$field}] where plain text is required by customer rules.",
            ];
        }

        foreach ($forbiddenPatterns as $pattern) {
            if (is_string($pattern) && $pattern !== '' && stripos($clean, $pattern) !== false) {
                $violations[] = [
                    'rule' => 'description_formatting.forbidden_html_patterns',
                    'field' => $field,
                    'message' => "Field [{$field}] contains forbidden HTML pattern [{$pattern}].",
                ];
            }
        }

        if ($violations !== [] || ! $allowHtml || $clean === '') {
            return [
                'sanitized' => $clean,
                'violations' => $violations,
            ];
        }

        $effectiveTags = $allowedTags !== null && $allowedTags !== []
            ? array_values(array_diff(array_map('strtolower', $allowedTags), self::FORBIDDEN_TAGS))
            : self::DEFAULT_ALLOWED_TAGS;

        $normalizedHtml = $this->filterDomHtml($clean, $effectiveTags, $disallowedTagsFound);
        if ($disallowedTagsFound !== []) {
            $violations[] = [
                'rule' => 'description_formatting.allowed_html_tags',
                'field' => $field,
                'message' => "Field [{$field}] uses disallowed HTML tag(s): " . implode(', ', $disallowedTagsFound) . '.',
            ];
        }

        return [
            'sanitized' => $normalizedHtml,
            'violations' => $violations,
        ];
    }

    /**
     * Render strictly sanitized HTML for display inside Forge Filament previews so
     * external/untrusted catalog HTML can never execute scripts in admin browsers.
     */
    public function renderSafePreviewHtml(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $html);
        $disallowed = [];

        return $this->filterDomHtml($clean, self::DEFAULT_ALLOWED_TAGS, $disallowed, stripUnknownTags: true);
    }

    /**
     * @param  list<string>  $allowedTags
     * @param  list<string>  $disallowedTagsFound
     */
    private function filterDomHtml(
        string $html,
        array $allowedTags,
        ?array &$disallowedTagsFound = [],
        bool $stripUnknownTags = false,
    ): string {
        $disallowedTagsFound = [];
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prevUseErrors = libxml_use_internal_errors(true);

        $wrapped = '<!DOCTYPE html><html><body><div id="forge-root">' . $html . '</div></body></html>';
        $doc->loadHTML(mb_convert_encoding($wrapped, 'HTML-ENTITIES', 'UTF-8'), LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        $root = $doc->getElementById('forge-root');
        if (! $root instanceof DOMElement) {
            return strip_tags($html);
        }

        $this->walkAndCleanNode($doc, $root, $allowedTags, $disallowedTagsFound, $stripUnknownTags);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child) ?: '';
        }

        return trim($out);
    }

    /**
     * @param  list<string>  $allowedTags
     * @param  list<string>  $disallowedTagsFound
     */
    private function walkAndCleanNode(
        DOMDocument $doc,
        DOMNode $node,
        array $allowedTags,
        array &$disallowedTagsFound,
        bool $stripUnknownTags,
    ): void {
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child->nodeType === XML_COMMENT_NODE) {
                $node->removeChild($child);

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::FORBIDDEN_TAGS, true)) {
                if (! in_array($tag, $disallowedTagsFound, true)) {
                    $disallowedTagsFound[] = $tag;
                }
                $node->removeChild($child);

                continue;
            }

            if (! in_array($tag, $allowedTags, true)) {
                if (! in_array($tag, $disallowedTagsFound, true)) {
                    $disallowedTagsFound[] = $tag;
                }

                if ($stripUnknownTags) {
                    $this->walkAndCleanNode($doc, $child, $allowedTags, $disallowedTagsFound, $stripUnknownTags);
                    while ($child->firstChild !== null) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);

                    continue;
                }
            }

            // Strip unsafe attributes (style, class, id, data-*, on*).
            $attrNames = [];
            foreach ($child->attributes as $attr) {
                $attrNames[] = $attr->name;
            }

            foreach ($attrNames as $attrName) {
                $lowerAttr = strtolower($attrName);
                if ($tag === 'a' && $lowerAttr === 'href') {
                    $href = trim((string) $child->getAttribute($attrName));
                    $isSafeHref = str_starts_with(strtolower($href), 'https://') || (str_starts_with($href, '/') && ! str_starts_with($href, '//'));
                    if (! $isSafeHref) {
                        $child->removeAttribute($attrName);
                    }

                    continue;
                }

                if ($tag === 'a' && $lowerAttr === 'title') {
                    continue;
                }

                $child->removeAttribute($attrName);
            }

            if ($tag === 'a' && $child->hasAttribute('href')) {
                $child->setAttribute('rel', 'noopener noreferrer');
            }

            $this->walkAndCleanNode($doc, $child, $allowedTags, $disallowedTagsFound, $stripUnknownTags);
        }
    }
}
