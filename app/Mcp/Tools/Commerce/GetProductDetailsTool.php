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

#[Name('get_product_details')]
#[Title('Get Product Details (Single or Bounded Bulk)')]
#[Description('Fetch detailed normalized product attributes, store-view localized content, and 5-category customer rule validation for a single SKU (sku) or up to 20 SKUs in one batched request (skus). For single configurable products, automatically inspects up to 20 child variations (pricing, option labels, descriptions, SEO metadata, and SKU conflicts) unless include_variations=false; always check variation_analysis_complete before reporting a complete audit. Never pass store_code="all" when customer policy restricts store views.')]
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
            'sku' => $schema->string()->description('Single product SKU to inspect (provide sku or skus).'),
            'skus' => $schema->array()
                ->description('Bounded batch of 1 to 20 unique SKUs to inspect in a single call with per-SKU results and errors (omits variation child hydration; inspect configurable parents individually).')
                ->items($schema->string()),
            'store_code' => $schema->string()->description('Optional authorized storefront view code (do not pass "all" when policy restricts store views; call get_store_hierarchy if unsure).'),
            'include_variations' => $schema->boolean()->description('Optional for single-SKU configurable lookups: defaults to true (bounded auto-audit of up to 20 children); set false for parent-only summary.'),
        ];
    }

    public function handle(Request $request, CommerceCatalogReaderResolver $resolver): Response|ResponseFactory
    {
        $maxBulk = max(1, min(20, (int) config('mcp.catalog_limits.max_bulk_product_skus', 20)));

        $validated = $request->validate([
            'sku' => ['nullable', 'string', 'max:128'],
            'skus' => ['nullable', 'array', 'min:1', "max:{$maxBulk}"],
            'skus.*' => ['required', 'string', 'max:128'],
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'include_variations' => ['nullable', 'boolean'],
        ]);

        $hasSkusArray = array_key_exists('skus', $validated) && is_array($validated['skus']) && $validated['skus'] !== [];
        $singleSku = is_string($validated['sku'] ?? null) ? trim($validated['sku']) : '';
        $includeVariations = array_key_exists('include_variations', $validated) && $validated['include_variations'] !== null
            ? (bool) $validated['include_variations']
            : null;

        if (! $hasSkusArray) {
            if ($singleSku === '') {
                throw ValidationException::withMessages([
                    'sku' => ['Provide either sku or skus (1 to 20 SKUs).'],
                ]);
            }

            return $this->runReadTool(function (Client $client) use ($resolver, $singleSku, $validated, $includeVariations): array {
                return $resolver->resolveForClient($client)->getProductDetails(
                    $client,
                    $singleSku,
                    $validated['store_code'] ?? null,
                    $includeVariations,
                );
            });
        }

        $skuList = [];
        if ($singleSku !== '') {
            $skuList[] = $singleSku;
        }
        foreach ((array) $validated['skus'] as $candidate) {
            $clean = is_string($candidate) ? trim($candidate) : '';
            if ($clean === '') {
                throw ValidationException::withMessages([
                    'skus' => ['Each SKU in skus[] must be a non-empty string.'],
                ]);
            }
            $skuList[] = $clean;
        }
        $uniqueSkus = array_values(array_unique($skuList));

        if ($uniqueSkus === [] || count($uniqueSkus) > $maxBulk) {
            throw ValidationException::withMessages([
                'skus' => ["Provide between 1 and {$maxBulk} unique SKUs per bulk request."],
            ]);
        }

        return $this->runReadTool(function (Client $client) use ($resolver, $uniqueSkus, $validated): array {
            return $resolver->resolveForClient($client)->getProductsDetailsBatch(
                $client,
                $uniqueSkus,
                $validated['store_code'] ?? null,
            );
        });
    }
}
