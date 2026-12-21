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

#[Name('get_product_details')]
#[Title('Get Product Details')]
#[Description('Fetch detailed normalized product attributes, store-view localized content, and deterministic customer rule-compliance results for a SKU.')]
#[IsReadOnly]
#[IsIdempotent]
class GetProductDetailsTool extends AbstractCommerceReadTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sku' => $schema->string()->description('Exact product SKU to inspect.')->required(),
            'store_code' => $schema->string()->description('Optional authorized store view code.'),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:128'],
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
        ]);

        return $this->runReadTool(function (Client $client) use ($resolver, $validated): array {
            return $resolver->resolveForClient($client)->getProductDetails(
                $client,
                (string) $validated['sku'],
                $validated['store_code'] ?? null,
            );
        });
    }
}
