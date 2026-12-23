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
use Illuminate\Validation\ValidationException;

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
        $ttl = (int) config('mcp.catalog_limits.entity_cache_ttl_seconds', 180);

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
     * Bounded batch product details lookup (up to 20 unique SKUs) in a single Magento query
     * for uncached SKUs, warming per-SKU scoped cache entries and returning individual items/errors.
     *
     * @param  list<string>  $skus
     * @return array<string, mixed>
     */
    public function getProductsDetailsBatch(Client $client, array $skus, ?string $storeCode = null): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $effectiveStore = $this->contextService->resolveEffectiveStoreCode($client, $storeCode);
        $ttl = (int) config('mcp.catalog_limits.entity_cache_ttl_seconds', 180);

        $globalMax = max(1, min(20, (int) config('mcp.catalog_limits.max_bulk_product_skus', 20)));
        $policyMax = (int) ($ctx['policy']['max_bulk_product_skus'] ?? $globalMax);
        $maxBulk = max(1, min($policyMax, $globalMax));

        $cleanSkus = array_values(array_unique(array_filter(array_map(
            static fn ($s): string => trim((string) $s),
            $skus,
        ), static fn (string $s): bool => $s !== '')));

        if ($cleanSkus === [] || count($cleanSkus) > $maxBulk) {
            throw ValidationException::withMessages([
                'skus' => ["Provide between 1 and {$maxBulk} unique SKUs per bulk request."],
            ]);
        }

        $rawBySku = [];
        $uncachedSkus = [];

        foreach ($cleanSkus as $sku) {
            $cacheKey = $this->buildScopedCacheKey($client, $effectiveStore, 'product_detail', ['sku' => rawurlencode($sku)]);
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                McpRequestTelemetry::current()->recordCacheHit(1);
                $rawBySku[$sku] = $cached;
            } else {
                $uncachedSkus[] = $sku;
            }
        }

        if ($uncachedSkus !== []) {
            McpRequestTelemetry::current()->recordCacheMiss(count($uncachedSkus));

            $queryParams = [
                'searchCriteria[currentPage]' => 1,
                'searchCriteria[pageSize]' => count($uncachedSkus),
            ];
            foreach ($uncachedSkus as $idx => $sku) {
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][field]"] = 'sku';
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][value]"] = $sku;
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][condition_type]"] = 'eq';
            }

            $batchRaw = $this->httpClient($client)->getJson(
                "/rest/{$effectiveStore}/V1/products",
                $queryParams,
                $client,
                $allowShared,
                'get_product_details_batch',
            );

            $returnedByLowerSku = [];
            foreach ((array) ($batchRaw['items'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $itemSku = trim((string) ($item['sku'] ?? ''));
                if ($itemSku !== '') {
                    $returnedByLowerSku[strtolower($itemSku)] = $item;
                }
            }

            foreach ($uncachedSkus as $requestedSku) {
                $matchedItem = $returnedByLowerSku[strtolower($requestedSku)] ?? null;
                if (is_array($matchedItem)) {
                    $rawBySku[$requestedSku] = $matchedItem;
                    $cacheKey = $this->buildScopedCacheKey($client, $effectiveStore, 'product_detail', ['sku' => rawurlencode($requestedSku)]);
                    Cache::put($cacheKey, $matchedItem, max(1, $ttl));
                }
            }
        }

        $items = [];
        $errors = [];

        foreach ($cleanSkus as $sku) {
            if (! isset($rawBySku[$sku])) {
                $errors[] = [
                    'sku' => $this->clean($sku),
                    'error_code' => 'not_found',
                    'message' => "Product SKU [{$sku}] was not found on store view [{$effectiveStore}].",
                ];
                continue;
            }

            $normalized = $this->normalizeProduct($rawBySku[$sku]);
            $compliance = $this->ruleValidator->evaluateProductCompliance(
                $normalized,
                $ctx['rules'],
                $effectiveStore,
            );

            $items[] = [
                'sku' => $normalized['sku'] !== '' ? $normalized['sku'] : $this->clean($sku),
                'product' => $normalized,
                'rule_compliance' => $compliance,
            ];
        }

        return [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'requested_count' => count($cleanSkus),
            'found_count' => count($items),
            'error_count' => count($errors),
            'items' => $items,
            'errors' => $errors,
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
        ?bool $includeOptionLabels = null,
    ): array {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $maxChildren = (int) ($ctx['policy']['max_configurable_children'] ?? config('mcp.catalog_limits.max_configurable_children', 100));
        $effectiveLimit = max(1, min($limit, $maxChildren));
        $effectiveOffset = max(0, $offset);
        $effectiveStore = $this->contextService->resolveEffectiveStoreCode($client, $storeCode);
        $encodedSku = rawurlencode(trim($sku));
        $ttl = (int) config('mcp.catalog_limits.entity_cache_ttl_seconds', 180);
        $metaTtl = (int) config('mcp.catalog_limits.metadata_cache_ttl_seconds', 900);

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

        $rawOptions = array_values(array_filter((array) ($bundle['options'] ?? []), 'is_array'));
        $resolveLabels = $includeOptionLabels ?? (bool) ($ctx['rules']['catalog_inconsistency_rules']['resolve_configurable_option_labels'] ?? false);

        $attrCodeById = [];
        $optionLabelsByAttrId = [];
        if ($resolveLabels && $rawOptions !== []) {
            $attrIds = array_values(array_unique(array_filter(array_map(
                static fn (array $opt): int => (int) ($opt['attribute_id'] ?? 0),
                $rawOptions,
            ), static fn (int $id): bool => $id > 0)));

            if ($attrIds !== []) {
                sort($attrIds);
                $attrsRaw = $this->rememberScoped(
                    $client,
                    $effectiveStore,
                    'configurable_attr_defs',
                    ['attribute_ids' => $attrIds],
                    $metaTtl,
                    function () use ($client, $effectiveStore, $attrIds, $allowShared): array {
                        $query = [
                            'searchCriteria[currentPage]' => 1,
                            'searchCriteria[pageSize]' => count($attrIds),
                        ];
                        foreach ($attrIds as $idx => $id) {
                            $query["searchCriteria[filter_groups][0][filters][{$idx}][field]"] = 'attribute_id';
                            $query["searchCriteria[filter_groups][0][filters][{$idx}][value]"] = $id;
                            $query["searchCriteria[filter_groups][0][filters][{$idx}][condition_type]"] = 'eq';
                        }

                        return $this->httpClient($client)->getJson(
                            "/rest/{$effectiveStore}/V1/products/attributes",
                            $query,
                            $client,
                            $allowShared,
                            'configurable_attribute_defs',
                        );
                    }
                );

                foreach ((array) ($attrsRaw['items'] ?? []) as $attrDef) {
                    if (! is_array($attrDef)) {
                        continue;
                    }
                    $attrId = (string) ($attrDef['attribute_id'] ?? '');
                    $attrCode = $this->clean((string) ($attrDef['attribute_code'] ?? ''));
                    if ($attrId === '' || $attrCode === '') {
                        continue;
                    }
                    $attrCodeById[$attrId] = $attrCode;
                    foreach ((array) ($attrDef['options'] ?? []) as $optDef) {
                        if (is_array($optDef) && isset($optDef['value']) && $optDef['value'] !== '') {
                            $optionLabelsByAttrId[$attrId][(string) $optDef['value']] = $this->clean((string) ($optDef['label'] ?? ''));
                        }
                    }
                }
            }
        }

        $allChildren = array_values(array_filter((array) ($bundle['children'] ?? []), 'is_array'));
        $totalCount = count($allChildren);
        $sliced = array_slice($allChildren, $effectiveOffset, $effectiveLimit);

        $children = array_map(function (array $child) use ($attrCodeById, $optionLabelsByAttrId): array {
            $normalized = $this->normalizeProduct($child, summaryOnly: true);
            if ($attrCodeById !== []) {
                $resolvedLabels = [];
                $customAttrs = (array) ($normalized['custom_attributes'] ?? []);
                foreach ($attrCodeById as $attrId => $attrCode) {
                    if (array_key_exists($attrCode, $customAttrs)) {
                        $val = (string) $customAttrs[$attrCode];
                        if (isset($optionLabelsByAttrId[$attrId][$val])) {
                            $resolvedLabels[$attrCode] = $optionLabelsByAttrId[$attrId][$val];
                        }
                    }
                }
                if ($resolvedLabels !== []) {
                    $normalized['variation_option_labels'] = $resolvedLabels;
                }
            }

            return $normalized;
        }, $sliced);

        $options = array_values(array_map(function (array $opt) use ($attrCodeById, $optionLabelsByAttrId): array {
            $attrId = isset($opt['attribute_id']) ? (string) $opt['attribute_id'] : '';
            $mapped = [
                'id' => isset($opt['id']) ? (int) $opt['id'] : null,
                'attribute_id' => $opt['attribute_id'] ?? null,
                'label' => $this->clean((string) ($opt['label'] ?? '')),
                'position' => isset($opt['position']) ? (int) $opt['position'] : null,
                'values' => array_values(array_map(
                    static function (array $v) use ($attrId, $optionLabelsByAttrId): array {
                        $valIndex = $v['value_index'] ?? null;
                        $entry = ['value_index' => $valIndex];
                        if ($attrId !== '' && $valIndex !== null && isset($optionLabelsByAttrId[$attrId][(string) $valIndex])) {
                            $entry['label'] = $optionLabelsByAttrId[$attrId][(string) $valIndex];
                        }

                        return $entry;
                    },
                    array_filter((array) ($opt['values'] ?? []), 'is_array'),
                )),
            ];
            if ($attrId !== '' && isset($attrCodeById[$attrId])) {
                $mapped['attribute_code'] = $attrCodeById[$attrId];
            }

            return $mapped;
        }, $rawOptions));

        $childRuleSubset = array_intersect_key(
            $ctx['rules'],
            array_flip(['product_structure', 'catalog_inconsistency_rules', 'terminology_rules']),
        );

        $compliance = $this->ruleValidator->evaluateProductCompliance(
            [
                'sku' => $this->clean(trim($sku)),
                'name' => $this->clean(trim($sku)),
                'type_id' => 'configurable',
                'configurable_product_options' => $options,
            ],
            $childRuleSubset,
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
        $configuredMaxDepth = max(5, (int) config('mcp.catalog_limits.max_category_depth', 8));
        $rawViewMode = (string) ($filters['view_mode'] ?? 'tree');
        $viewMode = in_array($rawViewMode, ['tree', 'flat'], true)
            ? $rawViewMode
            : 'tree';
        $defaultDepth = $viewMode === 'flat' ? $configuredMaxDepth : 3;
        $maxDepth = max(1, min((int) ($filters['max_depth'] ?? $defaultDepth), $configuredMaxDepth));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $maxNodesCap = max(1, (int) config('mcp.catalog_limits.max_category_nodes', 200));
        $pageSize = max(1, min((int) ($filters['page_size'] ?? $maxNodesCap), $maxNodesCap));
        $rootId = isset($filters['root_category_id']) && $filters['root_category_id'] !== ''
            ? (int) $filters['root_category_id']
            : null;
        $includeInactive = (bool) ($filters['include_inactive'] ?? false);
        $includeDuplicates = (bool) ($filters['include_duplicate_candidates'] ?? false);
        $ttl = (int) config('mcp.catalog_limits.metadata_cache_ttl_seconds', 900);

        // Fetch and cache the complete store category hierarchy once, then slice subtrees/pages in memory.
        $storeTreeRaw = $this->rememberScoped(
            $client,
            $effectiveStore,
            'categories',
            ['depth' => $configuredMaxDepth],
            $ttl,
            fn (): array => $this->httpClient($client)->getJson(
                "/rest/{$effectiveStore}/V1/categories",
                ['depth' => $configuredMaxDepth],
                $client,
                $allowShared,
                'categories_tree',
            ),
        );

        $targetRoot = $storeTreeRaw;
        $parentPrefix = [];
        if ($rootId !== null) {
            $foundPath = $this->findCategoryNodeAndBreadcrumb($storeTreeRaw, $rootId);
            if ($foundPath !== null) {
                $targetRoot = $foundPath['node'];
                $parentPrefix = $foundPath['prefix'];
            } else {
                $subtreeQuery = ['depth' => $maxDepth, 'rootCategoryId' => $rootId];
                $targetRoot = $this->rememberScoped(
                    $client,
                    $effectiveStore,
                    'categories',
                    $subtreeQuery,
                    $ttl,
                    fn (): array => $this->httpClient($client)->getJson(
                        "/rest/{$effectiveStore}/V1/categories",
                        $subtreeQuery,
                        $client,
                        $allowShared,
                        'categories_tree_subtree',
                    ),
                );
            }
        }

        $flatNodes = [];
        $truncatedByDepth = false;
        $unexpandedBranchIds = [];
        $this->collectFlattenedCategories(
            node: $targetRoot,
            depth: 0,
            maxDepth: $maxDepth,
            includeInactive: $includeInactive,
            parentBreadcrumb: $parentPrefix,
            flatNodes: $flatNodes,
            truncatedByDepth: $truncatedByDepth,
            unexpandedBranchIds: $unexpandedBranchIds,
        );

        $totalMatchingNodes = count($flatNodes);
        $totalPages = max(1, (int) ceil($totalMatchingNodes / $pageSize));
        $offset = ($page - 1) * $pageSize;
        $pagedNodes = array_slice($flatNodes, $offset, $pageSize);
        $hasMore = ($offset + count($pagedNodes)) < $totalMatchingNodes;

        $treeNodeCount = 0;
        $treeTruncated = false;
        $prunedTree = ($viewMode === 'tree' && $page === 1)
            ? $this->pruneCategoryTree($targetRoot, 0, $maxDepth, $includeInactive, $treeNodeCount, $pageSize, $treeTruncated, $parentPrefix)
            : null;

        $returnedCount = $viewMode === 'flat' || $page > 1 ? count($pagedNodes) : $treeNodeCount;
        $omittedByPageSize = max(0, $totalMatchingNodes - ($offset + count($pagedNodes)));
        $truncatedByPageSize = $omittedByPageSize > 0;
        $overallTruncated = $truncatedByDepth || $truncatedByPageSize || $treeTruncated;

        $result = [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'view_mode' => $viewMode,
            'max_depth' => $maxDepth,
            'node_count' => $returnedCount,
            'truncated' => $overallTruncated,
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total_nodes' => $totalMatchingNodes,
                'total_pages' => $totalPages,
                'returned_nodes' => $returnedCount,
                'has_more' => $hasMore,
                'next_page' => $hasMore ? $page + 1 : null,
            ],
            'truncation' => [
                'truncated' => $overallTruncated,
                'truncated_by_depth' => $truncatedByDepth,
                'truncated_by_page_size' => $truncatedByPageSize,
                'omitted_nodes' => $omittedByPageSize,
                'unexpanded_branch_ids' => array_values(array_unique($unexpandedBranchIds)),
            ],
            'tree' => $prunedTree,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];

        if ($viewMode === 'flat' || $page > 1) {
            $result['nodes'] = $pagedNodes;
        }

        if ($includeDuplicates) {
            $fullFlat = [];
            $dummyTruncated = false;
            $dummyUnexpanded = [];
            $this->collectFlattenedCategories(
                node: $storeTreeRaw,
                depth: 0,
                maxDepth: $configuredMaxDepth,
                includeInactive: $includeInactive,
                parentBreadcrumb: [],
                flatNodes: $fullFlat,
                truncatedByDepth: $dummyTruncated,
                unexpandedBranchIds: $dummyUnexpanded,
            );
            $result['advisory_duplicate_candidates'] = $this->detectAdvisoryCategoryDuplicates($fullFlat);
        }

        return $result;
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
        $key = $this->buildScopedCacheKey($client, $storeCode, $operation, $params);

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
     * @param  array<string, mixed>  $params
     */
    private function buildScopedCacheKey(
        Client $client,
        string $storeCode,
        string $operation,
        array $params,
    ): string {
        $integrationId = $this->integration?->id ?? 0;
        $ver = (int) Cache::get("mcp_cat_ver:c{$client->id}", 1);
        $hash = substr(hash('sha256', json_encode($params) ?: ''), 0, 20);

        return "mcp_cat:v1:c{$client->id}:e{$ver}:i{$integrationId}:s{$storeCode}:{$operation}:{$hash}";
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
     * @param  list<string>  $prefixNames
     * @return array{node: array<string, mixed>, prefix: list<string>}|null
     */
    private function findCategoryNodeAndBreadcrumb(array $node, int $targetId, array $prefixNames = []): ?array
    {
        $nodeId = (int) ($node['id'] ?? 0);
        if ($nodeId === $targetId) {
            return [
                'node' => $node,
                'prefix' => $prefixNames,
            ];
        }

        $nodeName = $this->clean((string) ($node['name'] ?? ''));
        $nextPrefix = $nodeName !== '' ? [...$prefixNames, $nodeName] : $prefixNames;

        foreach ((array) ($node['children_data'] ?? []) as $child) {
            if (! is_array($child)) {
                continue;
            }
            $found = $this->findCategoryNodeAndBreadcrumb($child, $targetId, $nextPrefix);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $parentBreadcrumb
     * @param  array<int, array<string, mixed>>  $flatNodes
     * @param  list<int>  $unexpandedBranchIds
     */
    private function collectFlattenedCategories(
        array $node,
        int $depth,
        int $maxDepth,
        bool $includeInactive,
        array $parentBreadcrumb,
        array &$flatNodes,
        bool &$truncatedByDepth,
        array &$unexpandedBranchIds,
    ): void {
        $isActive = (bool) ($node['is_active'] ?? true);
        if (! $includeInactive && ! $isActive && $depth > 0) {
            return;
        }

        $nodeId = (int) ($node['id'] ?? 0);
        $name = $this->clean((string) ($node['name'] ?? ''));
        $breadcrumbParts = $name !== '' ? [...$parentBreadcrumb, $name] : $parentBreadcrumb;
        $childNodes = array_values(array_filter((array) ($node['children_data'] ?? []), 'is_array'));

        $flatNodes[] = [
            'id' => $nodeId,
            'parent_id' => (int) ($node['parent_id'] ?? 0),
            'name' => $name,
            'breadcrumb' => implode(' > ', $breadcrumbParts),
            'level' => (int) ($node['level'] ?? $depth),
            'is_active' => $isActive,
            'product_count' => isset($node['product_count']) ? (int) $node['product_count'] : null,
            'children_count' => count($childNodes),
        ];

        if ($depth >= $maxDepth) {
            if ($childNodes !== []) {
                $truncatedByDepth = true;
                $unexpandedBranchIds[] = $nodeId;
            }

            return;
        }

        foreach ($childNodes as $child) {
            $this->collectFlattenedCategories(
                node: $child,
                depth: $depth + 1,
                maxDepth: $maxDepth,
                includeInactive: $includeInactive,
                parentBreadcrumb: $breadcrumbParts,
                flatNodes: $flatNodes,
                truncatedByDepth: $truncatedByDepth,
                unexpandedBranchIds: $unexpandedBranchIds,
            );
        }
    }

    /**
     * Advisory sibling duplicate & import-split detection scoped strictly by parent_id.
     * Identical category names under different parents (e.g. Ford > Kits vs GM > Kits) are never flagged.
     *
     * @param  array<int, array<string, mixed>>  $flatNodes
     * @return array<string, mixed>
     */
    private function detectAdvisoryCategoryDuplicates(array $flatNodes): array
    {
        $byParent = [];
        foreach ($flatNodes as $node) {
            $parentId = (int) ($node['parent_id'] ?? 0);
            if ($parentId <= 0 || ((int) ($node['id'] ?? 0)) <= 0) {
                continue;
            }
            $byParent[$parentId][] = $node;
        }

        $candidates = [];

        foreach ($byParent as $parentId => $siblings) {
            $byNormName = [];
            $bySlugKey = [];

            foreach ($siblings as $sib) {
                $rawName = (string) ($sib['name'] ?? '');
                $norm = mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($rawName)));
                $byNormName[$norm][] = $sib;

                $punctStripped = mb_strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $rawName));
                if ($punctStripped !== '') {
                    $bySlugKey[$punctStripped][] = $sib;
                }

                // Flag likely CSV/import-split artifacts (unbalanced parens or trailing separator).
                $unbalancedParens = substr_count($rawName, '(') !== substr_count($rawName, ')');
                $danglingSeparator = preg_match('/(?:[\/,&\-]\s*$|^[\s\/,&\-]+)/', trim($rawName)) === 1;
                if ($unbalancedParens || $danglingSeparator) {
                    $candidates[] = [
                        'candidate_type' => 'suspected_import_split_sibling',
                        'severity' => 'advisory',
                        'parent_id' => $parentId,
                        'reason' => 'Category name contains unmatched punctuation or trailing delimiter consistent with an import split.',
                        'categories' => [
                            [
                                'id' => $sib['id'],
                                'name' => $sib['name'],
                                'breadcrumb' => $sib['breadcrumb'],
                                'product_count' => $sib['product_count'],
                            ],
                        ],
                    ];
                }
            }

            foreach ($byNormName as $group) {
                if (count($group) < 2) {
                    continue;
                }
                $candidates[] = [
                    'candidate_type' => 'exact_sibling_duplicate',
                    'severity' => 'advisory',
                    'parent_id' => $parentId,
                    'reason' => 'Multiple sibling categories share the same normalized name under the same parent_id.',
                    'categories' => array_map(static fn (array $n): array => [
                        'id' => $n['id'],
                        'name' => $n['name'],
                        'breadcrumb' => $n['breadcrumb'],
                        'product_count' => $n['product_count'],
                    ], $group),
                ];
            }

            foreach ($bySlugKey as $group) {
                if (count($group) < 2) {
                    continue;
                }
                $distinctNorms = array_unique(array_map(
                    static fn (array $n): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $n['name']))),
                    $group,
                ));
                if (count($distinctNorms) > 1) {
                    $candidates[] = [
                        'candidate_type' => 'near_duplicate_sibling',
                        'severity' => 'advisory',
                        'parent_id' => $parentId,
                        'reason' => 'Multiple sibling categories under the same parent_id differ only by punctuation or spacing.',
                        'categories' => array_map(static fn (array $n): array => [
                            'id' => $n['id'],
                            'name' => $n['name'],
                            'breadcrumb' => $n['breadcrumb'],
                            'product_count' => $n['product_count'],
                        ], $group),
                    ];
                }
            }
        }

        return [
            'severity' => 'advisory',
            'requires_human_review' => true,
            'auto_modification_supported' => false,
            'parent_scoped_only' => true,
            'candidate_count' => count($candidates),
            'candidates' => $candidates,
        ];
    }

    /**
     * @param  list<string>  $prefixNames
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
        array $prefixNames = [],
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

        $name = $this->clean((string) ($node['name'] ?? ''));
        $breadcrumbParts = $name !== '' ? [...$prefixNames, $name] : $prefixNames;

        $children = [];
        if ($depth < $maxDepth) {
            foreach ((array) ($node['children_data'] ?? []) as $child) {
                if (! is_array($child)) {
                    continue;
                }
                $pruned = $this->pruneCategoryTree($child, $depth + 1, $maxDepth, $includeInactive, $nodeCount, $maxNodes, $truncated, $breadcrumbParts);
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
            'name' => $name,
            'breadcrumb' => implode(' > ', $breadcrumbParts),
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
