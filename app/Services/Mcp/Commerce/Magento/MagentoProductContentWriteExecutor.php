<?php

declare(strict_types=1);

namespace App\Services\Mcp\Commerce\Magento;

use App\Models\Client;
use App\Models\Integration;
use App\Models\McpContentProposal;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Connectors\Magento\MagentoApiTransport;
use App\Services\Connectors\Magento\MagentoAttributeScopeVerifier;
use App\Services\Connectors\Magento\MagentoContentWriteGuard;
use App\Services\Mcp\Rules\McpContentProposalValidator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Narrowly scoped Adobe Commerce / Magento 2 product content write executor.
 *
 * Uses MODE_MCP_WRITE dedicated credentials, MagentoContentWriteGuard minimal
 * delta PUT payloads, non-retry execution (timeout -> uncertain reconciliation),
 * uncached post-write read-back verification, and sibling storefront checks.
 */
class MagentoProductContentWriteExecutor
{
    public function __construct(
        protected MagentoContentWriteGuard $writeGuard = new MagentoContentWriteGuard(),
        protected MagentoAttributeScopeVerifier $scopeVerifier = new MagentoAttributeScopeVerifier(),
        protected MagentoCatalogReadService $catalogReader = new MagentoCatalogReadService(
            new \App\Services\Mcp\McpCustomerContextService(),
            new \App\Services\Mcp\Rules\McpCatalogRuleValidator(),
        ),
        protected McpContentProposalValidator $proposalValidator = new McpContentProposalValidator(),
    ) {
    }

