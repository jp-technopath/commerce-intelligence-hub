<?php

namespace App\Http\Middleware\Mcp;

use App\Models\Client;
use App\Services\Mcp\McpUsageTracker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureClientMcpEnabledMiddleware
{
    public function __construct(
        protected McpUsageTracker $tracker,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $client = $request->route('client');

        if (is_string($client) && $client !== '') {
            $client = Client::query()->where('slug', $client)->first();
            if ($client instanceof Client) {
                $request->route()?->setParameter('client', $client);
            }
        }

        if (! $client instanceof Client) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $request->input('id'),
                'error' => [
                    'code' => -32004,
                    'message' => 'Customer workspace not found.',
                ],
            ], 404);
        }

        if (! $client->isMcpEnabled()) {
            $body = json_decode((string) $request->getContent(), true);
            $method = is_array($body) && is_string($body['method'] ?? null) ? $body['method'] : null;
            $tool = $method === 'tools/call' && is_string($body['params']['name'] ?? null)
                ? $body['params']['name']
                : null;

            $this->tracker->recordAuditEvent(
                eventType: 'mcp_access_disabled',
                status: 'disabled',
                httpStatus: 403,
                client: $client,
                jsonrpcMethod: $method,
                toolName: $tool,
                errorCode: 'customer_mcp_disabled',
                ipAddress: $request->ip(),
            );

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => is_array($body) ? ($body['id'] ?? null) : null,
                'error' => [
                    'code' => -32003,
                    'message' => 'MCP access is currently disabled for this customer.',
                ],
            ], 403);
        }

        return $next($request);
    }
}
