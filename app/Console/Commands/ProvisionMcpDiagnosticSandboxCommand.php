<?php

namespace App\Console\Commands;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpScopeRegistrar;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProvisionMcpDiagnosticSandboxCommand extends Command
{
    public const PRIMARY_SLUG = 'mcp-diagnostic-sandbox';

    public const SECONDARY_SLUG = 'mcp-diagnostic-sandbox-b';

    protected $signature = 'mcp:provision-diagnostic-sandbox
                            {--operator-email=* : Authorized operator email(s) to grant customer_admin on the isolated sandbox}
                            {--with-secondary-sandbox : Also provision mcp-diagnostic-sandbox-b for live multi-customer token isolation testing}
                            {--confirm-isolated-sandbox : Explicit confirmation required}
                            {--cleanup : Disable MCP on diagnostic sandboxes, revoke sandbox OAuth tokens, and deactivate sandbox role assignments}';

    protected $description = 'Provision or clean up an isolated synthetic diagnostic MCP workspace for controlled Phase 1 validation without exposing production customer records or integrations.';

    public function handle(McpAuthorizationService $authorization, McpScopeRegistrar $scopeRegistrar): int
    {
        if (! (bool) $this->option('confirm-isolated-sandbox')) {
            $this->error('Explicit confirmation is required. Re-run with --confirm-isolated-sandbox.');

            return self::FAILURE;
        }

        $sandboxSlugs = [self::PRIMARY_SLUG, self::SECONDARY_SLUG];

        if ((bool) $this->option('cleanup')) {
            return $this->runCleanup($authorization, $scopeRegistrar, $sandboxSlugs);
        }

        $this->callSilently('db:seed', [
            '--class' => RolesAndPermissionsSeeder::class,
            '--force' => true,
        ]);

        $primary = $this->upsertSandbox(self::PRIMARY_SLUG, 'MCP Diagnostic Sandbox', 'Primary isolated diagnostic MCP workspace for Phase 1 validation. Zero integrations and zero customer PII.');
        $provisioned = [$primary];

        if ((bool) $this->option('with-secondary-sandbox')) {
            $provisioned[] = $this->upsertSandbox(self::SECONDARY_SLUG, 'MCP Diagnostic Sandbox B', 'Secondary isolated diagnostic MCP workspace for live multi-customer OAuth isolation testing. Zero integrations and zero customer PII.');
        }

        foreach ($provisioned as $sandbox) {
            if ($sandbox->integrations()->exists()) {
                $authorization->setClientMcpAccess($sandbox, false, null, 'Blocked: sandbox unexpectedly has integrations', true);
                $this->error("Safety violation: diagnostic sandbox [{$sandbox->slug}] has integration rows. MCP has been disabled.");

                return self::FAILURE;
            }

            if (Schema::hasTable('commerce_orders') && DB::table('commerce_orders')->where('client_id', $sandbox->id)->exists()) {
                $authorization->setClientMcpAccess($sandbox, false, null, 'Blocked: sandbox unexpectedly has commerce_orders', true);
                $this->error("Safety violation: diagnostic sandbox [{$sandbox->slug}] has commerce_orders rows. MCP has been disabled.");

                return self::FAILURE;
            }
        }

        $emails = collect($this->option('operator-email'))
            ->map(static fn ($email): string => strtolower(trim((string) $email)))
            ->filter(static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values();

        $customerAdminRole = Role::query()->where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();
        $assignedOperators = 0;

        foreach ($emails as $email) {
            $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
            if (! $user) {
                $this->warn("Skipping unknown operator [{$email}]; user must exist in Forge first.");
                continue;
            }

            foreach ($provisioned as $sandbox) {
                UserRoleAssignment::query()->updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'role_id' => $customerAdminRole->id,
                        'client_id' => $sandbox->id,
                    ],
                    [
                        'is_active' => true,
                        'expires_at' => null,
                        'notes' => 'Phase 1 isolated diagnostic sandbox operator assignment.',
                    ],
                );
            }

            $assignedOperators++;
        }

        $scopeRegistrar->sync();

        if (! $this->assertNoNonSandboxClientsEnabled($sandboxSlugs)) {
            return self::FAILURE;
        }

        $slugList = implode(', ', array_map(static fn (Client $c): string => (string) $c->slug, $provisioned));
        $this->info("Isolated diagnostic MCP sandbox ready: {$slugList}. Operators assigned: {$assignedOperators}. Non-sandbox MCP clients enabled: 0.");

        return self::SUCCESS;
    }

    protected function upsertSandbox(string $slug, string $name, string $notes): Client
    {
        return Client::query()->updateOrCreate(
            ['slug' => $slug],
            [
                'name' => $name,
                'industry' => 'Diagnostic Sandbox',
                'platform_type' => 'synthetic_sandbox',
                'status' => ClientStatus::Active->value,
                'mcp_enabled' => true,
                'mcp_disabled_at' => null,
                'mcp_disabled_reason' => null,
                'is_internal' => true,
                'monitoring_config' => ['is_synthetic_fixture' => true],
                'notes' => $notes,
            ],
        );
    }

    /**
     * @param  list<string>  $sandboxSlugs
     */
    protected function runCleanup(
        McpAuthorizationService $authorization,
        McpScopeRegistrar $scopeRegistrar,
        array $sandboxSlugs,
    ): int {
        $sandboxes = Client::query()->whereIn('slug', $sandboxSlugs)->get();
        $totalRevoked = 0;

        foreach ($sandboxes as $sandbox) {
            $totalRevoked += $authorization->setClientMcpAccess(
                client: $sandbox,
                enabled: false,
                actor: null,
                reason: 'Phase 1 validation cleanup',
                revokeTokens: true,
            );

            UserRoleAssignment::query()
                ->where('client_id', $sandbox->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);
        }

        $scopeRegistrar->sync();

        if (! $this->assertNoNonSandboxClientsEnabled($sandboxSlugs)) {
            return self::FAILURE;
        }

        $this->info("Cleaned up {$sandboxes->count()} diagnostic sandbox(es). Revoked {$totalRevoked} OAuth token(s). Non-sandbox MCP clients enabled: 0.");

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $sandboxSlugs
     */
    protected function assertNoNonSandboxClientsEnabled(array $sandboxSlugs): bool
    {
        $unexpectedCount = Client::query()
            ->whereNotIn('slug', $sandboxSlugs)
            ->where('mcp_enabled', true)
            ->count();

        if ($unexpectedCount > 0) {
            $this->error("Safety assertion failed: {$unexpectedCount} non-sandbox client(s) have mcp_enabled = true.");

            return false;
        }

        return true;
    }
}
