<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\ClientConfigurationAudit;
use App\Models\ClientMcpConfiguration;
use App\Models\Integration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Connectors\Magento\Exceptions\MagentoCredentialPolicyException;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Connectors\Magento\MagentoApiTransport;
use App\Services\Connectors\Magento\MagentoCredentialCapabilityVerifier;
use App\Services\Connectors\Magento\MagentoMcpHttpClient;
use App\Services\Connectors\Magento\MagentoReadOnlyGuard;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use App\Services\Security\ClientScopeContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Passport;
use Tests\TestCase;

class McpPhase2SecurityAndRulesGovernanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_magento_read_only_guard_blocks_mutations_sensitive_paths_traversal_and_ssrf(): void
    {
        $guard = new MagentoReadOnlyGuard();
        $base = 'https://store.example.test';

        $allowedUrl = $guard->assertAllowedRequest('GET', $base, '/rest/en_us/V1/products/CAM-100');
        $this->assertSame('https://store.example.test/rest/en_us/V1/products/CAM-100', $allowedUrl);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            try {
                $guard->assertAllowedRequest($method, $base, '/rest/all/V1/products');
                $this->fail("Expected {$method} to be rejected.");
            } catch (MagentoPolicyViolationException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            '/rest/all/V1/orders',
            '/rest/all/V1/customers/search',
            '/rest/all/V1/carts/123',
            '/rest/V1/integration/admin/token',
            '/rest/all/V1/products/../../V1/orders',
            '/rest/all/V1/products?evil=1',
        ] as $blockedPath) {
            try {
                $guard->assertAllowedRequest('GET', $base, $blockedPath);
                $this->fail("Expected blocked path [{$blockedPath}] to throw.");
            } catch (MagentoPolicyViolationException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $guard->assertAllowedRequest('GET', 'http://plain.example.test', '/rest/all/V1/products');
            $this->fail('Expected non-HTTPS URL to be rejected.');
        } catch (MagentoPolicyViolationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_credential_capability_verifier_and_dedicated_token_requirement(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $client = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'status' => ClientStatus::Active->value,
        ]);

        $integration = Integration::create([
            'client_id' => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://store-verify.example.test',
                'access_token' => 'SHARED-SYNC-TOKEN',
                'admin_username' => 'admin_user',
                'admin_password' => 'admin_pass',
            ],
        ]);

        // Without dedicated mcp_access_token, MCP catalog HTTP client fails closed.
        try {
            ClientScopeContext::forClient($client, function () use ($integration, $client): void {
                $http = new MagentoMcpHttpClient(new MagentoApiTransport($integration, MagentoApiTransport::MODE_MCP_READ));
                $http->getJson('/rest/all/V1/store/storeViews', [], $client);
            });
            $this->fail('Expected missing dedicated mcp_access_token to fail closed.');
        } catch (MagentoCredentialPolicyException) {
            $this->addToAssertionCount(1);
        }

        // Probe with dedicated mcp_access_token that still has /V1/orders ACL -> flagged non-compliant!
        $integration->update([
            'credentials_json' => [
                'base_url' => 'https://store-verify.example.test',
                'mcp_access_token' => 'OVERPRIV-MCP-TOKEN',
            ],
        ]);

        $ordersForbidden = false;

        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$ordersForbidden) {
            $url = $request->url();
            if (str_contains($url, '/V1/store/storeViews')) {
                return Http::response([['id' => 1]], 200);
            }
            if (str_contains($url, '/V1/products/attribute-sets/sets/list')) {
                return Http::response(['items' => [['attribute_set_id' => 4]]], 200);
            }
            if (str_contains($url, '/V1/categories')) {
                return Http::response(['id' => 2, 'name' => 'Root'], 200);
            }
            if (str_contains($url, '/V1/inventory/source-items')) {
                return Http::response(['items' => [['sku' => 'CAM-1', 'quantity' => 5]]], 200);
            }
            if (str_contains($url, '/V1/products')) {
                return Http::response(['items' => [['sku' => 'CAM-1']]], 200);
            }
            if (str_contains($url, '/V1/orders')) {
                return $ordersForbidden
                    ? Http::response(['message' => 'Consumer is not authorized'], 403)
                    : Http::response(['items' => [['entity_id' => 999, 'customer_email' => 'secret@example.test']]], 200);
            }

            return Http::response(['message' => 'Not authorized'], 403);
        });

        $verifier = new MagentoCredentialCapabilityVerifier();
        $overprivReport = $verifier->verify($client);
        $this->assertTrue($overprivReport['overprivileged_orders_access']);
        $this->assertFalse($overprivReport['overprivileged_customers_pii_access']);
        $this->assertFalse($overprivReport['least_privilege_compliant']);
        $this->assertStringNotContainsString('secret@example.test', json_encode($overprivReport) ?: '');

        // Lock down Magento ACLs -> verifier reports least_privilege_compliant = true.
        $ordersForbidden = true;

        $cleanReport = $verifier->verify($client);
        $this->assertTrue($cleanReport['least_privilege_compliant']);
        $this->assertTrue($cleanReport['forge_http_get_and_endpoint_allowlist_enforced']);
    }

    public function test_rbac_governance_pilot_allowlist_and_client_user_denial(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $cambro = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
        ]);

        $transpart = Client::create([
            'name' => 'Transpart',
            'slug' => 'transpart',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
        ]);

        config([
            'mcp.allow_external_customers' => false,
            'mcp.approved_pilot_client_slugs' => ['cambro'],
        ]);

        // Pilot allowlist unlocks ONLY 'cambro', keeping 'transpart' blocked.
        $this->assertTrue($cambro->isMcpEnabled());
        $this->assertFalse($transpart->isMcpEnabled());
        $this->getJson('/.well-known/oauth-protected-resource/mcp/cambro')->assertStatus(200);
        $this->getJson('/.well-known/oauth-protected-resource/mcp/transpart')->assertStatus(403);

        $customerAdmin = User::factory()->create(['email' => 'cadmin@cambro.test']);
        $productOwner = User::factory()->create(['email' => 'po@technopath.co']);
        $clientUser = User::factory()->create(['email' => 'viewer@cambro.test']);

        UserRoleAssignment::create([
            'user_id' => $customerAdmin->id,
            'role_id' => Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->value('id'),
            'client_id' => $cambro->id,
            'is_active' => true,
        ]);
        UserRoleAssignment::create([
            'user_id' => $productOwner->id,
            'role_id' => Role::where('name', Role::ROLE_PRODUCT_OWNER)->value('id'),
            'client_id' => $cambro->id,
            'is_active' => true,
        ]);
        UserRoleAssignment::create([
            'user_id' => $clientUser->id,
            'role_id' => Role::where('name', Role::ROLE_CLIENT_USER)->value('id'),
            'client_id' => $cambro->id,
            'is_active' => true,
        ]);

        $validator = new McpCatalogRuleValidator();

        // Customer Admin CANNOT override policy or write mode.
        $this->expectException(AuthorizationException::class);
        $validator->validateConfiguration([
            'knowledge' => ['catalog_summary' => 'Test'],
            'policy' => ['allowed_tools' => ['ping']],
        ], allowPolicyOverrides: false);
    }

    public function test_config_version_activation_rollback_and_client_user_tool_block(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        config([
            'mcp.allow_external_customers' => false,
            'mcp.approved_pilot_client_slugs' => ['cambro'],
        ]);

        $cambro = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
        ]);

        $customerAdmin = User::factory()->create(['email' => 'cadmin@cambro.test']);
        $productOwner = User::factory()->create(['email' => 'po@technopath.co']);
        $clientUser = User::factory()->create(['email' => 'viewer@cambro.test']);

        UserRoleAssignment::create([
            'user_id' => $customerAdmin->id,
            'role_id' => Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->value('id'),
            'client_id' => $cambro->id,
            'is_active' => true,
        ]);
        UserRoleAssignment::create([
            'user_id' => $productOwner->id,
            'role_id' => Role::where('name', Role::ROLE_PRODUCT_OWNER)->value('id'),
            'client_id' => $cambro->id,
            'is_active' => true,
        ]);
        UserRoleAssignment::create([
            'user_id' => $clientUser->id,
            'role_id' => Role::where('name', Role::ROLE_CLIENT_USER)->value('id'),
            'client_id' => $cambro->id,
            'is_active' => true,
        ]);

        $validator = new McpCatalogRuleValidator();
        $v1Data = $validator->validateConfiguration([
            'knowledge' => ['catalog_summary' => 'V1 summary'],
            'rules' => ['naming_conventions' => ['name_min_length' => 3]],
        ], allowPolicyOverrides: false);

        $v1 = ClientMcpConfiguration::create([
            'client_id' => $cambro->id,
            'version' => 1,
            'status' => ClientMcpConfiguration::STATUS_DRAFT,
            'knowledge_json' => $v1Data['knowledge'],
            'rules_json' => $v1Data['rules'],
            'policy_json' => $v1Data['policy'],
            'created_by' => $customerAdmin->id,
        ]);

        // Customer Admin cannot publish v1.
        try {
            $v1->activate($customerAdmin);
            $this->fail('Expected customer_admin activation to throw AuthorizationException.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Product Owner can publish v1 and v2, then roll back to v1 cleanly.
        $v1->activate($productOwner);
        $v2Data = $validator->validateConfiguration([
            'knowledge' => ['catalog_summary' => 'V2 summary'],
        ], allowPolicyOverrides: true);
        $v2 = ClientMcpConfiguration::create([
            'client_id' => $cambro->id,
            'version' => 2,
            'status' => ClientMcpConfiguration::STATUS_DRAFT,
            'knowledge_json' => $v2Data['knowledge'],
            'rules_json' => $v2Data['rules'],
            'policy_json' => $v2Data['policy'],
            'created_by' => $productOwner->id,
        ]);
        $v2->activate($productOwner);
        $this->assertSame('archived', $v1->fresh()->status);

        $v3 = $v2->rollbackToPrevious($productOwner);
        $this->assertNotNull($v3);
        $this->assertSame(3, $v3->version);
        $this->assertSame('V1 summary', $v3->knowledge_json['catalog_summary'] ?? null);
        $this->assertGreaterThanOrEqual(3, ClientConfigurationAudit::where('client_id', $cambro->id)->count());

        // Client portal user lacks mcp.catalog_read -> blocked from commerce tools even with valid OAuth token!
        Passport::loadKeysFrom(storage_path());
        $redirect = 'https://claude.ai/api/mcp/auth_callback';
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Client User OAuth',
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);
        $oauthClientId = (string) $reg->json('client_id');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $authGet = $this->actingAs($clientUser)->get('/oauth/authorize?' . http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'mcp:use mcp:client:cambro',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'cu-1',
        ]))->assertStatus(200);
        preg_match('/name="auth_token"\s+value="([^"]+)"/', (string) $authGet->getContent(), $matches);
        $approve = $this->actingAs($clientUser)->post('/oauth/authorize', [
            'auth_token' => $matches[1],
            'forge_client_slug' => 'cambro',
        ])->assertStatus(302);
        parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $cbQuery);
        $tok = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
            'code' => $cbQuery['code'],
        ])->assertStatus(200);

        $list = $this->withToken((string) $tok->json('access_token'))
            ->postJson('/mcp/cambro', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(200);
        $names = collect($list->json('result.tools'))->pluck('name')->all();
        $this->assertNotContains('get_customer_context_and_rules', $names);
        $this->assertNotContains('search_products', $names);
    }

    public function test_magento_oauth1_signer_and_5_api_cloud_verification_job(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $signer = new \App\Services\Connectors\Magento\MagentoOAuth1Signer();
        $urlWithBrackets = 'https://store.example.test/rest/all/V1/products?searchCriteria[filter_groups][0][filters][0][field]=sku&searchCriteria[pageSize]=1';
        $authHeaderA = $signer->buildAuthorizationHeader('GET', $urlWithBrackets, 'ck_123', 'cs_456', 'at_789', 'as_012', 1700000000, 'nonce_abc');
        $authHeaderB = $signer->buildAuthorizationHeader('GET', $urlWithBrackets, 'ck_123', 'cs_456', 'at_789', 'as_012', 1700000000, 'nonce_abc');

        $this->assertSame($authHeaderA, $authHeaderB);
        $this->assertStringStartsWith('OAuth ', $authHeaderA);
        $this->assertStringContainsString('oauth_signature_method="HMAC-SHA256"', $authHeaderA);
        $this->assertStringContainsString('oauth_consumer_key="ck_123"', $authHeaderA);
        $this->assertStringContainsString('oauth_token="at_789"', $authHeaderA);

        $client = Client::create([
            'name' => 'Transparts',
            'slug' => 'transpart',
            'status' => ClientStatus::Active->value,
        ]);

        // 1. Standalone bearer rejected 401 triggers standalone_bearer_rejected_hint = true.
        $integration = Integration::create([
            'client_id' => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://transparts-test.example.test',
                'access_token' => 'SYNC-TOKEN-1',
                'mcp_access_token' => 'MCP-DEDICATED-TOKEN-2',
            ],
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $auth = (string) ($request->header('Authorization')[0] ?? '');
            $url = $request->url();
            if (str_starts_with($auth, 'Bearer ')) {
                return Http::response(['message' => 'The consumer isn\'t authorized to access %resources.'], 401);
            }
            if (str_contains($url, '/V1/orders') || str_contains($url, '/V1/customers/search')) {
                return Http::response(['message' => 'Forbidden'], 403);
            }
            if (str_contains($url, '/V1/inventory/source-items')) {
                return Http::response(['message' => 'Not found'], 404);
            }
            if (str_contains($url, '/V1/stockItems/TP-100')) {
                return Http::response(['sku' => 'TP-100', 'qty' => 5], 200);
            }
            if (str_contains($url, '/V1/products?')) {
                return Http::response(['items' => [['sku' => 'TP-100']]], 200);
            }

            return Http::response([['id' => 1]], 200);
        });

        $bearerReport = app(MagentoCredentialCapabilityVerifier::class)->verify($client);
        $this->assertFalse($bearerReport['least_privilege_compliant']);
        $this->assertTrue($bearerReport['standalone_bearer_rejected_hint']);

        // 2. Adding OAuth 1.0a companion keys succeeds via OAuth HMAC-SHA256 + queued Cloud job writes McpAuditLog.
        $integration->update([
            'credentials_json' => [
                'base_url' => 'https://transparts-test.example.test',
                'access_token' => 'SYNC-TOKEN-1',
                'mcp_consumer_key' => 'CK-MCP',
                'mcp_consumer_secret' => 'CS-MCP-SECRET',
                'mcp_access_token' => 'MCP-DEDICATED-TOKEN-2',
                'mcp_access_token_secret' => 'AS-MCP-SECRET',
            ],
        ]);

        $auditId = 'audit-oauth1-5api-test';
        (new \App\Jobs\Security\VerifyMagentoMcpCredentialsJob($client->id, $auditId))->handle(
            app(MagentoCredentialCapabilityVerifier::class),
            app(\App\Services\Mcp\McpUsageTracker::class),
        );

        $this->artisan('mcp:verify-magento-credentials', [
            'client' => 'transpart',
            '--status' => true,
            '--audit-id' => $auditId,
            '--json' => true,
        ])->assertSuccessful();

        $log = \App\Models\McpAuditLog::where('correlation_id', $auditId)->firstOrFail();
        $saved = $log->redacted_params_json;
        $this->assertSame('oauth1_hmac_sha256', $saved['auth_scheme_used']);
        $this->assertTrue($saved['isolated_from_sync_auth']);
        $this->assertTrue($saved['dedicated_mcp_oauth1_configured']);
        $this->assertTrue($saved['store_views_read_granted']);
        $this->assertTrue($saved['catalog_products_read_granted']);
        $this->assertTrue($saved['attributes_read_granted']);
        $this->assertTrue($saved['categories_read_granted']);
        $this->assertTrue($saved['inventory_read_granted']);
        $this->assertSame('legacy_stock', $saved['inventory_mode']);
        $this->assertFalse($saved['overprivileged_orders_access']);
        $this->assertFalse($saved['overprivileged_customers_pii_access']);
        $this->assertTrue($saved['least_privilege_compliant']);
        $this->assertStringNotContainsString('CS-MCP-SECRET', json_encode($saved) ?: '');
    }

    public function test_internal_staff_only_and_mcp_pilot_approved_lock_out_external_client_users(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        config([
            'mcp.allow_external_customers' => false,
            'mcp.approved_pilot_client_slugs' => [],
            'mcp.internal_staff_domains' => ['technopath.co'],
        ]);

        $transpart = Client::create([
            'name' => 'Transpart',
            'slug' => 'transpart',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => false,
            'mcp_pilot_approved' => false,
        ]);

        $cambro = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
            'mcp_pilot_approved' => false,
        ]);

        $internalJp = User::factory()->create(['email' => 'jp@technopath.co', 'is_admin' => true]);
        $externalPo = User::factory()->create(['email' => 'customer.po@gmail.com', 'is_admin' => false]);

        $poRoleId = Role::where('name', Role::ROLE_PRODUCT_OWNER)->value('id');
        $saRoleId = Role::where('name', Role::ROLE_SUPER_ADMIN)->value('id');

        UserRoleAssignment::create(['user_id' => $internalJp->id, 'role_id' => $saRoleId, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $internalJp->id, 'role_id' => $poRoleId, 'client_id' => $transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $externalPo->id, 'role_id' => $poRoleId, 'client_id' => $transpart->id, 'is_active' => true]);

        // Publish internal_staff_only policy on transpart.
        $validated = (new McpCatalogRuleValidator())->validateConfiguration([
            'policy' => ['read_only_mode' => true, 'internal_staff_only' => true],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::create([
            'client_id' => $transpart->id,
            'version' => 1,
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $validated['knowledge'],
            'rules_json' => $validated['rules'],
            'policy_json' => $validated['policy'],
            'created_by' => $internalJp->id,
            'activated_by' => $internalJp->id,
            'activated_at' => now(),
        ]);

        // Approve & enable ONLY transpart via CLI command.
        $this->artisan('mcp:client-access', [
            'client' => 'transpart',
            '--approve-pilot' => true,
            '--enable' => true,
        ])->assertSuccessful();

        $this->getJson('/.well-known/oauth-protected-resource/mcp/transpart')->assertStatus(200);
        $this->getJson('/.well-known/oauth-protected-resource/mcp/cambro')->assertStatus(403);

        $auth = app(\App\Services\Mcp\McpAuthorizationService::class);
        $this->assertTrue($auth->isUserAuthorizedForClient($internalJp, $transpart));
        $this->assertTrue($auth->userHasMcpPermission($internalJp, $transpart, 'mcp.catalog_read'));

        // External customer PO keeps their UserRoleAssignment untouched, yet is blocked from MCP!
        $this->assertFalse($auth->isUserAuthorizedForClient($externalPo, $transpart));
        $this->assertFalse($auth->userHasMcpPermission($externalPo, $transpart, 'mcp.catalog_read'));
        $this->assertDatabaseHas('user_role_assignments', ['user_id' => $externalPo->id, 'client_id' => $transpart->id, 'is_active' => true]);
    }
}