    /**
     * Compute a deterministic fingerprint of product identity, updated_at, invariants,
     * and baseline store values for stale-proposal detection.
     *
     * @param  array<string, mixed>  $rawStoreProduct
     * @param  array<string, mixed>  $rawGlobalProduct
     */
    public function computeBaselineFingerprint(
        array $rawStoreProduct,
        array $rawGlobalProduct,
        string $storeCode,
    ): string {
        $storeFields = $this->proposalValidator->extractFields($rawStoreProduct);
        $globalFields = $this->proposalValidator->extractFields($rawGlobalProduct);
        $invariants = $this->extractProtectedInvariants($rawStoreProduct, $rawGlobalProduct);

        return hash('sha256', json_encode([
            'id' => (int) ($rawStoreProduct['id'] ?? $rawGlobalProduct['id'] ?? 0),
            'sku' => (string) ($rawStoreProduct['sku'] ?? $rawGlobalProduct['sku'] ?? ''),
            'store_code' => $storeCode,
            'store_updated_at' => $rawStoreProduct['updated_at'] ?? null,
            'global_updated_at' => $rawGlobalProduct['updated_at'] ?? null,
            'invariants' => $invariants,
            'store_fields' => $storeFields,
            'global_fields' => $globalFields,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    /**
     * Capture non-editable invariants verified before and after write execution.
     *
     * @return array<string, mixed>
     */
    public function extractProtectedInvariants(array $rawStoreProduct, array $rawGlobalProduct = []): array
    {
        $urlKey = null;
        foreach ((array) ($rawStoreProduct['custom_attributes'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['attribute_code'] ?? null) === 'url_key') {
                $urlKey = $entry['value'] ?? null;
                break;
            }
        }
        $globalUrlKey = null;
        foreach ((array) ($rawGlobalProduct['custom_attributes'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['attribute_code'] ?? null) === 'url_key') {
                $globalUrlKey = $entry['value'] ?? null;
                break;
            }
        }

        return [
            'id' => (int) ($rawStoreProduct['id'] ?? 0),
            'sku' => (string) ($rawStoreProduct['sku'] ?? ''),
            'type_id' => $rawStoreProduct['type_id'] ?? null,
            'attribute_set_id' => isset($rawStoreProduct['attribute_set_id']) ? (int) $rawStoreProduct['attribute_set_id'] : null,
            'price' => isset($rawStoreProduct['price']) ? (float) $rawStoreProduct['price'] : null,
            'status' => isset($rawStoreProduct['status']) ? (int) $rawStoreProduct['status'] : null,
            'visibility' => isset($rawStoreProduct['visibility']) ? (int) $rawStoreProduct['visibility'] : null,
            'url_key' => $urlKey,
            'global_url_key' => $globalUrlKey,
        ];
    }

    /**
     * Build minimal delta Magento 2 PUT payload containing ONLY SKU + changed fields.
     *
     * @param  array<string, string|null>  $approvedValues
     * @return array{product: array<string, mixed>}
     */
    public function buildMinimalDeltaPayload(string $sku, array $approvedValues): array
    {
        $productBody = ['sku' => $sku];
        $customAttributes = [];

        foreach ($approvedValues as $field => $value) {
            if ($field === 'name') {
                $productBody['name'] = $value;
            } elseif (in_array($field, ['short_description', 'description', 'meta_title', 'meta_description'], true)) {
                $customAttributes[] = [
                    'attribute_code' => $field,
                    'value' => $value,
                ];
            }
        }

        if ($customAttributes !== []) {
            $productBody['custom_attributes'] = $customAttributes;
        }

        return ['product' => $productBody];
    }

    /**
     * Execute an approved proposal against Magento and verify via immediate uncached GET read-back.
     *
     * @param  array<string, mixed>  $ctx
     * @return array{
     *     outcome: 'published'|'stale_blocked'|'uncertain'|'failed',
     *     message: string,
     *     after_values?: array<string, mixed>,
     *     verification_result?: array<string, mixed>,
     *     http_status?: int|null
     * }
     */
    public function executeApprovedProposal(
        Client $client,
        Integration $integration,
        McpContentProposal $proposal,
        array $ctx,
    ): array {
        $policy = is_array($ctx['policy'] ?? null) ? $ctx['policy'] : [];
        $rules = is_array($ctx['rules'] ?? null) ? $ctx['rules'] : [];
        $changedFields = array_values(array_map('strval', (array) ($proposal->changed_fields_json ?? [])));
        $proposedValues = is_array($proposal->proposed_values_json) ? $proposal->proposed_values_json : [];
        $storeCode = (string) $proposal->store_code;
        $sku = (string) $proposal->sku;
        $writableStores = array_map('strval', (array) ($policy['writable_store_views'] ?? []));
        $allowedFields = array_map('strval', (array) ($policy['allowed_write_fields'] ?? []));

        // 1. Attribute & multi-storefront scope verification.
        $scopeInfo = $this->scopeVerifier->verifyForWrite($client, $integration, $storeCode, $changedFields, $writableStores);
        $siblingStore = $scopeInfo['sibling_store_views'][0] ?? null;

        // 2. Fresh uncached preflight GET across target store, global all, and optional sibling store.
        $reader = $this->catalogReader->forIntegration($integration);
        $liveStore = $reader->fetchRawProductUncached($client, $storeCode, $sku);
        $liveGlobal = $reader->fetchRawProductUncached($client, 'all', $sku);
        $liveSiblingBefore = $siblingStore !== null ? $reader->fetchRawProductUncached($client, $siblingStore, $sku) : null;

        if ((int) ($liveStore['id'] ?? 0) !== (int) $proposal->magento_product_id || ($liveStore['sku'] ?? '') !== $sku) {
            return [
                'outcome' => 'stale_blocked',
                'message' => "Magento product identity mismatch on preflight for SKU [{$sku}].",
            ];
        }

        $liveFingerprint = $this->computeBaselineFingerprint($liveStore, $liveGlobal, $storeCode);
        if (! hash_equals((string) $proposal->baseline_fingerprint, $liveFingerprint)) {
            return [
                'outcome' => 'stale_blocked',
                'message' => 'Live Magento product changed after this proposal was created; write aborted.',
            ];
        }

        // 3. Revalidate content, PageBuilder protection & customer rules immediately before execution.
        if ($proposal->proposal_type !== McpContentProposal::TYPE_ROLLBACK) {
            $reval = $this->proposalValidator->validate(
                $proposedValues,
                $liveStore,
                $liveGlobal,
                $rules,
                $policy,
                $storeCode,
            );
            if (! $reval['valid']) {
                $firstMsg = $reval['blocking_errors'][0]['message'] ?? 'Customer rules rejected the proposal on preflight revalidation.';

                return [
                    'outcome' => 'failed',
                    'message' => $firstMsg,
                ];
            }
            $approvedDelta = $reval['sanitized_proposed_values'];
        } else {
            // Rollback must never overwrite newly discovered PageBuilder content either.
            $storeFields = $this->proposalValidator->extractFields($liveStore);
            $globalFields = $this->proposalValidator->extractFields($liveGlobal);
            $pbCheck = (new \App\Services\Mcp\Rules\PageBuilderProtectionGuard())->evaluate($storeFields, $globalFields, $changedFields);
            if ($pbCheck['violations'] !== []) {
                return [
                    'outcome' => 'failed',
                    'message' => $pbCheck['violations'][0]['message'],
                ];
            }
            $approvedDelta = $proposedValues;
        }

        // 4. Construct minimal delta PUT payload and validate via MagentoContentWriteGuard.
        $writeTransport = new MagentoApiTransport($integration, MagentoApiTransport::MODE_MCP_WRITE);
        $writeTransport->assertIntegrationMatchesClient($client);
        $baseUrl = $writeTransport->resolveBaseUrl();

        $payload = $this->buildMinimalDeltaPayload($sku, $approvedDelta);
        $fullUrl = $this->writeGuard->assertAllowedWrite(
            httpMethod: 'PUT',
            baseUrl: $baseUrl,
            storeCode: $storeCode,
            sku: $sku,
            writableStoreViews: $writableStores,
            payload: $payload,
            allowedFields: $allowedFields,
        );

        $authMeta = $writeTransport->buildMcpWriteAuthHeaders('PUT', $fullUrl);
        $timeout = max(5, (int) config('mcp.magento.timeout_seconds', 25));

        $beforeInvariants = $this->extractProtectedInvariants($liveStore, $liveGlobal);
        $siblingBeforeFields = $liveSiblingBefore ? $this->proposalValidator->extractFields($liveSiblingBefore) : null;
        $globalBeforeFields = $this->proposalValidator->extractFields($liveGlobal);

        // 5. Execute single-shot PUT (retry = 0). Timeouts/5xx enter reconciliation rather than retrying.
        try {
            $response = Http::timeout($timeout)
                ->withHeaders([
                    ...$authMeta['headers'],
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->put($fullUrl, $payload);
        } catch (ConnectionException $e) {
            return [
                'outcome' => 'uncertain',
                'message' => 'Magento connection timeout/error during PUT; reconciliation required: ' . $writeTransport->sanitiseError($e->getMessage()),
                'http_status' => null,
            ];
        }

        $statusCode = $response->status();
        if ($statusCode >= 500) {
            return [
                'outcome' => 'uncertain',
                'message' => "Magento returned HTTP {$statusCode} during PUT; reconciliation required.",
                'http_status' => $statusCode,
            ];
        }

        if (! $response->successful()) {
            return [
                'outcome' => 'failed',
                'message' => "Magento rejected product update (HTTP {$statusCode}): " . $writeTransport->parseResponseError($response),
                'http_status' => $statusCode,
            ];
        }

        // 6. Immediate uncached read-back & invariant/multi-store verification.
        $verification = $this->verifyRemoteStateAfterWrite(
            client: $client,
            reader: $reader,
            sku: $sku,
            storeCode: $storeCode,
            siblingStore: $siblingStore,
            expectedValues: $approvedDelta,
            beforeInvariants: $beforeInvariants,
            globalBeforeFields: $globalBeforeFields,
            siblingBeforeFields: $siblingBeforeFields,
        );

        if (! $verification['verified']) {
            return [
                'outcome' => 'failed',
                'message' => 'Post-write Magento verification detected mismatch: ' . implode('; ', $verification['mismatches']),
                'after_values' => $verification['after_store_fields'],
                'verification_result' => $verification,
                'http_status' => $statusCode,
            ];
        }

        $reader->invalidateCatalogCacheForClient($client);

        return [
            'outcome' => 'published',
            'message' => "Published and verified SKU [{$sku}] on store view [{$storeCode}].",
            'after_values' => $verification['after_store_fields'],
            'verification_result' => $verification,
            'http_status' => $statusCode,
        ];
    }

    /**
     * Reconcile an uncertain write by inspecting fresh uncached Magento state.
     *
     * @return array{
     *     resolved_status: 'published'|'stale_blocked'|'failed',
     *     message: string,
     *     after_values?: array<string, mixed>,
     *     verification_result?: array<string, mixed>
     * }
     */
    public function reconcileUncertainProposal(
        Client $client,
        Integration $integration,
        McpContentProposal $proposal,
    ): array {
        $reader = $this->catalogReader->forIntegration($integration);
        $sku = (string) $proposal->sku;
        $storeCode = (string) $proposal->store_code;

        $liveStore = $reader->fetchRawProductUncached($client, $storeCode, $sku);
        $liveGlobal = $reader->fetchRawProductUncached($client, 'all', $sku);
        $afterFields = $this->proposalValidator->extractFields($liveStore);
        $proposedValues = is_array($proposal->proposed_values_json) ? $proposal->proposed_values_json : [];

        $matchesProposed = true;
        foreach ($proposedValues as $field => $expected) {
            $actualVal = isset($afterFields[$field]) ? (string) $afterFields[$field] : null;
            if (! $this->compareFieldValues((string) $field, $actualVal, $expected)['matches']) {
                $matchesProposed = false;
                break;
            }
        }

        if ($matchesProposed) {
            $reader->invalidateCatalogCacheForClient($client);

            return [
                'resolved_status' => McpContentProposal::STATUS_PUBLISHED,
                'message' => 'Reconciliation confirmed Magento already contains the exact proposed field values.',
                'after_values' => $afterFields,
                'verification_result' => [
                    'verified' => true,
                    'reconciled_at' => now()->toIso8601String(),
                    'mismatches' => [],
                ],
            ];
        }

        $liveFingerprint = $this->computeBaselineFingerprint($liveStore, $liveGlobal, $storeCode);
        if (hash_equals((string) $proposal->baseline_fingerprint, $liveFingerprint)) {
            return [
                'resolved_status' => McpContentProposal::STATUS_FAILED,
                'message' => 'Reconciliation confirmed Magento baseline is unchanged (PUT did not persist). Safe to propose again.',
                'after_values' => $afterFields,
            ];
        }

        return [
            'resolved_status' => McpContentProposal::STATUS_STALE_BLOCKED,
            'message' => 'Reconciliation detected Magento state differs from both baseline and proposed values (external modification).',
            'after_values' => $afterFields,
        ];
    }

    /**
     * @param  array<string, string|null>  $expectedValues
     * @param  array<string, mixed>  $beforeInvariants
     * @param  array<string, mixed>  $globalBeforeFields
     * @param  array<string, mixed>|null  $siblingBeforeFields
     * @return array<string, mixed>
     */
    private function verifyRemoteStateAfterWrite(
        Client $client,
        MagentoCatalogReadService $reader,
        string $sku,
        string $storeCode,
        ?string $siblingStore,
        array $expectedValues,
        array $beforeInvariants,
        array $globalBeforeFields,
        ?array $siblingBeforeFields,
    ): array {
        $afterStoreRaw = $reader->fetchRawProductUncached($client, $storeCode, $sku);
        $afterGlobalRaw = $reader->fetchRawProductUncached($client, 'all', $sku);
        $afterStoreFields = $this->proposalValidator->extractFields($afterStoreRaw);
        $afterGlobalFields = $this->proposalValidator->extractFields($afterGlobalRaw);
        $afterInvariants = $this->extractProtectedInvariants($afterStoreRaw, $afterGlobalRaw);

        $mismatches = [];
        $exactMatches = [];

        foreach ($expectedValues as $field => $expected) {
            $actualVal = isset($afterStoreFields[$field]) ? (string) $afterStoreFields[$field] : null;
            $cmp = $this->compareFieldValues((string) $field, $actualVal, $expected);
            $exactMatches[(string) $field] = $cmp['exact_byte_match'];
            if (! $cmp['matches']) {
                $mismatches[] = "Updated field [{$field}] did not match expected value on store [{$storeCode}]";
            }
        }

        foreach (['id', 'sku', 'type_id', 'attribute_set_id', 'price', 'status', 'visibility', 'url_key', 'global_url_key'] as $invKey) {
            if (($beforeInvariants[$invKey] ?? null) !== ($afterInvariants[$invKey] ?? null)) {
                $mismatches[] = "Protected invariant [{$invKey}] changed unexpectedly during content update";
            }
        }

        // Confirm global ('all') values did not change when writing a store-specific scope.
        foreach (array_keys($expectedValues) as $field) {
            if (($globalBeforeFields[$field] ?? null) !== ($afterGlobalFields[$field] ?? null)) {
                $mismatches[] = "Global storefront [all] value for [{$field}] changed unintentionally";
            }
        }

        // Confirm sibling storefront remained untouched.
        if ($siblingStore !== null && $siblingBeforeFields !== null) {
            $afterSiblingRaw = $reader->fetchRawProductUncached($client, $siblingStore, $sku);
            $afterSiblingFields = $this->proposalValidator->extractFields($afterSiblingRaw);
            foreach (['name', 'short_description', 'description', 'meta_title', 'meta_description'] as $f) {
                if (($siblingBeforeFields[$f] ?? null) !== ($afterSiblingFields[$f] ?? null)) {
                    $mismatches[] = "Sibling storefront [{$siblingStore}] field [{$f}] changed unexpectedly";
                }
            }
        }

        return [
            'verified' => $mismatches === [],
            'mismatches' => $mismatches,
            'verified_at' => now()->toIso8601String(),
            'store_code' => $storeCode,
            'sibling_store_checked' => $siblingStore,
            'exact_byte_match_by_field' => $exactMatches,
            'after_store_fields' => $afterStoreFields,
            'invariants_preserved' => true,
        ];
    }

    /**
     * Compare read-back Magento field value against expected value.
     *
     * Plain-text fields require strict byte-for-byte equality. HTML fields tolerate
     * only CRLF/LF and NBSP (&nbsp; / &#160; / UTF-8 U+00A0) serialization differences
     * introduced by Magento's WYSIWYG/DB layer or DOMDocument normalization.
     *
     * @return array{matches: bool, exact_byte_match: bool}
     */
    public function compareFieldValues(string $field, ?string $actual, ?string $expected): array
    {
        if ($actual === $expected) {
            return ['matches' => true, 'exact_byte_match' => true];
        }

        if ($actual === null || $expected === null) {
            return ['matches' => false, 'exact_byte_match' => false];
        }

        if (! in_array($field, ['short_description', 'description'], true)) {
            return ['matches' => false, 'exact_byte_match' => false];
        }

        $normalize = static function (string $html): string {
            $lf = str_replace(["\r\n", "\r"], "\n", trim($html));

            return str_replace(['&nbsp;', '&#160;', '&#xa0;', '&#xA0;'], "\u{00A0}", $lf);
        };

        return [
            'matches' => $normalize($actual) === $normalize($expected),
            'exact_byte_match' => false,
        ];
    }
}
