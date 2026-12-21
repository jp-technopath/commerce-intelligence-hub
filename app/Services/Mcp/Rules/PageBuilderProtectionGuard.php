<?php

declare(strict_types=1);

namespace App\Services\Mcp\Rules;

/**
 * Non-bypassable safeguard preventing accidental replacement of Magento PageBuilder
 * blocks, Knockout templates, or CMS widget directives via plain content updates.
 */
class PageBuilderProtectionGuard
{
    /**
     * @var list<string>
     */
    private const PROTECTED_MARKERS = [
        'data-content-type=',
        'data-pb-style=',
        'data-appearance=',
        '<!-- ko',
        '<!-- /ko',
        '{{widget',
        '{{block',
        '{{media',
        '{{store',
        '{{config',
        '{{view',
        '{{customvar',
    ];

    public function hasProtectedMarkup(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return false;
        }

        $lower = strtolower($value);
        foreach (self::PROTECTED_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect PageBuilder / Magento directive markup across proposed fields.
     *
     * @param  array<string, string|null>  $existingStoreValues
     * @param  array<string, string|null>  $existingGlobalValues
     * @param  list<string>  $changedFields
     * @return array{
     *     detected_fields: list<string>,
     *     violations: list<array{rule: string, field: string, message: string}>
     * }
     */
    public function evaluate(
        array $existingStoreValues,
        array $existingGlobalValues,
        array $changedFields,
    ): array {
        $detectedFields = [];
        $violations = [];

        foreach ($changedFields as $field) {
            $storeVal = isset($existingStoreValues[$field]) && is_string($existingStoreValues[$field])
                ? $existingStoreValues[$field]
                : null;
            $globalVal = isset($existingGlobalValues[$field]) && is_string($existingGlobalValues[$field])
                ? $existingGlobalValues[$field]
                : null;

            if ($this->hasProtectedMarkup($storeVal) || $this->hasProtectedMarkup($globalVal)) {
                $detectedFields[] = $field;
                $violations[] = [
                    'rule' => 'pagebuilder_protection.incompatible_replacement_blocked',
                    'field' => $field,
                    'message' => "Field [{$field}] contains Magento PageBuilder or directive markup and cannot be overwritten through plain product content updates.",
                ];
            }
        }

        return [
            'detected_fields' => $detectedFields,
            'violations' => $violations,
        ];
    }
}
