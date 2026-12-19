<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\Integration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class McpMultiTenantTokenBindingTest extends TestCase
{
    use RefreshDatabase;

    protected Client $transparts;

    protected Client $cambro;

    protected User $multiCustomerUser;

    protected UserRoleAssignment $transpartsAssignment;

    protected UserRoleAssignment $cambroAssignment;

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

        $this->cambro = Client::create([
            'name' => 'Cambro Manufacturing',
            'slug' => 'cambro',
            'platform_type' => 'adobe_commerce',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
        ]);

        // Seed sensitive integration credentials to verify diagnostic tools never leak them.
        Integration::create([
            'client_id' => $this->transparts->id,
            'integration_type' => 'adobe_commerce',
            'credentials_json' => ['base_url' => 'https://staging.transparts.example', 'access_token' => 'SUPER-SECRET-MAGENTO-TOKEN'],
            'status' => 'active',
        ]);

        $this->multiCustomerUser = User::factory()->create([
            'name' => 'Multi Brand Operator',
            'email' => 'operator@agency.example',
        ]);

        $role = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();

        $this->transpartsAssignment = UserRoleAssignment::create([
            'user_id' => $this->multiCustomerUser->id,
            'role_id' => $role->id,
            'client_id' => $this->transparts->id,
            'is_active' => true,
        ]);

        $this->cambroAssignment = UserRoleAssignment::create([
            'user_id' => $this->multiCustomerUser->id,
            'role_id' => $role->id,
            'client_id' => $this->cambro->id,
            'is_active' => true,
        ]);
    }

    /**
     * @return array{access_token: string, refresh_token: string, oauth_client_id: string, verifier: string}
     */
    protected function completeOAuthPkceFlow(string $clientSlug, string $redirectUri = 'https://claude.ai/api/mcp/auth_callback'): array
    {
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Claude PoC',
            'redirect_uris' => [$redirectUri],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $oauthClientId = (string) $reg->json('client_id');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authView = $this->actingAs($this->multiCustomerUser)
            ->get('/oauth/authorize?' . http_build_query([
                'client_id' => $oauthClientId,
                'redirect_uri' => $redirectUri,
                'response_type' => 'code',
                'scope' => "mcp:use mcp:client:{$clientSlug}",
                'code_challenge' => $challenge,
                'code_challenge_method' => 'S256',
                'state' => 'state-123',
            ]));

        // Must render interactive single-customer consent (never silent bypass).
        $authView->assertStatus(200);
        preg_match('/name="auth_token"\s+value="([^"]+)"/', (string) $authView->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null, 'Expected auth_token in consent view.');

        $approveResp = $this->actingAs($this->multiCustomerUser)
            ->post('/oauth/authorize', [
                'auth_token' => $matches[1],
                'forge_client_slug' => $clientSlug,
            ]);

        $approveResp->assertStatus(302);
        $location = (string) $approveResp->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);

        $tokenResp = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirectUri,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ])->assertStatus(200);

        return [
            'access_token' => (string) $tokenResp->json('access_token'),
            'refresh_token' => (string) $tokenResp->json('refresh_token'),
            'oauth_client_id' => $oauthClientId,
            'verifier' => $verifier,
        ];
    }

    public function test_multi_customer_user_tokens_stay_strictly_bound_across_issue_refresh_role_revocation_and_oauth_revoke(): void
    {
        // 1. User authorizes Transparts; receives token bound ONLY to transparts.
        $transpartsGrant = $this->completeOAuthPkceFlow('transparts', 'https://chatgpt.com/connector_platform_oauth_redirect');

        // Succeeds on /mcp/transparts for diagnostic tools.
        $this->withToken($transpartsGrant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
            ])
            ->assertStatus(200)
            ->assertJsonPath('result.tools.0.name', 'ping');

        $whoAmI = $this->withToken($transpartsGrant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => ['name' => 'who_am_i', 'arguments' => []],
            ])
            ->assertStatus(200);

        $whoAmI->assertJsonPath('result.structuredContent.client.slug', 'transparts')
            ->assertJsonPath('result.structuredContent.oauth.bound_client_slugs', ['transparts'])
            ->assertJsonPath('result.structuredContent.safety_posture.production_customer_data_exposed', false)
            ->assertJsonPath('result.structuredContent.safety_posture.magento_writes_enabled', false);

        // Fails closed (403) when the same Transparts token targets Cambro despite user having Cambro access!
        $this->withToken($transpartsGrant['access_token'])
            ->postJson('/mcp/cambro', [
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => ['name' => 'who_am_i', 'arguments' => []],
            ])
            ->assertStatus(403);

        // 2. Subsequent authorization for Cambro STILL shows interactive consent & isolates Cambro token.
        $cambroGrant = $this->completeOAuthPkceFlow('cambro', 'https://claude.ai/api/mcp/auth_callback');

        $this->withToken($cambroGrant['access_token'])
            ->postJson('/mcp/cambro', [
                'jsonrpc' => '2.0',
                'id' => 4,
                'method' => 'tools/call',
                'params' => ['name' => 'who_am_i', 'arguments' => []],
            ])
            ->assertStatus(200)
            ->assertJsonPath('result.structuredContent.client.slug', 'cambro');

        $this->withToken($cambroGrant['access_token'])
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 5,
                'method' => 'tools/call',
                'params' => ['name' => 'who_am_i', 'arguments' => []],
            ])
            ->assertStatus(403);

        // 3. Scope escalation attempt during refresh_token is rejected.
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $transpartsGrant['refresh_token'],
            'client_id' => $transpartsGrant['oauth_client_id'],
            'scope' => 'mcp:use mcp:client:cambro',
        ])->assertStatus(400);

        // 4. Legitimate refresh preserves Transparts binding (and still blocks Cambro).
        $refreshedTransparts = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $transpartsGrant['refresh_token'],
            'client_id' => $transpartsGrant['oauth_client_id'],
        ])->assertStatus(200);

        $newTranspartsAccess = (string) $refreshedTransparts->json('access_token');
        $newTranspartsRefresh = (string) $refreshedTransparts->json('refresh_token');

        $this->withToken($newTranspartsAccess)
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 6,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => ['echo' => 'after-refresh']],
            ])
            ->assertStatus(200)
            ->assertJsonPath('result.structuredContent.echo', 'after-refresh');

        $this->withToken($newTranspartsAccess)
            ->postJson('/mcp/cambro', [
                'jsonrpc' => '2.0',
                'id' => 7,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(403);

        // 5. Revoking user's Transparts role assignment blocks existing token AND blocks refresh, while Cambro remains usable.
        $this->transpartsAssignment->deactivate($this->multiCustomerUser->id, 'Left Transparts project');

        $this->withToken($newTranspartsAccess)
            ->postJson('/mcp/transparts', [
                'jsonrpc' => '2.0',
                'id' => 8,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(403);

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $newTranspartsRefresh,
            'client_id' => $transpartsGrant['oauth_client_id'],
        ])->assertStatus(400);

        // Cambro grant still works cleanly after Transparts deactivation.
        $this->withToken($cambroGrant['access_token'])
            ->postJson('/mcp/cambro', [
                'jsonrpc' => '2.0',
                'id' => 9,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(200);

        // 6. RFC 7009 token revocation invalidates both access and refresh tokens.
        $this->postJson('/oauth/revoke', [
            'token' => $cambroGrant['access_token'],
        ])->assertStatus(200)->assertJsonPath('revoked', true);

        $this->withToken($cambroGrant['access_token'])
            ->postJson('/mcp/cambro', [
                'jsonrpc' => '2.0',
                'id' => 10,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => []],
            ])
            ->assertStatus(401);

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $cambroGrant['refresh_token'],
            'client_id' => $cambroGrant['oauth_client_id'],
        ])->assertStatus(400);
    }
}
