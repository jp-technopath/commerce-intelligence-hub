<?php

use App\Http\Controllers\Mcp\McpAuthorizationController;
use App\Http\Controllers\Mcp\McpOAuthMetadataController;
use App\Http\Controllers\Mcp\McpOAuthRevokeController;
use App\Http\Middleware\Mcp\SyncMcpPassportScopesMiddleware;
use App\Mcp\Servers\ForgeDiagnosticServer;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

// Customer-scoped RFC 9728 protected resource metadata (must precede nested wildcard).
Route::get('/.well-known/oauth-protected-resource/mcp/{client:slug}', [McpOAuthMetadataController::class, 'protectedResource'])
    ->middleware(SubstituteBindings::class)
    ->name('mcp.oauth.protected-resource.client');

Route::get('/.well-known/oauth-protected-resource', [McpOAuthMetadataController::class, 'protectedResourceRoot'])
    ->name('mcp.oauth.protected-resource');

Route::get('/.well-known/oauth-protected-resource/{path}', [McpOAuthMetadataController::class, 'protectedResourceNested'])
    ->where('path', '.*')
    ->name('mcp.oauth.protected-resource.nested');

// Controller-backed RFC 8414 authorization-server metadata (zero closures for route:cache).
Route::get('/.well-known/oauth-authorization-server', [McpOAuthMetadataController::class, 'authorizationServer'])
    ->name('mcp.oauth.authorization-server');

Route::get('/.well-known/oauth-authorization-server/{path}', [McpOAuthMetadataController::class, 'authorizationServer'])
    ->where('path', '.*')
    ->name('mcp.oauth.authorization-server.nested');

Route::post('/oauth/register', OAuthRegisterController::class)
    ->middleware('throttle:mcp-dcr')
    ->name('mcp.oauth.register');

Route::post('/oauth/revoke', McpOAuthRevokeController::class)
    ->middleware(['mcp.keys', 'throttle:mcp-dcr'])
    ->name('mcp.oauth.revoke');

Route::get('/oauth/authorize', [McpAuthorizationController::class, 'authorize'])
    ->middleware(['web', 'mcp.keys', SyncMcpPassportScopesMiddleware::class])
    ->name('passport.authorizations.authorize');

$passportWebGuard = config('passport.guard', 'web');

Route::middleware(['web', 'mcp.keys', "auth:{$passportWebGuard}", SyncMcpPassportScopesMiddleware::class])->group(function (): void {
    Route::post('/oauth/authorize', [McpAuthorizationController::class, 'approve'])
        ->name('passport.authorizations.approve');

    Route::delete('/oauth/authorize', [McpAuthorizationController::class, 'deny'])
        ->name('passport.authorizations.deny');
});

Mcp::web('/mcp/{client:slug}', ForgeDiagnosticServer::class)
    ->middleware([
        SubstituteBindings::class,
        'mcp.keys',
        'mcp.enabled',
        'auth:api',
        'mcp.tenant',
        'mcp.track',
        'throttle:mcp-requests',
    ])
    ->name('mcp.client.endpoint');
