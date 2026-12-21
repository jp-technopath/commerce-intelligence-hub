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
                            {--enable-proposals : Enable Phase 3 MCP content proposals (without enabling Magento writes)}
                            {--disable-proposals : Immediately disable Phase 3 MCP content proposals}
                            {--enable-writes : Enable controlled Phase 3 MCP content writes for this client}
                            {--disable-writes : Immediately disable Phase 3 MCP content writes for this client}
                            {--approve-pilot : Approve this customer for the controlled external MCP pilot}
                            {--revoke-pilot : Revoke controlled external MCP pilot approval}
                            {--revoke-tokens : Immediately revoke all active OAuth tokens bound to this client}
                            {--reason= : Audit reason recorded when disabling MCP access}';

    protected $description = 'Immediately enable or disable MCP access for an individual customer and optionally manage pilot approval or revoke OAuth tokens.';

    public function handle(McpAuthorizationService $authorization): int
    {
        $identifier = (string) $this->argument('client');
        $enable = (bool) $this->option('enable');
        $disable = (bool) $this->option('disable');
        $enableProposals = (bool) $this->option('enable-proposals');
        $disableProposals = (bool) $this->option('disable-proposals');
        $enableWrites = (bool) $this->option('enable-writes');
        $disableWrites = (bool) $this->option('disable-writes');
        $approvePilot = (bool) $this->option('approve-pilot');
        $revokePilot = (bool) $this->option('revoke-pilot');

        if ($enable && $disable) {
            $this->error('Specify at most one of --enable or --disable.');

            return self::FAILURE;
        }

        if ($enableProposals && $disableProposals) {
            $this->error('Specify at most one of --enable-proposals or --disable-proposals.');

            return self::FAILURE;
        }

        if ($enableWrites && $disableWrites) {
            $this->error('Specify at most one of --enable-writes or --disable-writes.');

            return self::FAILURE;
        }

        if (! $enable && ! $disable && ! $enableProposals && ! $disableProposals && ! $enableWrites && ! $disableWrites) {
            $this->error('Specify --enable, --disable, --enable-proposals, --disable-proposals, --enable-writes, or --disable-writes.');

            return self::FAILURE;
        }

        if ($approvePilot && $revokePilot) {
            $this->error('Specify at most one of --approve-pilot or --revoke-pilot.');

            return self::FAILURE;
        }

        $client = ctype_digit($identifier)
            ? Client::query()->find((int) $identifier)
            : Client::query()->where('slug', $identifier)->first();

        if (! $client) {
            $this->error("Client [{$identifier}] not found.");

            return self::FAILURE;
        }

        $pilotWillBeApproved = $approvePilot
            ? true
            : ($revokePilot ? false : $client->isApprovedMcpPilot());

        if ($enable && ! (bool) config('mcp.allow_external_customers', false) && ! $pilotWillBeApproved) {
            if (! $client->isInternal() || $client->integrations()->exists()) {
                $this->error("Refusing to enable MCP for [{$client->name}] (slug: {$client->slug}): mcp.allow_external_customers is disabled and only approved pilots or isolated internal synthetic workspaces may be enabled.");

                return self::FAILURE;
            }
        }

        $revokeTokens = (bool) $this->option('revoke-tokens');
        $reason = $this->option('reason') ? (string) $this->option('reason') : null;
        $pilotOverride = $approvePilot ? true : ($revokePilot ? false : null);

        if ($enable || $disable) {
            $revokedCount = $authorization->setClientMcpAccess(
                client: $client,
                enabled: $enable,
                actor: null,
                reason: $reason,
                revokeTokens: $revokeTokens,
                pilotApproved: $pilotOverride,
            );

            $stateLabel = $enable ? 'ENABLED' : 'DISABLED';
            $this->info("MCP access {$stateLabel} for [{$client->name}] (slug: {$client->slug}).");

            if ($pilotOverride !== null) {
                $this->info('Controlled pilot approval: ' . ($pilotOverride ? 'APPROVED' : 'REVOKED') . '.');
            }

            if ($revokeTokens) {
                $this->info("Revoked {$revokedCount} active OAuth token(s).");
            }
        }

        if ($enableProposals || $disableProposals) {
            $authorization->setClientMcpProposalAccess(
                client: $client,
                enabled: $enableProposals,
                actor: null,
                reason: $reason,
            );

            $this->info('MCP content proposals ' . ($enableProposals ? 'ENABLED' : 'DISABLED') . " for [{$client->name}] (slug: {$client->slug}). Global config mcp.proposals_enabled=" . (config('mcp.proposals_enabled', true) ? 'true' : 'false') . ', mcp.writes_enabled=' . (config('mcp.writes_enabled') ? 'true' : 'false') . '.');
        }

        if ($enableWrites || $disableWrites) {
            $authorization->setClientMcpWriteAccess(
                client: $client,
                enabled: $enableWrites,
                actor: null,
                reason: $reason,
            );

            $this->info('MCP content writes ' . ($enableWrites ? 'ENABLED' : 'DISABLED') . " for [{$client->name}] (slug: {$client->slug}). Global config mcp.writes_enabled=" . (config('mcp.writes_enabled') ? 'true' : 'false') . '.');
        }

        return self::SUCCESS;
    }
}
