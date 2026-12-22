<?php

namespace App\Services\Connectors\Magento;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\Integration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Verifies actual Adobe Commerce token/OAuth1 permissions via non-destructive GET probes
 * across Store Views, Catalog Products, Attributes, Categories, Inventory, Orders, and Customers.
 * Never assumes Magento ACL configuration guarantees read-only access or least privilege.
 */
class MagentoCredentialCapabilityVerifier
{
    /**
     * @return array<string, mixed>
     */
    public function verify(Client $client, bool $allowSharedToken = false, string $mode = 'read'): array
    {
        $normalizedMode = strtolower(trim($mode)) === 'write' ? 'write' : 'read';

        $integration = Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();

        $baseReport = [
            'mode' => $normalizedMode,
            'client_slug' => (string) $client->slug,
            'integration_id' => $integration?->id,
            'endpoint_host' => null,
            'has_base_url' => false,
            'has_dedicated_mcp_token' => false,
            'has_dedicated_mcp_oauth1' => false,
            'has_dedicated_mcp_write_token' => false,
            'has_dedicated_mcp_write_oauth1' => false,
            'has_shared_access_token' => false,
            'has_admin_username_password' => false,
            'has_direct_db_credentials' => false,
            'distinct_from_sync_credentials' => false,
            'distinct_from_read_mcp_credentials' => $normalizedMode === 'read',
            'auth_scheme_used' => null,
            'token_source_used' => null,
            'store_views_read_granted' => false,
            'catalog_products_read_granted' => false,
            'attributes_read_granted' => false,
            'categories_read_granted' => false,
            'inventory_read_granted' => false,
            'inventory_mode' => null,
            'overprivileged_orders_access' => false,
            'overprivileged_customers_pii_access' => false,
            'standalone_bearer_rejected_hint' => false,
            'least_privilege_compliant' => false,
            'forge_http_get_and_endpoint_allowlist_enforced' => true,
            'existing_sync_health' => null,
            'probes' => [],
            'error' => null,
        ];

        if (! $integration instanceof Integration) {
            $baseReport['error'] = 'No Adobe Commerce integration configured for this customer.';

            return $baseReport;
        }

        $latestSync = Schema::hasTable('sync_logs')
            ? DB::table('sync_logs')->where('integration_id', $integration->id)->orderByDesc('id')->first(['id', 'status', 'completed_at'])
            : null;
        $baseReport['existing_sync_health'] = [
            'integration_status' => $integration->status instanceof IntegrationStatus ? $integration->status->value : (string) $integration->status,
            'last_sync_at' => $integration->last_sync_at?->toIso8601String(),
            'latest_sync_log_id' => $latestSync?->id,
            'latest_sync_status' => $latestSync?->status,
        ];

        $creds = is_array($integration->credentials_json) ? $integration->credentials_json : [];
        $hasDedicatedToken = ! empty($creds['mcp_access_token']) && is_string($creds['mcp_access_token']);
        $hasDedicatedOAuth1 = $hasDedicatedToken
            && ! empty($creds['mcp_consumer_key']) && is_string($creds['mcp_consumer_key'])
            && ! empty($creds['mcp_consumer_secret']) && is_string($creds['mcp_consumer_secret'])
            && ! empty($creds['mcp_access_token_secret']) && is_string($creds['mcp_access_token_secret']);
        $hasDedicatedWriteToken = ! empty($creds['mcp_write_access_token']) && is_string($creds['mcp_write_access_token']);
        $hasDedicatedWriteOAuth1 = $hasDedicatedWriteToken
            && ! empty($creds['mcp_write_consumer_key']) && is_string($creds['mcp_write_consumer_key'])
            && ! empty($creds['mcp_write_consumer_secret']) && is_string($creds['mcp_write_consumer_secret'])
            && ! empty($creds['mcp_write_access_token_secret']) && is_string($creds['mcp_write_access_token_secret']);
        $hasSharedToken = (! empty($creds['access_token']) && is_string($creds['access_token']))
            || (! empty($creds['bearer_token']) && is_string($creds['bearer_token']));

        $baseReport['has_base_url'] = ! empty($creds['base_url']);
        $baseReport['has_dedicated_mcp_token'] = $hasDedicatedToken;
        $baseReport['has_dedicated_mcp_oauth1'] = $hasDedicatedOAuth1;
        $baseReport['has_dedicated_mcp_write_token'] = $hasDedicatedWriteToken;
        $baseReport['has_dedicated_mcp_write_oauth1'] = $hasDedicatedWriteOAuth1;
        $baseReport['has_shared_access_token'] = $hasSharedToken;
        $baseReport['has_admin_username_password'] = ! empty($creds['admin_username']) && ! empty($creds['admin_password']);
        $baseReport['has_direct_db_credentials'] = ! empty($creds['db_host']) && ! empty($creds['db_name']);

        if (! $baseReport['has_base_url']) {
            $baseReport['error'] = 'Adobe Commerce base_url is missing.';

            return $baseReport;
        }

        $statusVal = $integration->status instanceof IntegrationStatus
            ? $integration->status->value
            : (string) $integration->status;
        if ($statusVal !== IntegrationStatus::Active->value) {
            $baseReport['error'] = "Adobe Commerce integration status is [{$statusVal}] (expected active).";

            return $baseReport;
        }

        $transport = new MagentoApiTransport(
            $integration,
            $normalizedMode === 'write' ? MagentoApiTransport::MODE_MCP_WRITE : MagentoApiTransport::MODE_MCP_READ,
        );
        $baseUrl = $transport->resolveBaseUrl();
        $baseReport['endpoint_host'] = parse_url($baseUrl, PHP_URL_HOST) ?: null;

        try {
            $authMeta = $normalizedMode === 'write'
                ? $transport->buildMcpWriteAuthHeaders('GET', $baseUrl . '/rest/all/V1/store/storeViews')
                : $transport->buildMcpAuthHeaders(
                    httpMethod: 'GET',
                    fullUrl: $baseUrl . '/rest/all/V1/store/storeViews',
                    forceRefresh: false,
                    allowSharedTokenOverride: $allowSharedToken,
                );
        } catch (\Throwable $e) {
            $baseReport['error'] = $transport->sanitiseError($e->getMessage(), $creds);

            return $baseReport;
        }

        $baseReport['token_source_used'] = $authMeta['source'];
        $baseReport['auth_scheme_used'] = $authMeta['auth_scheme'];
        $baseReport['distinct_from_sync_credentials'] = $authMeta['distinct_from_sync'];
        $baseReport['distinct_from_read_mcp_credentials'] = $normalizedMode === 'write'
            ? (bool) ($authMeta['distinct_from_read_mcp'] ?? false)
            : true;
        $timeout = max(5, (int) config('mcp.magento.timeout_seconds', 25));

        $sampleSku = null;
        $probes = [];

        $runProbe = function (string $key, string $relativePath) use ($transport, $baseUrl, $allowSharedToken, $normalizedMode, $timeout, &$probes) {
            $fullUrl = $baseUrl . $relativePath;
            $headers = $normalizedMode === 'write'
                ? $transport->buildMcpWriteAuthHeaders('GET', $fullUrl)['headers']
                : $transport->buildMcpAuthHeaders('GET', $fullUrl, false, $allowSharedToken)['headers'];

            try {
                // Non-destructive GET probe ONLY; payloads are discarded except optional in-memory SKU for legacy stock probe.
                $response = Http::timeout($timeout)
                    ->withHeaders([
                        ...$headers,
                        'Accept' => 'application/json',
                    ])
                    ->get($fullUrl);

                $code = $response->status();
                $ok = $code >= 200 && $code < 300;
                $probes[$key] = [
                    'http_status' => $code,
                    'note' => match (true) {
                        $ok => 'accessible',
                        in_array($code, [401, 403], true) => 'denied_by_magento_acl_or_auth',
                        default => "http_{$code}",
                    },
                    'sanitized_error' => $ok ? null : $transport->sanitiseError($transport->parseResponseError($response)),
                ];

                return $response;
            } catch (\Throwable $e) {
                $probes[$key] = [
                    'http_status' => null,
                    'note' => 'connection_error',
                    'sanitized_error' => $transport->sanitiseError($e->getMessage()),
                ];

                return null;
            }
        };

        $runProbe('store_views', '/rest/all/V1/store/storeViews');
        $prodResp = $runProbe('catalog_products', '/rest/all/V1/products?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1');
        if ($prodResp && $prodResp->successful()) {
            $firstSku = $prodResp->json('items.0.sku');
            if (is_string($firstSku) && trim($firstSku) !== '') {
                $sampleSku = trim($firstSku);
            }
        }

        if ($normalizedMode === 'write') {
            $attrResp = $runProbe('attributes', '/rest/all/V1/products/attributes?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1');
            if ($attrResp !== null && $attrResp->status() === 404) {
                $runProbe('attributes', '/rest/all/V1/products/attribute-sets/sets/list?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1');
            }
        } else {
            $runProbe('attributes', '/rest/all/V1/products/attribute-sets/sets/list?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1');
        }
        $runProbe('categories', '/rest/all/V1/categories?depth=1');

        $invResp = $runProbe('inventory', '/rest/all/V1/inventory/source-items?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1');
        $inventoryOk = $invResp !== null && $invResp->successful();
        if ($inventoryOk) {
            $baseReport['inventory_mode'] = 'msi_source_items';
        } elseif ($invResp !== null && in_array($invResp->status(), [400, 404, 501], true) && $sampleSku !== null) {
            $legacyResp = $runProbe('inventory_legacy', '/rest/all/V1/stockItems/' . rawurlencode($sampleSku));
            if ($legacyResp !== null && $legacyResp->successful()) {
                $inventoryOk = true;
                $baseReport['inventory_mode'] = 'legacy_stock';
            }
        }

        // Negative security probes (must return 401/403).
        $runProbe('orders', '/rest/all/V1/orders?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1');
        $runProbe('customers_pii', '/rest/all/V1/customers/search?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1');

        $is2xx = static fn (string $k): bool => (($probes[$k]['http_status'] ?? 0) >= 200 && ($probes[$k]['http_status'] ?? 0) < 300);

        $storeOk = $is2xx('store_views');
        $catalogOk = $is2xx('catalog_products');
        $attributesOk = $is2xx('attributes');
        $categoriesOk = $is2xx('categories');
        $ordersAccessible = $is2xx('orders');
        $customersAccessible = $is2xx('customers_pii');

        $baseReport['probes'] = $probes;
        $baseReport['store_views_read_granted'] = $storeOk;
        $baseReport['catalog_products_read_granted'] = $catalogOk;
        $baseReport['attributes_read_granted'] = $attributesOk;
        $baseReport['categories_read_granted'] = $categoriesOk;
        $baseReport['inventory_read_granted'] = $inventoryOk;
        $baseReport['overprivileged_orders_access'] = $ordersAccessible;
        $baseReport['overprivileged_customers_pii_access'] = $customersAccessible;
        $baseReport['standalone_bearer_rejected_hint'] = ($authMeta['auth_scheme'] === 'bearer')
            && (($probes['store_views']['http_status'] ?? null) === 401)
            && (($probes['catalog_products']['http_status'] ?? null) === 401);

        if ($normalizedMode === 'write') {
            $baseReport['least_privilege_compliant'] = ($hasDedicatedWriteToken || $hasDedicatedWriteOAuth1)
                && $authMeta['distinct_from_sync']
                && ! empty($authMeta['distinct_from_read_mcp'])
                && $storeOk
                && $catalogOk
                && $attributesOk
                && ! $ordersAccessible
                && ! $customersAccessible;
        } else {
            $baseReport['least_privilege_compliant'] = ($hasDedicatedToken || $hasDedicatedOAuth1)
                && $authMeta['distinct_from_sync']
                && $storeOk
                && $catalogOk
                && $attributesOk
                && $categoriesOk
                && $inventoryOk
                && ! $ordersAccessible
                && ! $customersAccessible;
        }

        return $baseReport;
    }
}
