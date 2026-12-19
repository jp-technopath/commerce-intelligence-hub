<?php

namespace App\Http\Controllers\Mcp;

use App\Models\Client;
use App\Models\User as ForgeUser;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpScopeRegistrar;
use App\Services\Mcp\McpUsageTracker;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User as BridgeUser;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Exceptions\AuthenticationException;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use Laravel\Passport\Http\Controllers\HandlesOAuthErrors;
use Laravel\Passport\Http\Controllers\RetrievesAuthRequestFromSession;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

class McpAuthorizationController
{
    use ConvertsPsrResponses, HandlesOAuthErrors, RetrievesAuthRequestFromSession;

    public function __construct(
        protected AuthorizationServer $server,
        protected ClientRepository $clients,
        protected McpAuthorizationService $authorization,
        protected McpScopeRegistrar $scopeRegistrar,
        protected McpUsageTracker $tracker,
    ) {
    }

    public function authorize(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
    ): Response {
        if (! (bool) config('mcp.enabled', true)) {
            abort(403, 'MCP is globally disabled.');
        }

        $this->scopeRegistrar->sync();

        $authRequest = $this->withErrorHandling(
            fn (): AuthorizationRequestInterface => $this->server->validateAuthorizationRequest($psrRequest),
            ($psrRequest->getQueryParams()['response_type'] ?? null) === 'token'
        );

        // Enforce mandatory OAuth 2.1 PKCE (S256).
        if ($authRequest->getCodeChallengeMethod() !== 'S256' || blank($authRequest->getCodeChallenge())) {
            abort(400, 'PKCE with code_challenge_method=S256 is required.');
        }

        $guard = $this->guard();
        if ($guard->guest()) {
            $request->session()->put('promptedForLogin', true);

            throw new AuthenticationException(guards: [config('passport.guard', 'web')]);
        }

        $request->session()->forget('promptedForLogin');

        /** @var ForgeUser $user */
        $user = $guard->user();
        $authRequest->setUser(new BridgeUser($user->getAuthIdentifier()));

        $requestedSlugs = McpAuthorizationService::extractClientSlugsFromScopes($authRequest->getScopes());
        if (count($requestedSlugs) > 1) {
            abort(400, 'An MCP OAuth grant can bind to at most one customer workspace.');
        }

        $resourceSlug = $this->extractResourceClientSlug($request->query('resource'));
        if ($resourceSlug !== null && $requestedSlugs !== [] && $requestedSlugs[0] !== $resourceSlug) {
            abort(400, 'Requested resource parameter does not match requested customer scope.');
        }

        $targetSlug = $requestedSlugs[0] ?? $resourceSlug;
        $lockedClient = null;

        if ($targetSlug !== null) {
            $lockedClient = Client::query()->where('slug', $targetSlug)->first();
            if (! $lockedClient || ! $lockedClient->isMcpEnabled() || ! $this->authorization->isUserAuthorizedForClient($user, $lockedClient)) {
                $this->tracker->recordAuditEvent(
                    eventType: 'oauth_authorize_denied',
                    status: 'denied',
                    httpStatus: 403,
                    client: $lockedClient,
                    user: $user,
                    oauthClientId: (string) $authRequest->getClient()->getIdentifier(),
                    errorCode: $lockedClient && ! $lockedClient->isMcpEnabled() ? 'customer_mcp_disabled' : 'user_not_authorized_for_client',
                    ipAddress: $request->ip(),
                );

                abort(403, 'You are not authorized to authorize MCP access for this customer.');
            }
        }

        $authorizedClients = $this->authorization->getAuthorizedMcpClientsForUser($user);
        if ($authorizedClients->isEmpty()) {
            abort(403, 'No active MCP-enabled customer workspaces are authorized for this user.');
        }

        $oauthClient = $this->clients->find($authRequest->getClient()->getIdentifier());
        if (! $oauthClient) {
            throw OAuthServerException::consentRequired($authRequest);
        }

        // Always require explicit single-customer interactive consent (never skip via hasGrantedScopes).
        $authToken = Str::random(40);
        $request->session()->put('authToken', $authToken);
        $request->session()->put('authRequest', serialize($authRequest));
        $request->session()->put('mcp_oauth_locked_client_slug', $lockedClient?->slug);

        return response()->view('mcp.oauth.authorize', [
            'oauthClient' => $oauthClient,
            'user' => $user,
            'authToken' => $authToken,
            'lockedClient' => $lockedClient,
            'authorizedClients' => $authorizedClients,
        ]);
    }

    public function approve(Request $request, ResponseInterface $psrResponse): Response
    {
        if (! (bool) config('mcp.enabled', true)) {
            abort(403, 'MCP is globally disabled.');
        }

        $this->scopeRegistrar->sync();

        $authRequest = $this->getAuthRequestFromSession($request);
        $lockedSlug = $request->session()->pull('mcp_oauth_locked_client_slug');

        /** @var ForgeUser $user */
        $user = $this->guard()->user();
        $chosenSlug = trim((string) $request->input('forge_client_slug', ''));

        if ($chosenSlug === '') {
            abort(422, 'A customer workspace selection is required.');
        }

        if ($lockedSlug !== null && $lockedSlug !== '' && $chosenSlug !== $lockedSlug) {
            abort(403, 'Customer workspace mismatch.');
        }

        $client = Client::query()->where('slug', $chosenSlug)->first();
        if (! $client || ! $client->isMcpEnabled() || ! $this->authorization->isUserAuthorizedForClient($user, $client)) {
            $this->tracker->recordAuditEvent(
                eventType: 'oauth_authorize_denied',
                status: 'denied',
                httpStatus: 403,
                client: $client,
                user: $user,
                oauthClientId: (string) $authRequest->getClient()->getIdentifier(),
                errorCode: 'approve_unauthorized_or_disabled',
                ipAddress: $request->ip(),
            );

            abort(403, 'You are not authorized to authorize MCP access for this customer.');
        }

        $authRequest->setUser(new BridgeUser($user->getAuthIdentifier()));
        $authRequest->setScopes([
            new Scope(McpAuthorizationService::SCOPE_USE),
            new Scope(McpAuthorizationService::clientScope($client)),
        ]);
        $authRequest->setAuthorizationApproved(true);

        $this->tracker->recordAuditEvent(
            eventType: 'oauth_consent_granted',
            status: 'success',
            httpStatus: 302,
            client: $client,
            user: $user,
            oauthClientId: (string) $authRequest->getClient()->getIdentifier(),
            params: [
                'scopes' => [
                    McpAuthorizationService::SCOPE_USE,
                    McpAuthorizationService::clientScope($client),
                ],
            ],
            ipAddress: $request->ip(),
        );

        return $this->withErrorHandling(fn () => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
        ));
    }

    public function deny(Request $request, ResponseInterface $psrResponse): Response
    {
        $authRequest = $this->getAuthRequestFromSession($request);
        $request->session()->forget('mcp_oauth_locked_client_slug');
        $authRequest->setAuthorizationApproved(false);

        return $this->withErrorHandling(fn () => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
        ));
    }

    protected function guard(): StatefulGuard
    {
        return Auth::guard(config('passport.guard', 'web'));
    }

    protected function extractResourceClientSlug(mixed $resource): ?string
    {
        if (! is_string($resource) || trim($resource) === '') {
            return null;
        }

        $path = parse_url(trim($resource), PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }

        if (preg_match('#^/mcp/([a-zA-Z0-9_-]+)$#', $path, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
