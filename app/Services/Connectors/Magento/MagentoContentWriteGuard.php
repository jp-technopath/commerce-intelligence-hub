<?php

declare(strict_types=1);

namespace App\Services\Connectors\Magento;

use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;

/**
 * Strict server-side fail-closed guard for Phase 3 Magento product content writes.
 *
 * Only permits HTTPS PUT requests to /rest/{explicitStoreCode}/V1/products/{sku}
 * (strictly rejecting all/admin scopes) and validates the serialized JSON payload
 * contains ONLY the SKU and an approved subset of the 5 editable content fields.
 */
class MagentoContentWriteGuard
{
    /**
     * @param  list<string>  $writableStoreViews
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $allowedFields
     */
    public function assertAllowedWrite(
        string $httpMethod,
        string $baseUrl,
        string $storeCode,
        string $sku,
        array $writableStoreViews,
        array $payload,
        array $allowedFields = McpCatalogRuleValidator::WRITABLE_CONTENT_FIELDS,
    ): string {
        if (strtoupper(trim($httpMethod)) !== 'PUT') {
            throw new MagentoPolicyViolationException(
                "Blocked HTTP method [{$httpMethod}]. Phase 3 product content executor allows PUT only."
            );
        }

        $cleanStore = trim($storeCode);
        if ($cleanStore === ''
            || in_array(strtolower($cleanStore), ['all', 'admin', '0'], true)
            || preg_match('/^[a-zA-Z0-9_]{1,64}$/', $cleanStore) !== 1
        ) {
            throw new MagentoPolicyViolationException(
                "Prohibited or invalid store_code [{$storeCode}] for Magento write. Explicit non-admin store view is required."
            );
        }

        if ($writableStoreViews === [] || ! in_array($cleanStore, $writableStoreViews, true)) {
            throw new MagentoPolicyViolationException(
                "Store view [{$cleanStore}] is not in customer writable_store_views."
            );
        }

        $cleanSku = trim($sku);
        if ($cleanSku === ''
            || str_contains($cleanSku, '..')
            || str_contains($cleanSku, '/')
            || str_contains($cleanSku, '\\')
            || str_contains($cleanSku, "\0")
            || str_contains($cleanSku, '?')
            || str_contains($cleanSku, '#')
        ) {
            throw new MagentoPolicyViolationException('Unsafe or invalid target SKU format for Magento PUT path.');
        }

        $normalizedBase = rtrim(trim($baseUrl), '/');
        $parsedBase = parse_url($normalizedBase);
        if (! is_array($parsedBase) || empty($parsedBase['scheme']) || empty($parsedBase['host'])) {
            throw new MagentoPolicyViolationException('Invalid Magento base_url configuration.');
        }

        $scheme = strtolower((string) $parsedBase['scheme']);
        $host = strtolower((string) $parsedBase['host']);
        $isLocalTestingHost = app()->environment('testing') && in_array($host, ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && ! ($scheme === 'http' && $isLocalTestingHost)) {
            throw new MagentoPolicyViolationException('Magento base_url must use HTTPS for write execution.');
        }

        $this->assertMinimalDeltaPayload($cleanSku, $payload, $allowedFields);

        $fullUrl = $normalizedBase . '/rest/' . $cleanStore . '/V1/products/' . rawurlencode($cleanSku);

        $parsedBuilt = parse_url($fullUrl);
        if (! is_array($parsedBuilt)
            || strtolower((string) ($parsedBuilt['scheme'] ?? '')) !== $scheme
            || strtolower((string) ($parsedBuilt['host'] ?? '')) !== $host
            || ($parsedBuilt['port'] ?? null) !== ($parsedBase['port'] ?? null)
        ) {
            throw new MagentoPolicyViolationException('Built Magento write URL failed origin-pinning check.');
        }

        return $fullUrl;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $allowedFields
     */
    private function assertMinimalDeltaPayload(string $expectedSku, array $payload, array $allowedFields): void
    {
        if (array_keys($payload) !== ['product'] || ! is_array($payload['product'])) {
            throw new MagentoPolicyViolationException('Magento write payload root must contain only [product].');
        }

        $product = $payload['product'];
        if (($product['sku'] ?? null) !== $expectedSku) {
            throw new MagentoPolicyViolationException('Magento write payload SKU must match approved proposal SKU.');
        }

        $allowedTopKeys = ['sku'];
        if (in_array('name', $allowedFields, true)) {
            $allowedTopKeys[] = 'name';
        }
        if (array_intersect(['short_description', 'description', 'meta_title', 'meta_description'], $allowedFields) !== []) {
            $allowedTopKeys[] = 'custom_attributes';
        }

        foreach (array_keys($product) as $key) {
            if (! in_array((string) $key, $allowedTopKeys, true)) {
                throw new MagentoPolicyViolationException(
                    "Protected product payload key [{$key}] is blocked from Magento content writes."
                );
            }
        }

        $customAttrCodes = ['short_description', 'description', 'meta_title', 'meta_description'];
        $allowedCustomCodes = array_values(array_intersect($customAttrCodes, $allowedFields));

        if (isset($product['custom_attributes'])) {
            if (! is_array($product['custom_attributes'])) {
                throw new MagentoPolicyViolationException('product.custom_attributes must be a list.');
            }

            foreach ($product['custom_attributes'] as $entry) {
                if (! is_array($entry) || ! isset($entry['attribute_code'])) {
                    throw new MagentoPolicyViolationException('Malformed custom_attributes entry in Magento write payload.');
                }
                $code = (string) $entry['attribute_code'];
                if (! in_array($code, $allowedCustomCodes, true)) {
                    throw new MagentoPolicyViolationException(
                        "Protected attribute_code [{$code}] is blocked from Magento content writes."
                    );
                }
            }
        }
    }
}
