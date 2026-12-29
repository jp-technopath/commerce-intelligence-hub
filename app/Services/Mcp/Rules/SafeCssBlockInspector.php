<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

/**
 * Deterministic token- and rule-level CSS inspector for <style> blocks inside
 * Adobe Commerce / Magento PageBuilder and customer-configured dynamic variation HTML.
 *
 * Rejects CSS hex-escape obfuscation, external resource fetches (@import/url),
 * active scriptable CSS constructs (expression/behavior/javascript), and arbitrary
 * selectors or properties outside explicitly configured customer patterns.
 */
class SafeCssBlockInspector
{
    /**
     * @var list<string>
     */
    private const ALLOWED_SAFE_CSS_PROPERTIES = ['display'];

    /**
     * @var list<string>
     */
    private const ALLOWED_DISPLAY_VALUES = ['none', 'block', 'inline', 'inline-block', 'flex'];

    /**
     * Inspect the inner text of a <style>...</style> block.
     *
     * @param  array<string, mixed>  $dynamicPatternConfig
     * @return array{
     *     safe_pagebuilder: bool,
     *     safe_customer_dynamic: bool,
     *     hazardous: bool,
     *     reasons: list<string>
     * }
     */
    public function inspectStyleBlock(string $cssContent, array $dynamicPatternConfig = []): array
    {
        $reasons = [];
        $trimmed = trim($cssContent);

        if ($trimmed === '') {
            return [
                'safe_pagebuilder' => false,
                'safe_customer_dynamic' => false,
                'hazardous' => false,
                'reasons' => ['Empty style block.'],
            ];
        }

        if ($this->containsHazardousConstructs($trimmed, $reasons)) {
            return [
                'safe_pagebuilder' => false,
                'safe_customer_dynamic' => false,
                'hazardous' => true,
                'reasons' => $reasons,
            ];
        }

        $strippedComments = trim((string) preg_replace('#/\*.*?\*/#s', '', $trimmed));
        if ($strippedComments !== $trimmed && $this->containsHazardousConstructs($strippedComments, $reasons)) {
            return [
                'safe_pagebuilder' => false,
                'safe_customer_dynamic' => false,
                'hazardous' => true,
                'reasons' => $reasons,
            ];
        }

        $blocks = $this->parseRuleBlocks($strippedComments);
        if ($blocks === null || $blocks === []) {
            return [
                'safe_pagebuilder' => false,
                'safe_customer_dynamic' => false,
                'hazardous' => true,
                'reasons' => ['Malformed or unbalanced CSS rule blocks.'],
            ];
        }

        if ($this->isSafePageBuilderCss($blocks)) {
            return [
                'safe_pagebuilder' => true,
                'safe_customer_dynamic' => false,
                'hazardous' => false,
                'reasons' => [],
            ];
        }

        $dynamicEnabled = (bool) ($dynamicPatternConfig['enabled'] ?? false);
        if ($dynamicEnabled && $this->isSafeCustomerDynamicCss($blocks, $dynamicPatternConfig, $reasons)) {
            return [
                'safe_pagebuilder' => false,
                'safe_customer_dynamic' => true,
                'hazardous' => false,
                'reasons' => [],
            ];
        }

        if ($reasons === []) {
            $reasons[] = $dynamicEnabled
                ? 'CSS style block uses selectors or declarations outside the approved PageBuilder and customer dynamic patterns.'
                : 'CSS style block is not a recognized Magento PageBuilder style and customer dynamic_content_patterns is disabled.';
        }

        return [
            'safe_pagebuilder' => false,
            'safe_customer_dynamic' => false,
            'hazardous' => false,
            'reasons' => $reasons,
        ];
    }

    /**
     * Check raw HTML content for any hazardous inline <style> block.
     *
     * @param  array<string, mixed>  $dynamicPatternConfig
     * @return list<array{index: int, reasons: list<string>, safe_pagebuilder: bool, safe_customer_dynamic: bool, hazardous: bool}>
     */
    public function inspectAllStyleTags(string $html, array $dynamicPatternConfig = []): array
    {
        if (preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $html, $matches) <= 0) {
            return [];
        }

        $results = [];
        foreach ($matches[1] as $idx => $innerCss) {
            $res = $this->inspectStyleBlock((string) $innerCss, $dynamicPatternConfig);
            $res['index'] = $idx;
            $results[] = $res;
        }

