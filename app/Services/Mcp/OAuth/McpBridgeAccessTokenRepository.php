<?php

namespace App\Services\Mcp\OAuth;

use App\Models\Client;
use App\Models\User;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpUsageTracker;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

class McpBridgeAccessTokenRepository extends AccessTokenRepository
{
    public function __construct(
        Dispatcher $events,
        protected McpAuthorizationService $authorization,
        protected McpUsageTracker $tracker,
    ) {
        parent::__construct($events);
    }

    /**
     * Enforce single-customer binding and active authorization on EVERY token issuance,
     * including initial authorization_code exchange and subsequent refresh_token rotations.
     *
     * @throws OAuthServerException
     */
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $scopeIds = array_map(
            static fn ($scope): string => $scope->getIdentifier(),
            $accessTokenEntity->getScopes()
        );

        $isMcpGrant = in_array(McpAuthorizationService::SCOPE_USE, $scopeIds, true)
            || McpAuthorizationService::extractClientSlugsFromScopes($scopeIds) !== [];

        $grantType = (string) (request()?->input('grant_type') ?? 'authorization_code');
        $boundClient = null;
        $user = null;

        if ($isMcpGrant) {
            $slugs = McpAuthorizationService::extractClientSlugsFromScopes($scopeIds);

            if (count($slugs) !== 1) {
                $this->tracker->recordAuditEvent(
                    eventType: 'oauth_token_denied',
                    status: 'denied',
                    httpStatus: 400,
                    oauthClientId: (string) $accessTokenEntity->getClient()->getIdentifier(),
                    tokenId: $accessTokenEntity->getIdentifier(),
                    errorCode: 'invalid_customer_scope_count',
                    ipAddress: request()?->ip(),
                );

                throw OAuthServerException::invalidScope('mcp:client:{slug}');
            }

            $boundClient = Client::query()->where('slug', $slugs[0])->first();
            if (! $boundClient || ! $boundClient->isMcpEnabled()) {
                $this->tracker->recordAuditEvent(
                    eventType: 'oauth_token_denied',
                    status: 'disabled',
                    httpStatus: $grantType === 'refresh_token' ? 400 : 401,
                    client: $boundClient,
                    oauthClientId: (string) $accessTokenEntity->getClient()->getIdentifier(),
                    tokenId: $accessTokenEntity->getIdentifier(),
                    errorCode: 'customer_mcp_disabled',
                    ipAddress: request()?->ip(),
                );

                throw $grantType === 'refresh_token'
                    ? OAuthServerException::invalidRefreshToken('MCP access is disabled for this customer.')
                    : OAuthServerException::accessDenied('MCP access is disabled for this customer.');
            }

            $userId = $accessTokenEntity->getUserIdentifier();
            $user = $userId !== null ? User::query()->find($userId) : null;

            if (! $user || ! $this->authorization->isUserAuthorizedForClient($user, $boundClient)) {
                $this->tracker->recordAuditEvent(
                    eventType: 'oauth_token_denied',
                    status: 'denied',
                    httpStatus: $grantType === 'refresh_token' ? 400 : 401,
                    client: $boundClient,
                    user: $user,
                    oauthClientId: (string) $accessTokenEntity->getClient()->getIdentifier(),
                    tokenId: $accessTokenEntity->getIdentifier(),
                    errorCode: 'user_not_authorized_for_client',
                    ipAddress: request()?->ip(),
                );

                // Revoke stale active tokens for this user+client when refresh/issue fails authorization.
                if ($user) {
                    $this->authorization->revokeTokensForClient($boundClient, $user);
                }

                throw $grantType === 'refresh_token'
                    ? OAuthServerException::invalidRefreshToken('User authorization for this customer is no longer active.')
                    : OAuthServerException::accessDenied('User authorization for this customer is no longer active.');
            }

            // Ensure Passport static scope registry recognizes this scope during tests or refresh calls.
            $currentScopes = Passport::$scopes ?? [];
            if (! array_key_exists(McpAuthorizationService::clientScope($boundClient), $currentScopes)) {
                $currentScopes[McpAuthorizationService::clientScope($boundClient)] = "Access Forge MCP for {$boundClient->name}";
                Passport::tokensCan($currentScopes);
            }
        }

        parent::persistNewAccessToken($accessTokenEntity);

        if ($isMcpGrant && $boundClient) {
            $this->tracker->recordAuditEvent(
                eventType: $grantType === 'refresh_token' ? 'oauth_token_refreshed' : 'oauth_token_issued',
                status: 'success',
                httpStatus: 200,
                client: $boundClient,
                user: $user,
                oauthClientId: (string) $accessTokenEntity->getClient()->getIdentifier(),
                tokenId: $accessTokenEntity->getIdentifier(),
                params: [
                    'grant_type' => $grantType,
                    'scopes' => $scopeIds,
                ],
                ipAddress: request()?->ip(),
            );
        }
    }
}
