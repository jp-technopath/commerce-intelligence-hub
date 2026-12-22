<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\Integration;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Tests\TestCase;

class McpLaravelCloudReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_oauth_authorize_preserves_intended_url_across_google_login_and_blocks_open_redirects(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        Client::create([
            'name' => 'MCP Diagnostic Sandbox',
            'slug' => 'mcp-diagnostic-sandbox',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
            'is_internal' => true,
            'monitoring_config' => ['is_synthetic_fixture' => true],
        ]);

        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Claude Web',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $challenge = rtrim(strtr(base64_encode(hash('sha256', str_repeat('s', 64), true)), '+/', '-_'), '=');
        $authorizePath = '/oauth/authorize?' . http_build_query([
            'client_id' => $reg->json('client_id'),
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'response_type' => 'code',
            'scope' => 'mcp:use mcp:client:mcp-diagnostic-sandbox',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'st-1',
        ]);

        $this->get($authorizePath)
            ->assertRedirect(route('login'));

        config([
            'google.client_id' => 'test-google-client-id',
            'google.client_secret' => 'test-google-secret',
            'google.redirect_uri' => 'http://localhost/google/oauth/callback',
            'google.scopes' => ['openid', 'email', 'profile'],
        ]);

        $googleResp = $this->get(route('google.login'));
        $googleResp->assertStatus(302);
        parse_str((string) parse_url((string) $googleResp->headers->get('Location'), PHP_URL_QUERY), $googleQuery);
        $statePayload = json_decode(base64_decode((string) ($googleQuery['state'] ?? '')), true);

        $this->assertSame('login', $statePayload['purpose'] ?? null);
        $this->assertStringStartsWith('/oauth/authorize?', (string) ($statePayload['redirect_to'] ?? ''));

        $evilRedirectResp = $this->withSession(['url.intended' => 'https://evil.example/phish'])
            ->get(route('google.login'));
        parse_str((string) parse_url((string) $evilRedirectResp->headers->get('Location'), PHP_URL_QUERY), $evilQuery);
        $evilState = json_decode(base64_decode((string) ($evilQuery['state'] ?? '')), true);
        $this->assertSame('/admin', $evilState['redirect_to'] ?? null);
    }

    public function test_provision_diagnostic_sandbox_requires_confirmation_provisions_isolated_sandboxes_and_cleans_up(): void
    {
        config([
            'app.env' => 'production',
            'mcp.allow_external_customers' => false,
        ]);

        $this->artisan('mcp:provision-diagnostic-sandbox')
            ->assertExitCode(1);

        $operator = User::factory()->create([
            'name' => 'Controlled Validator',
            'email' => 'validator@technopath.co',
            'is_admin' => false,
        ]);

        $this->artisan('mcp:provision-diagnostic-sandbox', [
            '--operator-email' => [$operator->email],
            '--with-secondary-sandbox' => true,
            '--confirm-isolated-sandbox' => true,
        ])->assertSuccessful();

        $primary = Client::where('slug', 'mcp-diagnostic-sandbox')->firstOrFail();
        $secondary = Client::where('slug', 'mcp-diagnostic-sandbox-b')->firstOrFail();

        $this->assertTrue($primary->isInternal());
        $this->assertTrue($secondary->isInternal());
        $this->assertTrue($primary->isMcpEnabled());
        $this->assertTrue($secondary->isMcpEnabled());
        $this->assertFalse(Client::query()->external()->where('id', $primary->id)->exists());
        $this->assertFalse(Client::query()->external()->where('id', $secondary->id)->exists());
        $this->assertSame(0, $primary->integrations()->count());

        $customerAdminRoleId = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->value('id');
        $this->assertDatabaseHas('user_role_assignments', [
            'user_id' => $operator->id,
            'role_id' => $customerAdminRoleId,
            'client_id' => $primary->id,
            'is_active' => true,
        ]);

        // Seed an OAuth token for primary sandbox to verify cleanup revokes tokens + disables MCP.
        $oauthClient = PassportClient::create([
            'name' => 'Cleanup Test Client',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ]);

        Token::create([
            'id' => str_repeat('t', 40),
            'user_id' => $operator->id,
            'client_id' => $oauthClient->id,
            'scopes' => ['mcp:use', 'mcp:client:mcp-diagnostic-sandbox'],
            'revoked' => false,
            'expires_at' => now()->addHour(),
        ]);

        $this->artisan('mcp:provision-diagnostic-sandbox', [
            '--confirm-isolated-sandbox' => true,
            '--cleanup' => true,
        ])->assertSuccessful();

        $primary->refresh();
        $secondary->refresh();

        $this->assertFalse($primary->isMcpEnabled());
        $this->assertFalse($secondary->isMcpEnabled());
        $this->assertDatabaseHas('oauth_access_tokens', [
            'id' => str_repeat('t', 40),
            'revoked' => true,
        ]);
        $this->assertDatabaseHas('user_role_assignments', [
            'user_id' => $operator->id,
            'client_id' => $primary->id,
            'is_active' => false,
        ]);
    }

    public function test_external_customer_and_integrated_client_hard_lock_blocks_mcp_even_if_flag_is_set(): void
    {
        config([
            'app.env' => 'production',
            'mcp.allow_external_customers' => false,
        ]);

        $externalClient = Client::create([
            'name' => 'Real Customer Corp',
            'slug' => 'real-customer-corp',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
        ]);

        $integratedInternal = Client::create([
            'name' => 'Integrated Internal Client',
            'slug' => 'integrated-internal',
            'status' => ClientStatus::Active->value,
            'is_internal' => true,
            'monitoring_config' => ['is_synthetic_fixture' => true],
            'mcp_enabled' => true,
        ]);

        Integration::create([
            'client_id' => $integratedInternal->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
        ]);

        $this->assertFalse($externalClient->isMcpEnabled());
        $this->assertFalse($integratedInternal->isMcpEnabled());

        $this->getJson('/.well-known/oauth-protected-resource/mcp/real-customer-corp')
            ->assertStatus(403);
        $this->getJson('/.well-known/oauth-protected-resource/mcp/integrated-internal')
            ->assertStatus(403);

        // Unauthenticated MCP requests fail closed at auth:api (401), and EnsureClientMcpEnabledMiddleware fails closed with 403.
        $this->postJson('/mcp/real-customer-corp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ])->assertStatus(401);

        $this->postJson('/mcp/integrated-internal', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ])->assertStatus(401);

        $middleware = app(\App\Http\Middleware\Mcp\EnsureClientMcpEnabledMiddleware::class);
        foreach ([$externalClient, $integratedInternal] as $blockedClient) {
            $req = \Illuminate\Http\Request::create("/mcp/{$blockedClient->slug}", 'POST', [], [], [], [], json_encode([
                'jsonrpc' => '2.0',
                'id' => 99,
                'method' => 'initialize',
            ]) ?: '');
            $req->setRouteResolver(function () use ($blockedClient, $req) {
                $route = new \Illuminate\Routing\Route(['POST'], '/mcp/{client}', []);
                $route->bind($req);
                $route->setParameter('client', $blockedClient);

                return $route;
            });

            $resp = $middleware->handle($req, static fn () => response()->json(['ok' => true]));
            $this->assertSame(403, $resp->getStatusCode());
        }

        $this->artisan('mcp:client-access', [
            'client' => $externalClient->slug,
            '--enable' => true,
        ])->assertExitCode(1);

        $this->artisan('mcp:client-access', [
            'client' => $integratedInternal->slug,
            '--enable' => true,
        ])->assertExitCode(1);
    }

    public function test_base64_passport_keys_decode_cleanly_and_missing_keys_fail_closed_with_503(): void
    {
        $keyPair = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($keyPair);
        openssl_pkey_export($keyPair, $privatePem);
        $details = openssl_pkey_get_details($keyPair);
        $publicPem = $details['key'];

        $origPriv = getenv('PASSPORT_PRIVATE_KEY');
        $origPub = getenv('PASSPORT_PUBLIC_KEY');

        try {
            putenv('PASSPORT_PRIVATE_KEY=base64:' . base64_encode($privatePem));
            putenv('PASSPORT_PUBLIC_KEY=base64:' . base64_encode($publicPem));

            $loaded = require config_path('passport.php');
            $this->assertSame(trim($privatePem), trim((string) $loaded['private_key']));
            $this->assertSame(trim($publicPem), trim((string) $loaded['public_key']));

            config([
                'passport.private_key' => $loaded['private_key'],
                'passport.public_key' => $loaded['public_key'],
            ]);

            $this->artisan('mcp:verify-phase1-status --json')
                ->assertSuccessful();
        } finally {
            putenv($origPriv === false ? 'PASSPORT_PRIVATE_KEY' : "PASSPORT_PRIVATE_KEY={$origPriv}");
            putenv($origPub === false ? 'PASSPORT_PUBLIC_KEY' : "PASSPORT_PUBLIC_KEY={$origPub}");
        }

        // Now simulate missing keys in Laravel Cloud before env vars are set.
        Client::create([
            'name' => 'MCP Diagnostic Sandbox',
            'slug' => 'mcp-diagnostic-sandbox',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
            'is_internal' => true,
            'monitoring_config' => ['is_synthetic_fixture' => true],
        ]);

        config([
            'passport.private_key' => null,
            'passport.public_key' => null,
        ]);
        Passport::loadKeysFrom(sys_get_temp_dir() . '/forge-missing-passport-keys-' . uniqid('', true));

        try {
            $this->getJson('/oauth/authorize')->assertStatus(503)->assertJsonPath('error', 'temporarily_unavailable');
            $this->postJson('/oauth/token', [])->assertStatus(503)->assertJsonPath('error', 'temporarily_unavailable');
            $this->postJson('/mcp/mcp-diagnostic-sandbox', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
                ->assertStatus(503)
                ->assertJsonPath('error.code', -32005);

            // Existing Forge web login & health endpoints remain completely unaffected.
            $this->get('/up')->assertStatus(200);
            $this->get('/login')->assertRedirect('/admin/login');
            $this->get('/admin/login')->assertStatus(200);
        } finally {
            Passport::loadKeysFrom(storage_path());
        }
    }

    public function test_phase1_migrations_support_clean_rollback_and_re_migration_preserving_existing_clients(): void
    {
        $existingId = DB::table('clients')->insertGetId([
            'name' => 'Transparts Legacy Customer',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('migrate:rollback', ['--step' => 12, '--no-interaction' => true])
            ->assertSuccessful();

        foreach ([
            'oauth_auth_codes',
            'oauth_access_tokens',
            'oauth_refresh_tokens',
            'oauth_clients',
            'oauth_device_codes',
            'mcp_audit_logs',
            'mcp_usage_daily_rollups',
            'client_mcp_configurations',
            'mcp_content_proposals',
            'mcp_operational_controls',
        ] as $table) {
            $this->assertFalse(Schema::hasTable($table), "Expected {$table} to be dropped on rollback.");
        }

        foreach (['slug', 'mcp_enabled', 'mcp_pilot_approved', 'mcp_proposals_enabled', 'mcp_writes_enabled', 'mcp_disabled_at', 'mcp_disabled_reason'] as $col) {
            $this->assertFalse(Schema::hasColumn('clients', $col), "Expected clients.{$col} to be dropped on rollback.");
        }

        $this->assertDatabaseHas('clients', [
            'id' => $existingId,
            'name' => 'Transparts Legacy Customer',
        ]);

        // Re-run all Phase 1, Phase 2 & Phase 3 migrations against the intact legacy clients table.
        $this->artisan('migrate', ['--no-interaction' => true])
            ->assertSuccessful();

        foreach (['slug', 'mcp_enabled', 'mcp_pilot_approved', 'mcp_proposals_enabled', 'mcp_writes_enabled', 'mcp_disabled_at', 'mcp_disabled_reason'] as $col) {
            $this->assertTrue(Schema::hasColumn('clients', $col));
        }
        $this->assertTrue(Schema::hasTable('mcp_content_proposals'));

        $row = DB::table('clients')->where('id', $existingId)->first();
        $this->assertSame('transparts-legacy-customer', $row->slug);
        $this->assertSame(0, (int) $row->mcp_enabled);
    }

    public function test_verify_phase1_status_command_emits_structured_non_sensitive_json(): void
    {
        $operator = User::factory()->create([
            'name' => 'Diagnostic Operator',
            'email' => 'diag.operator@technopath.co',
        ]);

        $this->artisan('mcp:provision-diagnostic-sandbox', [
            '--operator-email' => [$operator->email],
            '--confirm-isolated-sandbox' => true,
        ])->assertSuccessful();

        $exitCode = Artisan::call('mcp:verify-phase1-status', ['--json' => true]);
        $this->assertSame(0, $exitCode);

        $output = Artisan::output();
        $decoded = json_decode($output, true);

        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['invariants_passed']);
        $this->assertSame(0, $decoded['tenant_isolation']['external_or_integrated_mcp_enabled_count']);
        $this->assertTrue($decoded['sandbox']['exists']);
        $this->assertTrue($decoded['sandbox']['excluded_from_external_scope']);
        $this->assertSame(0, $decoded['sandbox']['integrations_count']);
        $this->assertStringNotContainsString($operator->email, $output);
    }
}
