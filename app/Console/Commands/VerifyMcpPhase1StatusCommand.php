<?php

namespace App\Console\Commands;

use App\Http\Middleware\Mcp\EnsurePassportKeysConfiguredMiddleware;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\UserRoleAssignment;
use App\Services\Mcp\McpUsageTracker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use League\OAuth2\Server\CryptKey;

class VerifyMcpPhase1StatusCommand extends Command
{
    protected $signature = 'mcp:verify-phase1-status
                            {--sandbox-slug=mcp-diagnostic-sandbox : Isolated diagnostic sandbox slug to inspect}
                            {--json : Emit machine-readable JSON summary}';

    protected $description = 'Inspect non-sensitive Phase 1 MCP readiness, tenant isolation invariants, Passport keys, OAuth platform activity, usage rollups, and existing Forge health.';

    public function handle(McpUsageTracker $tracker): int
    {
        $sandboxSlug = (string) $this->option('sandbox-slug');
        $allowedSandboxes = [
            ProvisionMcpDiagnosticSandboxCommand::PRIMARY_SLUG,
            ProvisionMcpDiagnosticSandboxCommand::SECONDARY_SLUG,
        ];

        $requiredTables = [
            'oauth_auth_codes',
            'oauth_access_tokens',
            'oauth_refresh_tokens',
            'oauth_clients',
            'oauth_device_codes',
            'mcp_audit_logs',
            'mcp_usage_daily_rollups',
        ];

        $tablesPresent = [];
        foreach ($requiredTables as $table) {
            $tablesPresent[$table] = Schema::hasTable($table);
        }

        $clientColumnsPresent = [
            'slug' => Schema::hasColumn('clients', 'slug'),
            'mcp_enabled' => Schema::hasColumn('clients', 'mcp_enabled'),
            'mcp_disabled_at' => Schema::hasColumn('clients', 'mcp_disabled_at'),
            'mcp_disabled_reason' => Schema::hasColumn('clients', 'mcp_disabled_reason'),
        ];

        $passportStatus = $this->checkPassportKeys();

        $externalOrIntegratedEnabledCount = 0;
        if ($clientColumnsPresent['mcp_enabled']) {
            $enabledClients = Client::query()->where('mcp_enabled', true)->get();
            foreach ($enabledClients as $enabledClient) {
                $inExternalScope = Client::query()->external()->where('id', $enabledClient->id)->exists();
                $hasIntegrations = $enabledClient->integrations()->exists();
                if ($enabledClient->isApprovedMcpPilot()) {
                    continue;
                }
                if ($inExternalScope || ! $enabledClient->isInternal() || $hasIntegrations || ! in_array((string) $enabledClient->slug, $allowedSandboxes, true)) {
                    $externalOrIntegratedEnabledCount++;
                }
            }
        }

        $sandbox = $clientColumnsPresent['slug']
            ? Client::query()->where('slug', $sandboxSlug)->first()
            : null;

        $sandboxStatus = [
            'slug' => $sandboxSlug,
            'exists' => $sandbox !== null,
            'is_internal' => $sandbox ? $sandbox->isInternal() : false,
            'is_mcp_enabled' => $sandbox && $clientColumnsPresent['mcp_enabled'] ? $sandbox->isMcpEnabled() : false,
            'excluded_from_external_scope' => $sandbox
                ? ! Client::query()->external()->where('id', $sandbox->id)->exists()
                : false,
            'integrations_count' => $sandbox ? $sandbox->integrations()->count() : 0,
            'commerce_orders_count' => ($sandbox && Schema::hasTable('commerce_orders'))
                ? DB::table('commerce_orders')->where('client_id', $sandbox->id)->count()
                : 0,
            'active_operator_assignments' => $sandbox
                ? UserRoleAssignment::query()->where('client_id', $sandbox->id)->currentlyActive()->count()
                : 0,
        ];

        $oauthStats = $this->collectOAuthStats($tablesPresent['oauth_clients'], $tablesPresent['oauth_access_tokens'], $tablesPresent['oauth_refresh_tokens']);
        $usageSummary = $sandbox && $tablesPresent['mcp_usage_daily_rollups']
            ? $tracker->summarizeForClient($sandbox, 30)
            : [
                'window_days' => 30,
                'total_invocations' => 0,
                'total_successes' => 0,
                'total_errors' => 0,
                'total_duration_ms' => 0,
                'total_request_bytes' => 0,
                'total_response_bytes' => 0,
                'by_tool' => [],
                'by_user' => [],
            ];

        // Omit user names from diagnostic status JSON to guarantee zero PII output.
        $usageSummary['by_user'] = array_map(
            static fn (array $row): array => [
                'user_id' => $row['user_id'],
                'invocations' => $row['invocations'],
                'successes' => $row['successes'],
                'errors' => $row['errors'],
            ],
            $usageSummary['by_user'],
        );

        $auditCounts = [
            'by_event_type' => [],
            'by_status' => [],
        ];
        if ($tablesPresent['mcp_audit_logs']) {
            $auditCounts['by_event_type'] = McpAuditLog::query()
                ->select('event_type', DB::raw('COUNT(*) as total'))
                ->groupBy('event_type')
                ->pluck('total', 'event_type')
                ->map(static fn ($v): int => (int) $v)
                ->all();

            $auditCounts['by_status'] = McpAuditLog::query()
                ->select('status', DB::raw('COUNT(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(static fn ($v): int => (int) $v)
                ->all();
        }

        $forgeHealth = [
            'roles_count' => Schema::hasTable('roles') ? DB::table('roles')->count() : 0,
            'permissions_count' => Schema::hasTable('permissions') ? DB::table('permissions')->count() : 0,
            'active_integrations_count' => Schema::hasTable('integrations') ? DB::table('integrations')->where('status', 'active')->count() : 0,
            'recent_failed_jobs_1h' => Schema::hasTable('failed_jobs')
                ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count()
                : 0,
        ];

        $allTablesOk = ! in_array(false, $tablesPresent, true);
        $allColumnsOk = ! in_array(false, $clientColumnsPresent, true);
        $invariantsPassed = $allTablesOk
            && $allColumnsOk
            && $passportStatus['loadable']
            && $externalOrIntegratedEnabledCount === 0
            && ($sandboxStatus['exists'] === false || (
                $sandboxStatus['is_internal']
                && $sandboxStatus['excluded_from_external_scope']
                && $sandboxStatus['integrations_count'] === 0
                && $sandboxStatus['commerce_orders_count'] === 0
            ));

        $payload = [
            'invariants_passed' => $invariantsPassed,
            'schema' => [
                'tables_present' => $tablesPresent,
                'phase2_tables_present' => [
                    'client_mcp_configurations' => Schema::hasTable('client_mcp_configurations'),
                ],
                'clients_columns_present' => $clientColumnsPresent,
            ],
            'passport' => $passportStatus,
            'tenant_isolation' => [
                'allow_external_customers' => (bool) config('mcp.allow_external_customers', false),
                'approved_pilot_client_slugs' => array_values((array) config('mcp.approved_pilot_client_slugs', [])),
                'external_or_integrated_mcp_enabled_count' => $externalOrIntegratedEnabledCount,
            ],
            'sandbox' => $sandboxStatus,
            'oauth' => $oauthStats,
            'usage_summary_30d' => $usageSummary,
            'audit_counts' => $auditCounts,
            'forge_health' => $forgeHealth,
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

            return $invariantsPassed ? self::SUCCESS : self::FAILURE;
        }

        $this->info('=== Forge MCP Phase 1 Status ===');
        $this->line('Invariants passed: ' . ($invariantsPassed ? 'YES' : 'NO'));
        $this->line('Passport keys loadable: ' . ($passportStatus['loadable'] ? 'YES' : 'NO'));
        $this->line("External/integrated clients with mcp_enabled=true: {$externalOrIntegratedEnabledCount}");
        $this->line("Sandbox [{$sandboxSlug}]: " . ($sandboxStatus['exists'] ? ('exists, mcp_enabled=' . ($sandboxStatus['is_mcp_enabled'] ? 'true' : 'false') . ", integrations={$sandboxStatus['integrations_count']}, orders={$sandboxStatus['commerce_orders_count']}") : 'not provisioned'));
        $this->line('DCR OAuth clients (chatgpt/claude/other): ' . "{$oauthStats['clients_by_platform']['chatgpt']}/{$oauthStats['clients_by_platform']['claude']}/{$oauthStats['clients_by_platform']['other']}");
        $this->line("30d Usage invocations: {$usageSummary['total_invocations']} (success={$usageSummary['total_successes']}, error={$usageSummary['total_errors']})");
        $this->line("Forge health: roles={$forgeHealth['roles_count']}, permissions={$forgeHealth['permissions_count']}, active_integrations={$forgeHealth['active_integrations_count']}, failed_jobs_1h={$forgeHealth['recent_failed_jobs_1h']}");

        return $invariantsPassed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{configured: bool, loadable: bool, error: string|null}
     */
    protected function checkPassportKeys(): array
    {
        if (! EnsurePassportKeysConfiguredMiddleware::keysAreConfigured()) {
            return [
                'configured' => false,
                'loadable' => false,
                'error' => 'Passport private/public keys are not configured.',
            ];
        }

        try {
            $private = (string) (config('passport.private_key') ?: ('file://' . Passport::keyPath('oauth-private.key')));
            $public = (string) (config('passport.public_key') ?: ('file://' . Passport::keyPath('oauth-public.key')));

            $privKey = new CryptKey($private, null, false);
            $pubKey = new CryptKey($public, null, false);

            $privOk = openssl_pkey_get_private($privKey->getKeyContents()) !== false;
            $pubOk = openssl_pkey_get_public($pubKey->getKeyContents()) !== false;

            return [
                'configured' => true,
                'loadable' => $privOk && $pubOk,
                'error' => ($privOk && $pubOk) ? null : 'OpenSSL rejected configured Passport RSA key(s).',
            ];
        } catch (\Throwable $e) {
            return [
                'configured' => true,
                'loadable' => false,
                'error' => get_class($e) . ': ' . $e->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function collectOAuthStats(bool $hasClients, bool $hasAccessTokens, bool $hasRefreshTokens): array
    {
        $clientsByPlatform = [
            'chatgpt' => 0,
            'claude' => 0,
            'other' => 0,
        ];

        if ($hasClients) {
            $rows = DB::table('oauth_clients')->where('revoked', false)->get(['redirect_uris']);
            foreach ($rows as $row) {
                $raw = strtolower((string) ($row->redirect_uris ?? ''));
                if (str_contains($raw, 'chatgpt.com') || str_contains($raw, 'chat.openai.com') || str_contains($raw, 'platform.openai.com')) {
                    $clientsByPlatform['chatgpt']++;
                } elseif (str_contains($raw, 'claude.ai') || str_contains($raw, 'claude.com') || str_contains($raw, 'claude://')) {
                    $clientsByPlatform['claude']++;
                } else {
                    $clientsByPlatform['other']++;
                }
            }
        }

        return [
            'clients_by_platform' => $clientsByPlatform,
            'access_tokens_active' => $hasAccessTokens ? DB::table('oauth_access_tokens')->where('revoked', false)->count() : 0,
            'access_tokens_revoked' => $hasAccessTokens ? DB::table('oauth_access_tokens')->where('revoked', true)->count() : 0,
            'refresh_tokens_active' => $hasRefreshTokens ? DB::table('oauth_refresh_tokens')->where('revoked', false)->count() : 0,
            'refresh_tokens_revoked' => $hasRefreshTokens ? DB::table('oauth_refresh_tokens')->where('revoked', true)->count() : 0,
        ];
    }
}
