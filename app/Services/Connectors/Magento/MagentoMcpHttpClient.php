<?php

namespace App\Services\Connectors\Magento;

use App\Models\Client;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Mcp\McpRequestTelemetry;
use App\Services\Security\ClientScopeContext;
use Illuminate\Support\Facades\Http;

/**
 * Customer-scoped read-only HTTP client for Magento MCP operations.
 * Wraps MagentoApiTransport + MagentoReadOnlyGuard and enforces fail-closed
 * tenant scoping, read-only endpoint allowlisting, OAuth 1.0a / Bearer auth,
 * telemetry, and secret redaction.
 */
class MagentoMcpHttpClient
{
    public function __construct(
        private readonly MagentoApiTransport $transport,
        private readonly MagentoReadOnlyGuard $guard = new MagentoReadOnlyGuard(),
    ) {
    }

    /**
     * @param  array<string, mixed>  $queryParams
     * @return array<mixed>
     */
    public function getJson(
        string $relativePath,
        array $queryParams = [],
        ?Client $expectedClient = null,
        ?bool $allowSharedTokenOverride = null,
        string $operation = 'magento_catalog_read',
    ): array {
        $integration = $this->transport->integration();

        if ($expectedClient !== null) {
            $this->transport->assertIntegrationMatchesClient($expectedClient);
        }

        ClientScopeContext::assertAuthorizedForClient((int) $integration->client_id);

        $baseUrl = $this->transport->resolveBaseUrl();
        $url = $this->guard->assertAllowedRequest('GET', $baseUrl, $relativePath, $queryParams);

        $authMeta = $this->transport->buildMcpAuthHeaders(
            httpMethod: 'GET',
            fullUrl: $url,
            forceRefresh: false,
            allowSharedTokenOverride: $allowSharedTokenOverride,
        );

        $timeoutSeconds = max(5, (int) config('mcp.magento.timeout_seconds', 25));

        $response = $this->sendGet($url, $timeoutSeconds, $operation, forceRefresh: false, allowSharedTokenOverride: $allowSharedTokenOverride);

        if ($response->status() === 401 && $authMeta['refreshable']) {
            $response = $this->sendGet($url, $timeoutSeconds, "{$operation}_retry", forceRefresh: true, allowSharedTokenOverride: $allowSharedTokenOverride);
        }

        if (! $response->successful()) {
            $safeErr = $this->transport->parseResponseError($response);
            throw new \RuntimeException(
                "Adobe Commerce read error (HTTP {$response->status()}): " . $this->transport->sanitiseError($safeErr),
                $response->status(),
            );
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new MagentoPolicyViolationException('Unexpected non-JSON payload received from Adobe Commerce.');
        }

        return $decoded;
    }

    private function sendGet(
        string $url,
        int $timeoutSeconds,
        string $operation,
        bool $forceRefresh,
        ?bool $allowSharedTokenOverride,
    ): \Illuminate\Http\Client\Response {
        return $this->transport->sendWithRetry(function () use ($url, $timeoutSeconds, $forceRefresh, $allowSharedTokenOverride) {
            McpRequestTelemetry::current()->recordOutboundApiCall(1);
            $freshAuth = $this->transport->buildMcpAuthHeaders(
                httpMethod: 'GET',
                fullUrl: $url,
                forceRefresh: $forceRefresh,
                allowSharedTokenOverride: $allowSharedTokenOverride,
            );

            return Http::timeout($timeoutSeconds)
                ->withHeaders([
                    ...$freshAuth['headers'],
                    'Accept' => 'application/json',
                    'Cache-Control' => 'no-cache',
                ])
                ->get($url);
        }, $operation, $timeoutSeconds);
    }
}
