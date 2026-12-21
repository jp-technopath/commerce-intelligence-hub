<?php

namespace App\Services\Connectors\Magento;

use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\Integration;
use App\Services\Connectors\Magento\Exceptions\MagentoCredentialPolicyException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shared Adobe Commerce / Magento 2 REST API transport extracted from
 * AdobeCommerceConnector for reuse by batch sync and read-only MCP services.
 */
class MagentoApiTransport
{
    public const MODE_SYNC = 'sync';

    public const MODE_MCP_READ = 'mcp_read';

    public const MODE_MCP_WRITE = 'mcp_write';

    public function __construct(
        private readonly Integration $integration,
        private readonly string $credentialMode = self::MODE_SYNC,
    ) {
    }

    public function integration(): Integration
    {
        return $this->integration;
    }

    public function assertIntegrationMatchesClient(Client|int $expectedClient): void
    {
        $clientId = $expectedClient instanceof Client ? (int) $expectedClient->id : (int) $expectedClient;

        if ((int) $this->integration->client_id !== $clientId) {
            throw new MagentoCredentialPolicyException('Integration does not belong to the authorized customer workspace.');
        }

        $type = $this->integration->integration_type instanceof IntegrationType
            ? $this->integration->integration_type->value
            : (string) $this->integration->integration_type;

        if ($type !== IntegrationType::AdobeCommerce->value) {
            throw new MagentoCredentialPolicyException('Active integration is not an Adobe Commerce / Magento connection.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function credentials(): array
    {
        return is_array($this->integration->credentials_json)
            ? $this->integration->credentials_json
            : [];
    }

    public function resolveBaseUrl(): string
    {
        $creds = $this->credentials();
        $baseUrl = trim((string) ($creds['base_url'] ?? ''));

        if ($baseUrl === '') {
            throw new MagentoCredentialPolicyException('Adobe Commerce base_url is not configured on the integration.');
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * Build Authorization headers for read-only MCP Magento calls, supporting both
     * RFC 5849 OAuth 1.0a (HMAC-SHA256) and standalone Integration Bearer tokens.
     *
     * @return array{
     *     headers: array<string, string>,
     *     source: string,
     *     auth_scheme: string,
     *     refreshable: bool,
     *     distinct_from_sync: bool
     * }
     */
    public function buildMcpAuthHeaders(
        string $httpMethod,
        string $fullUrl,
        bool $forceRefresh = false,
        ?bool $allowSharedTokenOverride = null,
    ): array {
        $creds = $this->credentials();

        $consumerKey = trim((string) ($creds['mcp_consumer_key'] ?? ''));
        $consumerSecret = trim((string) ($creds['mcp_consumer_secret'] ?? ''));
        $mcpToken = trim((string) ($creds['mcp_access_token'] ?? ''));
        $mcpTokenSecret = trim((string) ($creds['mcp_access_token_secret'] ?? ''));

        $syncToken = trim((string) ($creds['access_token'] ?? ($creds['bearer_token'] ?? '')));

        if ($this->credentialMode === self::MODE_MCP_READ
            && $consumerKey !== ''
            && $consumerSecret !== ''
            && $mcpToken !== ''
            && $mcpTokenSecret !== ''
        ) {
            $header = (new MagentoOAuth1Signer())->buildAuthorizationHeader(
                httpMethod: $httpMethod,
                fullUrl: $fullUrl,
                consumerKey: $consumerKey,
                consumerSecret: $consumerSecret,
                accessToken: $mcpToken,
                accessTokenSecret: $mcpTokenSecret,
            );

            return [
                'headers' => ['Authorization' => $header],
                'source' => 'dedicated_mcp_oauth1',
                'auth_scheme' => 'oauth1_hmac_sha256',
                'refreshable' => false,
                'distinct_from_sync' => $syncToken === '' || $mcpToken !== $syncToken,
            ];
        }

        $tokenMeta = $this->resolveAccessTokenWithSource($forceRefresh, $allowSharedTokenOverride);
        $distinctFromSync = $tokenMeta['source'] === 'dedicated_mcp_token'
            && ($syncToken === '' || $tokenMeta['token'] !== $syncToken);

        return [
            'headers' => ['Authorization' => 'Bearer ' . $tokenMeta['token']],
            'source' => $tokenMeta['source'],
            'auth_scheme' => 'bearer',
            'refreshable' => $tokenMeta['refreshable'],
            'distinct_from_sync' => $distinctFromSync,
        ];
    }

    /**
     * Build Authorization headers strictly from dedicated Phase 3 MCP write credentials.
     * Enforces non-overlap against both batch sync credentials and read-only MCP credentials.
     *
     * @return array{
     *     headers: array<string, string>,
     *     source: string,
     *     auth_scheme: string,
     *     distinct_from_sync: bool,
     *     distinct_from_read_mcp: bool
     * }
     */
    public function buildMcpWriteAuthHeaders(string $httpMethod, string $fullUrl): array
    {
        if ($this->credentialMode !== self::MODE_MCP_WRITE) {
            throw new MagentoCredentialPolicyException('Write authentication requires MagentoApiTransport::MODE_MCP_WRITE.');
        }

        $creds = $this->credentials();
        $writeToken = trim((string) ($creds['mcp_write_access_token'] ?? ''));

        if ($writeToken === '') {
            throw new MagentoCredentialPolicyException(
                'Dedicated MCP write credentials (mcp_write_access_token) are not configured on this Adobe Commerce integration.'
            );
        }

        $syncToken = trim((string) ($creds['access_token'] ?? ($creds['bearer_token'] ?? '')));
        $readToken = trim((string) ($creds['mcp_access_token'] ?? ''));

        if ($syncToken !== '' && hash_equals($syncToken, $writeToken)) {
            throw new MagentoCredentialPolicyException(
                'MCP write token must be separate from Adobe Commerce synchronization credentials.'
            );
        }

        if ($readToken !== '' && hash_equals($readToken, $writeToken)) {
            throw new MagentoCredentialPolicyException(
                'MCP write token must be separate from read-only MCP credentials.'
            );
        }

        $consumerKey = trim((string) ($creds['mcp_write_consumer_key'] ?? ''));
        $consumerSecret = trim((string) ($creds['mcp_write_consumer_secret'] ?? ''));
        $tokenSecret = trim((string) ($creds['mcp_write_access_token_secret'] ?? ''));

        if ($consumerKey !== '' && $consumerSecret !== '' && $tokenSecret !== '') {
            $header = (new MagentoOAuth1Signer())->buildAuthorizationHeader(
                httpMethod: $httpMethod,
                fullUrl: $fullUrl,
                consumerKey: $consumerKey,
                consumerSecret: $consumerSecret,
                accessToken: $writeToken,
                accessTokenSecret: $tokenSecret,
            );

            return [
                'headers' => ['Authorization' => $header],
                'source' => 'dedicated_mcp_write_oauth1',
                'auth_scheme' => 'oauth1_hmac_sha256',
                'distinct_from_sync' => true,
                'distinct_from_read_mcp' => true,
            ];
        }

        return [
            'headers' => ['Authorization' => 'Bearer ' . $writeToken],
            'source' => 'dedicated_mcp_write_token',
            'auth_scheme' => 'bearer',
            'distinct_from_sync' => true,
            'distinct_from_read_mcp' => true,
        ];
    }

    /**
     * Resolve an API bearer token plus provenance label without leaking secrets.
     *
     * @return array{token: string, source: string, refreshable: bool}
     */
    public function resolveAccessTokenWithSource(
        bool $forceRefresh = false,
        ?bool $allowSharedTokenOverride = null,
    ): array {
        $creds = $this->credentials();

        if ($this->credentialMode === self::MODE_SYNC) {
            return [
                'token' => $this->getAdminToken($creds, $forceRefresh),
                'source' => ! empty($creds['access_token']) || ! empty($creds['bearer_token'])
                    ? 'integration_token'
                    : 'admin_user_credentials',
                'refreshable' => empty($creds['access_token']) && empty($creds['bearer_token']),
            ];
        }

        if (! empty($creds['mcp_access_token']) && is_string($creds['mcp_access_token'])) {
            return [
                'token' => trim($creds['mcp_access_token']),
                'source' => 'dedicated_mcp_token',
                'refreshable' => false,
            ];
        }

        $allowShared = $allowSharedTokenOverride ?? (bool) config('mcp.magento.allow_shared_integration_token', false);
        if ($allowShared) {
            if (! empty($creds['access_token']) && is_string($creds['access_token'])) {
                return [
                    'token' => trim($creds['access_token']),
                    'source' => 'shared_integration_token',
                    'refreshable' => false,
                ];
            }

            if (! empty($creds['bearer_token']) && is_string($creds['bearer_token'])) {
                return [
                    'token' => trim($creds['bearer_token']),
                    'source' => 'shared_integration_token',
                    'refreshable' => false,
                ];
            }
        }

        if ((bool) config('mcp.magento.allow_admin_user_credentials', false)
            && ! empty($creds['admin_username'])
            && ! empty($creds['admin_password'])
        ) {
            $cacheSuffix = substr(hash('sha256', (string) $creds['admin_username']), 0, 12);
            $cacheKey = "magento_mcp_token:c{$this->integration->client_id}:i{$this->integration->id}:{$cacheSuffix}";

            return [
                'token' => $this->fetchAndCacheAdminToken($creds, $cacheKey, $forceRefresh),
                'source' => 'admin_user_credentials',
                'refreshable' => true,
            ];
        }

        throw new MagentoCredentialPolicyException(
            'A dedicated read-only Magento Integration token (mcp_access_token) is required for MCP catalog access.'
        );
    }

    public function getAdminToken(array $creds, bool $forceRefresh = false): string
    {
        if (! empty($creds['access_token'])) {
            return trim((string) $creds['access_token']);
        }
        if (! empty($creds['bearer_token'])) {
            return trim((string) $creds['bearer_token']);
        }

        return $this->fetchAndCacheAdminToken($creds, 'adobe_token:' . $this->integration->id, $forceRefresh);
    }

    public function sendWithRetry(callable $requestFn, string $operation, ?int $timeoutSeconds = null): Response
    {
        $maxAttempts = max(1, (int) config('intelligence.commerce_sync.retry_max_attempts', 3));
        $baseDelayMs = max(0, (int) config('intelligence.commerce_sync.retry_base_delay_ms', 1000));
        $retryableStatuses = [429, 500, 502, 503, 504];

        $lastException = null;
        $lastResponse = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                /** @var Response $response */
                $response = $requestFn($timeoutSeconds);
                $lastResponse = $response;

                if (! in_array($response->status(), $retryableStatuses, true) || $attempt === $maxAttempts) {
                    return $response;
                }

                $delayMs = $baseDelayMs * (2 ** ($attempt - 1));
                Log::warning("MagentoApiTransport: transient HTTP {$response->status()} on {$operation}, retrying", [
                    'integration_id' => $this->integration->id,
                    'client_id' => $this->integration->client_id,
                    'attempt' => $attempt,
                    'max_attempts' => $maxAttempts,
                    'delay_ms' => $delayMs,
                ]);
            } catch (ConnectionException $e) {
                $lastException = $e;
                if ($attempt === $maxAttempts) {
                    throw $e;
                }

                $delayMs = $baseDelayMs * (2 ** ($attempt - 1));
                Log::warning("MagentoApiTransport: connection error on {$operation}, retrying", [
                    'integration_id' => $this->integration->id,
                    'client_id' => $this->integration->client_id,
                    'attempt' => $attempt,
                    'error' => $this->sanitiseError($e->getMessage()),
                ]);
            }

            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }

        if ($lastResponse instanceof Response) {
            return $lastResponse;
        }

        throw $lastException ?? new \RuntimeException("Adobe Commerce {$operation} failed after retries.");
    }

    public function parseResponseError(Response $response): string
    {
        $status = $response->status();
        $body = $response->body();

        if (str_contains($body, 'Just a moment...') || str_contains($body, 'challenges.cloudflare.com') || str_contains($body, '_cf_chl_opt')) {
            $serverIp = $this->getServerPublicIp();
            $configuredUrl = (string) ($this->credentials()['base_url'] ?? '');
            $storeHost = $configuredUrl !== '' ? (parse_url($configuredUrl, PHP_URL_HOST) ?: $configuredUrl) : 'configured store';

            return "Cloudflare WAF Security Challenge (HTTP {$status}). Target store ({$storeHost}) Cloudflare firewall blocked the API request. Production server outbound IP: {$serverIp}. Ensure IP {$serverIp} is whitelisted in Cloudflare (Security > WAF > Tools > IP Access Rules) or set rule Action to 'Skip' / 'Bypass'.";
        }

        $jsonMsg = $response->json('message');
        if (is_string($jsonMsg) && $jsonMsg !== '') {
            return $this->sanitiseError($jsonMsg);
        }

        if (str_starts_with(trim($body), '<') || str_contains($body, '<html')) {
            $stripped = trim(strip_tags($body));
            $summary = strlen($stripped) > 150 ? substr($stripped, 0, 150) . '...' : $stripped;

            return "HTTP {$status} HTML Response: " . ($summary ?: 'Access Denied');
        }

        return strlen($body) < 200 ? $this->sanitiseError($body) : "HTTP {$status}";
    }

    public function sanitiseError(string $message, ?array $creds = null): string
    {
        $creds ??= $this->credentials();

        foreach ([
            'mcp_write_consumer_key',
            'mcp_write_consumer_secret',
            'mcp_write_access_token',
            'mcp_write_access_token_secret',
            'mcp_consumer_key',
            'mcp_consumer_secret',
            'mcp_access_token',
            'mcp_access_token_secret',
            'access_token',
            'bearer_token',
            'admin_password',
            'admin_username',
            'db_password',
        ] as $key) {
            if (! empty($creds[$key]) && is_string($creds[$key]) && strlen($creds[$key]) > 2) {
                $message = str_replace($creds[$key], '••••••', $message);
            }
        }

        $message = (string) preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer ••••••', $message);

        return (string) preg_replace('/OAuth\s+[^\r\n]+/i', 'OAuth ••••••', $message);
    }

    private function fetchAndCacheAdminToken(array $creds, string $cacheKey, bool $forceRefresh): string
    {
        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, 3600, function () use ($creds) {
            $baseUrl = rtrim((string) ($creds['base_url'] ?? ''), '/');
            $endpoints = [
                $baseUrl . '/rest/V1/integration/admin/token',
                $baseUrl . '/rest/all/V1/integration/admin/token',
                $baseUrl . '/rest/default/V1/integration/admin/token',
            ];

            $lastError = null;

            foreach ($endpoints as $endpoint) {
                try {
                    $response = $this->sendWithRetry(fn () => Http::timeout(30)
                        ->withHeaders([
                            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
                            'Content-Type' => 'application/json',
                            'Accept' => 'application/json, text/plain, */*',
                            'Accept-Language' => 'en-US,en;q=0.9',
                            'Cache-Control' => 'no-cache',
                        ])
                        ->post($endpoint, [
                            'username' => $creds['admin_username'] ?? '',
                            'password' => $creds['admin_password'] ?? '',
                        ]), 'admin_token');

                    if ($response->successful()) {
                        $token = trim($response->body(), " \t\n\r\0\x0B\"");
                        if ($token !== '') {
                            return $token;
                        }
                    }

                    $lastError = "Adobe Commerce auth failed (HTTP {$response->status()}): " . $this->parseResponseError($response);
                } catch (\Exception $e) {
                    $lastError = $this->sanitiseError($e->getMessage(), $creds);
                }
            }

            throw new \RuntimeException($lastError ?? 'Adobe Commerce authentication failed. Check credentials or Cloudflare settings.');
        });
    }

    private function getServerPublicIp(): string
    {
        return Cache::remember('server_public_ip', 86400, function () {
            try {
                $resp = Http::timeout(3)->get('https://api.ipify.org');
                if ($resp->successful()) {
                    return trim($resp->body());
                }
            } catch (\Exception) {
                // Ignore transient metadata failures
            }

            return request()->server('SERVER_ADDR') ?? 'unknown';
        });
    }
}
