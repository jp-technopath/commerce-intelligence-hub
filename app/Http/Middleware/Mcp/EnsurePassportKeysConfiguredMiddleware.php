<?php

namespace App\Http\Middleware\Mcp;

use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class EnsurePassportKeysConfiguredMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (self::keysAreConfigured()) {
            return $next($request);
        }

        if (str_starts_with(ltrim($request->path(), '/'), 'mcp/')) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $request->input('id'),
                'error' => [
                    'code' => -32005,
                    'message' => 'MCP OAuth signing keys are not configured in this environment.',
                ],
            ], 503);
        }

        return response()->json([
            'error' => 'temporarily_unavailable',
            'error_description' => 'MCP OAuth signing keys are not configured in this environment.',
        ], 503);
    }

    public static function keysAreConfigured(): bool
    {
        if (filled(config('passport.private_key')) && filled(config('passport.public_key'))) {
            return true;
        }

        return is_file(Passport::keyPath('oauth-private.key'))
            && is_file(Passport::keyPath('oauth-public.key'));
    }
}
