<?php

namespace App\Services\Mcp;

use App\Enums\ClientStatus;
use App\Models\Client;
use Laravel\Passport\Passport;

class McpScopeRegistrar
{
    /**
     * Synchronize Passport's allowed scopes dynamically from active MCP-enabled clients.
     *
     * @return array<string, string>
     */
    public function sync(): array
    {
        $scopes = [
            McpAuthorizationService::SCOPE_USE => 'Use Forge MCP server',
        ];

        try {
            $columns = ['id', 'name', 'slug', 'status', 'mcp_enabled', 'is_internal', 'monitoring_config', 'jira_project_key'];
            if (\Illuminate\Support\Facades\Schema::hasColumn('clients', 'mcp_pilot_approved')) {
                $columns[] = 'mcp_pilot_approved';
            }

            $clients = Client::query()
                ->where('mcp_enabled', true)
                ->where('status', ClientStatus::Active->value)
                ->whereNotNull('slug')
                ->get($columns);

            foreach ($clients as $client) {
                if (! $client->isMcpEnabled()) {
                    continue;
                }

                $scopes[McpAuthorizationService::clientScope($client)] = "Access Forge MCP for {$client->name}";
            }
        } catch (\Throwable) {
            // Ignore during early build/migration bootstrap commands.
        }

        Passport::tokensCan($scopes);

        return $scopes;
    }
}
