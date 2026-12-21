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
#[Description('Browse bounded Magento catalog category hierarchy with optional store-view context and depth cap.')]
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
            'store_code' => $schema->string()->description('Optional authorized store view code.'),
            'root_category_id' => $schema->integer()->description('Optional root category ID subtree filter.')->min(1),
            'max_depth' => $schema->integer()->description('Maximum tree depth to return (1-5, default 3).')->min(1)->max(5),
            'include_inactive' => $schema->boolean()->description('Whether to include inactive categories (default false).'),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $validated = $request->validate([
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'root_category_id' => ['nullable', 'integer', 'min:1'],
            'max_depth' => ['nullable', 'integer', 'min:1', 'max:5'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        return $this->runReadTool(function (Client $client) use ($resolver, $validated): array {
            return $resolver->resolveForClient($client)->getCategories($client, $validated);
        });
    }
}
