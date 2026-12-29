<?php

namespace App\Mcp\Tools\Commerce;

use App\Models\Client;
use App\Services\Mcp\Commerce\CommerceCatalogReaderResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_product_inventory')]
#[Title('Get Product Inventory & Stock')]
#[Description('Check stock availability, effective manage_stock inheritance (use_config_manage_stock), configurable parent status, and quantities across Magento MSI source items or legacy stock items for up to 10 SKUs. Always check availability_status and effective_purchasability_known before concluding stock status.')]
#[IsReadOnly]
#[IsIdempotent]
class GetProductInventoryTool extends AbstractCommerceReadTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sku' => $schema->string()->description('Single product SKU to inspect.'),
            'skus' => $schema->array()
                ->description('Batch of up to 10 SKUs to inspect.')
                ->items($schema->string()),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sku' => ['nullable', 'string', 'max:128'],
            'skus' => ['nullable', 'array', 'max:10'],
            'skus.*' => ['string', 'max:128'],
        ]);

        $skuList = [];
        if (! empty($validated['sku'])) {
            $skuList[] = trim((string) $validated['sku']);
        }
        foreach ((array) ($validated['skus'] ?? []) as $s) {
            if (is_string($s) && trim($s) !== '') {
                $skuList[] = trim($s);
            }
        }
        $skuList = array_values(array_unique($skuList));

        if ($skuList === []) {
            throw ValidationException::withMessages([
                'sku' => ['Provide at least one SKU via sku or skus.'],
            ]);
        }

        if (count($skuList) > 10) {
            throw ValidationException::withMessages([
                'skus' => ['Maximum 10 SKUs allowed per inventory lookup.'],
            ]);
        }

        return $this->runReadTool(function (Client $client) use ($resolver, $skuList): array {
            return $resolver->resolveForClient($client)->getProductInventory($client, $skuList);
        });
    }
}
