<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Commerce;

use App\Models\Client;
use App\Models\User;
use App\Services\Connectors\Magento\Exceptions\MagentoCredentialPolicyException;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Mcp\Commerce\CommerceCatalogReaderResolver;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpCustomerContextService;
use App\Services\Security\ClientScopeContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class AbstractCommerceProposalTool extends Tool
{
    /**
     * @var list<string>
     */
    protected array $requiredPermissions = ['mcp.content_propose'];

    public function shouldRegister(): bool
    {
        $client = request()->attributes->get('mcp_client') ?? request()->route('client');
        $user = request()->attributes->get('mcp_user') ?? request()->user('api') ?? request()->user();

        if (! $client instanceof Client || ! $user instanceof User) {
            return false;
        }

        if (! (bool) config('mcp.enabled', true) || ! (bool) config('mcp.writes_enabled', false)) {
            return false;
        }

        if (! $client->isMcpWritesEnabled()) {
            return false;
        }

        if (! $this->userHasAnyRequiredPermission($user, $client)) {
            return false;
        }

        if (! app(McpCustomerContextService::class)->isToolAllowedForClient($client, $this->name())) {
            return false;
        }

        return app(CommerceCatalogReaderResolver::class)->supports($client);
    }

    /**
     * @return array{client: Client, user: User, oauth_client_id: string|null}
     *
     * @throws AuthorizationException
     */
    protected function resolveAuthorizedProposalContext(): array
    {
        $client = request()->attributes->get('mcp_client') ?? request()->route('client');
        $user = request()->attributes->get('mcp_user') ?? request()->user('api') ?? request()->user();

        if (! $client instanceof Client || ! $user instanceof User) {
            throw new AuthorizationException('Authenticated customer workspace context is required.');
        }

        ClientScopeContext::assertAuthorizedForClient($client, $user);

        if (! (bool) config('mcp.enabled', true) || ! (bool) config('mcp.writes_enabled', false)) {
            throw new AuthorizationException('Phase 3 content proposals and writes are globally disabled.');
        }

        if (! $client->isMcpWritesEnabled()) {
            throw new AuthorizationException('MCP content proposals and writes are disabled for this customer.');
        }

        if (! $this->userHasAnyRequiredPermission($user, $client)) {
            throw new AuthorizationException(
                'User lacks required permission (' . implode(' or ', $this->requiredPermissions) . ') for this customer workspace.'
            );
        }

        if (! app(McpCustomerContextService::class)->isToolAllowedForClient($client, $this->name())) {
            throw new AuthorizationException("Tool [{$this->name()}] is disabled by customer operational policy.");
        }

        $token = $user->currentAccessToken();
        $oauthClientId = null;
        if ($token instanceof \Laravel\Passport\AccessToken) {
            $oauthClientId = $token->oauth_client_id ? (string) $token->oauth_client_id : null;
        } elseif ($token && isset($token->client_id)) {
            $oauthClientId = (string) $token->client_id;
        }

        return [
            'client' => $client,
            'user' => $user,
            'oauth_client_id' => $oauthClientId,
        ];
    }

    protected function userHasAnyRequiredPermission(User $user, Client $client): bool
    {
        $auth = app(McpAuthorizationService::class);
        foreach ($this->requiredPermissions as $permission) {
            if ($auth->userHasMcpPermission($user, $client, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(Client, User, string|null): array<string, mixed>  $callback
     */
    protected function runProposalTool(callable $callback): Response|ResponseFactory
    {
        try {
            ['client' => $client, 'user' => $user, 'oauth_client_id' => $oauthClientId] = $this->resolveAuthorizedProposalContext();
            $payload = $callback($client, $user, $oauthClientId);

            return Response::structured($payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (AuthorizationException|MagentoPolicyViolationException|MagentoCredentialPolicyException $e) {
            return Response::error($e->getMessage());
        } catch (\Throwable $e) {
            return Response::error($e->getMessage() ?: 'Unable to process content proposal operation.');
        }
    }
}
