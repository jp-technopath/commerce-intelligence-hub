<?php

namespace App\Http\Middleware\Mcp;

use App\Services\Mcp\McpScopeRegistrar;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SyncMcpPassportScopesMiddleware
{
    public function __construct(
        protected McpScopeRegistrar $registrar,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->registrar->sync();

        return $next($request);
    }
}
