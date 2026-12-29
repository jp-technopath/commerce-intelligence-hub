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
    public function getProductDetails(Client $client, string $sku, ?string $storeCode = null, ?bool $includeVariations = null): array
    {
        $ctx = $this->contextService->resolveForClient($client);
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $effectiveStore = $this->contextService->resolveEffectiveStoreCode($client, $storeCode);
        $cleanSku = trim($sku);
        $encodedSku = rawurlencode($cleanSku);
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
        $isConfigurable = ($normalized['type_id'] ?? '') === 'configurable';

        if (! $isConfigurable) {
            $compliance = $this->ruleValidator->evaluateProductCompliance(
                $normalized,
                $ctx['rules'],
                $effectiveStore,
            );

            return [
                'platform' => $this->platformKey(),
                'store_code' => $effectiveStore,
                'audit_complete' => true,
                'variation_analysis_complete' => true,
                'analyzed_children_count' => 0,
                'total_children_count' => 0,
                'variation_analysis_note' => null,
                'product' => $normalized,
                'rule_compliance' => $compliance,
                '_content_trust' => 'untrusted_external_catalog_data',
            ];
        }

        $shouldAnalyze = $includeVariations ?? true;
        if (! $shouldAnalyze) {
            $compliance = $this->ruleValidator->evaluateProductCompliance(
                $normalized,
                $ctx['rules'],
                $effectiveStore,
            );

            return [
                'platform' => $this->platformKey(),
                'store_code' => $effectiveStore,
                'audit_complete' => false,
                'variation_analysis_complete' => false,
                'analyzed_children_count' => 0,
                'total_children_count' => null,
                'variation_analysis_note' => "Configurable variation analysis was skipped (include_variations=false). Product audit is incomplete; pass include_variations=true or call get_configurable_product_children(sku=\"{$normalized['sku']}\") to inspect child pricing, fitment, and SEO metadata.",
                'product' => $normalized,
                'rule_compliance' => $compliance,
                '_content_trust' => 'untrusted_external_catalog_data',
            ];
        }

        $autoChildLimit = 20;
        $childData = $this->loadAndNormalizeConfigurableChildren(
            client: $client,
            ctx: $ctx,
            sku: $cleanSku,
            effectiveStore: $effectiveStore,
            limit: $autoChildLimit,
            offset: 0,
            includeOptionLabels: null,
            hydrateChildMetadata: true,
        );

        $totalChildren = $childData['total_children'];
        $analyzedChildren = $childData['children'];
        $analyzedCount = count($analyzedChildren);
        $variationComplete = $analyzedCount >= $totalChildren;
        $note = $variationComplete
            ? "Automatically analyzed all {$totalChildren} configurable variation child product(s), including pricing, dropdown option labels, descriptions, and SEO metadata."
            : "Analyzed first {$analyzedCount} of {$totalChildren} configurable variation children (bounded 20-child auto-audit cap). Product audit is incomplete; call get_configurable_product_children(sku=\"{$normalized['sku']}\", offset={$analyzedCount}, limit=50) to inspect remaining variations.";

        // Pass full normalized option metadata (with resolved labels) so structure + fitment rules run accurately.
        $productForCompliance = $normalized;
        $productForCompliance['configurable_product_options'] = $childData['options'];

        $compliance = $this->ruleValidator->evaluateProductCompliance(
            $productForCompliance,
            $ctx['rules'],
            $effectiveStore,
            $analyzedChildren,
        );

        // Also run per-child compliance summaries (hidden/visible SEO, spelling, metadata) without extra HTTP calls.
        $childSummaries = array_map(function (array $child) use ($ctx, $effectiveStore): array {
            $childComp = $this->ruleValidator->evaluateProductCompliance($child, $ctx['rules'], $effectiveStore);

            return [
                'id' => $child['id'] ?? null,
                'sku' => $child['sku'] ?? '',
                'name' => $child['name'] ?? '',
                'price' => $child['price'] ?? null,
                'status' => $child['status'] ?? null,
                'visibility' => $child['visibility'] ?? null,
                'variation_option_labels' => $child['variation_option_labels'] ?? [],
                'meta_title' => $child['custom_attributes']['meta_title'] ?? null,
                'meta_description' => $child['custom_attributes']['meta_description'] ?? null,
                'advisory_recommendations' => $childComp['advisory_recommendations'] ?? [],
                'catalog_inconsistencies' => $childComp['catalog_inconsistencies'] ?? [],
            ];
        }, $analyzedChildren);

        return [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'audit_complete' => $variationComplete,
            'variation_analysis_complete' => $variationComplete,
            'analyzed_children_count' => $analyzedCount,
            'total_children_count' => $totalChildren,
            'variation_analysis_note' => $note,
            'product' => $normalized,
            'variation_summary' => [
                'variation_options' => $childData['options'],
                'analyzed_children' => $childSummaries,
            ],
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

            $isConfig = ($normalized['type_id'] ?? '') === 'configurable';
            $itemEntry = [
                'sku' => $normalized['sku'] !== '' ? $normalized['sku'] : $this->clean($sku),
                'product' => $normalized,
                'rule_compliance' => $compliance,
                'audit_complete' => ! $isConfig,
                'variation_analysis_complete' => ! $isConfig,
                'analyzed_children_count' => 0,
                'total_children_count' => $isConfig ? null : 0,
                'variation_analysis_note' => $isConfig
                    ? "Bulk SKU lookup omits configurable child variation analysis to protect Magento API concurrency. Call get_product_details(sku=\"{$normalized['sku']}\") or get_configurable_product_children(sku=\"{$normalized['sku']}\") for complete variation pricing, fitment, and SEO metadata analysis."
                    : null,
            ];

            $items[] = $itemEntry;
        }

        $anyIncomplete = collect($items)->contains(static fn (array $i): bool => empty($i['variation_analysis_complete']));

        return [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'audit_complete' => ! $anyIncomplete && $errors === [],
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
        $maxChildren = (int) ($ctx['policy']['max_configurable_children'] ?? config('mcp.catalog_limits.max_configurable_children', 100));
        $effectiveLimit = max(1, min($limit, $maxChildren));
        $effectiveOffset = max(0, $offset);
        $effectiveStore = $this->contextService->resolveEffectiveStoreCode($client, $storeCode);

        $childData = $this->loadAndNormalizeConfigurableChildren(
            client: $client,
            ctx: $ctx,
            sku: trim($sku),
            effectiveStore: $effectiveStore,
            limit: $effectiveLimit,
            offset: $effectiveOffset,
            includeOptionLabels: $includeOptionLabels,
            hydrateChildMetadata: true,
        );

        $children = $childData['children'];
        $options = $childData['options'];
        $totalCount = $childData['total_children'];

        $childRuleSubset = array_intersect_key(
            $ctx['rules'],
            array_flip(['product_structure', 'catalog_inconsistency_rules', 'terminology_rules', 'spelling_and_quality_rules', 'seo_rules']),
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

        $truncated = ($effectiveOffset + count($children)) < $totalCount;
        $variationComplete = $effectiveOffset === 0 && ! $truncated;
        $nextOffset = $effectiveOffset + count($children);
        $note = $variationComplete
            ? "Analyzed all {$totalCount} variation children."
            : "Showing variations [{$effectiveOffset}.." . ($nextOffset - 1) . "] of {$totalCount} total children. Call get_configurable_product_children(sku=\"" . $this->clean(trim($sku)) . "\", offset={$nextOffset}, limit={$effectiveLimit}) to inspect remaining variations.";

        return [
            'platform' => $this->platformKey(),
            'store_code' => $effectiveStore,
            'parent_sku' => $this->clean(trim($sku)),
            'audit_complete' => $variationComplete,
            'variation_analysis_complete' => $variationComplete,
            'analyzed_children_count' => count($children),
            'total_children_count' => $totalCount,
            'variation_analysis_note' => $note,
            'variation_options' => $options,
            'pagination' => [
                'offset' => $effectiveOffset,
                'limit' => $effectiveLimit,
                'total_children' => $totalCount,
                'returned_children' => count($children),
                'truncated' => $truncated,
            ],
            'children' => $children,
            'rule_compliance' => $compliance,
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    /**
     * Shared bounded loader for configurable product children, option labels, and
     * single-call batched full-attribute metadata hydration (meta_title / meta_description).
     *
     * @param  array<string, mixed>  $ctx
     * @return array{
     *     total_children: int,
     *     children: list<array<string, mixed>>,
     *     options: list<array<string, mixed>>
     * }
     */
    private function loadAndNormalizeConfigurableChildren(
        Client $client,
        array $ctx,
        string $sku,
        string $effectiveStore,
        int $limit,
        int $offset,
        ?bool $includeOptionLabels,
        bool $hydrateChildMetadata,
    ): array {
        $allowShared = (bool) ($ctx['policy']['allow_shared_magento_token'] ?? false);
        $encodedSku = rawurlencode($sku);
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
                try {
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
                } catch (\Throwable $e) {
                    // Non-fatal fallback: option labels remain raw option indices if attribute definition endpoint is unavailable.
                }
            }
        }

        $allChildren = array_values(array_filter((array) ($bundle['children'] ?? []), 'is_array'));
        $totalCount = count($allChildren);
        $sliced = array_slice($allChildren, max(0, $offset), max(1, $limit));

        // Hydrate full custom attributes (including meta_title / meta_description omitted by /children)
        // in ONE bounded batch query for any sliced child SKUs not already in per-SKU scoped cache.
        $hydratedByLowerSku = [];
        if ($hydrateChildMetadata && $sliced !== []) {
            $slicedSkus = array_values(array_unique(array_filter(array_map(
                static fn (array $c): string => trim((string) ($c['sku'] ?? '')),
                $sliced,
            ), static fn (string $s): bool => $s !== '')));

            $hydratedByLowerSku = $this->hydrateFullChildRecordsInSingleBatch(
                client: $client,
                effectiveStore: $effectiveStore,
                childSkus: $slicedSkus,
                allowShared: $allowShared,
                ttl: $ttl,
            );
        }

        $children = array_map(function (array $child) use ($attrCodeById, $optionLabelsByAttrId, $hydratedByLowerSku): array {
            $lowerChildSku = strtolower(trim((string) ($child['sku'] ?? '')));
            if (isset($hydratedByLowerSku[$lowerChildSku]) && is_array($hydratedByLowerSku[$lowerChildSku])) {
                // Merge full custom_attributes (meta_title, meta_description, etc.) onto child record.
                $mergedRaw = $child;
                $fullAttrs = is_array($hydratedByLowerSku[$lowerChildSku]['custom_attributes'] ?? null)
                    ? $hydratedByLowerSku[$lowerChildSku]['custom_attributes']
                    : [];
                if ($fullAttrs !== []) {
                    $byCode = [];
                    foreach ((array) ($child['custom_attributes'] ?? []) as $ca) {
                        if (is_array($ca) && isset($ca['attribute_code'])) {
                            $byCode[(string) $ca['attribute_code']] = $ca;
                        }
                    }
                    foreach ($fullAttrs as $fa) {
                        if (is_array($fa) && isset($fa['attribute_code'])) {
                            $byCode[(string) $fa['attribute_code']] = $fa;
                        }
                    }
                    $mergedRaw['custom_attributes'] = array_values($byCode);
                }
                $child = $mergedRaw;
            }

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

        return [
            'total_children' => $totalCount,
            'children' => $children,
            'options' => $options,
        ];
    }

    /**
     * Bounded single-batch /V1/products?searchCriteria hydration for uncached child SKUs.
     *
     * @param  list<string>  $childSkus
     * @return array<string, array<string, mixed>>
     */
    private function hydrateFullChildRecordsInSingleBatch(
        Client $client,
        string $effectiveStore,
        array $childSkus,
        bool $allowShared,
        int $ttl,
    ): array {
        $byLower = [];
        $uncached = [];

        foreach (array_slice($childSkus, 0, 25) as $cSku) {
            $cacheKey = $this->buildScopedCacheKey($client, $effectiveStore, 'product_detail', ['sku' => rawurlencode($cSku)]);
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                McpRequestTelemetry::current()->recordCacheHit(1);
                $byLower[strtolower($cSku)] = $cached;
            } else {
                // Check negative sentinel so repeated tool calls in the same window do not re-fetch mocked/missing child batch rows.
                $missKey = $this->buildScopedCacheKey($client, $effectiveStore, 'product_detail_batch_miss', ['sku' => rawurlencode($cSku)]);
                if (Cache::has($missKey)) {
                    McpRequestTelemetry::current()->recordCacheHit(1);
                } else {
                    $uncached[] = $cSku;
                }
            }
        }

        if ($uncached !== []) {
            McpRequestTelemetry::current()->recordCacheMiss(count($uncached));
            $queryParams = [
                'searchCriteria[currentPage]' => 1,
                'searchCriteria[pageSize]' => count($uncached),
            ];
            foreach ($uncached as $idx => $uSku) {
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][field]"] = 'sku';
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][value]"] = $uSku;
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][condition_type]"] = 'eq';
            }

            try {
                $batchRaw = $this->httpClient($client)->getJson(
                    "/rest/{$effectiveStore}/V1/products",
                    $queryParams,
                    $client,
                    $allowShared,
                    'configurable_children_metadata_batch',
                );

                foreach ((array) ($batchRaw['items'] ?? []) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $iSku = trim((string) ($item['sku'] ?? ''));
                    if ($iSku !== '') {
                        $lower = strtolower($iSku);
                        $byLower[$lower] = $item;
                        $cacheKey = $this->buildScopedCacheKey($client, $effectiveStore, 'product_detail', ['sku' => rawurlencode($iSku)]);
                        Cache::put($cacheKey, $item, max(1, $ttl));
                    }
                }

                foreach ($uncached as $reqSku) {
                    if (! isset($byLower[strtolower($reqSku)])) {
                        $missKey = $this->buildScopedCacheKey($client, $effectiveStore, 'product_detail_batch_miss', ['sku' => rawurlencode($reqSku)]);
                        Cache::put($missKey, true, min(60, max(1, $ttl)));
                    }
                }
            } catch (\Throwable $e) {
                // Non-fatal fallback: /children data is still available for core price & option label checks.
            }
        }

        return $byLower;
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

        $defaultStore = $this->contextService->resolveEffectiveStoreCode($client, null);
        $productTypesByLowerSku = $this->resolveProductTypesForInventory($client, $defaultStore, $cleanSkus, $allowShared, $ttl);
        $storeDefaultManageStock = $this->resolveStoreDefaultManageStock($client, $ctx, $allowShared);

        $items = [];
        foreach ($cleanSkus as $sku) {
            $productType = $productTypesByLowerSku[strtolower($sku)] ?? null;
            $isConfigurableParent = $productType === 'configurable';

            if (! empty($msiBySku[$sku])) {
                $totalQty = array_sum(array_map(static fn (array $r): float => (float) $r['quantity'], $msiBySku[$sku]));
                $inStock = collect($msiBySku[$sku])->contains(static fn (array $r): bool => ((int) ($r['status'] ?? 0)) === 1 && $r['quantity'] > 0);
                $items[] = [
                    'sku' => $this->clean($sku),
                    'mode' => 'msi_source_items',
                    'product_type' => $productType,
                    'total_quantity' => $totalQty,
                    'is_in_stock' => $inStock,
                    'effective_purchasability_known' => ! $isConfigurableParent,
                    'availability_status' => $isConfigurableParent
                        ? 'configurable_parent_inspect_children'
                        : ($inStock ? 'salable_in_stock' : 'out_of_stock'),
                    'availability_note' => $isConfigurableParent
                        ? 'Configurable parent SKU does not hold physical sellable stock directly; inspect child variation SKUs.'
                        : null,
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

            $qty = isset($legacy['qty']) ? (float) $legacy['qty'] : 0.0;
            $minQty = isset($legacy['min_qty']) ? (float) $legacy['min_qty'] : 0.0;
            $isInStock = (bool) ($legacy['is_in_stock'] ?? false);
            $rawManageStock = isset($legacy['manage_stock']) ? (bool) $legacy['manage_stock'] : null;
            $useConfigManageStock = array_key_exists('use_config_manage_stock', $legacy)
                ? (bool) $legacy['use_config_manage_stock']
                : false;
            $useConfigBackorders = array_key_exists('use_config_backorders', $legacy)
                ? (bool) $legacy['use_config_backorders']
                : false;
            $rawBackorders = isset($legacy['backorders']) ? (int) $legacy['backorders'] : null;

            if ($useConfigManageStock) {
                $effectiveManageStock = $storeDefaultManageStock;
                $manageStockResolution = $storeDefaultManageStock !== null
                    ? 'resolved_from_store_config'
                    : 'inherited_store_config_unresolved_via_rest';
            } else {
                $effectiveManageStock = $rawManageStock;
                $manageStockResolution = 'explicit_product_override';
            }

            if ($isConfigurableParent) {
                $availabilityStatus = 'configurable_parent_inspect_children';
                $purchasabilityKnown = false;
                $availabilityNote = 'Configurable parent SKU aggregates variations and does not hold sellable stock directly; inspect child SKUs via get_configurable_product_children.';
            } elseif (! $isInStock) {
                $availabilityStatus = 'out_of_stock';
                $purchasabilityKnown = true;
                $availabilityNote = null;
            } elseif ($effectiveManageStock === null) {
                $availabilityStatus = 'in_stock_flag_true_manage_stock_inheritance_unresolved';
                $purchasabilityKnown = false;
                $availabilityNote = 'Magento reports is_in_stock=true, but use_config_manage_stock=true inherits store-level Catalog Inventory settings that cannot be verified from stockItems alone. Do not infer purchasability solely from qty or raw manage_stock=false.';
            } elseif ($effectiveManageStock === false) {
                $availabilityStatus = 'in_stock_manage_stock_disabled';
                $purchasabilityKnown = true;
                $availabilityNote = 'Effective manage_stock is false; item remains orderable regardless of qty.';
            } elseif ($qty > $minQty) {
                $availabilityStatus = 'salable_in_stock';
                $purchasabilityKnown = true;
                $availabilityNote = null;
            } elseif ($useConfigBackorders) {
                $availabilityStatus = 'in_stock_zero_qty_backorder_inheritance_unresolved';
                $purchasabilityKnown = false;
                $availabilityNote = 'Quantity is at or below min_qty with is_in_stock=true and use_config_backorders=true; effective backorder policy is inherited and cannot be confirmed from stockItems alone.';
            } elseif ($rawBackorders !== null && $rawBackorders > 0) {
                $availabilityStatus = 'in_stock_backorders_enabled';
                $purchasabilityKnown = true;
                $availabilityNote = 'Quantity is at or below min_qty with explicit product backorders enabled.';
            } else {
                $availabilityStatus = 'ambiguous_in_stock_flag_with_zero_qty';
                $purchasabilityKnown = false;
                $availabilityNote = 'Magento reports is_in_stock=true with manage_stock=true, qty<=min_qty, and backorders=0; effective storefront availability requires live index verification.';
            }

            $items[] = [
                'sku' => $this->clean($sku),
                'mode' => $msiSupported ? 'legacy_stock_fallback' : 'legacy_stock',
                'product_type' => $productType,
                'total_quantity' => $qty,
                'is_in_stock' => $isInStock,
                'min_qty' => isset($legacy['min_qty']) ? (float) $legacy['min_qty'] : null,
                'manage_stock' => $effectiveManageStock,
                'raw_manage_stock' => $rawManageStock,
                'use_config_manage_stock' => $useConfigManageStock,
                'manage_stock_resolution' => $manageStockResolution,
                'backorders' => $rawBackorders,
                'use_config_backorders' => $useConfigBackorders,
                'effective_purchasability_known' => $purchasabilityKnown,
                'availability_status' => $availabilityStatus,
                'availability_note' => $availabilityNote,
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
     * Resolve product type_id for inventory SKUs using cached product details first
     * and one bounded batch lookup for any uncached SKUs (failing softly if restricted).
     *
     * @param  list<string>  $skus
     * @return array<string, string>
     */
    private function resolveProductTypesForInventory(
        Client $client,
        string $defaultStore,
        array $skus,
        bool $allowShared,
        int $ttl,
    ): array {
        $types = [];
        $uncached = [];

        foreach ($skus as $sku) {
            $found = null;
            foreach ([$defaultStore, 'all'] as $sc) {
                $cached = Cache::get($this->buildScopedCacheKey($client, $sc, 'product_detail', ['sku' => rawurlencode($sku)]));
                if (is_array($cached) && isset($cached['type_id'])) {
                    $found = (string) $cached['type_id'];
                    break;
                }
            }
            if ($found !== null) {
                $types[strtolower($sku)] = $found;
            } else {
                $uncached[] = $sku;
            }
        }

        if ($uncached !== []) {
            $queryParams = [
                'searchCriteria[currentPage]' => 1,
                'searchCriteria[pageSize]' => count($uncached),
            ];
            foreach ($uncached as $idx => $uSku) {
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][field]"] = 'sku';
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][value]"] = $uSku;
                $queryParams["searchCriteria[filter_groups][0][filters][{$idx}][condition_type]"] = 'eq';
            }

            try {
                $res = $this->rememberScoped(
                    $client,
                    $defaultStore,
                    'inventory_product_types',
                    ['skus' => $uncached],
                    $ttl,
                    fn (): array => $this->httpClient($client)->getJson(
                        "/rest/{$defaultStore}/V1/products",
                        $queryParams,
                        $client,
                        $allowShared,
                        'inventory_product_types',
                    ),
                );
                foreach ((array) ($res['items'] ?? []) as $item) {
                    if (is_array($item) && isset($item['sku'], $item['type_id'])) {
                        $types[strtolower(trim((string) $item['sku']))] = (string) $item['type_id'];
                    }
                }
            } catch (\Throwable $e) {
                // Soft fallback if store product search mock isn't configured in a minimal stock-only test.
            }
        }

        return $types;
    }

    /**
     * Resolve inherited store-level default manage_stock setting from customer config
     * or Magento /V1/store/storeConfigs if exposed (standard Magento REST typically omits
     * cataloginventory keys, in which case null triggers explicit unresolved-inheritance disclosure).
     *
     * @param  array<string, mixed>  $ctx
     */
    private function resolveStoreDefaultManageStock(Client $client, array $ctx, bool $allowShared): ?bool
    {
        $configured = $ctx['rules']['inventory_rules']['store_default_manage_stock'] ?? null;
        if (is_bool($configured)) {
            return $configured;
        }

        $metaTtl = (int) config('mcp.catalog_limits.metadata_cache_ttl_seconds', 900);
        try {
            $configs = $this->rememberScoped(
                $client,
                'all',
                'store_configs_inventory',
                [],
                $metaTtl,
                fn (): array => $this->httpClient($client)->getJson(
                    '/rest/all/V1/store/storeConfigs',
                    [],
                    $client,
                    $allowShared,
                    'store_configs_inventory',
                ),
            );
            foreach ((array) $configs as $cfg) {
                if (! is_array($cfg)) {
                    continue;
                }
                if (array_key_exists('cataloginventory_item_options_manage_stock', $cfg)) {
                    return (bool) $cfg['cataloginventory_item_options_manage_stock'];
                }
                if (isset($cfg['cataloginventory']['item_options']['manage_stock'])) {
                    return (bool) $cfg['cataloginventory']['item_options']['manage_stock'];
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal: Magento /V1/store/storeConfigs may be absent or unmocked.
        }

        return null;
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
