<?php

namespace App\Mcp\Tools\Commerce;

use App\Models\Client;
use App\Services\Mcp\Commerce\CommerceCatalogReaderResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_products')]
#[Title('Search Catalog Products')]
#[Description('Search and filter Adobe Commerce catalog products with bounded pagination and optional store-view context.')]
#[IsReadOnly]
#[IsIdempotent]
class SearchProductsTool extends AbstractCommerceReadTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sku_prefix' => $schema->string()->description('Optional SKU prefix filter (e.g. CAM-).'),
            'name_contains' => $schema->string()->description('Optional substring match on product name.'),
            'type_id' => $schema->string()->description('Optional product type filter (simple, configurable, bundle, grouped, virtual).'),
            'status' => $schema->integer()->description('Optional Magento status filter (1=enabled, 2=disabled).'),
            'visibility' => $schema->integer()->description('Optional visibility filter (1-4).'),
            'attribute_set_id' => $schema->integer()->description('Optional attribute set ID.'),
            'category_id' => $schema->integer()->description('Optional category ID filter.'),
            'store_code' => $schema->string()->description('Optional authorized storefront view code (omit for customer default; do not pass "all" when policy restricts store views).'),
            'page' => $schema->integer()->description('1-based page number.')->min(1),
            'page_size' => $schema->integer()->description('Items per page (bounded to customer max_page_size, ceiling 25).')->min(1)->max(25),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sku_prefix' => ['nullable', 'string', 'max:100'],
            'name_contains' => ['nullable', 'string', 'max:120'],
            'type_id' => ['nullable', 'string', 'in:simple,configurable,bundle,grouped,virtual,downloadable'],
            'status' => ['nullable', 'integer', 'in:1,2'],
            'visibility' => ['nullable', 'integer', 'min:1', 'max:4'],
            'attribute_set_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);

        return $this->runReadTool(function (Client $client) use ($resolver, $validated): array {
            return $resolver->resolveForClient($client)->searchProducts($client, $validated);
        });
    }
}
