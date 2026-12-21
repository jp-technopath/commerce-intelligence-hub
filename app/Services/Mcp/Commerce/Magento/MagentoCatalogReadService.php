<?php

namespace App\Services\Mcp\Commerce\Magento;

use App\Models\Client;
use App\Models\Integration;
use App\Services\Connectors\Magento\Exceptions\MagentoCredentialPolicyException;
use App\Services\Connectors\Magento\MagentoApiTransport;
use App\Services\Connectors\Magento\MagentoMcpHttpClient;
use App\Services\Mcp\Commerce\Contracts\CommerceCatalogReaderInterface;
use App\Services\Mcp\McpCustomerContextService;
use App\Services\Mcp\McpRequestTelemetry;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use Illuminate\Support\Facades\Cache;

class MagentoCatalogReadService implements CommerceCatalogReaderInterface
{
    private ?Integration $integration = null;

    public function __construct(
        protected McpCustomerContextService $contextService,
        protected McpCatalogRuleValidator $ruleValidator,
    ) {
    }

    public function forIntegration(Integration $integration): self
    {
        $clone = clone $this;
        $clone->integration = $integration;

        return $clone;
    }

    public function platformKey(): string
    {
        return 'adobe_commerce';
    }

    /**
     * @return array<string, mixed>
     */
    public function getStoreHierarchy(Client $client): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowedStores = $ctx['policy']['allowed_store_views'] ?? [];
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $ttl = (int) config('mcp.catalog_limits.metadata_cache_ttl_seconds', 900);

        $raw = $this->rememberScoped(
            $client,
            'all',
            'store_hierarchy',
            [],
            $ttl,
            function () use ($client, $allowShared): array {
                $http = $this->httpClient($client);

                return [
                    'websites' => $http->getJson('/rest/all/V1/store/websites', [], $client, $allowShared, 'store_websites'),
                    'store_groups' => $http->getJson('/rest/all/V1/store/storeGroups', [], $client, $allowShared, 'store_groups'),
                    'store_views' => $http->getJson('/rest/all/V1/store/storeViews', [], $client, $allowShared, 'store_views'),
                ];
            }
        );

        $storeViews = array_values(array_map(fn (array $sv): array => [
            'id' => (int) ($sv['id'] ?? 0),
            'code' => $this->clean((string) ($sv['code'] ?? '')),
            'name' => $this->clean((string) ($sv['name'] ?? '')),
            'website_id' => (int) ($sv['website_id'] ?? 0),
            'store_group_id' => (int) ($sv['store_group_id'] ?? 0),
            'is_active' => (bool) ($sv['is_active'] ?? true),
        ], (array) ($raw['store_views'] ?? [])));

        if ($allowedStores !== []) {
            $storeViews = array_values(array_filter(
                $storeViews,
                static fn (array $sv): bool => in_array($sv['code'], $allowedStores, true),
            ));
        }

        return [
            'platform' => $this->platformKey(),
            'websites' => array_values(array_map(fn (array $w): array => [
                'id' => (int) ($w['id'] ?? 0),
                'code' => $this->clean((string) ($w['code'] ?? '')),
                'name' => $this->clean((string) ($w['name'] ?? '')),
                'default_group_id' => (int) ($w['default_group_id'] ?? 0),
            ], (array) ($raw['websites'] ?? []))),
            'store_groups' => array_values(array_map(fn (array $g): array => [
                'id' => (int) ($g['id'] ?? 0),
                'code' => $this->clean((string) ($g['code'] ?? '')),
                'name' => $this->clean((string) ($g['name'] ?? '')),
                'website_id' => (int) ($g['website_id'] ?? 0),
                'root_category_id' => (int) ($g['root_category_id'] ?? 0),
                'default_store_id' => (int) ($g['default_store_id'] ?? 0),
            ], (array) ($raw['store_groups'] ?? []))),
            'store_views' => $storeViews,
            'restricted_to_store_views' => $allowedStores,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function searchProducts(Client $client, array $filters): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $maxPage = (int) ($ctx['policy']['max_page_size'] ?? config('mcp.catalog_limits.max_page_size', 25));
        $defaultPage = min($maxPage, (int) config('mcp.catalog_limits.default_page_size', 20));
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);

