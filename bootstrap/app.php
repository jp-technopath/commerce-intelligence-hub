<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            require base_path('routes/mcp.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The staging HTTPS load balancer terminates TLS before forwarding to
        // Apache. Trust its forwarded headers so Laravel generates HTTPS asset
        // and redirect URLs instead of mixed-content HTTP URLs.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_HOST |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->validateCsrfTokens(except: [
            'mcp/*',
            'oauth/register',
            'oauth/token',
            'oauth/revoke',
        ]);

        $middleware->alias([
            'worker.auth' => \App\Http\Middleware\AuthenticateWorkerRequest::class,
            'mcp.keys' => \App\Http\Middleware\Mcp\EnsurePassportKeysConfiguredMiddleware::class,
            'mcp.enabled' => \App\Http\Middleware\Mcp\EnsureClientMcpEnabledMiddleware::class,
            'mcp.tenant' => \App\Http\Middleware\Mcp\EnforceMcpTenantBindingMiddleware::class,
            'mcp.track' => \App\Http\Middleware\Mcp\TrackMcpUsageAndAuditMiddleware::class,
        ]);

        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\Mcp\EnsurePassportKeysConfiguredMiddleware::class,
        );

        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \App\Http\Middleware\Mcp\TrackMcpUsageAndAuditMiddleware::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
