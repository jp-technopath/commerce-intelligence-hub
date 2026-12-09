<?php

use App\Http\Controllers\GoogleOAuthController;
use App\Http\Controllers\JiraOAuthController;
use Illuminate\Support\Facades\Route;

// Redirect root to the Filament admin panel
Route::get('/', fn () => redirect('/admin'));

Route::get('/login', fn () => redirect('/admin/login'))->name('login');

if (app()->environment('local')) {
    Route::middleware('web')->get('/dev/impersonate/{id}', function ($id) {
        $user = \App\Models\User::findOrFail($id);
        auth()->login($user);
        $redirectUrl = request('redirect', '/admin/findings');
        $query = request()->query();
        unset($query['redirect']);
        $queryString = http_build_query($query);
        if ($queryString) {
            $redirectUrl .= (str_contains($redirectUrl, '?') ? '&' : '?') . $queryString;
        }
        return redirect($redirectUrl);
    });
}

// Google OAuth2 — GA4 authorization flow
// Protected by Filament's auth: only logged-in panel users can initiate
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/google/oauth/ga4/{integration}', [GoogleOAuthController::class, 'redirect'])
        ->name('google.oauth.redirect');

    Route::get('/google/oauth/ga4/{integration}/revoke', [GoogleOAuthController::class, 'revoke'])
        ->name('google.oauth.revoke');
});

// Google Sign-in (unauthenticated users)
Route::get('/google/login', [GoogleOAuthController::class, 'redirectLogin'])
    ->name('google.login');

// Google Workspace connect (authenticated users only)
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/google/workspace/connect', [GoogleOAuthController::class, 'redirectWorkspace'])
        ->name('google.workspace.connect');
    Route::get('/google/workspace/revoke', [GoogleOAuthController::class, 'revokeWorkspace'])
        ->name('google.workspace.revoke');
});

// Google OAuth callback — must be outside auth middleware (Google redirects here unauthenticated)
Route::get('/google/oauth/callback', [GoogleOAuthController::class, 'callback'])
    ->name('google.oauth.callback');

// Jira Workspace connect (authenticated users only)
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/jira/oauth/connect', [JiraOAuthController::class, 'redirect'])
        ->name('jira.oauth.connect');
    Route::get('/jira/oauth/revoke', [JiraOAuthController::class, 'revoke'])
        ->name('jira.oauth.revoke');
});

// Jira OAuth callback — must be outside auth middleware
Route::get('/jira/oauth/callback', [JiraOAuthController::class, 'callback'])
    ->name('jira.oauth.callback');

// Jira Webhooks
Route::post('/api/webhooks/jira', [\App\Http\Controllers\Api\JiraWebhookController::class, 'handle'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
    ->name('api.webhooks.jira');

// Server Public IP diagnostic endpoint
Route::get('/server-ip', function () {
    try {
        $ip = \Illuminate\Support\Facades\Http::timeout(5)->get('https://api.ipify.org')->body();
        return response()->json(['outbound_ip' => trim($ip)]);
    } catch (\Throwable $e) {
        return response()->json(['error' => $e->getMessage()], 500);
    }
});

// Client Findings Configuration Activation / Rollback
Route::middleware(['web', 'auth'])->group(function () {
    Route::post('/clients/{client}/findings-config/{config}/activate', function (\App\Models\Client $client, \App\Models\ClientFindingConfiguration $config) {
        \Illuminate\Support\Facades\Gate::authorize('update', $client);

        if ((int) $config->client_id !== (int) $client->id) {
            abort(403);
        }

        $previousActive = \App\Models\ClientFindingConfiguration::forClient($client->id)
            ->active()
            ->orderByDesc('version')
            ->first();

        $config->activate();

        app(\App\Services\Configuration\ClientConfigurationManager::class)->recordAudit(
            clientId: (int) $client->id,
            integrationId: null,
            actorUserId: auth()->id(),
            configScope: 'client.finding_configuration',
            version: (int) $config->version,
            changedKeys: ['active_configuration_version', 'schema_version'],
            before: [
                'configuration_id' => $previousActive?->id,
                'version'          => $previousActive?->version,
                'schema_version'   => $previousActive?->schema_version,
                'status'           => $previousActive?->status,
            ],
            after: [
                'configuration_id' => $config->id,
                'version'          => $config->version,
                'schema_version'   => $config->schema_version,
                'status'           => \App\Models\ClientFindingConfiguration::STATUS_ACTIVE,
            ],
            source: 'web_config_activate',
            ipAddress: request()->ip(),
        );

        return back();
    })->name('clients.findings-config.activate');

    // Jira Task Attachment & Inline Media Streaming Proxy
    Route::get('/pm/attachments/{workItemKey}/{attachmentId}', [\App\Http\Controllers\PmAttachmentController::class, 'show'])
        ->name('pm.attachments.show');
});

