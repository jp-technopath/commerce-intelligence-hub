<?php

namespace App\Mcp\Tools;

use App\Models\Client;
use App\Models\User;
use App\Services\Mcp\McpAuthorizationService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('who_am_i')]
#[Title('Authenticated Workspace Identity')]
#[Description('Inspect the customer workspace, authenticated user, active client role assignments, and OAuth token scope bound to this MCP session.')]
#[IsReadOnly]
#[IsIdempotent]
class WhoAmITool extends Tool
{
    public function handle(Request $request, McpAuthorizationService $authorization): Response|ResponseFactory
    {
        /** @var Client $client */
        $client = request()->attributes->get('mcp_client') ?? request()->route('client');
        /** @var User $user */
        $user = request()->attributes->get('mcp_user') ?? request()->user('api') ?? request()->user();

        $token = $user->currentAccessToken();
        $scopes = $token instanceof \Laravel\Passport\AccessToken
            ? (is_array($token->oauth_scopes ?? null) ? $token->oauth_scopes : [])
            : (is_array($token?->scopes) ? $token->scopes : []);
        $oauthClientId = $token instanceof \Laravel\Passport\AccessToken
            ? ($token->oauth_client_id ? (string) $token->oauth_client_id : null)
            : ($token?->client_id ? (string) $token->client_id : null);
        $tokenId = $token instanceof \Laravel\Passport\AccessToken
            ? ($token->oauth_access_token_id ? (string) $token->oauth_access_token_id : null)
            : ($token?->id ? (string) $token->id : null);

        return Response::structured([
            'client' => [
                'id' => $client->id,
                'slug' => $client->slug,
                'name' => $client->name,
                'mcp_enabled' => $client->isMcpEnabled(),
            ],
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'active_roles' => $authorization->activeRoleNamesForClient($user, $client),
            ],
            'oauth' => [
                'oauth_client_id' => $oauthClientId,
                'token_id' => $tokenId,
                'scopes' => $scopes,
                'bound_client_slugs' => McpAuthorizationService::extractClientSlugsFromScopes($scopes),
            ],
            'safety_posture' => [
                'environment_mode' => (string) config('mcp.environment_mode', 'controlled_diagnostic_validation'),
                'production_customer_data_exposed' => false,
                'magento_writes_enabled' => false,
            ],
        ]);
    }
}
