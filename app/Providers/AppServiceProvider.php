<?php

namespace App\Providers;

use App\Contracts\ComputeEngineClient;
use App\Contracts\WorkerIdentityVerifier;
use App\Models\Client;
use App\Models\ClientMeeting;
use App\Models\DevelopmentRequest;
use App\Models\Deployment;
use App\Models\Finding;
use App\Models\Integration;
use App\Models\Permission;
use App\Models\Project;
use App\Models\ProjectEnvironmentMapping;
use App\Models\Role;
use App\Models\User;
use App\Observers\FindingObserver;
use App\Policies\ClientMeetingPolicy;
use App\Policies\ClientPolicy;
use App\Policies\DevelopmentRequestPolicy;
use App\Policies\DeploymentPolicy;
use App\Policies\FindingPolicy;
use App\Policies\IntegrationPolicy;
use App\Policies\PermissionPolicy;
use App\Policies\ProjectEnvironmentMappingPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\RolePolicy;
use App\Policies\UserPolicy;
use App\Services\GoogleComputeEngineClient;
use App\Services\GoogleWorkerIdentityVerifier;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ComputeEngineClient::class, GoogleComputeEngineClient::class);
        $this->app->singleton(WorkerIdentityVerifier::class, GoogleWorkerIdentityVerifier::class);
        $this->app->singleton(\App\Services\PM\ProjectManagementProvider::class, \App\Services\PM\Providers\JiraProvider::class);

        // Request/job-scoped dashboard and identity caches (never leaked across HTTP requests or queue jobs)
        $this->app->scoped(\App\Support\CommerceCurrency::class);
        $this->app->scoped(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class);
        $this->app->scoped(\App\Services\Intelligence\DataQualification\FindingFreshnessService::class);
        $this->app->scoped(\App\Services\Intelligence\InitiativeAggregationService::class);
        $this->app->scoped(\App\Services\Intelligence\FindingDashboardCacheService::class);

        // Configure Passport static flags before PassportServiceProvider::boot() registers routes.
        \Laravel\Passport\Passport::$deviceCodeGrantEnabled = false;
        \Laravel\Passport\Passport::$registersJsonApiRoutes = false;
        \Laravel\Passport\Passport::$validateKeyPermissions = false;

        // Enforce single-customer binding and active authorization on every Passport access & refresh issuance.
        $this->app->singleton(
            \Laravel\Passport\Bridge\AccessTokenRepository::class,
            \App\Services\Mcp\OAuth\McpBridgeAccessTokenRepository::class,
        );
    }

    public function boot(): void
    {
        \Laravel\Passport\Passport::tokensExpireIn(now()->addMinutes((int) config('mcp.access_token_ttl_minutes', 60)));
        \Laravel\Passport\Passport::refreshTokensExpireIn(now()->addDays((int) config('mcp.refresh_token_ttl_days', 14)));

        \Illuminate\Support\Facades\RateLimiter::for('mcp-requests', function (\Illuminate\Http\Request $request) {
            $user = $request->user('api') ?? $request->user();
            $routeClient = $request->attributes->get('mcp_client') ?? $request->route('client');
            $client = $routeClient instanceof Client
                ? $routeClient
                : (is_string($routeClient) && $routeClient !== '' ? Client::where('slug', $routeClient)->first() : null);
            $key = ($user?->id ?? $request->ip()) . '|' . ($client?->id ?? 'global');

            $body = json_decode((string) $request->getContent(), true);
            $method = is_array($body) && is_string($body['method'] ?? null) ? $body['method'] : null;

            if ($method === 'tools/call') {
                return \Illuminate\Cache\RateLimiting\Limit::perMinute((int) config('mcp.rate_limits.requests_per_minute', 60))
                    ->by("tools|{$key}");
            }

            return \Illuminate\Cache\RateLimiting\Limit::perMinute((int) config('mcp.rate_limits.protocol_per_minute', 120))
                ->by("proto|{$key}");
        });

        \Illuminate\Support\Facades\RateLimiter::for('mcp-dcr', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute((int) config('mcp.rate_limits.dcr_per_minute', 10))
                ->by((string) $request->ip());
        });

        \Illuminate\Support\Facades\Auth::resolved(function ($auth): void {
            $auth->extend('passport_bearer', function ($app, $name, array $config) use ($auth) {
                $guard = new \App\Services\Mcp\OAuth\StatelessPassportGuard(
                    $app->make(\League\OAuth2\Server\ResourceServer::class),
                    new \Laravel\Passport\PassportUserProvider(
                        $auth->createUserProvider($config['provider']),
                        $config['provider'],
                    ),
                    $app->make(\Laravel\Passport\ClientRepository::class),
                    $app->make('encrypter'),
                    $app->make('request'),
                );

                $app->refresh('request', $guard, 'setRequest');

                return $guard;
            });
        });

        \Laravel\Passport\Passport::tokensCan([
            \App\Services\Mcp\McpAuthorizationService::SCOPE_USE => 'Use Forge MCP server',
        ]);

        if (! $this->app->runningInConsole()) {
            app(\App\Services\Mcp\McpScopeRegistrar::class)->sync();
        }

        $flushRequestCaches = function (): void {
            \App\Support\CommerceCurrency::clearCache();
            \App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::clearCache();
            if ($this->app->bound(\App\Services\Intelligence\DataQualification\FindingFreshnessService::class)) {
                $this->app->make(\App\Services\Intelligence\DataQualification\FindingFreshnessService::class)->flushCache();
            }
            if ($this->app->bound(\App\Services\Intelligence\InitiativeAggregationService::class)) {
                $this->app->make(\App\Services\Intelligence\InitiativeAggregationService::class)->flushRequestCache();
            }
            if ($this->app->bound(\App\Services\Intelligence\FindingDashboardCacheService::class)) {
                $this->app->make(\App\Services\Intelligence\FindingDashboardCacheService::class)->flushRequestMemo();
            }
        };

        $this->app->terminating($flushRequestCaches);
        Queue::before($flushRequestCaches);
        Queue::after($flushRequestCaches);
        Queue::failing($flushRequestCaches);

        Finding::observe(FindingObserver::class);

        $invalidateForClientAfterCommit = static function (?int $clientId): void {
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($clientId): void {
                app(\App\Services\Intelligence\FindingDashboardCacheService::class)->invalidateForClient($clientId);
            });
        };

        $clientListener = static function (Client $client) use ($invalidateForClientAfterCommit): void {
            $invalidateForClientAfterCommit($client->id ? (int) $client->id : null);
        };
        Client::saved($clientListener);
        Client::deleted($clientListener);

        $configListener = static function (\App\Models\ClientFindingConfiguration $config) use ($invalidateForClientAfterCommit): void {
            $invalidateForClientAfterCommit($config->client_id ? (int) $config->client_id : null);
        };
        \App\Models\ClientFindingConfiguration::saved($configListener);
        \App\Models\ClientFindingConfiguration::deleted($configListener);

        $outcomeListener = static function (\App\Models\RecommendationOutcome $outcome) use ($invalidateForClientAfterCommit): void {
            $clientId = $outcome->finding?->client_id
                ?? ($outcome->finding_id ? Finding::whereKey($outcome->finding_id)->value('client_id') : null);
            $invalidateForClientAfterCommit($clientId ? (int) $clientId : null);
        };
        \App\Models\RecommendationOutcome::saved($outcomeListener);
        \App\Models\RecommendationOutcome::deleted($outcomeListener);

        // Explicit Policy Registrations
        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(ProjectEnvironmentMapping::class, ProjectEnvironmentMappingPolicy::class);
        Gate::policy(Finding::class, FindingPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Permission::class, PermissionPolicy::class);
        Gate::policy(Deployment::class, DeploymentPolicy::class);
        Gate::policy(Integration::class, IntegrationPolicy::class);
        Gate::policy(ClientMeeting::class, ClientMeetingPolicy::class);
        Gate::policy(DevelopmentRequest::class, DevelopmentRequestPolicy::class);

        // Bypass non-MCP permission checks for explicit Super Admins only.
        // Global administrative privileges must NEVER override MCP customer isolation,
        // approval separation, or write/publication governance.
        Gate::before(function ($user, string $ability, array $arguments = []) {
            if (str_starts_with($ability, 'mcp.')) {
                if (! $user instanceof User) {
                    return false;
                }

                $clientArg = $arguments[0] ?? null;
                $clientId = $clientArg instanceof Client
                    ? (int) $clientArg->id
                    : (is_numeric($clientArg) ? (int) $clientArg : null);

                return $user->hasPermission($ability, $clientId);
            }

            return $user instanceof User && $user->isSuperAdmin() ? true : null;
        });

        // Register dynamic gates for permissions with optional scope arguments
        try {
            if ($this->app->runningInConsole() === false || Schema::hasTable('permissions')) {
                $permissions = Permission::all();
                foreach ($permissions as $permission) {
                    Gate::define($permission->name, function ($user, ?int $clientId = null, ?int $projectId = null) use ($permission) {
                        return $user->hasPermission($permission->name, $clientId, $projectId);
                    });
                }
            }
        } catch (\Throwable $e) {
            // Safeguard against a missing database, missing tables, or connection errors
            // during image builds, migrations, and other early bootstrap commands.
        }
    }
}
