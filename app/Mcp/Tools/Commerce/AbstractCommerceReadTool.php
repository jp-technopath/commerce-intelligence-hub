<?php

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

abstract class AbstractCommerceReadTool extends Tool
{
    protected bool $requiresCommerceIntegration = true;

    public function shouldRegister(): bool
    {
        $client = request()->attributes->get('mcp_client') ?? request()->route('client');
        $user = request()->attributes->get('mcp_user') ?? request()->user('api') ?? request()->user();

        if (! $client instanceof Client || ! $user instanceof User) {
            return false;
        }

        if (! (bool) config('mcp.read_only_mode', true)) {
            return false;
        }

        if (! app(McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.catalog_read')) {
            return false;
        }

        if (! app(McpCustomerContextService::class)->isToolAllowedForClient($client, $this->name())) {
            return false;
        }

        if ($this->requiresCommerceIntegration && ! app(CommerceCatalogReaderResolver::class)->supports($client)) {
            return false;
        }

        return true;
    }

    /**
     * @return array{client: Client, user: User}
     *
     * @throws AuthorizationException
     */
    protected function resolveAuthorizedContext(): array
    {
        $client = request()->attributes->get('mcp_client') ?? request()->route('client');
        $user = request()->attributes->get('mcp_user') ?? request()->user('api') ?? request()->user();

        if (! $client instanceof Client || ! $user instanceof User) {
            throw new AuthorizationException('Authenticated customer workspace context is required.');
        }

        ClientScopeContext::assertAuthorizedForClient($client, $user);

        if (! (bool) config('mcp.read_only_mode', true)) {
            throw new AuthorizationException('Read-only MCP mode is enforced; invalid runtime posture.');
        }

        if (! app(McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.catalog_read')) {
            throw new AuthorizationException('User lacks mcp.catalog_read permission for this customer workspace.');
        }

        if (! app(McpCustomerContextService::class)->isToolAllowedForClient($client, $this->name())) {
            throw new AuthorizationException("Tool [{$this->name()}] is disabled by customer operational policy.");
        }

        return [
            'client' => $client,
            'user' => $user,
        ];
    }

    /**
     * @param  callable(Client, User): array<string, mixed>  $callback
     */
    protected function runReadTool(callable $callback): Response|ResponseFactory
    {
        try {
            ['client' => $client, 'user' => $user] = $this->resolveAuthorizedContext();
            $payload = $callback($client, $user);

            return Response::structured($payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (AuthorizationException|MagentoPolicyViolationException|MagentoCredentialPolicyException $e) {
            return Response::error($e->getMessage());
        } catch (\Throwable $e) {
            return Response::error($e->getMessage() ?: 'Unable to execute commerce read operation.');
        }
    }
}
