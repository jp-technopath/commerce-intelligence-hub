<?php

namespace App\Services\Connectors\Magento;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\Integration;
use Illuminate\Support\Facades\Http;

/**
 * Verifies actual Adobe Commerce token permissions via non-destructive GET probes.
 * Never assumes Magento ACL configuration guarantees read-only access or least privilege.
 */
class MagentoCredentialCapabilityVerifier
{
    /**
     * @return array{
     *     client_slug: string,
     *     integration_id: int|null,
     *     has_base_url: bool,
     *     has_dedicated_mcp_token: bool,
     *     has_shared_access_token: bool,
     *     has_admin_username_password: bool,
     *     has_direct_db_credentials: bool,
     *     token_source_used: string|null,
     *     store_views_read_granted: bool,
     *     catalog_products_read_granted: bool,
     *     overprivileged_orders_access: bool,
     *     overprivileged_customers_pii_access: bool,
     *     least_privilege_compliant: bool,
     *     forge_http_get_and_endpoint_allowlist_enforced: bool,
     *     probes: array<string, array{http_status: int|null, note: string}>,
     *     error: string|null
     * }
     */
    public function verify(Client $client, bool $allowSharedToken = false): array
    {
        $integration = Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();

        $baseReport = [
            'client_slug' => (string) $client->slug,
            'integration_id' => $integration?->id,
            'has_base_url' => false,
            'has_dedicated_mcp_token' => false,
            'has_shared_access_token' => false,
            'has_admin_username_password' => false,
            'has_direct_db_credentials' => false,
            'token_source_used' => null,
            'store_views_read_granted' => false,
            'catalog_products_read_granted' => false,
            'overprivileged_orders_access' => false,
            'overprivileged_customers_pii_access' => false,
            'least_privilege_compliant' => false,
            'forge_http_get_and_endpoint_allowlist_enforced' => true,
            'probes' => [],
            'error' => null,
        ];

        if (! $integration instanceof Integration) {
            $baseReport['error'] = 'No Adobe Commerce integration configured for this customer.';

            return $baseReport;
        }

        $creds = is_array($integration->credentials_json) ? $integration->credentials_json : [];
        $hasDedicatedToken = ! empty($creds['mcp_access_token']) && is_string($creds['mcp_access_token']);
        $hasSharedToken = (! empty($creds['access_token']) && is_string($creds['access_token']))
            || (! empty($creds['bearer_token']) && is_string($creds['bearer_token']));

        $baseReport['has_base_url'] = ! empty($creds['base_url']);
        $baseReport['has_dedicated_mcp_token'] = $hasDedicatedToken;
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

        $transport = new MagentoApiTransport($integration, MagentoApiTransport::MODE_MCP_READ);

        try {
            $tokenMeta = $transport->resolveAccessTokenWithSource(
                forceRefresh: false,
                allowSharedTokenOverride: $allowSharedToken,
            );
        } catch (\Throwable $e) {
            $baseReport['error'] = $transport->sanitiseError($e->getMessage(), $creds);

            return $baseReport;
        }

        $baseUrl = $transport->resolveBaseUrl();
        $token = $tokenMeta['token'];
        $baseReport['token_source_used'] = $tokenMeta['source'];
        $timeout = max(5, (int) config('mcp.magento.timeout_seconds', 25));

        $probeDefinitions = [
            'store_views' => '/rest/all/V1/store/storeViews',
            'catalog_products' => '/rest/all/V1/products?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1',
            'orders' => '/rest/all/V1/orders?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1',
            'customers_pii' => '/rest/all/V1/customers/search?searchCriteria[pageSize]=1&searchCriteria[currentPage]=1',
        ];

        $probes = [];
        foreach ($probeDefinitions as $key => $path) {
            try {
                // Non-destructive GET probe ONLY; response body is immediately discarded so zero order/customer data is retained.
                $response = Http::timeout($timeout)
                    ->withHeaders([
                        'Authorization' => "Bearer {$token}",
                        'Accept' => 'application/json',
                    ])
                    ->get($baseUrl . $path);

                $code = $response->status();
                $probes[$key] = [
                    'http_status' => $code,
                    'note' => match (true) {
                        $code >= 200 && $code < 300 => 'accessible',
                        in_array($code, [401, 403], true) => 'denied_by_magento_acl',
                        default => "http_{$code}",
                    },
                ];
            } catch (\Throwable $e) {
                $probes[$key] = [
                    'http_status' => null,
                    'note' => 'connection_error: ' . $transport->sanitiseError($e->getMessage(), $creds),
                ];
            }
        }

        $storeOk = (($probes['store_views']['http_status'] ?? 0) >= 200 && ($probes['store_views']['http_status'] ?? 0) < 300);
        $catalogOk = (($probes['catalog_products']['http_status'] ?? 0) >= 200 && ($probes['catalog_products']['http_status'] ?? 0) < 300);
        $ordersAccessible = (($probes['orders']['http_status'] ?? 0) >= 200 && ($probes['orders']['http_status'] ?? 0) < 300);
        $customersAccessible = (($probes['customers_pii']['http_status'] ?? 0) >= 200 && ($probes['customers_pii']['http_status'] ?? 0) < 300);

        $baseReport['probes'] = $probes;
        $baseReport['store_views_read_granted'] = $storeOk;
        $baseReport['catalog_products_read_granted'] = $catalogOk;
        $baseReport['overprivileged_orders_access'] = $ordersAccessible;
        $baseReport['overprivileged_customers_pii_access'] = $customersAccessible;
        $baseReport['least_privilege_compliant'] = $hasDedicatedToken
            && $storeOk
            && $catalogOk
            && ! $ordersAccessible
            && ! $customersAccessible;

        return $baseReport;
    }
}
