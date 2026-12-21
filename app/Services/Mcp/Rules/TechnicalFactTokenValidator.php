<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

/**
 * Deterministic safeguard detecting newly introduced technical specifications,
 * model years, measurements, or alphanumeric part/fitment codes in proposed
 * product content that are absent from the verified Magento product record.
 *
 * This is a deterministic safeguard, not proof of semantic truth.
 */
class TechnicalFactTokenValidator
{
    /**
     * Extract technical tokens (model years, unit measurements, alphanumeric codes).
     *
     * @return list<string>
     */
    public function extractTokens(string $text): array
    {
        if (trim($text) === '') {
            return [];
        }

        $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tokens = [];

        // 1. Model years (1950-2039).
        if (preg_match_all('/\b(19[5-9][0-9]|20[0-3][0-9])\b/', $plain, $yearMatches) > 0) {
            foreach ($yearMatches[1] as $y) {
                $tokens[] = $y;
            }
        }

        // 2. Numeric + unit measurements (e.g. 12V, 24mm, 3/8in, 45psi, 6-speed, 2.5qt, 100mm).
        if (preg_match_all('/\b(\d+(?:\.\d+|\/\d+)?\s*(?:-| )?(?:mm|cm|in|inch|inches|psi|rpm|v|volt|volts|amp|amps|spline|splines|tooth|teeth|speed|qt|qts|lb|lbs|oz|hp|kw))\b/i', $plain, $measMatches) > 0) {
            foreach ($measMatches[1] as $m) {
                $tokens[] = strtoupper((string) preg_replace('/\s+/', '', $m));
            }
        }

        // 3. Alphanumeric OEM/transmission/part identifiers (>= 4 chars containing BOTH letter and digit).
        if (preg_match_all('/\b([A-Z0-9][A-Z0-9\-]{2,}[A-Z0-9])\b/', strtoupper($plain), $codeMatches) > 0) {
            foreach ($codeMatches[1] as $code) {
                if (preg_match('/[A-Z]/', $code) === 1 && preg_match('/[0-9]/', $code) === 1) {
                    $tokens[] = $code;
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Validate proposed field values against the existing Magento product facts corpus.
     *
     * @param  array<string, mixed>  $rawStoreProduct
     * @param  array<string, mixed>  $rawGlobalProduct
     * @param  array<string, string|null>  $proposedValues
     * @param  array<string, mixed>  $technicalFactRules
     * @return array{
     *     verified_corpus_tokens: list<string>,
     *     proposed_tokens: list<string>,
     *     unverified_tokens: list<string>,
     *     dropped_existing_tokens: list<string>,
     *     blocking_violations: list<array{rule: string, field: string, message: string}>,
     *     warnings: list<array{rule: string, field: string, message: string}>
     * }
     */
    public function validateAgainstProduct(
        array $rawStoreProduct,
        array $rawGlobalProduct,
        array $proposedValues,
        array $technicalFactRules = [],
    ): array {
        $corpusPieces = [];

        $collectProductPieces = static function (array $product) use (&$corpusPieces): void {
            foreach (['sku', 'name'] as $topKey) {
                if (! empty($product[$topKey]) && is_string($product[$topKey])) {
                    $corpusPieces[] = $product[$topKey];
                }
            }
            foreach ((array) ($product['custom_attributes'] ?? []) as $attr) {
                if (is_array($attr) && isset($attr['value']) && (is_string($attr['value']) || is_numeric($attr['value']))) {
                    $corpusPieces[] = (string) $attr['value'];
                }
            }
        };

        $collectProductPieces($rawStoreProduct);
        $collectProductPieces($rawGlobalProduct);

        foreach ((array) ($technicalFactRules['allowed_baseline_terms'] ?? []) as $term) {
            if (is_string($term) && trim($term) !== '') {
                $corpusPieces[] = trim($term);
            }
        }

        $corpusTokens = $this->extractTokens(implode("\n", $corpusPieces));
        $corpusSet = array_flip($corpusTokens);

        $blockUnverified = (bool) ($technicalFactRules['block_on_unverified_tokens'] ?? true);
        $mustPreserveExisting = (bool) ($technicalFactRules['must_preserve_existing_technical_tokens'] ?? false);

        $allProposedTokens = [];
        $unverifiedTokens = [];
        $droppedTokens = [];
        $blocking = [];
        $warnings = [];

        foreach ($proposedValues as $field => $newValue) {
            if (! is_string($newValue) || trim($newValue) === '') {
                continue;
            }

            $fieldTokens = $this->extractTokens($newValue);
            $allProposedTokens = array_merge($allProposedTokens, $fieldTokens);

            $fieldUnverified = array_values(array_filter(
                $fieldTokens,
                static fn (string $tok): bool => ! isset($corpusSet[$tok]),
            ));

            if ($fieldUnverified !== []) {
                $unverifiedTokens = array_merge($unverifiedTokens, $fieldUnverified);
                $entry = [
                    'rule' => 'technical_fact_rules.unverified_technical_or_fitment_token',
                    'field' => (string) $field,
                    'message' => "Field [{$field}] introduces technical/fitment token(s) not verified in existing Magento product data: " . implode(', ', $fieldUnverified) . '.',
                ];
                if ($blockUnverified) {
                    $blocking[] = $entry;
                } else {
                    $warnings[] = $entry;
                }
            }

            // Check if existing tokens in that specific field were removed in the rewrite.
            $existingFieldVal = $this->extractFieldFromRawProduct($rawStoreProduct, (string) $field)
                ?? $this->extractFieldFromRawProduct($rawGlobalProduct, (string) $field)
                ?? '';
            $existingFieldTokens = $this->extractTokens($existingFieldVal);
            $fieldTokenSet = array_flip($fieldTokens);
            $missingFromRewrite = array_values(array_filter(
                $existingFieldTokens,
                static fn (string $tok): bool => ! isset($fieldTokenSet[$tok]),
            ));

            if ($missingFromRewrite !== []) {
                $droppedTokens = array_merge($droppedTokens, $missingFromRewrite);
                $dropEntry = [
                    'rule' => 'technical_fact_rules.dropped_existing_technical_token',
                    'field' => (string) $field,
                    'message' => "Field [{$field}] removed existing technical/fitment token(s): " . implode(', ', $missingFromRewrite) . '. Please confirm during review.',
                ];
                if ($mustPreserveExisting) {
                    $blocking[] = $dropEntry;
                } else {
                    $warnings[] = $dropEntry;
                }
            }
        }

        return [
            'verified_corpus_tokens' => $corpusTokens,
            'proposed_tokens' => array_values(array_unique($allProposedTokens)),
            'unverified_tokens' => array_values(array_unique($unverifiedTokens)),
            'dropped_existing_tokens' => array_values(array_unique($droppedTokens)),
            'blocking_violations' => $blocking,
            'warnings' => $warnings,
        ];
    }

    private function extractFieldFromRawProduct(array $rawProduct, string $field): ?string
    {
        if ($field === 'name') {
            return isset($rawProduct['name']) && is_string($rawProduct['name']) ? $rawProduct['name'] : null;
        }

        foreach ((array) ($rawProduct['custom_attributes'] ?? []) as $attr) {
            if (is_array($attr) && ($attr['attribute_code'] ?? null) === $field) {
                return isset($attr['value']) && is_scalar($attr['value']) ? (string) $attr['value'] : null;
            }
        }

        return null;
    }
}
