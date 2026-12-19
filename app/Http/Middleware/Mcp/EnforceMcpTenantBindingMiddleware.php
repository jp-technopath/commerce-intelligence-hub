<?php

namespace App\Http\Middleware\Mcp;

use App\Models\Client;
use App\Models\User;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpUsageTracker;
use App\Services\Security\ClientScopeContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EnforceMcpTenantBindingMiddleware
{
    public function __construct(
        protected McpAuthorizationService $authorization,
        protected McpUsageTracker $tracker,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $client = $request->route('client');
        /** @var User|null $user */
        $user = $request->user('api') ?? $request->user();
        $correlationId = (string) ($request->header('X-Correlation-Id') ?: Str::uuid());
        $request->attributes->set('mcp_correlation_id', $correlationId);

        if (! $client instanceof Client || ! $user instanceof User) {
            return $this->forbidden($request, $correlationId, $client instanceof Client ? $client : null, $user instanceof User ? $user : null, 'unauthenticated_or_missing_client');
        }

        $token = $user->currentAccessToken();
        if (! $token instanceof \Laravel\Passport\AccessToken || $token->transient()) {
            return $this->forbidden($request, $correlationId, $client, $user, 'bearer_access_token_required');
        }

        $oauthClientId = is_string($token->oauth_client_id ?? null) ? $token->oauth_client_id : null;
        $tokenId = is_string($token->oauth_access_token_id ?? null) ? $token->oauth_access_token_id : null;
        $tokenScopes = is_array($token->oauth_scopes ?? null) ? $token->oauth_scopes : [];

        // 1. Token must carry general mcp:use and exact single tenant scope matching route {client:slug}.
        $tokenSlugs = McpAuthorizationService::extractClientSlugsFromScopes($tokenScopes);

        if (
            ! $user->tokenCan(McpAuthorizationService::SCOPE_USE)
            || count($tokenSlugs) !== 1
            || $tokenSlugs[0] !== $client->slug
        ) {
            return $this->forbidden(
                $request,
                $correlationId,
                $client,
                $user,
                'token_tenant_scope_mismatch',
                $oauthClientId,
                $tokenId,
            );
        }

        // 2. Fail-closed active UserRoleAssignment check (bypasses legacy User::isSuperAdmin fallbacks).
        if (! $this->authorization->isUserAuthorizedForClient($user, $client)) {
            return $this->forbidden(
                $request,
                $correlationId,
                $client,
                $user,
                'user_client_assignment_inactive_or_missing',
                $oauthClientId,
                $tokenId,
            );
        }

        // 3. Reject forged client_id / client_slug arguments inside JSON-RPC payload.
        $body = json_decode((string) $request->getContent(), true);
        $args = is_array($body['params']['arguments'] ?? null) ? $body['params']['arguments'] : [];

        if (isset($args['client_id']) && (int) $args['client_id'] !== (int) $client->id) {
            return $this->forbidden($request, $correlationId, $client, $user, 'forged_client_id_argument', $oauthClientId, $tokenId);
        }

        if (isset($args['client_slug']) && (string) $args['client_slug'] !== (string) $client->slug) {
            return $this->forbidden($request, $correlationId, $client, $user, 'forged_client_slug_argument', $oauthClientId, $tokenId);
        }

        $request->attributes->set('mcp_client', $client);
        $request->attributes->set('mcp_user', $user);

        return ClientScopeContext::forClient($client, fn (): Response => $next($request));
    }

    protected function forbidden(
        Request $request,
        string $correlationId,
        ?Client $client,
        ?User $user,
        string $reasonCode,
        ?string $oauthClientId = null,
        ?string $tokenId = null,
    ): Response {
        $body = json_decode((string) $request->getContent(), true);
        $method = is_array($body) && is_string($body['method'] ?? null) ? $body['method'] : null;
        $tool = $method === 'tools/call' && is_string($body['params']['name'] ?? null)
            ? $body['params']['name']
            : null;

        $this->tracker->recordAuditEvent(
            eventType: 'mcp_access_denied',
            status: 'denied',
            httpStatus: 403,
            client: $client,
            user: $user,
            oauthClientId: $oauthClientId,
            tokenId: $tokenId,
            jsonrpcMethod: $method,
            toolName: $tool,
            params: is_array($body['params']['arguments'] ?? null) ? $body['params']['arguments'] : [],
            errorCode: $reasonCode,
            ipAddress: $request->ip(),
            correlationId: $correlationId,
        );

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => is_array($body) ? ($body['id'] ?? null) : null,
            'error' => [
                'code' => -32003,
                'message' => 'Forbidden: Token or user is not authorized for this customer workspace.',
            ],
        ], 403);
    }
}
