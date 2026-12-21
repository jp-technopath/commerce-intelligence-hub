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

#[Name('get_store_hierarchy')]
#[Title('Magento Store Hierarchy')]
#[Description('List authorized Adobe Commerce / Magento websites, store groups, and store views for this customer workspace.')]
#[IsReadOnly]
#[IsIdempotent]
class GetStoreHierarchyTool extends AbstractCommerceReadTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        return $this->runReadTool(function (Client $client) use ($resolver): array {
            return $resolver->resolveForClient($client)->getStoreHierarchy($client);
        });
    }
}
