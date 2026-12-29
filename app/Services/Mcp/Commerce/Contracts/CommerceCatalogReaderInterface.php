<?php

namespace App\Services\Mcp\Commerce\Contracts;

use App\Models\Client;

/**
 * Platform-neutral read-only catalog reader contract so Phase 2 Magento tools
 * can share infrastructure cleanly with future Shopify or other connectors.
 */
interface CommerceCatalogReaderInterface
{
    public function platformKey(): string;

    /**
     * @return array<string, mixed>
     */
    public function getStoreHierarchy(Client $client): array;

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function searchProducts(Client $client, array $filters): array;

    /**
     * @return array<string, mixed>
     */
    public function getProductDetails(Client $client, string $sku, ?string $storeCode = null, ?bool $includeVariations = null): array;

    /**
     * Bounded bulk product details lookup (max 20 unique SKUs) with per-SKU rule compliance.
     *
     * @param  list<string>  $skus
     * @return array<string, mixed>
     */
    public function getProductsDetailsBatch(Client $client, array $skus, ?string $storeCode = null): array;

    /**
     * @return array<string, mixed>
     */
    public function getConfigurableProductChildren(Client $client, string $sku, ?string $storeCode = null, int $limit = 50, int $offset = 0, ?bool $includeOptionLabels = null): array;

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAttributesAndSets(Client $client, array $filters): array;

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getCategories(Client $client, array $filters): array;

    /**
     * @param  list<string>  $skus
     * @return array<string, mixed>
     */
    public function getProductInventory(Client $client, array $skus): array;
}
