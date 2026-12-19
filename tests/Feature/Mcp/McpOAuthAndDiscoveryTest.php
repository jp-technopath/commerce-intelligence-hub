<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpOAuthAndDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected Client $transparts;

    protected Client $disabledClient;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->transparts = Client::create([
            'name' => 'Transparts Warehouse',
            'slug' => 'transparts',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
        ]);

        $this->disabledClient = Client::create([
            'name' => 'Disabled Workspace',
            'slug' => 'disabled-ws',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => false,
        ]);

        $this->user = User::factory()->create(['email' => 'kelly@transpartswarehouse.com']);
        $role = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();

        UserRoleAssignment::create([
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'client_id' => $this->transparts->id,
            'is_active' => true,
        ]);
    }

    public function test_unauthenticated_mcp_request_returns_401_with_protected_resource_header(): void
    {
        $response = $this->postJson('/mcp/transparts', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ]);

        $response->assertStatus(401);
        $header = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('Bearer realm="mcp"', $header);
        $this->assertStringContainsString('resource_metadata="', $header);
        $this->assertStringContainsString('.well-known/oauth-protected-resource/mcp/transparts', $header);
    }

    public function test_protected_resource_metadata_is_customer_bound_and_respects_kill_switch(): void
    {
        $enabledResp = $this->getJson('/.well-known/oauth-protected-resource/mcp/transparts');
        $enabledResp->assertStatus(200)
            ->assertJsonFragment([
                'scopes_supported' => ['mcp:use', 'mcp:client:transparts'],
            ]);
        $this->assertStringEndsWith('/mcp/transparts', (string) $enabledResp->json('resource'));

        $disabledResp = $this->getJson('/.well-known/oauth-protected-resource/mcp/disabled-ws');
        $disabledResp->assertStatus(403);
    }

    public function test_authorization_server_metadata_exposes_pkce_s256_and_revocation(): void
    {
        $resp = $this->getJson('/.well-known/oauth-authorization-server/mcp/transparts');
        $resp->assertStatus(200)
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonFragment(['grant_types_supported' => ['authorization_code', 'refresh_token']]);

        $this->assertContains('mcp:client:transparts', $resp->json('scopes_supported'));
        $this->assertNotContains('mcp:client:disabled-ws', $resp->json('scopes_supported'));
        $this->assertStringEndsWith('/oauth/revoke', (string) $resp->json('revocation_endpoint'));
    }

    public function test_dynamic_client_registration_enforces_redirect_allowlist_and_blocks_untrusted_domains(): void
    {
        // Trusted ChatGPT redirect URI succeeds and persists a non-stateless client row.
        $chatgptReg = $this->postJson('/oauth/register', [
            'client_name' => 'ChatGPT Custom Connector',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'token_endpoint_auth_method' => 'none',
        ]);
        $chatgptReg->assertStatus(201);
        $this->assertDatabaseHas('oauth_clients', [
            'id' => $chatgptReg->json('client_id'),
            'name' => 'ChatGPT Custom Connector',
        ]);

        // Trusted Claude callback + custom scheme succeeds.
        $claudeReg = $this->postJson('/oauth/register', [
            'client_name' => 'Claude Connector',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'claude://oauth/callback'],
            'token_endpoint_auth_method' => 'none',
        ]);
        $claudeReg->assertStatus(201);

        // Untrusted domain must be rejected (no wildcard '*' permitted).
        $evilReg = $this->postJson('/oauth/register', [
            'client_name' => 'Untrusted App',
            'redirect_uris' => ['https://evil-exfiltration.example/callback'],
            'token_endpoint_auth_method' => 'none',
        ]);
        $evilReg->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_authorize_rejects_missing_or_plain_pkce_challenge(): void
    {
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'ChatGPT',
            'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $clientId = $reg->json('client_id');

        $this->actingAs($this->user)
            ->get('/oauth/authorize?' . http_build_query([
                'client_id' => $clientId,
                'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect',
                'response_type' => 'code',
                'scope' => 'mcp:use mcp:client:transparts',
                'state' => 'abc',
            ]))
            ->assertStatus(400);

        $this->actingAs($this->user)
            ->get('/oauth/authorize?' . http_build_query([
                'client_id' => $clientId,
                'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect',
                'response_type' => 'code',
                'scope' => 'mcp:use mcp:client:transparts',
                'code_challenge' => 'plain-challenge-not-allowed',
                'code_challenge_method' => 'plain',
                'state' => 'abc',
            ]))
            ->assertStatus(400);
    }
}
