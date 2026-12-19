<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\ClientConfigurationAudit;
use App\Models\Integration;
use App\Models\McpAuditLog;
use App\Models\McpUsageDailyRollup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Mcp\McpUsageTracker;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpKillSwitchUsageAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected Client $transparts;

    protected Client $otherClient;

    protected User $authorizedUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->transparts = Client::create([
            'name' => 'Transparts Warehouse',
            'slug' => 'transparts',
            'platform_type' => 'adobe_commerce',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
        ]);

        $this->otherClient = Client::create([
            'name' => 'Other Store',
            'slug' => 'other-store',
            'platform_type' => 'shopify',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
        ]);

        Integration::create([
            'client_id' => $this->transparts->id,
            'integration_type' => 'adobe_commerce',
            'credentials_json' => ['base_url' => 'https://staging.transparts.example', 'access_token' => 'DO-NOT-LEAK-TOKEN'],
            'status' => 'active',
        ]);

        $this->authorizedUser = User::factory()->create([
            'name' => 'Kelly Operator',
            'email' => 'kelly@transparts.example',
        ]);

        $role = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();

        UserRoleAssignment::create([
            'user_id' => $this->authorizedUser->id,
            'role_id' => $role->id,
            'client_id' => $this->transparts->id,
            'is_active' => true,
        ]);
    }

    /**
     * @return array{access_token: string, refresh_token: string, oauth_client_id: string}
     */
    protected function issueTokenForUser(User $user, Client $client): array
    {
        $redirect = 'https://claude.ai/api/mcp/auth_callback';
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Claude Test',
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $oauthClientId = (string) $reg->json('client_id');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authResp = $this->actingAs($user)->get('/oauth/authorize?' . http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => "mcp:use mcp:client:{$client->slug}",
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
        ]))->assertStatus(200);

        preg_match('/name="auth_token"\s+value="([^"]+)"/', (string) $authResp->getContent(), $matches);

        $approve = $this->actingAs($user)->post('/oauth/authorize', [
            'auth_token' => $matches[1],
            'forge_client_slug' => $client->slug,
        ])->assertStatus(302);

        parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $query);

        $tokenResp = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ])->assertStatus(200);

        return [
            'access_token' => (string) $tokenResp->json('access_token'),
            'refresh_token' => (string) $tokenResp->json('refresh_token'),
            'oauth_client_id' => $oauthClientId,
        ];
    }

    public function test_unassigned_technopath_email_and_is_admin_fallback_users_cannot_authorize_mcp(): void
    {
        $unassignedStaff = User::factory()->create([
            'email' => 'unassigned@technopath.co',
            'is_admin' => true,
        ]);

        // Confirm legacy helper still evaluates true while MCP strictly fails closed.
        $this->assertTrue($unassignedStaff->isSuperAdmin());

        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $challenge = rtrim(strtr(base64_encode(hash('sha256', str_repeat('a', 64), true)), '+/', '-_'), '=');

        $this->actingAs($unassignedStaff)
            ->get('/oauth/authorize?' . http_build_query([
                'client_id' => $reg->json('client_id'),
                'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
                'response_type' => 'code',
                'scope' => 'mcp:use mcp:client:transparts',
                'code_challenge' => $challenge,
                'code_challenge_method' => 'S256',
                'state' => 's1',
            ]))
            ->assertStatus(403);
    }

    public function test_usage_tracking_audit_redaction_forged_args_and_non_secret_diagnostics(): void
    {
        $grant = $this->issueTokenForUser($this->authorizedUser, $this->transparts);

        // 1. Non-secret connection diagnostics returns integration metadata without secrets.
        $diag = $this->withToken($grant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 11,
                'method' => 'tools/call',
                'params' => ['name' => 'connection_diagnostics', 'arguments' => ['days' => 7]],
            ])
            ->assertStatus(200);

        $rawBody = (string) $diag->getContent();
        $this->assertStringNotContainsString('DO-NOT-LEAK-TOKEN', $rawBody);
        $diag->assertJsonPath('result.structuredContent.integrations_configured.0.integration_type', 'adobe_commerce')
            ->assertJsonPath('result.structuredContent.safety_posture.credentials_exposed', false)
            ->assertJsonPath('result.structuredContent.safety_posture.magento_writes_enabled', false);

        // 2. Ping with secret-like field name ensures PayloadRedactor masks audit parameters.
        $this->withToken($grant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 12,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'ping',
                    'arguments' => [
                        'echo' => 'ok',
                        'password' => 'top-secret-password',
                    ],
                ],
            ])
            ->assertStatus(200);

        $pingAudit = McpAuditLog::query()
            ->where('client_id', $this->transparts->id)
            ->where('tool_name', 'ping')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('[redacted]', $pingAudit->redacted_params_json['password'] ?? null);

        // 3. Forged client_id argument targeting another tenant is blocked with 403.
        $this->withToken($grant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 13,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'ping',
                    'arguments' => ['client_id' => $this->otherClient->id],
                ],
            ])
            ->assertStatus(403);

        // 4. Lightweight daily usage rollups are scoped by customer, user, and tool.
        $summary = app(McpUsageTracker::class)->summarizeForClient($this->transparts, 30);
        $this->assertSame(2, $summary['total_invocations']);
        $this->assertSame(2, $summary['total_successes']);
        $this->assertDatabaseHas('mcp_usage_daily_rollups', [
            'client_id' => $this->transparts->id,
            'user_id' => $this->authorizedUser->id,
            'tool_name' => 'ping',
            'invocation_count' => 1,
        ]);
        $this->assertSame(0, app(McpUsageTracker::class)->summarizeForClient($this->otherClient, 30)['total_invocations']);
    }

    public function test_operational_kill_switch_disables_customer_immediately_via_cli_and_model(): void
    {
        $grant = $this->issueTokenForUser($this->authorizedUser, $this->transparts);

        // Works prior to kill switch.
        $this->withToken($grant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 21,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(200);

        // 1. Toggle off without revoking tokens -> active token immediately blocked with 403 by mcp.enabled.
        $this->artisan('mcp:client-access', [
            'client' => 'transparts',
            '--disable' => true,
            '--reason' => 'Scheduled pause',
        ])->assertSuccessful();

        $this->withToken($grant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 22,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(403);

        // Re-enable -> same non-revoked token immediately resumes working.
        $this->artisan('mcp:client-access', [
            'client' => 'transparts',
            '--enable' => true,
        ])->assertSuccessful();

        $this->withToken($grant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 23,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(200);

        // 2. Toggle off via Artisan CLI operational command with --revoke-tokens -> revokes Bearer + Refresh tokens.
        $this->artisan('mcp:client-access', [
            'client' => 'transparts',
            '--disable' => true,
            '--revoke-tokens' => true,
            '--reason' => 'Emergency maintenance',
        ])->assertSuccessful();

        $this->transparts->refresh();
        $this->assertFalse($this->transparts->mcp_enabled);
        $this->assertSame('Emergency maintenance', $this->transparts->mcp_disabled_reason);

        // Immediate block on MCP endpoint (401 revoked token), discovery (403), and refresh (400).
        $this->withToken($grant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 24,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(401);

        $this->getJson('/.well-known/oauth-protected-resource/mcp/transparts')->assertStatus(403);

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $grant['refresh_token'],
            'client_id' => $grant['oauth_client_id'],
        ])->assertStatus(400);

        $this->assertDatabaseHas('client_configuration_audits', [
            'client_id' => $this->transparts->id,
            'config_scope' => 'client.mcp_access',
        ]);
    }
}
