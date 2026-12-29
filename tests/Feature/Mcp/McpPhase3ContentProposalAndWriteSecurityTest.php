<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Filament\Resources\McpContentProposalResource;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\Integration;
use App\Models\McpContentProposal;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\ApprovalService;
use App\Services\Connectors\Magento\Exceptions\MagentoCredentialPolicyException;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Connectors\Magento\MagentoApiTransport;
use App\Services\Connectors\Magento\MagentoContentWriteGuard;
use App\Services\Mcp\Commerce\McpContentProposalService;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\Rules\HtmlContentSanitizer;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Tests\TestCase;

class McpPhase3ContentProposalAndWriteSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected Client $transpart;

    protected Client $cambro;

    protected Integration $transpartIntegration;

    protected User $proposer;

    protected User $approver;

    protected User $publisher;

    protected User $readOnlyUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        config([
            'mcp.enabled' => true,
            'mcp.allow_external_customers' => false,
            'mcp.writes_enabled' => true,
        ]);

        $this->transpart = Client::create([
            'name' => 'Transpart',
            'slug' => 'transpart',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
            'mcp_pilot_approved' => true,
            'mcp_writes_enabled' => true,
            'business_context' => 'Heavy-duty transmission and drivetrain parts supplier.',
        ]);

        $this->cambro = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
            'mcp_pilot_approved' => true,
            'mcp_writes_enabled' => false,
        ]);

        $this->transpartIntegration = Integration::create([
            'client_id' => $this->transpart->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://transparts-magento.example.test',
                'access_token' => 'TRANSPARTS-SYNC-SECRET',
                'mcp_access_token' => 'TRANSPARTS-MCP-READ-SECRET',
                'mcp_write_access_token' => 'TRANSPARTS-MCP-WRITE-SECRET',
            ],
            'last_sync_at' => now(),
        ]);

        $this->proposer = User::factory()->create(['email' => 'jp@technopath.co', 'name' => 'JP Proposer']);
        $this->approver = User::factory()->create(['email' => 'kelly@transparts.example.test', 'name' => 'Kelly Approver']);
        $this->publisher = User::factory()->create(['email' => 'publisher@technopath.co', 'name' => 'Tech Publisher']);
        $this->readOnlyUser = User::factory()->create(['email' => 'noor@technopath.co', 'name' => 'Noor ReadOnly', 'is_admin' => true]);

        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->firstOrFail();
        $approverRole = Role::where('name', Role::ROLE_MCP_CONTENT_APPROVER)->firstOrFail();
        $publisherRole = Role::where('name', Role::ROLE_MCP_CONTENT_PUBLISHER)->firstOrFail();
        $poRole = Role::where('name', Role::ROLE_PRODUCT_OWNER)->firstOrFail();
        $superAdminRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();

        // Grant proposer explicit internal staff role (analyst) plus tenant-scoped mcp_content_proposer.
        UserRoleAssignment::create(['user_id' => $this->proposer->id, 'role_id' => $analystRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->proposer->id, 'role_id' => $proposerRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->approver->id, 'role_id' => $approverRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->publisher->id, 'role_id' => $publisherRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->readOnlyUser->id, 'role_id' => $superAdminRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->readOnlyUser->id, 'role_id' => $poRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);

        $this->publishTranspartsConfig();
    }

    public function test_write_permissions_are_never_auto_granted_and_tools_list_hides_write_tools_when_disabled(): void
    {
        $auth = app(McpAuthorizationService::class);

        // Even Super Admin / Product Owner does NOT auto-receive propose/approve/publish permissions.
        $this->assertTrue($auth->userHasMcpPermission($this->readOnlyUser, $this->transpart, 'mcp.catalog_read'));
        $this->assertFalse($auth->userHasMcpPermission($this->readOnlyUser, $this->transpart, 'mcp.content_propose'));
        $this->assertFalse($auth->userHasMcpPermission($this->readOnlyUser, $this->transpart, 'mcp.content_approve'));
        $this->assertFalse($auth->userHasMcpPermission($this->readOnlyUser, $this->transpart, 'mcp.content_publish'));

        // Read-only user still sees ONLY the 11 read/diagnostic tools.
        $readToken = $this->issueToken($this->readOnlyUser, $this->transpart);
        $listResp = $this->withToken($readToken)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(200);
        $readToolNames = collect($listResp->json('result.tools'))->pluck('name')->all();
        $this->assertCount(11, $readToolNames);
        $this->assertNotContains('propose_product_content_update', $readToolNames);

        // Proposer with writes enabled sees 13 tools.
        $propToken = $this->issueToken($this->proposer, $this->transpart);
        $propList = $this->withToken($propToken)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])
            ->assertStatus(200);
        $propToolNames = collect($propList->json('result.tools'))->pluck('name')->all();
        $this->assertCount(13, $propToolNames);
        $this->assertContains('propose_product_content_update', $propToolNames);
        $this->assertContains('get_content_proposals', $propToolNames);

        // Global write kill switch immediately drops write tools back to 11.
        config(['mcp.writes_enabled' => false]);
        $killList = $this->withToken($propToken)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'])
            ->assertStatus(200);
        $this->assertCount(11, collect($killList->json('result.tools'))->pluck('name')->all());
    }

    public function test_write_credentials_must_be_isolated_from_sync_and_read_tokens_and_pass_cloud_verifier(): void
    {
        Http::fake([
            'https://transparts-magento.example.test/rest/all/V1/store/storeViews' => Http::response([['id' => 1, 'code' => 'default']], 200),
            'https://transparts-magento.example.test/rest/all/V1/products?*' => Http::response(['items' => [['sku' => 'TP-4001']]], 200),
            'https://transparts-magento.example.test/rest/all/V1/products/attributes?*' => Http::response(['items' => []], 200),
            'https://transparts-magento.example.test/rest/all/V1/products/attribute-sets/sets/list?*' => Http::response(['items' => []], 200),
            'https://transparts-magento.example.test/rest/all/V1/categories?*' => Http::response(['id' => 2], 200),
            'https://transparts-magento.example.test/rest/all/V1/inventory/source-items?*' => Http::response([], 404),
            'https://transparts-magento.example.test/rest/all/V1/stockItems/*' => Http::response(['qty' => 5], 200),
            'https://transparts-magento.example.test/rest/all/V1/orders?*' => Http::response(['message' => 'Denied'], 401),
            'https://transparts-magento.example.test/rest/all/V1/customers/search?*' => Http::response(['message' => 'Denied'], 401),
        ]);

        $exitCode = \Illuminate\Support\Facades\Artisan::call('mcp:verify-magento-credentials transpart --mode=write --json');
        $verifyOut = \Illuminate\Support\Facades\Artisan::output();
        $this->assertSame(0, $exitCode, $verifyOut);
        $this->assertStringContainsString('"least_privilege_compliant": true', $verifyOut);

        // Reusing read-only MCP token as write token is hard-blocked.
        $badIntegration = Integration::create([
            'client_id' => $this->cambro->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://cambro.example.test',
                'mcp_access_token' => 'SAME-TOKEN',
                'mcp_write_access_token' => 'SAME-TOKEN',
            ],
        ]);

        $this->expectException(MagentoCredentialPolicyException::class);
        (new MagentoApiTransport($badIntegration, MagentoApiTransport::MODE_MCP_WRITE))
            ->buildMcpWriteAuthHeaders('PUT', 'https://cambro.example.test/rest/default/V1/products/CAM-1');
    }

    public function test_content_proposal_blocks_xss_pagebuilder_unverified_facts_disallowed_fields_and_global_store(): void
    {
        Http::fake([
            'https://transparts-magento.example.test/rest/default/V1/products/TP-4001' => Http::response([
                'id' => 401,
                'sku' => 'TP-4001',
                'name' => '4L60E Master Rebuild Kit TP-4001',
                'type_id' => 'simple',
                'attribute_set_id' => 4,
                'price' => 199.99,
                'status' => 1,
                'visibility' => 4,
                'updated_at' => '2026-12-21 12:00:00',
                'custom_attributes' => [
                    ['attribute_code' => 'short_description', 'value' => 'OEM grade rebuild kit for 4L60E'],
                    ['attribute_code' => 'description', 'value' => '<div data-content-type="row"><p>PageBuilder layout</p></div>'],
                    ['attribute_code' => 'url_key', 'value' => 'tp-4001-rebuild-kit'],
                ],
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/products/TP-4001' => Http::response([
                'id' => 401,
                'sku' => 'TP-4001',
                'name' => '4L60E Master Rebuild Kit TP-4001',
                'type_id' => 'simple',
                'attribute_set_id' => 4,
                'price' => 199.99,
                'status' => 1,
                'visibility' => 4,
                'updated_at' => '2026-12-21 12:00:00',
                'custom_attributes' => [
                    ['attribute_code' => 'short_description', 'value' => 'OEM grade rebuild kit for 4L60E'],
                    ['attribute_code' => 'description', 'value' => '<div data-content-type="row"><p>PageBuilder layout</p></div>'],
                    ['attribute_code' => 'url_key', 'value' => 'tp-4001-rebuild-kit'],
                ],
            ], 200),
        ]);

        $token = $this->issueToken($this->proposer, $this->transpart);

        // 1. Disallowed store_code ('all') is rejected cleanly.
        $allStoreResp = $this->callMcp($token, 'transpart', 'propose_product_content_update', [
            'sku' => 'TP-4001',
            'store_code' => 'all',
            'proposed_fields' => ['meta_title' => '4L60E Kit'],
        ]);
        $this->assertTrue((bool) ($allStoreResp->json('result.isError') ?? false));

        // 2. PageBuilder + XSS + unverified 2024/TH400 technical tokens are blocked deterministically.
        $invalidResp = $this->callMcp($token, 'transpart', 'propose_product_content_update', [
            'sku' => 'TP-4001',
            'store_code' => 'default',
            'proposed_fields' => [
                'description' => '<p>Updated text</p><script>alert(1)</script>',
                'short_description' => '<p>Fits 2024 TH400 heavy trucks</p>',
            ],
        ]);
        $invalidResp->assertJsonPath('result.structuredContent.status', 'validation_failed')
            ->assertJsonPath('result.structuredContent.validation.valid', false);
        $rulesHit = collect($invalidResp->json('result.structuredContent.validation.blocking_errors'))->pluck('rule')->all();
        $this->assertContains('pagebuilder_protection.incompatible_replacement_blocked', $rulesHit);
        $this->assertContains('content_sanitizer.dangerous_html_tag', $rulesHit);
        $this->assertContains('technical_fact_rules.unverified_technical_or_fitment_token', $rulesHit);
        $this->assertDatabaseCount('mcp_content_proposals', 0);

        // 3. Verify HtmlContentSanitizer strips XSS vectors safely for Filament rendering.
        $safeHtml = (new HtmlContentSanitizer())->renderSafePreviewHtml('<p onclick="alert(1)">Safe</p><script>evil()</script><a href="javascript:alert(2)">Bad</a>');
        $this->assertStringNotContainsString('<script', $safeHtml);
        $this->assertStringNotContainsString('onclick', $safeHtml);
        $this->assertStringNotContainsString('javascript:', $safeHtml);

        // 4. Verify write guard directly blocks protected fields (price, url_key, inventory) and 'all' path.
        $guard = new MagentoContentWriteGuard();
        $thrownGuard = false;
        try {
            $guard->assertAllowedWrite(
                'PUT',
                'https://transparts-magento.example.test',
                'default',
                'TP-4001',
                ['default'],
                ['product' => ['sku' => 'TP-4001', 'price' => 1.00]],
            );
        } catch (MagentoPolicyViolationException) {
            $thrownGuard = true;
        }
        $this->assertTrue($thrownGuard);

        // 5. Verify MagentoAttributeScopeVerifier blocks global-scoped attributes on multi-storefront Magento.
        Http::fake([
            'https://transparts-magento.example.test/rest/all/V1/store/storeViews' => Http::response([
                ['id' => 1, 'code' => 'default', 'website_id' => 1, 'is_active' => true],
                ['id' => 2, 'code' => 'trans_es', 'website_id' => 2, 'is_active' => true],
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/products/attributes/meta_title' => Http::response([
                'attribute_code' => 'meta_title',
                'scope' => 'global',
            ], 200),
        ]);

        $this->switchWebUser($this->proposer);
        $this->expectException(MagentoPolicyViolationException::class);
        (new \App\Services\Connectors\Magento\MagentoAttributeScopeVerifier())->verifyForWrite(
            $this->transpart,
            $this->transpartIntegration,
            'default',
            ['meta_title'],
            ['default'],
        );
    }

    public function test_full_end_to_end_propose_approve_publish_verify_and_inherited_rollback_flow(): void
    {
        $storeState = [
            'id' => 401,
            'sku' => 'TP-4001',
            'name' => '4L60E Master Rebuild Kit TP-4001',
            'type_id' => 'simple',
            'attribute_set_id' => 4,
            'price' => 199.99,
            'status' => 1,
            'visibility' => 4,
            'updated_at' => '2026-12-21 12:00:00',
            'custom_attributes' => [
                ['attribute_code' => 'short_description', 'value' => 'OEM rebuild kit for 4L60E'],
                ['attribute_code' => 'url_key', 'value' => 'tp-4001-rebuild-kit'],
            ],
        ];
        $globalState = $storeState;
        $siblingState = $storeState;
        $siblingState['custom_attributes'] = [
            ['attribute_code' => 'short_description', 'value' => 'Spanish Storefront Untouched'],
            ['attribute_code' => 'url_key', 'value' => 'tp-4001-rebuild-kit'],
        ];
        $putCount = 0;

        Http::fake(function (HttpClientRequest $req) use (&$storeState, &$globalState, &$siblingState, &$putCount) {
            $url = $req->url();
            if ($req->method() === 'GET' && str_contains($url, '/V1/store/storeViews')) {
                return Http::response([
                    ['id' => 1, 'code' => 'default', 'website_id' => 1, 'is_active' => true],
                    ['id' => 2, 'code' => 'trans_es', 'website_id' => 2, 'is_active' => true],
                ], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/V1/products/attributes/')) {
                return Http::response(['attribute_code' => 'short_description', 'scope' => 'store'], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/default/V1/products/TP-4001')) {
                return Http::response($storeState, 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/all/V1/products/TP-4001')) {
                return Http::response($globalState, 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/trans_es/V1/products/TP-4001')) {
                return Http::response($siblingState, 200);
            }
            if ($req->method() === 'PUT' && str_contains($url, '/rest/default/V1/products/TP-4001')) {
                $this->assertTrue($req->hasHeader('Authorization', 'Bearer TRANSPARTS-MCP-WRITE-SECRET'));
                $putCount++;
                $body = $req->data();
                // Verify minimal delta payload has ONLY product.sku and custom_attributes.
                $this->assertSame(['sku', 'custom_attributes'], array_keys($body['product']));
                foreach ($body['product']['custom_attributes'] as $ca) {
                    if ($ca['attribute_code'] === 'meta_title') {
                        // Simulate applying or clearing custom attribute value.
                        $storeState['custom_attributes'] = array_values(array_filter(
                            $storeState['custom_attributes'],
                            static fn ($e): bool => $e['attribute_code'] !== 'meta_title',
                        ));
                        if ($ca['value'] !== null) {
                            $storeState['custom_attributes'][] = ['attribute_code' => 'meta_title', 'value' => $ca['value']];
                        }
                    }
                    if ($ca['attribute_code'] === 'short_description') {
                        $storeState['custom_attributes'] = array_values(array_filter(
                            $storeState['custom_attributes'],
                            static fn ($e): bool => $e['attribute_code'] !== 'short_description',
                        ));
                        $storeState['custom_attributes'][] = ['attribute_code' => 'short_description', 'value' => $ca['value']];
                    }
                }
                $storeState['updated_at'] = '2026-12-21 12:05:00';

                return Http::response($storeState, 200);
            }

            return Http::response(['message' => 'Unexpected'], 404);
        });

        $token = $this->issueToken($this->proposer, $this->transpart);
        $resp = $this->callMcp($token, 'transpart', 'propose_product_content_update', [
            'sku' => 'TP-4001',
            'store_code' => 'default',
            'proposed_fields' => [
                'short_description' => '<p>Complete <strong>4L60E</strong> OEM rebuild kit</p>',
                'meta_title' => '4L60E Master Rebuild Kit | TP-4001',
            ],
            'rationale' => 'Improve clarity and SEO title while keeping verified OEM facts.',
            'idempotency_key' => 'idem-tp-4001-01',
        ]);

        $resp->assertJsonPath('result.structuredContent.status', 'pending_approval')
            ->assertJsonPath('result.structuredContent.requires_human_approval_in_forge', true);

        $uuid = (string) $resp->json('result.structuredContent.proposal_uuid');
        $proposal = McpContentProposal::where('uuid', $uuid)->firstOrFail();

        // Idempotent replay with same key returns same proposal without creating duplicate.
        $replay = $this->callMcp($token, 'transpart', 'propose_product_content_update', [
            'sku' => 'TP-4001',
            'store_code' => 'default',
            'proposed_fields' => ['meta_title' => '4L60E Master Rebuild Kit | TP-4001'],
            'idempotency_key' => 'idem-tp-4001-01',
        ]);
        $replay->assertJsonPath('result.structuredContent.idempotent_replay', true)
            ->assertJsonPath('result.structuredContent.proposal_uuid', $uuid);

        $svc = app(McpContentProposalService::class);

        // Cannot publish directly from pending_approval.
        try {
            $svc->publish($proposal, $this->publisher);
            $this->fail('Expected direct publish from pending_approval to fail.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        // Self-approval blocked by default even though proposer proposed it.
        $this->assertFalse(ApprovalService::canApprove($this->proposer, $proposal, 'mcp_content_proposal'));
        $this->assertTrue(ApprovalService::canApprove($this->approver, $proposal, 'mcp_content_proposal'));

        // Explicit human approval + publish + immediate read-back verification.
        $approved = $svc->approve($proposal, $this->approver, 'Looks accurate.');
        $this->assertSame(McpContentProposal::STATUS_APPROVED, $approved->status);

        $published = $svc->publish($approved, $this->publisher);
        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $published->status, (string) $published->failure_reason);
        $this->assertNotNull($published->verified_at);
        $this->assertSame(1, $putCount);

        // Duplicate execution click is blocked idempotently.
        try {
            $svc->publish($published->fresh(), $this->publisher);
            $this->fail('Expected duplicate publish to be blocked.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
        }

        // Request rollback -> restores inheritance (null) for meta_title and original value for short_description.
        $rollback = $svc->createRollbackProposal($published, $this->proposer, 'Test rollback verification');
        $this->assertSame(McpContentProposal::TYPE_ROLLBACK, $rollback->proposal_type);
        $this->assertNull($rollback->proposed_values_json['meta_title']);
        $this->assertSame('OEM rebuild kit for 4L60E', $rollback->proposed_values_json['short_description']);

        $approvedRollback = $svc->approve($rollback, $this->approver, 'Approve rollback');
        $publishedRollback = $svc->publish($approvedRollback, $this->publisher);
        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $publishedRollback->status);
        $this->assertSame(McpContentProposal::STATUS_ROLLED_BACK, $published->fresh()->status);

        // Filament authorization & route access check: authorized reviewer allowed; cross-client user denied.
        $this->switchWebUser($this->approver);
        $this->assertTrue(McpContentProposalResource::canView($published->fresh()));
        $this->get('/admin/mcp-content-proposals/' . $published->uuid)
            ->assertStatus(200)
            ->assertSee('TP-4001');

        $cambroOnlyUser = User::factory()->create();
        $approverRole = Role::where('name', Role::ROLE_MCP_CONTENT_APPROVER)->firstOrFail();
        UserRoleAssignment::create(['user_id' => $cambroOnlyUser->id, 'role_id' => $approverRole->id, 'client_id' => $this->cambro->id, 'is_active' => true]);
        $this->switchWebUser($cambroOnlyUser);
        $this->assertFalse(McpContentProposalResource::canView($published->fresh()));
        $this->get('/admin/mcp-content-proposals/' . $published->uuid)->assertStatus(404);
    }

    public function test_stale_detection_uncertain_reconciliation_and_jp_single_user_pilot_exception(): void
    {
        $storeState = [
            'id' => 402,
            'sku' => 'TP-4002',
            'name' => 'Transmission Filter TP-4002',
            'type_id' => 'simple',
            'attribute_set_id' => 4,
            'price' => 29.50,
            'status' => 1,
            'visibility' => 4,
            'updated_at' => '2026-12-21 10:00:00',
            'custom_attributes' => [
                ['attribute_code' => 'short_description', 'value' => 'Original Filter Desc'],
            ],
        ];

        $putCall = 0;
        Http::fake(function (HttpClientRequest $req) use (&$storeState, &$putCall) {
            $url = $req->url();
            if ($req->method() === 'GET' && str_contains($url, '/V1/store/storeViews')) {
                return Http::response([['id' => 1, 'code' => 'default', 'website_id' => 1, 'is_active' => true]], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/V1/products/attributes/')) {
                return Http::response(['attribute_code' => 'short_description', 'scope' => 'store'], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/V1/products/TP-4002')) {
                return Http::response($storeState, 200);
            }
            if ($req->method() === 'PUT' && str_contains($url, '/rest/default/V1/products/TP-4002')) {
                $putCall++;
                // Simulate timeout even though Magento persisted the write remotely.
                $storeState['custom_attributes'][0]['value'] = '<p>Updated Filter Copy</p>';
                $storeState['updated_at'] = '2026-12-21 10:05:00';
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response([], 404);
        });

        // Grant proposer BOTH propose + approve + publish + configure explicit single-user pilot exception for JP.
        $approverRole = Role::where('name', Role::ROLE_MCP_CONTENT_APPROVER)->firstOrFail();
        $publisherRole = Role::where('name', Role::ROLE_MCP_CONTENT_PUBLISHER)->firstOrFail();
        UserRoleAssignment::create(['user_id' => $this->proposer->id, 'role_id' => $approverRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->proposer->id, 'role_id' => $publisherRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);

        $this->publishTranspartsConfig(requireDistinctApprover: false, selfApprovalIds: [$this->proposer->id]);

        $svc = app(McpContentProposalService::class);
        $res = $svc->propose(
            $this->transpart,
            $this->proposer,
            'TP-4002',
            'default',
            ['short_description' => '<p>Updated Filter Copy</p>'],
            'Single-user pilot self-approval check',
        );
        $proposal = McpContentProposal::where('uuid', $res['proposal_uuid'])->firstOrFail();

        $approved = $svc->approve($proposal, $this->proposer, 'JP pilot self-approval');
        $uncertain = $svc->publish($approved, $this->proposer);

        // Timeout enters uncertain_reconciliation_required with ZERO automatic retries.
        $this->assertSame(1, $putCall);
        $this->assertSame(McpContentProposal::STATUS_UNCERTAIN_RECONCILIATION, $uncertain->status);

        // Reconciliation detects the remote write persisted cleanly.
        $reconciled = $svc->reconcileUncertain($uncertain, $this->proposer);
        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $reconciled->status);

        // Now simulate external Magento edit before publishing a second proposal -> stale_blocked.
        $res2 = $svc->propose(
            $this->transpart,
            $this->proposer,
            'TP-4002',
            'default',
            ['meta_title' => 'TP-4002 Transmission Filter'],
        );
        $proposal2 = McpContentProposal::where('uuid', $res2['proposal_uuid'])->firstOrFail();
        $approved2 = $svc->approve($proposal2, $this->proposer);

        // External admin modifies product name in Magento.
        $storeState['updated_at'] = '2026-12-21 10:15:00';
        $stale = $svc->publish($approved2, $this->proposer);
        $this->assertSame(McpContentProposal::STATUS_STALE_BLOCKED, $stale->status);
    }

    public function test_proposals_can_be_created_reviewed_approved_and_rejected_while_writes_are_disabled_and_without_write_token(): void
    {
        // Configure global & client proposal mode ON while Magento writes stay OFF, and remove write token entirely.
        config([
            'mcp.writes_enabled' => false,
            'mcp.proposals_enabled' => true,
        ]);

        $this->transpart->update([
            'mcp_writes_enabled' => false,
            'mcp_proposals_enabled' => true,
        ]);

        $this->transpartIntegration->update([
            'credentials_json' => [
                'base_url' => 'https://transparts-magento.example.test',
                'access_token' => 'TRANSPARTS-SYNC-SECRET',
                'mcp_access_token' => 'TRANSPARTS-MCP-READ-SECRET',
            ],
        ]);

        $validator = new McpCatalogRuleValidator();
        $validated = $validator->validateConfiguration([
            'knowledge' => ['catalog_summary' => 'Aftermarket transmission parts supplier.'],
            'rules' => [
                'seo_rules' => [
                    'meta_title_max_length' => 120,
                    'meta_description_max_length' => 500,
                    'meta_description_recommended_min' => 70,
                    'meta_description_recommended_max' => 160,
                ],
                'technical_fact_rules' => [
                    'block_on_unverified_tokens' => true,
                    'must_preserve_existing_technical_tokens' => false,
                ],
                'write_protection_rules' => [
                    'locked_content_fields' => ['name'],
                ],
            ],
            'policy' => [
                'read_only_mode' => true,
                'proposals_enabled' => true,
                'writes_enabled' => false,
                'internal_staff_only' => false,
                'allowed_user_ids' => [$this->proposer->id, $this->approver->id, $this->readOnlyUser->id],
                'allowed_store_views' => ['transparts'],
                'writable_store_views' => ['transparts'],
                'require_distinct_approver' => true,
            ],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::query()->forClient($this->transpart->id)->active()->update(['status' => ClientMcpConfiguration::STATUS_ARCHIVED]);
        ClientMcpConfiguration::create([
            'client_id' => $this->transpart->id,
            'version' => ClientMcpConfiguration::nextVersionForClient($this->transpart->id),
            'schema_version' => '1.1',
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $validated['knowledge'],
            'rules_json' => $validated['rules'],
            'policy_json' => $validated['policy'],
            'created_by' => $this->proposer->id,
            'activated_by' => $this->proposer->id,
            'activated_at' => now(),
        ]);
        \Illuminate\Support\Facades\Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");

        $putCalled = false;
        $storeState = [
            'id' => 107,
            'sku' => 'BK107WS',
            'name' => 'BK107WS Bearing Kit',
            'type_id' => 'simple',
            'attribute_set_id' => 4,
            'price' => 89.50,
            'status' => 1,
            'visibility' => 4,
            'updated_at' => '2026-12-21 15:00:00',
            'custom_attributes' => [
                ['attribute_code' => 'short_description', 'value' => 'BK107WS manual transmission bearing kit with synchro rings'],
                ['attribute_code' => 'meta_description', 'value' => ''],
            ],
        ];

        Http::fake(function (HttpClientRequest $req) use (&$storeState, &$putCalled) {
            $url = $req->url();
            if ($req->method() === 'PUT') {
                $putCalled = true;

                return Http::response([], 500);
            }
            if (str_contains($url, '/V1/store/storeViews')) {
                return Http::response([
                    ['id' => 1, 'code' => 'transparts', 'website_id' => 1, 'is_active' => true],
                    ['id' => 2, 'code' => 'norcal_trans', 'website_id' => 2, 'is_active' => true],
                ], 200);
            }
            if (str_contains($url, '/V1/products/attributes/meta_description')) {
                return Http::response(['attribute_code' => 'meta_description', 'scope' => 'global'], 200);
            }
            if (str_contains($url, '/V1/products/BK107WS')) {
                return Http::response($storeState, 200);
            }

            return Http::response([], 404);
        });

        // 1. Read-only user (Noor equivalent) sees only 11 tools and is denied proposal creation & write governance.
        $readOnlyToken = $this->issueToken($this->readOnlyUser, $this->transpart);
        $roTools = $this->withToken($readOnlyToken)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(200);
        $roNames = collect($roTools->json('result.tools'))->pluck('name')->all();
        $this->assertCount(11, $roNames);
        $this->assertNotContains('propose_product_content_update', $roNames);

        $roCtx = $this->callMcp($readOnlyToken, 'transpart', 'get_customer_context_and_rules', []);
        $roCtx->assertJsonPath('result.structuredContent.safety_posture.read_only_mode', true)
            ->assertJsonPath('result.structuredContent.safety_posture.write_operations_enabled', false)
            ->assertJsonPath('result.structuredContent.safety_posture.proposal_workflow_enabled', true);

        // 2. Proposer sees 13 tools and successfully creates proposal WITHOUT write token or writes_enabled=true.
        //    When meta_description is global across multi-storefront Magento, propose() warns + sets safe_for_store_view_write=false while verifyForWrite() remains fail-closed.
        $proposerToken = $this->issueToken($this->proposer, $this->transpart);
        $propTools = $this->withToken($proposerToken)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])
            ->assertStatus(200);
        $this->assertCount(13, collect($propTools->json('result.tools'))->pluck('name')->all());

        $proposeResp = $this->callMcp($proposerToken, 'transpart', 'propose_product_content_update', [
            'sku' => 'BK107WS',
            'store_code' => 'transparts',
            'proposed_fields' => [
                'meta_description' => 'Shop BK107WS Bearing Kit: manual transmission bearing kit with synchro rings at Transparts Warehouse.',
            ],
            'rationale' => 'Populate SEO meta_description grounded strictly in verified product facts.',
        ]);
        $proposeResp->assertJsonPath('result.structuredContent.created', true)
            ->assertJsonPath('result.structuredContent.status', McpContentProposal::STATUS_PENDING_APPROVAL)
            ->assertJsonPath('result.structuredContent.attribute_scope_snapshot.attribute_scopes.meta_description', 'global')
            ->assertJsonPath('result.structuredContent.attribute_scope_snapshot.safe_for_store_view_write', false);

        $warningRules = collect($proposeResp->json('result.structuredContent.validation.warnings'))->pluck('rule')->all();
        $this->assertContains('attribute_scope.global_cross_storefront_impact', $warningRules);

        // Confirm verifyForWrite() still throws fail-closed for global attribute on multi-storefront Magento.
        $scopeBlocked = false;
        try {
            $this->switchWebUser($this->proposer);
            (new \App\Services\Connectors\Magento\MagentoAttributeScopeVerifier())->verifyForWrite(
                $this->transpart,
                $this->transpartIntegration,
                'transparts',
                ['meta_description'],
                ['transparts'],
            );
        } catch (MagentoPolicyViolationException) {
            $scopeBlocked = true;
        }
        $this->assertTrue($scopeBlocked);

        $uuid = (string) $proposeResp->json('result.structuredContent.proposal_uuid');
        $proposal = McpContentProposal::where('uuid', $uuid)->firstOrFail();

        // Read back via get_content_proposals tool.
        $listProposals = $this->callMcp($proposerToken, 'transpart', 'get_content_proposals', ['sku' => 'BK107WS']);
        $listProposals->assertJsonPath('result.structuredContent.count', 1);

        // 3. Approver can approve in Forge while Magento publication is disabled, and Filament shows held banner & no Publish button.
        $svc = app(McpContentProposalService::class);
        $approved = $svc->approve($proposal, $this->approver, 'Content approved while writes remain disabled');
        $this->assertSame(McpContentProposal::STATUS_APPROVED, $approved->status);

        $this->switchWebUser($this->approver);
        $this->get('/admin/mcp-content-proposals/' . $approved->uuid)
            ->assertStatus(200)
            ->assertSee('Magento Publication Disabled')
            ->assertDontSee('Publish to Magento');

        // 4. Attempting publish() fails closed and sends ZERO PUT requests to Magento.
        $publishBlocked = false;
        try {
            $svc->publish($approved, $this->publisher);
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $publishBlocked = true;
        }
        $this->assertTrue($publishBlocked);
        $this->assertFalse($putCalled);

        // 5. Approver can reject cleanly without writes enabled.
        $rejected = $svc->reject($approved, $this->approver, 'Superseded by revised SEO wording');
        $this->assertSame(McpContentProposal::STATUS_REJECTED, $rejected->status);
        $this->assertFalse($putCalled);
    }

    public function test_mcp_pilot_proposal_command_inspects_and_proposes_cleanly_via_queue(): void
    {
        config([
            'mcp.writes_enabled' => false,
            'mcp.proposals_enabled' => true,
        ]);

        $this->transpart->update([
            'mcp_writes_enabled' => false,
            'mcp_proposals_enabled' => true,
        ]);
        $this->publishTranspartsConfig(requireDistinctApprover: false, selfApprovalIds: [$this->proposer->id]);

        Http::fake([
            'https://transparts-magento.example.test/rest/all/V1/store/storeViews' => Http::response([
                ['id' => 1, 'code' => 'default', 'name' => 'Default Store View', 'website_id' => 1, 'store_group_id' => 1, 'is_active' => true],
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/products/attributes/*' => Http::response([
                'attribute_code' => 'meta_description',
                'scope' => 'store',
                'is_global' => 0,
                'frontend_input' => 'textarea',
            ], 200),
            'https://transparts-magento.example.test/rest/*/V1/products/TP-4001' => Http::response([
                'id' => 401,
                'sku' => 'TP-4001',
                'name' => '4L60E Master Rebuild Kit TP-4001',
                'type_id' => 'simple',
                'attribute_set_id' => 4,
                'price' => 199.99,
                'status' => 1,
                'visibility' => 4,
                'updated_at' => '2026-12-21 12:00:00',
                'custom_attributes' => [
                    ['attribute_code' => 'short_description', 'value' => 'OEM rebuild kit for 4L60E'],
                    ['attribute_code' => 'meta_description', 'value' => ''],
                ],
            ], 200),
        ]);

        $inspectCode = \Illuminate\Support\Facades\Artisan::call('mcp:pilot-proposal', [
            'client' => 'transpart',
            '--sku' => 'TP-4001',
            '--store' => 'default',
            '--inspect' => true,
            '--json' => true,
        ]);
        $inspectOut = \Illuminate\Support\Facades\Artisan::output();
        $inspectJson = json_decode($inspectOut, true);
        $this->assertSame(0, $inspectCode, $inspectOut);
        $this->assertSame('success', $inspectJson['audit_status'] ?? null, $inspectOut);
        $this->assertNotEmpty($inspectJson['live_baseline_fingerprint'] ?? null, $inspectOut);

        $proposeCode = \Illuminate\Support\Facades\Artisan::call('mcp:pilot-proposal', [
            'client' => 'transpart',
            '--sku' => 'TP-4001',
            '--store' => 'default',
            '--propose' => true,
            '--proposer-id' => $this->proposer->id,
            '--fields-json' => json_encode(['meta_description' => '4L60E Master Rebuild Kit TP-4001 OEM rebuild kit for 4L60E transmission service.']),
            '--rationale' => 'CLI pilot proposal test',
            '--idempotency-key' => 'cli-pilot-test-1',
            '--json' => true,
        ]);
        $proposeOut = \Illuminate\Support\Facades\Artisan::output();
        $this->assertSame(0, $proposeCode, $proposeOut);

        $this->assertDatabaseHas('mcp_content_proposals', [
            'client_id' => $this->transpart->id,
            'sku' => 'TP-4001',
            'store_code' => 'default',
            'status' => McpContentProposal::STATUS_PENDING_APPROVAL,
        ]);
    }

    public function test_html_crlf_nbsp_normalization_preserves_verification_and_exact_raw_rollback(): void
    {
        $executor = app(\App\Services\Mcp\Commerce\Magento\MagentoProductContentWriteExecutor::class);

        $origRaw = "<p>Rebuild Kit. Please idenitfy what you have!</p>\r\n<p>&nbsp;</p>";
        $propNormalized = "<p>Rebuild Kit. Please identify what you have!</p>\n<p>\u{00A0}</p>";
        $magentoReEncoded = "<p>Rebuild Kit. Please identify what you have!</p>\r\n<p>&nbsp;</p>";

        $htmlCmp = $executor->compareFieldValues('short_description', $magentoReEncoded, $propNormalized);
        $this->assertTrue($htmlCmp['matches']);
        $this->assertFalse($htmlCmp['exact_byte_match']);

        $textDiffCmp = $executor->compareFieldValues('short_description', '<p>Rebuild Kit. Modified text</p>', $propNormalized);
        $this->assertFalse($textDiffCmp['matches']);

        $plainCmp = $executor->compareFieldValues('meta_description', "Line1\r\nLine2", "Line1\nLine2");
        $this->assertFalse($plainCmp['matches']);

        // End-to-end publish + rollback where Magento normalizes NBSP/CRLF on read-back, then restores exact raw 681-byte style baseline.
        $storeState = [
            'id' => 5,
            'sku' => 'BK107WS',
            'name' => 'BK107WS - GM Chevy Ford T5 5 Speed Transmission Rebuild Kit',
            'type_id' => 'simple',
            'attribute_set_id' => 4,
            'price' => 171.67,
            'status' => 1,
            'visibility' => 4,
            'updated_at' => '2026-12-07 17:18:47',
            'custom_attributes' => [
                ['attribute_code' => 'short_description', 'value' => $origRaw],
            ],
        ];
        $globalState = $storeState;
        $siblingState = $storeState;
        $capturedPutValues = [];

        Http::fake(function (HttpClientRequest $req) use (&$storeState, &$globalState, &$siblingState, &$capturedPutValues) {
            $url = $req->url();
            if ($req->method() === 'GET' && str_contains($url, '/V1/store/storeViews')) {
                return Http::response([
                    ['id' => 1, 'code' => 'default', 'website_id' => 1, 'is_active' => true],
                    ['id' => 2, 'code' => 'trans_es', 'website_id' => 2, 'is_active' => true],
                ], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/V1/products/attributes/')) {
                return Http::response(['attribute_code' => 'short_description', 'scope' => 'store'], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/default/V1/products/BK107WS')) {
                return Http::response($storeState, 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/all/V1/products/BK107WS')) {
                return Http::response($globalState, 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/trans_es/V1/products/BK107WS')) {
                return Http::response($siblingState, 200);
            }
            if ($req->method() === 'PUT' && str_contains($url, '/rest/default/V1/products/BK107WS')) {
                $body = $req->data();
                $newVal = (string) ($body['product']['custom_attributes'][0]['value'] ?? '');
                $capturedPutValues[] = $newVal;
                // Simulate Magento WYSIWYG/DB re-encoding \u{00A0} -> &nbsp; and LF -> CRLF on read-back!
                $withCrLf = (string) preg_replace('/\r\n|\r|\n/', "\r\n", $newVal);
                $storeState['custom_attributes'][0]['value'] = str_replace("\u{00A0}", '&nbsp;', $withCrLf);
                $storeState['updated_at'] = '2026-12-22 15:50:00';

                return Http::response($storeState, 200);
            }

            return Http::response([], 404);
        });

        $svc = app(McpContentProposalService::class);
        $res = $svc->propose(
            $this->transpart,
            $this->proposer,
            'BK107WS',
            'default',
            ['short_description' => str_replace('idenitfy', 'identify', $origRaw)],
            'Verify HTML CRLF/NBSP round-trip',
        );
        $proposal = McpContentProposal::where('uuid', $res['proposal_uuid'])->firstOrFail();
        $approved = $svc->approve($proposal, $this->approver, 'Approved');
        $published = $svc->publish($approved, $this->publisher);

        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $published->status, (string) $published->failure_reason);
        $this->assertTrue((bool) ($published->verification_result_json['verified'] ?? false));
        $this->assertFalse((bool) ($published->verification_result_json['exact_byte_match_by_field']['short_description'] ?? true));

        // Rollback sends exact raw pre-write string ($origRaw including \r\n and &nbsp;) and verifies cleanly.
        $rollback = $svc->createRollbackProposal($published, $this->proposer, 'Restore exact raw HTML');
        $this->assertSame($origRaw, $rollback->proposed_values_json['short_description']);

        $approvedRb = $svc->approve($rollback, $this->approver, 'Approve rollback');
        $publishedRb = $svc->publish($approvedRb, $this->publisher);
        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $publishedRb->status);
        $this->assertSame($origRaw, $capturedPutValues[1]);
        $this->assertSame(McpContentProposal::STATUS_ROLLED_BACK, $published->fresh()->status);
    }

    public function test_operational_write_window_pins_single_proposal_and_rollback_flags_use_default_followup(): void
    {
        $this->transpart->update(['mcp_proposals_enabled' => true]);
        $origHtml = "<p>Rebuild Kit. Please idenitfy what you have!</p>\r\n<p>&nbsp;</p>";
        $storeState = [
            'id' => 5,
            'sku' => 'BK107WS',
            'name' => 'BK107WS - GM Chevy Ford T5 5 Speed Transmission Rebuild Kit',
            'type_id' => 'simple',
            'attribute_set_id' => 4,
            'price' => 171.67,
            'status' => 1,
            'visibility' => 4,
            'updated_at' => '2026-12-07 17:18:47',
            'custom_attributes' => [
                ['attribute_code' => 'short_description', 'value' => $origHtml],
                ['attribute_code' => 'meta_description', 'value' => 'Existing global meta description'],
            ],
        ];
        $globalState = $storeState;
        $siblingState = $storeState;

        Http::fake(function (HttpClientRequest $req) use (&$storeState, &$globalState, &$siblingState) {
            $url = $req->url();
            if ($req->method() === 'GET' && str_contains($url, '/V1/store/storeViews')) {
                return Http::response([
                    ['id' => 1, 'code' => 'default', 'website_id' => 1, 'is_active' => true],
                    ['id' => 2, 'code' => 'trans_es', 'website_id' => 2, 'is_active' => true],
                ], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/V1/products/attributes/')) {
                return Http::response(['attribute_code' => 'short_description', 'scope' => 'store'], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/default/V1/products/BK107WS')) {
                return Http::response($storeState, 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/all/V1/products/BK107WS')) {
                return Http::response($globalState, 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/rest/trans_es/V1/products/BK107WS')) {
                return Http::response($siblingState, 200);
            }
            if ($req->method() === 'PUT' && str_contains($url, '/rest/default/V1/products/BK107WS')) {
                $body = $req->data();
                $storeState['custom_attributes'][0]['value'] = (string) ($body['product']['custom_attributes'][0]['value'] ?? '');
                $storeState['updated_at'] = '2026-12-22 19:40:00';

                return Http::response($storeState, 200);
            }

            return Http::response([], 404);
        });

        $svc = app(McpContentProposalService::class);
        $res1 = $svc->propose(
            $this->transpart,
            $this->proposer,
            'BK107WS',
            'default',
            ['short_description' => str_replace('idenitfy', 'identify', $origHtml)],
            'Allowed pinned proposal',
        );
        $proposal1 = $svc->approve(McpContentProposal::where('uuid', $res1['proposal_uuid'])->firstOrFail(), $this->approver);

        $res2 = $svc->propose(
            $this->transpart,
            $this->proposer,
            'BK107WS',
            'default',
            ['short_description' => '<p>Rebuild Kit. Please identify what you have! Second edit.</p>'],
            'Non-pinned proposal must be blocked',
        );
        $proposal2 = $svc->approve(McpContentProposal::where('uuid', $res2['proposal_uuid'])->firstOrFail(), $this->approver);

        // Turn static config('mcp.writes_enabled') OFF and enable operational write window pinned strictly to proposal1.
        config(['mcp.writes_enabled' => false]);
        $auth = app(McpAuthorizationService::class);
        $auth->setGlobalMcpWriteWindow(
            enabled: true,
            allowedClient: $this->transpart,
            allowedProposalUuid: $proposal1->uuid,
            ttlMinutes: 10,
            actor: $this->publisher,
            reason: 'Unit test pinned write lease',
        );

        // Proposal 2 MUST be rejected because the write lease is pinned strictly to proposal1->uuid!
        $blockedOther = false;
        try {
            $svc->publish($proposal2, $this->publisher);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $blockedOther = str_contains($e->getMessage(), $proposal1->uuid);
        }
        $this->assertTrue($blockedOther);

        // Publishing pinned proposal1 via CLI --publish succeeds.
        $pubCode = \Illuminate\Support\Facades\Artisan::call('mcp:pilot-proposal', [
            'client' => 'transpart',
            '--publish' => true,
            '--proposal-uuid' => $proposal1->uuid,
            '--publisher-id' => $this->publisher->id,
            '--json' => true,
        ]);
        $pubOut = \Illuminate\Support\Facades\Artisan::output();
        $this->assertSame(0, $pubCode, $pubOut);
        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $proposal1->fresh()->status);

        // Disable operational write window again and confirm writes are immediately blocked.
        $auth->setGlobalMcpWriteWindow(false, actor: $this->publisher, reason: 'Re-lock after test');
        $this->assertFalse($auth->isGlobalWritesEnabled($this->transpart));

        $reLocked = false;
        try {
            $svc->publish($proposal2->fresh(), $this->publisher);
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $reLocked = true;
        }
        $this->assertTrue($reLocked);

        // Prepare rollback via CLI --prepare-rollback while writes are OFF; stays pending_approval and flags Use Default Value followup.
        $rbCode = \Illuminate\Support\Facades\Artisan::call('mcp:pilot-proposal', [
            'client' => 'transpart',
            '--prepare-rollback' => true,
            '--proposal-uuid' => $proposal1->uuid,
            '--proposer-id' => $this->proposer->id,
            '--rationale' => 'Prepare rollback with Use Default Value accounting',
            '--json' => true,
        ]);
        $rbOut = \Illuminate\Support\Facades\Artisan::output();
        $this->assertSame(0, $rbCode, $rbOut);

        $rbJson = json_decode($rbOut, true);
        $rbProposal = McpContentProposal::where('uuid', $rbJson['rollback_proposal_uuid'] ?? '')->firstOrFail();
        $this->assertSame(McpContentProposal::TYPE_ROLLBACK, $rbProposal->proposal_type);
        $this->assertSame(McpContentProposal::STATUS_PENDING_APPROVAL, $rbProposal->status);
        $this->assertSame(['short_description'], $rbProposal->validation_result_json['manual_use_default_restoration_fields'] ?? []);
        $this->assertSame('rollback.magento_use_default_manual_followup', $rbProposal->validation_result_json['warnings'][0]['rule'] ?? null);
    }

    /**
     * @param  list<int>  $selfApprovalIds
     */
    private function publishTranspartsConfig(bool $requireDistinctApprover = true, array $selfApprovalIds = []): void
    {
        $validator = new McpCatalogRuleValidator();
        $validated = $validator->validateConfiguration([
            'knowledge' => ['brand_voice' => 'Technical and exact'],
            'rules' => [
                'description_formatting' => [
                    'allow_html' => true,
                    'allowed_html_tags' => ['p', 'strong', 'em', 'ul', 'li', 'br'],
                ],
                'seo_rules' => [
                    'meta_title_max_length' => 120,
                    'meta_description_max_length' => 300,
                ],
                'technical_fact_rules' => [
                    'block_on_unverified_tokens' => true,
                ],
            ],
            'policy' => [
                'read_only_mode' => false,
                'writes_enabled' => true,
                'allowed_store_views' => ['default', 'trans_es'],
                'writable_store_views' => ['default'],
                'require_distinct_approver' => $requireDistinctApprover,
                'self_approval_exception_user_ids' => $selfApprovalIds,
            ],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::query()->forClient($this->transpart->id)->active()->update(['status' => ClientMcpConfiguration::STATUS_ARCHIVED]);

        $version = ClientMcpConfiguration::nextVersionForClient($this->transpart->id);
        ClientMcpConfiguration::create([
            'client_id' => $this->transpart->id,
            'version' => $version,
            'schema_version' => '1.1',
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $validated['knowledge'],
            'rules_json' => $validated['rules'],
            'policy_json' => $validated['policy'],
            'created_by' => $this->proposer->id,
            'activated_by' => $this->proposer->id,
            'activated_at' => now(),
        ]);

        \Illuminate\Support\Facades\Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");
    }

    private function switchWebUser(User $user): self
    {
        $this->flushHeaders();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->app['session.store']->flush();

        return $this->actingAs($user, 'web')
            ->withSession(['password_hash_web' => $user->getAuthPassword()]);
    }

    private function issueToken(User $user, Client $client): string
    {
        Passport::loadKeysFrom(storage_path());

        $this->flushHeaders();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->app['session.store']->flush();

        $redirect = 'https://chatgpt.com/connector_platform_oauth_redirect';
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Phase3 Test Client ' . $user->id,
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $oauthClientId = (string) $reg->json('client_id');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authGet = $this->switchWebUser($user)->get('/oauth/authorize?' . http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => "mcp:use mcp:client:{$client->slug}",
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'p3-state-' . $user->id,
        ]))->assertStatus(200);

        preg_match('/name="auth_token"\s+value="([^"]+)"/', (string) $authGet->getContent(), $matches);

        $approve = $this->actingAs($user, 'web')
            ->withSession(['password_hash_web' => $user->getAuthPassword()])
            ->post('/oauth/authorize', [
                'auth_token' => $matches[1],
                'forge_client_slug' => $client->slug,
            ])->assertStatus(302);

        parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $cbQuery);

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders();

        $tok = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
            'code' => $cbQuery['code'],
        ])->assertStatus(200);

        return (string) $tok->json('access_token');
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function callMcp(string $bearer, string $slug, string $tool, array $arguments)
    {
        return $this->withToken($bearer)->postJson("/mcp/{$slug}", [
            'jsonrpc' => '2.0',
            'id' => random_int(10, 99999),
            'method' => 'tools/call',
            'params' => [
                'name' => $tool,
                'arguments' => $arguments,
            ],
        ])->assertStatus(200);
    }
}
