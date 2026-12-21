<?php

namespace App\Mcp\Tools;

use App\Models\Client;
use App\Models\Integration;
use App\Models\User;
use App\Services\Mcp\McpUsageTracker;
use App\Services\Security\ClientScopeContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('connection_diagnostics')]
#[Title('Non-Sensitive Connection Diagnostics')]
#[Description('Return sanitized integration readiness metadata and recent MCP usage counters for the bound customer without exposing credentials or customer data.')]
#[IsReadOnly]
#[IsIdempotent]
class ConnectionDiagnosticsTool extends Tool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()
                ->description('Number of days (1-30) to summarize MCP usage rollups.')
                ->min(1)
                ->max(30),
        ];
    }

    public function handle(Request $request, McpUsageTracker $tracker): Response|ResponseFactory
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        /** @var Client $client */
        $client = request()->attributes->get('mcp_client') ?? request()->route('client');
        /** @var User $user */
        $user = request()->attributes->get('mcp_user') ?? request()->user('api') ?? request()->user();

        ClientScopeContext::assertAuthorizedForClient($client, $user);

        // Explicitly select only non-secret operational columns (never credentials_json).
        $integrations = Integration::query()
            ->where('client_id', $client->id)
            ->select(['id', 'integration_type', 'status', 'last_sync_at', 'updated_at'])
            ->orderBy('id')
            ->get()
            ->map(static fn (Integration $integration): array => [
                'integration_id' => $integration->id,
                'integration_type' => $integration->integration_type instanceof \BackedEnum
                    ? $integration->integration_type->value
                    : $integration->integration_type,
                'status' => $integration->status instanceof \BackedEnum
                    ? $integration->status->value
                    : $integration->status,
                'last_synced_at' => $integration->last_sync_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $days = (int) ($validated['days'] ?? 30);

        return Response::structured([
            'client_slug' => $client->slug,
            'platform_type' => $client->platform_type,
            'integrations_configured' => $integrations,
            'usage_summary' => $tracker->summarizeForClient($client, $days),
            'safety_posture' => [
                'credentials_exposed' => false,
                'production_customer_data_exposed' => false,
                'magento_writes_enabled' => false,
            ],
        ]);
    }
}