        $storeCode = $this->contextService->resolveEffectiveStoreCode($client, $filters['store_code'] ?? null);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = max(1, min((int) ($filters['page_size'] ?? $defaultPage), $maxPage));

        $queryParams = [
            'searchCriteria[currentPage]' => $page,
            'searchCriteria[pageSize]' => $pageSize,
            'searchCriteria[sortOrders][0][field]' => 'entity_id',
            'searchCriteria[sortOrders][0][direction]' => 'ASC',
        ];

        $group = 0;
        $addFilter = static function (string $field, string|int $value, string $condition) use (&$queryParams, &$group): void {
            $queryParams["searchCriteria[filter_groups][{$group}][filters][0][field]"] = $field;
            $queryParams["searchCriteria[filter_groups][{$group}][filters][0][value]"] = $value;
            $queryParams["searchCriteria[filter_groups][{$group}][filters][0][condition_type]"] = $condition;
            $group++;
        };

        if (! empty($filters['sku_prefix'])) {
            $addFilter('sku', trim((string) $filters['sku_prefix']) . '%', 'like');
        }
        if (! empty($filters['name_contains'])) {
            $addFilter('name', '%' . trim((string) $filters['name_contains']) . '%', 'like');
        }
        if (! empty($filters['type_id'])) {
            $addFilter('type_id', trim((string) $filters['type_id']), 'eq');
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $addFilter('status', (int) $filters['status'], 'eq');
        }
        if (isset($filters['visibility']) && $filters['visibility'] !== '') {
            $addFilter('visibility', (int) $filters['visibility'], 'eq');
        }
        if (isset($filters['attribute_set_id']) && $filters['attribute_set_id'] !== '') {
            $addFilter('attribute_set_id', (int) $filters['attribute_set_id'], 'eq');
        }
        if (isset($filters['category_id']) && $filters['category_id'] !== '') {
            $addFilter('category_id', (int) $filters['category_id'], 'eq');
        }

        $ttl = (int) config('mcp.catalog_limits.entity_cache_ttl_seconds', 60);
        $raw = $this->rememberScoped(
            $client,
            $storeCode,
            'search_products',
            $queryParams,
            $ttl,
            fn (): array => $this->httpClient($client)->getJson(
                "/rest/{$storeCode}/V1/products",
                $queryParams,
                $client,
                $allowShared,
                'search_products',
            ),
        );