        return $results;
    }

    /**
     * @param  list<string>  $reasons
     */
    private function containsHazardousConstructs(string $css, array &$reasons): bool
    {
        if (str_contains($css, '\\')) {
            $reasons[] = 'CSS escape backslashes are prohibited.';
        }

        $lower = strtolower($css);
        $blockedTokens = [
            '@import' => '@import directive is prohibited.',
            '@charset' => '@charset directive is prohibited.',
            '@font-face' => '@font-face directive is prohibited.',
            '@keyframes' => '@keyframes directive is prohibited.',
            '@namespace' => '@namespace directive is prohibited.',
            'url(' => 'External/data CSS url() references are prohibited.',
            'expression(' => 'CSS expression() is prohibited.',
            'behavior:' => 'CSS behavior: is prohibited.',
            '-moz-binding' => 'CSS -moz-binding is prohibited.',
            'javascript:' => 'javascript: URI inside CSS is prohibited.',
            'vbscript:' => 'vbscript: URI inside CSS is prohibited.',
            'data:' => 'data: URI inside CSS is prohibited.',
            '</style' => 'Nested </style breakout token is prohibited.',
            '<script' => 'Nested <script token inside CSS is prohibited.',
            '<!--' => 'HTML comment delimiter inside CSS is prohibited.',
            '-->' => 'HTML comment delimiter inside CSS is prohibited.',
        ];

        foreach ($blockedTokens as $needle => $msg) {
            if (str_contains($lower, $needle)) {
                $reasons[] = $msg;
            }
        }

        if (preg_match('/@import|@charset|url\s*\(|expression\s*\(|behavior\s*:/i', $css) === 1) {
            $reasons[] = 'Prohibited active CSS function or at-rule detected.';
        }

        return $reasons !== [];
    }

    /**
     * Parse comment-free CSS into deterministic `selector_group { declarations }` pairs.
     *
     * @return list<array{selector: string, declarations: string}>|null
     */
    private function parseRuleBlocks(string $css): ?array
    {
        $len = strlen($css);
        $i = 0;
        $blocks = [];

        while ($i < $len) {
            while ($i < $len && ctype_space($css[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }

            $braceOpen = strpos($css, '{', $i);
            if ($braceOpen === false) {
                return null;
            }

            $selector = trim(substr($css, $i, $braceOpen - $i));
            if ($selector === '' || str_contains($selector, '}')) {
                return null;
            }

            $braceClose = strpos($css, '}', $braceOpen + 1);
            if ($braceClose === false) {
                return null;
            }

            $declarations = trim(substr($css, $braceOpen + 1, $braceClose - $braceOpen - 1));
            if (str_contains($declarations, '{')) {
                // Reject nested @media / @supports / nested blocks in product descriptions.
                return null;
            }

            $blocks[] = [
                'selector' => $selector,
                'declarations' => $declarations,
            ];

            $i = $braceClose + 1;
        }

        return $blocks;
    }

    /**
     * @param  list<array{selector: string, declarations: string}>  $blocks
     */
    private function isSafePageBuilderCss(array $blocks): bool
    {
        foreach ($blocks as $block) {
            $selectors = array_filter(array_map('trim', explode(',', $block['selector'])), static fn (string $s): bool => $s !== '');
            if ($selectors === []) {
                return false;
            }
            foreach ($selectors as $sel) {
                if (preg_match('/^#html-body\s+\[data-pb-style\s*=\s*["\']?[a-zA-Z0-9_\-]+["\']?\](?:\s+[a-zA-Z0-9_.\-#\[\]="\'\-:>\s]*)?$/i', $sel) !== 1
                    && preg_match('/\[data-pb-style\s*=\s*["\']?[a-zA-Z0-9_\-]+["\']?\]/i', $sel) !== 1
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  list<array{selector: string, declarations: string}>  $blocks
     * @param  array<string, mixed>  $config
     * @param  list<string>  $reasons
     */
    private function isSafeCustomerDynamicCss(array $blocks, array $config, array &$reasons): bool
    {
        $selectorPrefixes = array_values(array_filter(array_map(
            static fn ($p): string => trim((string) $p),
            (array) ($config['allowed_css_selector_prefixes'] ?? []),
        ), static fn (string $p): bool => $p !== ''));

        $allowedProps = array_values(array_intersect(
            array_map('strtolower', array_map('strval', (array) ($config['allowed_css_properties'] ?? self::ALLOWED_SAFE_CSS_PROPERTIES))),
            self::ALLOWED_SAFE_CSS_PROPERTIES,
        ));
        if ($allowedProps === []) {
            $allowedProps = self::ALLOWED_SAFE_CSS_PROPERTIES;
        }

        if ($selectorPrefixes === []) {
            $reasons[] = 'Customer dynamic_content_patterns enabled without allowed_css_selector_prefixes.';

            return false;
        }

        foreach ($blocks as $block) {
            $selectors = $this->splitTopLevelCommaSelectors($block['selector']);
            if ($selectors === []) {
                $reasons[] = 'Empty CSS selector group in dynamic style block.';

                return false;
            }

            foreach ($selectors as $sel) {
                if (! $this->isAllowedDynamicSelector($sel, $selectorPrefixes)) {
                    $reasons[] = 'CSS selector [' . mb_substr($sel, 0, 120) . '] is outside allowed customer dynamic selector prefixes.';

                    return false;
                }
            }

            if (! $this->areDeclarationsSafe($block['declarations'], $allowedProps, $reasons)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Split comma-separated selectors without breaking commas inside parentheses.
     *
     * @return list<string>
     */
    private function splitTopLevelCommaSelectors(string $selectorGroup): array
    {
        $parts = [];
        $buf = '';
        $parenDepth = 0;
        $bracketDepth = 0;
        $len = strlen($selectorGroup);

        for ($i = 0; $i < $len; $i++) {
            $ch = $selectorGroup[$i];
            if ($ch === '(') {
                $parenDepth++;
            } elseif ($ch === ')') {
                $parenDepth = max(0, $parenDepth - 1);
            } elseif ($ch === '[') {
                $bracketDepth++;
            } elseif ($ch === ']') {
                $bracketDepth = max(0, $bracketDepth - 1);
            }

            if ($ch === ',' && $parenDepth === 0 && $bracketDepth === 0) {
                $clean = trim($buf);
                if ($clean !== '') {
                    $parts[] = $clean;
                }
                $buf = '';

                continue;
            }

            $buf .= $ch;
        }

        $tail = trim($buf);
        if ($tail !== '') {
            $parts[] = $tail;
        }

        return $parts;
    }

    /**
     * @param  list<string>  $selectorPrefixes
     */
    private function isAllowedDynamicSelector(string $selector, array $selectorPrefixes): bool
    {
        $sel = trim($selector);
        if ($sel === '') {
            return false;
        }

        foreach ($selectorPrefixes as $prefix) {
            $quotedPrefix = preg_quote($prefix, '/');
            // Direct dynamic class selector e.g. `.tps-var` or `.tps-var-145`
            if (preg_match('/^' . $quotedPrefix . '(?:[a-zA-Z0-9_-]*)$/', $sel) === 1) {
                return true;
            }

            // Scoped Magento variation visibility selector: `body:has(<safe attribute selector>) .tps-var-145`
            // Supports deterministic balanced parentheses up to depth 2 (e.g. `:not([value=""])`).
            if ($this->matchesScopedBodyHasDynamicSelector($sel, $quotedPrefix)) {
                return true;
            }
        }

        return false;
    }

    private function matchesScopedBodyHasDynamicSelector(string $sel, string $quotedPrefix): bool
    {
        if (stripos($sel, 'body:has(') !== 0) {
            return false;
        }

        $len = strlen($sel);
        $depth = 0;
        $maxDepth = 0;
        $closeIdx = null;

        for ($i = 8; $i < $len; $i++) {
            $ch = $sel[$i];
            if ($ch === '(') {
                $depth++;
                if ($depth > $maxDepth) {
                    $maxDepth = $depth;
                }
                if ($depth > 2) {
                    return false;
                }
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    $closeIdx = $i;
                    break;
                }
                if ($depth < 0) {
                    return false;
                }
            }
        }

        if ($closeIdx === null || $maxDepth < 1) {
            return false;
        }

        $innerHas = trim(substr($sel, 9, $closeIdx - 9));
        $trailing = trim(substr($sel, $closeIdx + 1));

        if ($innerHas === '' || strlen($innerHas) > 500) {
            return false;
        }

        if (preg_match('/^' . $quotedPrefix . '(?:[a-zA-Z0-9_-]*)$/', $trailing) !== 1) {
            return false;
        }

        if (preg_match('/^[a-zA-Z0-9\s\[\]()="\':._,+~*\->]+$/', $innerHas) !== 1) {
            return false;
        }

        if (preg_match_all('/([^\s(]*?)\b([a-zA-Z_-]+)\s*\(/', $innerHas, $fnMatches, PREG_SET_ORDER) > 0) {
            foreach ($fnMatches as $match) {
                $prefixChar = $match[1];
                $fnName = strtolower($match[2]);
                if (! str_ends_with($prefixChar, ':') || ! in_array($fnName, ['not', 'is', 'where'], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $allowedProps
     * @param  list<string>  $reasons
     */
    private function areDeclarationsSafe(string $declarations, array $allowedProps, array &$reasons): bool
    {
        $items = array_filter(array_map('trim', explode(';', $declarations)), static fn (string $d): bool => $d !== '');
        if ($items === []) {
            $reasons[] = 'Dynamic style block contains empty declaration list.';

            return false;
        }

        foreach ($items as $decl) {
            $colon = strpos($decl, ':');
            if ($colon === false) {
                $reasons[] = "Malformed CSS declaration [{$decl}].";

                return false;
            }

            $prop = strtolower(trim(substr($decl, 0, $colon)));
            $val = strtolower(trim(substr($decl, $colon + 1)));
            $val = trim((string) preg_replace('/!\s*important$/i', '', $val));

            if (! in_array($prop, $allowedProps, true)) {
                $reasons[] = "CSS property [{$prop}] is not permitted in customer dynamic style blocks (allowed: " . implode(', ', $allowedProps) . ').';

                return false;
            }

            if ($prop === 'display' && ! in_array($val, self::ALLOWED_DISPLAY_VALUES, true)) {
                $reasons[] = "CSS display value [{$val}] is not permitted in dynamic style blocks.";

                return false;
            }
        }

        return true;
    }
}
