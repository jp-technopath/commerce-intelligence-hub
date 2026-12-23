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

#[Name('get_categories')]
#[Title('Get Category Hierarchy')]
#[Description('Browse Magento catalog category hierarchy with full-tree caching, pagination, breadcrumb paths, truncation metadata, and optional advisory sibling duplicate detection.')]
#[IsReadOnly]
#[IsIdempotent]
class GetCategoriesTool extends AbstractCommerceReadTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'store_code' => $schema->string()->description('Optional authorized storefront view code (do not pass "all" when policy restricts store views).'),
            'root_category_id' => $schema->integer()->description('Optional root category ID subtree filter.')->min(1),
            'max_depth' => $schema->integer()->description('Maximum depth relative to root (1-8; default 3 in tree mode, 8 in flat mode).')->min(1)->max(8),
            'include_inactive' => $schema->boolean()->description('Whether to include inactive categories (default false).'),
            'page' => $schema->integer()->description('1-based page number across flattened/paginated category nodes (default 1).')->min(1),
            'page_size' => $schema->integer()->description('Nodes per page (1-200, default 200).')->min(1)->max(200),
            'view_mode' => $schema->string()->description('Response view: "tree" (default hierarchical tree, plus nodes on page > 1) or "flat" (paginated nodes with breadcrumbs for full traversal).'),
            'include_duplicate_candidates' => $schema->boolean()->description('If true, return advisory sibling duplicate and suspected import-split candidates grouped strictly by parent_id.'),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $validated = $request->validate([
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'root_category_id' => ['nullable', 'integer', 'min:1'],
            'max_depth' => ['nullable', 'integer', 'min:1', 'max:8'],
            'include_inactive' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:200'],
            'view_mode' => ['nullable', 'string', 'in:tree,flat'],
            'include_duplicate_candidates' => ['nullable', 'boolean'],
        ]);

        return $this->runReadTool(function (Client $client) use ($resolver, $validated): array {
            return $resolver->resolveForClient($client)->getCategories($client, $validated);
        });
    }
}
