<?php

declare(strict_types=1);

namespace App\Services\Connectors\Magento;

use App\Models\Client;
use App\Models\Integration;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;

/**
 * Verifies Adobe Commerce / Magento 2 attribute & store-view scope metadata
 * before writing so multi-storefront catalogs never suffer unintended cross-store
 * overrides when updating content on an authorized storefront view.
 */
class MagentoAttributeScopeVerifier
{
    /**
     * @param  list<string>  $changedFields
     * @param  list<string>  $writableStoreViews
     * @return array{
     *     store_code: string,
     *     active_store_views: list<string>,
     *     sibling_store_views: list<string>,
     *     attribute_scopes: array<string, string>,
     *     safe_for_store_view_write: bool
     * }
     */
    public function verifyForWrite(
        Client $client,
        Integration $integration,
        string $storeCode,
        array $changedFields,
        array $writableStoreViews = [],
    ): array {
        $transport = new MagentoApiTransport($integration, MagentoApiTransport::MODE_MCP_READ);
        $transport->assertIntegrationMatchesClient($client);
        $http = new MagentoMcpHttpClient($transport);

        $storeViewsRaw = $http->getJson('/rest/all/V1/store/storeViews', [], $client, false, 'scope_verify_store_views');

        $targetView = null;
        $activeNonAdminViews = [];
        foreach ($storeViewsRaw as $sv) {
            if (! is_array($sv)) {
                continue;
            }
            $code = trim((string) ($sv['code'] ?? ''));
            $isActive = (bool) ($sv['is_active'] ?? true);
            if ($code === '' || strtolower($code) === 'admin' || ! $isActive) {
                continue;
            }
            $activeNonAdminViews[] = $sv;
            if ($code === $storeCode) {
                $targetView = $sv;
            }
        }

        if ($targetView === null) {
            throw new MagentoPolicyViolationException(
                "Target store view [{$storeCode}] is missing or inactive in Magento /store/storeViews."
            );
        }

        $targetWebsiteId = (int) ($targetView['website_id'] ?? 0);
        $hasMultipleStoreViews = count($activeNonAdminViews) > 1;
        $siblingCodes = [];
        $sameWebsiteUntrustedSiblings = [];

        foreach ($activeNonAdminViews as $sv) {
            $code = trim((string) ($sv['code'] ?? ''));
            if ($code === $storeCode) {
                continue;
            }
            $siblingCodes[] = $code;
            if ((int) ($sv['website_id'] ?? 0) === $targetWebsiteId && ! in_array($code, $writableStoreViews, true)) {
                $sameWebsiteUntrustedSiblings[] = $code;
            }
        }

        $attributeScopes = [];
        foreach ($changedFields as $field) {
            $encoded = rawurlencode($field);
            $attr = $http->getJson("/rest/all/V1/products/attributes/{$encoded}", [], $client, false, 'scope_verify_attr');
            $rawScope = strtolower(trim((string) ($attr['scope'] ?? '')));
            if ($rawScope === '' && array_key_exists('is_global', $attr)) {
                $rawScope = match ((int) $attr['is_global']) {
                    0 => 'store',
                    1 => 'global',
                    2 => 'website',
                    default => 'unknown',
                };
            }
            if ($rawScope === '') {
                $rawScope = 'unknown';
            }

            $attributeScopes[$field] = $rawScope;

            if ($hasMultipleStoreViews && $rawScope === 'global') {
                throw new MagentoPolicyViolationException(
                    "Attribute [{$field}] has [global] scope in multi-storefront Magento; modifying it via store view [{$storeCode}] would affect other storefronts (" . implode(', ', $siblingCodes) . ').'
                );
            }

            if ($hasMultipleStoreViews && $rawScope === 'website' && $sameWebsiteUntrustedSiblings !== []) {
                throw new MagentoPolicyViolationException(
                    "Attribute [{$field}] has [website] scope and shares website_id [{$targetWebsiteId}] with non-writable storefront(s): " . implode(', ', $sameWebsiteUntrustedSiblings) . '.'
                );
            }

            if ($hasMultipleStoreViews && $rawScope === 'unknown') {
                throw new MagentoPolicyViolationException(
                    "Unable to verify Magento EAV attribute scope for [{$field}]; aborting multi-storefront write."
                );
            }
        }

        return [
            'store_code' => $storeCode,
            'active_store_views' => array_values(array_map(static fn (array $v): string => (string) $v['code'], $activeNonAdminViews)),
            'sibling_store_views' => $siblingCodes,
            'attribute_scopes' => $attributeScopes,
            'safe_for_store_view_write' => true,
        ];
    }
}
