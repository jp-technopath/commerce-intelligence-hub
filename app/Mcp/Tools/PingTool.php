<?php

namespace App\Mcp\Tools;

use App\Models\Client;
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

#[Name('ping')]
#[Title('Diagnostic Ping')]
#[Description('Verify authenticated Forge MCP diagnostic connectivity and latency for the bound customer workspace.')]
#[IsReadOnly]
#[IsIdempotent]
class PingTool extends Tool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'echo' => $schema->string()
                ->description('Optional diagnostic message (max 120 characters) to echo back.')
                ->max(120),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'echo' => ['nullable', 'string', 'max:120'],
        ]);

        /** @var Client|null $client */
        $client = request()->attributes->get('mcp_client') ?? request()->route('client');

        return Response::structured([
            'ok' => true,
            'server' => 'forge-mcp-diagnostic-poc',
            'environment_mode' => (string) config('mcp.environment_mode', 'controlled_diagnostic_validation'),
            'client_slug' => $client?->slug,
            'echo' => $validated['echo'] ?? 'pong',
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}
