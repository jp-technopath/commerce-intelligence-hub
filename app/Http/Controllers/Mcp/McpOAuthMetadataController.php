<?php

namespace App\Http\Controllers\Mcp;

use App\Models\Client;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpScopeRegistrar;
use Illuminate\Http\JsonResponse;
use Laravel\Mcp\Server\Registrar;

class McpOAuthMetadataController
{
    public function __construct(
        protected McpScopeRegistrar $scopeRegistrar,
    ) {
    }

    public function protectedResource(Client $client): JsonResponse
    {
        if (! $client->isMcpEnabled()) {
            return response()->json([
                'error' => 'access_denied',
                'error_description' => 'MCP access is disabled for this customer.',
            ], 403);
        }

        $this->scopeRegistrar->sync();

        return response()->json([
            'resource' => url("/mcp/{$client->slug}"),
            'authorization_servers' => [
                config('mcp.authorization_server') ?: url('/'),
            ],
            'scopes_supported' => [
                McpAuthorizationService::SCOPE_USE,
                McpAuthorizationService::clientScope($client),
            ],
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function protectedResourceRoot(): JsonResponse
    {
        return $this->protectedResourceNested('');
    }

    public function protectedResourceNested(string $path = ''): JsonResponse
    {
        Registrar::ensureMcpScope();
        $normalizedPath = ltrim($path, '/');

        return response()->json([
            'resource' => $normalizedPath === '' ? url('/') : url("/{$normalizedPath}"),
            'authorization_servers' => [
                config('mcp.authorization_server') ?: url('/'),
            ],
            'scopes_supported' => [
                McpAuthorizationService::SCOPE_USE,
            ],
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function authorizationServer(): JsonResponse
    {
        $scopes = array_keys($this->scopeRegistrar->sync());

        return response()->json([
            'issuer' => config('mcp.authorization_server') ?: url('/'),
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'revocation_endpoint' => route('mcp.oauth.revoke'),
            'response_types_supported' => ['code'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => $scopes,
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
        ]);
    }
}
