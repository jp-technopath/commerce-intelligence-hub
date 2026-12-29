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

#[Name('get_configurable_product_children')]
#[Title('Get Configurable Product Variations')]
#[Description('Resolve configurable parent variation options, option labels, child SKUs, child SEO metadata, pricing spreads, fitment conflicts, and SKU inconsistencies with bounded pagination (use offset/limit to continue past 20 or 50 children).')]
#[IsReadOnly]
#[IsIdempotent]
class GetConfigurableProductChildrenTool extends AbstractCommerceReadTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sku' => $schema->string()->description('Parent configurable product SKU.')->required(),
            'store_code' => $schema->string()->description('Optional authorized storefront view code (do not pass "all" when policy restricts store views).'),
            'limit' => $schema->integer()->description('Maximum child variations to return (up to 100).')->min(1)->max(100),
            'offset' => $schema->integer()->description('0-based offset for paginated child slicing.')->min(0),
            'include_option_labels' => $schema->boolean()->description('Optional flag to resolve human-readable option labels onto variation options and children (enabled automatically when customer inconsistency rules request it).'),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:128'],
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'include_option_labels' => ['nullable', 'boolean'],
        ]);

        return $this->runReadTool(function (Client $client) use ($resolver, $validated): array {
            return $resolver->resolveForClient($client)->getConfigurableProductChildren(
                $client,
                (string) $validated['sku'],
                $validated['store_code'] ?? null,
                (int) ($validated['limit'] ?? 50),
                (int) ($validated['offset'] ?? 0),
                array_key_exists('include_option_labels', $validated) ? (bool) $validated['include_option_labels'] : null,
            );
        });
    }
}
