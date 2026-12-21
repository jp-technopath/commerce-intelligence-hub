<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Mcp\McpAuthorizationService;
use Illuminate\Console\Command;

class McpClientAccessCommand extends Command
{
    protected $signature = 'mcp:client-access
                            {client : The client ID or slug}
                            {--enable : Enable MCP access for this client}
                            {--disable : Disable MCP access for this client}
                            {--revoke-tokens : Immediately revoke all active OAuth tokens bound to this client}
                            {--reason= : Audit reason recorded when disabling MCP access}';

    protected $description = 'Immediately enable or disable MCP access for an individual customer and optionally revoke active OAuth tokens.';

    public function handle(McpAuthorizationService $authorization): int
    {
        $identifier = (string) $this->argument('client');
        $enable = (bool) $this->option('enable');
        $disable = (bool) $this->option('disable');

        if ($enable === $disable) {
            $this->error('Specify exactly one of --enable or --disable.');

            return self::FAILURE;
        }

        $client = ctype_digit($identifier)
            ? Client::query()->find((int) $identifier)
            : Client::query()->where('slug', $identifier)->first();

        if (! $client) {
            $this->error("Client [{$identifier}] not found.");

            return self::FAILURE;
        }

        if ($enable && ! (bool) config('mcp.allow_external_customers', false) && ! $client->isApprovedMcpPilot()) {
            if (! $client->isInternal() || $client->integrations()->exists()) {
                $this->error("Refusing to enable MCP for [{$client->name}] (slug: {$client->slug}): mcp.allow_external_customers is disabled and only approved pilots or isolated internal synthetic workspaces may be enabled.");

                return self::FAILURE;
            }
        }

        $revokeTokens = (bool) $this->option('revoke-tokens');
        $reason = $this->option('reason') ? (string) $this->option('reason') : null;

        $revokedCount = $authorization->setClientMcpAccess(
            client: $client,
            enabled: $enable,
            actor: null,
            reason: $reason,
            revokeTokens: $revokeTokens,
        );

        $stateLabel = $enable ? 'ENABLED' : 'DISABLED';
        $this->info("MCP access {$stateLabel} for [{$client->name}] (slug: {$client->slug}).");

        if ($revokeTokens) {
            $this->info("Revoked {$revokedCount} active OAuth token(s).");
        }

        return self::SUCCESS;
    }
}
