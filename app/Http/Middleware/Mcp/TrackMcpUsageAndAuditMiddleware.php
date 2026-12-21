<?php

namespace App\Http\Middleware\Mcp;

use App\Models\Client;
use App\Models\User;
use App\Services\Mcp\McpRequestTelemetry;
use App\Services\Mcp\McpUsageTracker;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class TrackMcpUsageAndAuditMiddleware
{
    public function __construct(
        protected McpUsageTracker $tracker,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $telemetry = new McpRequestTelemetry();
        $request->attributes->set('mcp_telemetry', $telemetry);
        app()->instance(McpRequestTelemetry::class, $telemetry);

        /** @var Response $response */
        $response = $next($request);

        $client = $request->attributes->get('mcp_client') ?? $request->route('client');
        $user = $request->attributes->get('mcp_user') ?? $request->user('api') ?? $request->user();

        if (! $client instanceof Client || ! $user instanceof User) {
            return $response;
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $rawBody = (string) $request->getContent();
        $body = json_decode($rawBody, true);
        $method = is_array($body) && is_string($body['method'] ?? null) ? $body['method'] : null;
        $toolName = $method === 'tools/call' && is_string($body['params']['name'] ?? null)
            ? $body['params']['name']
            : null;
        $params = is_array($body['params']['arguments'] ?? null) ? $body['params']['arguments'] : [];

        $responseContent = $response->getContent();
        $responseBytes = is_string($responseContent) ? strlen($responseContent) : 0;
        $responseJson = is_string($responseContent) ? json_decode($responseContent, true) : null;

        $isJsonRpcError = is_array($responseJson) && (
            isset($responseJson['error'])
            || (bool) ($responseJson['result']['isError'] ?? false)
        );

        $succeeded = $response->getStatusCode() >= 200 && $response->getStatusCode() < 300 && ! $isJsonRpcError;
        $errorCode = null;
        if ($isJsonRpcError) {
            $errorCode = isset($responseJson['error']['code'])
                ? (string) $responseJson['error']['code']
                : 'tool_error';
        } elseif (! $succeeded) {
            $errorCode = 'http_' . $response->getStatusCode();
        }

        $token = $user->currentAccessToken();
        $oauthClientId = $token instanceof \Laravel\Passport\AccessToken
            ? ($token->oauth_client_id ? (string) $token->oauth_client_id : null)
            : ($token?->client_id ? (string) $token->client_id : null);
        $tokenId = $token instanceof \Laravel\Passport\AccessToken
            ? ($token->oauth_access_token_id ? (string) $token->oauth_access_token_id : null)
            : ($token?->id ? (string) $token->id : null);

        $this->tracker->recordMcpCall(
            client: $client,
            user: $user,
            oauthClientId: $oauthClientId,
            tokenId: $tokenId,
            jsonrpcMethod: $method,
            toolName: $toolName,
            succeeded: $succeeded,
            httpStatus: $response->getStatusCode(),
            durationMs: $durationMs,
            requestBytes: strlen($rawBody),
            responseBytes: $responseBytes,
            params: $params,
            errorCode: $errorCode,
            ipAddress: $request->ip(),
            correlationId: (string) ($request->attributes->get('mcp_correlation_id') ?: Str::uuid()),
            outboundApiCalls: $telemetry->outboundApiCalls(),
            cacheHits: $telemetry->cacheHits(),
            cacheMisses: $telemetry->cacheMisses(),
        );

        app()->forgetInstance(McpRequestTelemetry::class);

        return $response;
    }
}
