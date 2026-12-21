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
 * tenant scoping, read-only endpoint allowlisting, telemetry, and secret redaction.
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

        $tokenMeta = $this->transport->resolveAccessTokenWithSource(
            forceRefresh: false,
            allowSharedTokenOverride: $allowSharedTokenOverride,
        );

        $timeoutSeconds = max(5, (int) config('mcp.magento.timeout_seconds', 25));

        $response = $this->sendGet($url, $tokenMeta['token'], $timeoutSeconds, $operation);

        if ($response->status() === 401 && $tokenMeta['refreshable']) {
            $tokenMeta = $this->transport->resolveAccessTokenWithSource(
                forceRefresh: true,
                allowSharedTokenOverride: $allowSharedTokenOverride,
            );
            $response = $this->sendGet($url, $tokenMeta['token'], $timeoutSeconds, "{$operation}_retry");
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

    private function sendGet(string $url, string $token, int $timeoutSeconds, string $operation): \Illuminate\Http\Client\Response
    {
        return $this->transport->sendWithRetry(function () use ($url, $token, $timeoutSeconds) {
            McpRequestTelemetry::current()->recordOutboundApiCall(1);

            return Http::timeout($timeoutSeconds)
                ->withHeaders([
                    'Authorization' => "Bearer {$token}",
                    'Accept' => 'application/json',
                    'Cache-Control' => 'no-cache',
                ])
                ->get($url);
        }, $operation, $timeoutSeconds);
    }
}
