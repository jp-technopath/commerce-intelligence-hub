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

#[Name('get_attributes_and_sets')]
#[Title('Get Product Attributes & Sets')]
#[Description('Inspect Adobe Commerce attribute sets, product attribute metadata/options, and customer canonical attribute mappings.')]
#[IsReadOnly]
#[IsIdempotent]
class GetAttributesAndSetsTool extends AbstractCommerceReadTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'attribute_code' => $schema->string()->description('Optional specific attribute code to inspect.'),
            'attribute_set_id' => $schema->integer()->description('Optional attribute set ID whose attributes should be listed.')->min(1),
            'page' => $schema->integer()->description('1-based page number when listing attributes.')->min(1),
            'page_size' => $schema->integer()->description('Attributes per page (max 25).')->min(1)->max(25),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $validated = $request->validate([
            'attribute_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'attribute_set_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);

        return $this->runReadTool(function (Client $client) use ($resolver, $validated): array {
            return $resolver->resolveForClient($client)->getAttributesAndSets($client, $validated);
        });
    }
}