        $items = [];
        foreach ((array) ($raw['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $items[] = [
                'id' => (int) ($item['id'] ?? 0),
                'sku' => $this->clean((string) ($item['sku'] ?? '')),
                'name' => $this->clean((string) ($item['name'] ?? '')),
                'type_id' => $this->clean((string) ($item['type_id'] ?? '')),
                'attribute_set_id' => isset($item['attribute_set_id']) ? (int) $item['attribute_set_id'] : null,
                'price' => isset($item['price']) ? (float) $item['price'] : null,
                'status' => isset($item['status']) ? (int) $item['status'] : null,
                'visibility' => isset($item['visibility']) ? (int) $item['visibility'] : null,
                'updated_at' => $item['updated_at'] ?? null,
            ];
        }

        $totalCount = (int) ($raw['total_count'] ?? count($items));
        $hasMore = ($page * $pageSize) < $totalCount;

        return [
            'platform' => $this->platformKey(),
            'store_code' => $storeCode,
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total_count' => $totalCount,
                'returned_count' => count($items),
                'has_more' => $hasMore,
                'next_page' => $hasMore ? $page + 1 : null,
            ],
            'items' => $items,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getProductDetails(Client $client, string $sku, ?string $storeCode = null): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $effectiveStore = $this->contextService->resolveEffectiveStoreCode($client, $storeCode);
        $encodedSku = rawurlencode(trim($sku));
        $ttl = (int) config('mcp.catalog_limits.entity_cache_ttl_seconds', 60);

        $raw = $this->rememberScoped(
            $client,
            $effectiveStore,
            'product_detail',
            ['sku' => $encodedSku],
            $ttl,
            fn (): array => $this->httpClient($client)->getJson(
                "/rest/{$effectiveStore}/V1/products/{$encodedSku}",
                [],
                $client,
                $allowShared,
                'get_product_details',
            ),
        );

        $normalized = $this->normalizeProduct($raw);
        $compliance = $this->ruleValidator->evaluateProductCompliance(
            $normalized,
            $ctx['rules'],
            $effectiveStore,
        );

        return [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'product' => $normalized,
            'rule_compliance' => $compliance,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfigurableProductChildren(
        Client $client,
        string $sku,
        ?string $storeCode = null,
        int $limit = 50,
        int $offset = 0,
    ): array {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $maxChildren = (int) ($ctx['policy']['max_configurable_children'] ?? config('mcp.catalog_limits.max_configurable_children', 100));
        $effectiveLimit = max(1, min($limit, $maxChildren));
        $effectiveOffset = max(0, $offset);
        $effectiveStore = $this->contextService->resolveEffectiveStoreCode($client, $storeCode);
        $encodedSku = rawurlencode(trim($sku));
        $ttl = (int) config('mcp.catalog_limits.entity_cache_ttl_seconds', 60);

        $bundle = $this->rememberScoped(
            $client,
            $effectiveStore,
            'configurable_children',
            ['sku' => $encodedSku],
            $ttl,
            function () use ($client, $effectiveStore, $encodedSku, $allowShared): array {
                $http = $this->httpClient($client);

                return [
                    'children' => $http->getJson(
                        "/rest/{$effectiveStore}/V1/configurable-products/{$encodedSku}/children",
                        [],
                        $client,
                        $allowShared,
                        'configurable_children',
                    ),
                    'options' => $http->getJson(
                        "/rest/{$effectiveStore}/V1/configurable-products/{$encodedSku}/options/all",
                        [],
                        $client,
                        $allowShared,
                        'configurable_options',
                    ),
                ];
            }
        );

        $allChildren = array_values(array_filter((array) ($bundle['children'] ?? []), 'is_array'));
        $totalCount = count($allChildren);
        $sliced = array_slice($allChildren, $effectiveOffset, $effectiveLimit);

        $children = array_map(fn (array $child): array => $this->normalizeProduct($child, summaryOnly: true), $sliced);
        $options = array_values(array_map(function (array $opt): array {
            return [
                'id' => isset($opt['id']) ? (int) $opt['id'] : null,
                'attribute_id' => $opt['attribute_id'] ?? null,
                'label' => $this->clean((string) ($opt['label'] ?? '')),
                'position' => isset($opt['position']) ? (int) $opt['position'] : null,
                'values' => array_values(array_map(
                    static fn (array $v): array => ['value_index' => $v['value_index'] ?? null],
                    array_filter((array) ($opt['values'] ?? []), 'is_array'),
                )),
            ];
        }, array_filter((array) ($bundle['options'] ?? []), 'is_array')));

        $compliance = $this->ruleValidator->evaluateProductCompliance(
            [
                'sku' => $this->clean(trim($sku)),
                'name' => $this->clean(trim($sku)),
                'type_id' => 'configurable',
                'configurable_product_options' => $options,
            ],
            (($ctx['rules']['product_structure'] ?? []) !== [])
                ? ['product_structure' => $ctx['rules']['product_structure']]
                : [],
            $effectiveStore,
            $children,
        );

        return [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'parent_sku' => $this->clean(trim($sku)),
            'variation_options' => $options,
            'pagination' => [
                'offset' => $effectiveOffset,
                'limit' => $effectiveLimit,
                'total_children' => $totalCount,
                'returned_children' => count($children),
                'truncated' => ($effectiveOffset + count($children)) < $totalCount,
            ],
            'children' => $children,
            'rule_compliance' => $compliance,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAttributesAndSets(Client $client, array $filters): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $maxPage = (int) ($ctx['policy']['max_page_size'] ?? config('mcp.catalog_limits.max_page_size', 25));
        $ttl = (int) config('mcp.catalog_limits.metadata_cache_ttl_seconds', 900);

        $attributeCode = isset($filters['attribute_code']) && trim((string) $filters['attribute_code']) !== ''
            ? trim((string) $filters['attribute_code'])
            : null;
        $attributeSetId = isset($filters['attribute_set_id']) && $filters['attribute_set_id'] !== ''
            ? (int) $filters['attribute_set_id']
            : null;
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = max(1, min((int) ($filters['page_size'] ?? 20), $maxPage));

        $setsRaw = $this->rememberScoped(
            $client,
            'all',
            'attribute_sets',
            ['pageSize' => 50],
            $ttl,
            fn (): array => $this->httpClient($client)->getJson(
                '/rest/all/V1/products/attribute-sets/sets/list',
                ['searchCriteria[pageSize]' => 50, 'searchCriteria[currentPage]' => 1],
                $client,
                $allowShared,
                'attribute_sets',
            ),
        );

        $attributeSets = array_values(array_map(fn (array $set): array => [
            'attribute_set_id' => (int) ($set['attribute_set_id'] ?? 0),
            'attribute_set_name' => $this->clean((string) ($set['attribute_set_name'] ?? '')),
            'entity_type_id' => (int) ($set['entity_type_id'] ?? 4),
        ], array_filter((array) ($setsRaw['items'] ?? []), 'is_array')));

        $attributes = [];
        $totalAttributes = 0;

        if ($attributeCode !== null) {
            $encodedCode = rawurlencode($attributeCode);
            $attr = $this->rememberScoped(
                $client,
                'all',
                'attribute_single',
                ['code' => $encodedCode],
                $ttl,
                fn (): array => $this->httpClient($client)->getJson(
                    "/rest/all/V1/products/attributes/{$encodedCode}",
                    [],
                    $client,
                    $allowShared,
                    'attribute_single',
                ),
            );
            $attributes = [$this->normalizeAttribute($attr)];
            $totalAttributes = 1;
        } elseif ($attributeSetId !== null) {
            $setAttrs = $this->rememberScoped(
                $client,
                'all',
                'attribute_set_attrs',
                ['set_id' => $attributeSetId],
                $ttl,
                fn (): array => $this->httpClient($client)->getJson(
                    "/rest/all/V1/products/attribute-sets/{$attributeSetId}/attributes",
                    [],
                    $client,
                    $allowShared,
                    'attribute_set_attrs',
                ),
            );
            $all = array_values(array_filter($setAttrs, 'is_array'));
            $totalAttributes = count($all);
            $attributes = array_values(array_map(
                fn (array $attr): array => $this->normalizeAttribute($attr),
                array_slice($all, ($page - 1) * $pageSize, $pageSize),
            ));
        } else {
            $attrList = $this->rememberScoped(
                $client,
                'all',
                'attributes_page',
                ['page' => $page, 'pageSize' => $pageSize],
                $ttl,
                fn (): array => $this->httpClient($client)->getJson(
                    '/rest/all/V1/products/attributes',
                    ['searchCriteria[currentPage]' => $page, 'searchCriteria[pageSize]' => $pageSize],
                    $client,
                    $allowShared,
                    'attributes_list',
                ),
            );
            $attributes = array_values(array_map(
                fn (array $attr): array => $this->normalizeAttribute($attr),
                array_filter((array) ($attrList['items'] ?? []), 'is_array'),
            ));
            $totalAttributes = (int) ($attrList['total_count'] ?? count($attributes));
        }

        return [
            'platform' => $this->platformKey(),
            'attribute_sets' => $attributeSets,
            'attributes' => $attributes,
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total_count' => $totalAttributes,
                'returned_count' => count($attributes),
            ],
            'customer_attribute_mappings' => $ctx['rules']['attribute_mappings'] ?? [],
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getCategories(Client $client, array $filters): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $effectiveStore = $this->contextService->resolveEffectiveStoreCode($client, $filters['store_code'] ?? null);
        $maxDepth = max(1, min((int) ($filters['max_depth'] ?? 3), (int) config('mcp.catalog_limits.max_category_depth', 5)));
        $maxNodes = (int) config('mcp.catalog_limits.max_category_nodes', 200);
        $rootId = isset($filters['root_category_id']) && $filters['root_category_id'] !== ''
            ? (int) $filters['root_category_id']
            : null;
        $includeInactive = (bool) ($filters['include_inactive'] ?? false);
        $ttl = (int) config('mcp.catalog_limits.metadata_cache_ttl_seconds', 900);

        $treeQuery = ['depth' => $maxDepth];
        if ($rootId !== null) {
            $treeQuery['rootCategoryId'] = $rootId;
        }

        $raw = $this->rememberScoped(
            $client,
            $effectiveStore,
            'categories',
            $treeQuery,
            $ttl,
            fn (): array => $this->httpClient($client)->getJson(
                "/rest/{$effectiveStore}/V1/categories",
                $treeQuery,
                $client,
                $allowShared,
                'categories_tree',
            ),
        );

        $nodeCount = 0;
        $truncated = false;
        $prunedTree = $this->pruneCategoryTree($raw, 0, $maxDepth, $includeInactive, $nodeCount, $maxNodes, $truncated);

        return [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'max_depth' => $maxDepth,
            'node_count' => $nodeCount,
            'truncated' => $truncated,
            'tree' => $prunedTree,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * @param  list<string>  $skus
     * @return array<string, mixed>
     */
    public function getProductInventory(Client $client, array $skus): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $maxSkus = (int) ($ctx['policy']['max_inventory_skus'] ?? config('mcp.catalog_limits.max_inventory_skus', 10));

        $cleanSkus = array_values(array_unique(array_filter(array_map(
            static fn ($s): string => trim((string) $s),
            $skus,
        ), static fn (string $s): bool => $s !== '')));

        $cleanSkus = array_slice($cleanSkus, 0, $maxSkus);
        $ttl = (int) config('mcp.catalog_limits.entity_cache_ttl_seconds', 60);

        $msiBySku = [];
        $msiSupported = true;

        $queryParams = ['searchCriteria[pageSize]' => max(10, count($cleanSkus) * 5)];
        foreach ($cleanSkus as $idx => $sku) {
            $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][field]"] = 'sku';
            $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][value]"] = $sku;
            $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][condition_type]"] = 'eq';
        }

        try {
            $msiRaw = $this->rememberScoped(
                $client,
                'all',
                'inventory_msi',
                ['skus' => $cleanSkus],
                $ttl,
                fn (): array => $this->httpClient($client)->getJson(
                    '/rest/all/V1/inventory/source-items',
                    $queryParams,
                    $client,
                    $allowShared,
                    'inventory_source_items',
                ),
            );

            foreach ((array) ($msiRaw['items'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $rowSku = (string) ($row['sku'] ?? '');
                if ($rowSku !== '') {
                    $msiBySku[$rowSku][] = [
                        'source_code' => $this->clean((string) ($row['source_code'] ?? '')),
                        'quantity' => isset($row['quantity']) ? (float) $row['quantity'] : 0.0,
                        'status' => isset($row['status']) ? (int) $row['status'] : null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            if (in_array($code, [400, 404, 501], true)) {
                $msiSupported = false;
            } else {
                throw $e;
            }
        }

        $items = [];
        foreach ($cleanSkus as $sku) {
            if (! empty($msiBySku[$sku])) {
                $totalQty = array_sum(array_map(static fn (array $r): float => (float) $r['quantity'], $msiBySku[$sku]));
                $inStock = collect($msiBySku[$sku])->contains(static fn (array $r): bool => ((int) ($r['status'] ?? 0)) === 1 && $r['quantity'] > 0);
                $items[] = [
                    'sku' => $this->clean($sku),
                    'mode' => 'msi_source_items',
                    'total_quantity' => $totalQty,
                    'is_in_stock' => $inStock,
                    'sources' => $msiBySku[$sku],
                ];
                continue;
            }

            $encodedSku = rawurlencode($sku);
            $legacy = $this->rememberScoped(
                $client,
                'all',
                'inventory_legacy',
                ['sku' => $encodedSku],
                $ttl,
                fn (): array => $this->httpClient($client)->getJson(
                    "/rest/all/V1/stockItems/{$encodedSku}",
                    [],
                    $client,
                    $allowShared,
                    'stock_items_legacy',
                ),
            );

            $items[] = [
                'sku' => $this->clean($sku),
                'mode' => $msiSupported ? 'legacy_stock_fallback' : 'legacy_stock',
                'total_quantity' => isset($legacy['qty']) ? (float) $legacy['qty'] : 0.0,
                'is_in_stock' => (bool) ($legacy['is_in_stock'] ?? false),
                'min_qty' => isset($legacy['min_qty']) ? (float) $legacy['min_qty'] : null,
                'manage_stock' => isset($legacy['manage_stock']) ? (bool) $legacy['manage_stock'] : null,
                'backorders' => isset($legacy['backorders']) ? (int) $legacy['backorders'] : null,
            ];
        }

        return [
            'platform' => $this->platformKey(),
            'sku_count' => count($items),
            'items' => $items,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * Uncached raw Magento product GET for proposal baselines, preflight stale checks,
     * and post-write verification (preserving strict GET-only transport).
     *
     * @return array<string, mixed>
     */
    public function fetchRawProductUncached(Client $client, string $storeCode, string $sku): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $validStore = $this->readGuardStoreCheck($storeCode);
        $encodedSku = rawurlencode(trim($sku));

        return $this->httpClient($client)->getJson(
            "/rest/{$validStore}/V1/products/{$encodedSku}",
            [],
            $client,
            $allowShared,
            'product_raw_uncached',
        );
    }

    public function invalidateCatalogCacheForClient(Client $client): void
    {
        $verKey = "mcp_cat_ver:c{$client->id}";
        $current = (int) Cache::get($verKey, 1);
        Cache::forever($verKey, $current + 1);
    }

    private function readGuardStoreCheck(string $storeCode): string
    {
        $clean = trim($storeCode);
        if (preg_match('/^[a-zA-Z0-9_]{1,64}$/', $clean) !== 1) {
            throw new \App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException('Invalid Magento store_code.');
        }

        return $clean;
    }

    private function httpClient(Client $client): MagentoMcpHttpClient
    {
        if (! $this->integration instanceof Integration) {
            throw new MagentoCredentialPolicyException('MagentoCatalogReadService requires an active integration binding.');
        }

        $transport = new MagentoApiTransport($this->integration, MagentoApiTransport::MODE_MCP_READ);
        $transport->assertIntegrationMatchesClient($client);

        return new MagentoMcpHttpClient($transport);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     */
    private function rememberScoped(
        Client $client,
        string $storeCode,
        string $operation,
        array $params,
        int $ttlSeconds,
        callable $fetcher,
    ): array {
        $integrationId = $this->integration?->id ?? 0;
        $ver = (int) Cache::get("mcp_cat_ver:c{$client->id}", 1);
        $hash = substr(hash('sha256', json_encode($params) ?: ''), 0, 20);
        $key = "mcp_cat:v1:c{$client->id}:e{$ver}:i{$integrationId}:s{$storeCode}:{$operation}:{$hash}";

        $cached = Cache::get($key);
        if (is_array($cached)) {
            McpRequestTelemetry::current()->recordCacheHit(1);

            return $cached;
        }

        McpRequestTelemetry::current()->recordCacheMiss(1);
        $fresh = $fetcher();
        Cache::put($key, $fresh, max(1, $ttlSeconds));

        return $fresh;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeProduct(array $raw, bool $summaryOnly = false): array
    {
        $base = [
            'id' => (int) ($raw['id'] ?? 0),
            'sku' => $this->clean((string) ($raw['sku'] ?? '')),
            'name' => $this->clean((string) ($raw['name'] ?? '')),
            'type_id' => $this->clean((string) ($raw['type_id'] ?? '')),
            'attribute_set_id' => isset($raw['attribute_set_id']) ? (int) $raw['attribute_set_id'] : null,
            'price' => isset($raw['price']) ? (float) $raw['price'] : null,
            'status' => isset($raw['status']) ? (int) $raw['status'] : null,
            'visibility' => isset($raw['visibility']) ? (int) $raw['visibility'] : null,
            'updated_at' => $raw['updated_at'] ?? null,
        ];

        $customAttrs = [];
        foreach ((array) ($raw['custom_attributes'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['attribute_code'])) {
                $code = (string) $entry['attribute_code'];
                $val = $entry['value'] ?? null;
                $customAttrs[$code] = is_string($val) ? $this->clean($val) : $val;
            }
        }

        if ($summaryOnly) {
            if ($customAttrs !== []) {
                $base['custom_attributes'] = $customAttrs;
            }

            return $base;
        }

        $base['weight'] = isset($raw['weight']) ? (float) $raw['weight'] : null;
        $base['custom_attributes'] = $customAttrs;
        $base['tier_prices'] = array_values(array_slice(array_filter((array) ($raw['tier_prices'] ?? []), 'is_array'), 0, 25));

        $ext = is_array($raw['extension_attributes'] ?? null) ? $raw['extension_attributes'] : [];
        $base['category_links'] = array_values(array_map(
            static fn (array $l): array => [
                'category_id' => (string) ($l['category_id'] ?? ''),
                'position' => (int) ($l['position'] ?? 0),
            ],
            array_filter((array) ($ext['category_links'] ?? []), 'is_array'),
        ));

        if (! empty($ext['configurable_product_options']) && is_array($ext['configurable_product_options'])) {
            $base['configurable_product_options'] = array_values(array_map(
                fn (array $opt): array => [
                    'attribute_id' => $opt['attribute_id'] ?? null,
                    'label' => $this->clean((string) ($opt['label'] ?? '')),
                    'values_count' => count((array) ($opt['values'] ?? [])),
                ],
                array_filter($ext['configurable_product_options'], 'is_array'),
            ));
        }

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeAttribute(array $raw): array
    {
        $options = [];
        foreach (array_slice((array) ($raw['options'] ?? []), 0, 50) as $opt) {
            if (is_array($opt) && ($opt['value'] ?? '') !== '') {
                $options[] = [
                    'value' => $opt['value'],
                    'label' => $this->clean((string) ($opt['label'] ?? '')),
                ];
            }
        }

        return [
            'attribute_id' => isset($raw['attribute_id']) ? (int) $raw['attribute_id'] : null,
            'attribute_code' => $this->clean((string) ($raw['attribute_code'] ?? '')),
            'frontend_input' => $this->clean((string) ($raw['frontend_input'] ?? '')),
            'default_frontend_label' => $this->clean((string) ($raw['default_frontend_label'] ?? '')),
            'is_required' => (bool) ($raw['is_required'] ?? false),
            'is_user_defined' => (bool) ($raw['is_user_defined'] ?? false),
            'options' => $options,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pruneCategoryTree(
        array $node,
        int $depth,
        int $maxDepth,
        bool $includeInactive,
        int &$nodeCount,
        int $maxNodes,
        bool &$truncated,
    ): ?array {
        $isActive = (bool) ($node['is_active'] ?? true);
        if (! $includeInactive && ! $isActive && $depth > 0) {
            return null;
        }

        if ($nodeCount >= $maxNodes) {
            $truncated = true;

            return null;
        }

        $nodeCount++;

        $children = [];
        if ($depth < $maxDepth) {
            foreach ((array) ($node['children_data'] ?? []) as $child) {
                if (! is_array($child)) {
                    continue;
                }
                $pruned = $this->pruneCategoryTree($child, $depth + 1, $maxDepth, $includeInactive, $nodeCount, $maxNodes, $truncated);
                if ($pruned !== null) {
                    $children[] = $pruned;
                }
            }
        } elseif (! empty($node['children_data'])) {
            $truncated = true;
        }

        return [
            'id' => (int) ($node['id'] ?? 0),
            'parent_id' => (int) ($node['parent_id'] ?? 0),
            'name' => $this->clean((string) ($node['name'] ?? '')),
            'level' => (int) ($node['level'] ?? $depth),
            'is_active' => $isActive,
            'product_count' => isset($node['product_count']) ? (int) $node['product_count'] : null,
            'children' => $children,
        ];
    }

    private function clean(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    }
}
