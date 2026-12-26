<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Filament\Pages\AgencyDashboard;
use App\Filament\Pages\EngineerDashboard;
use App\Filament\Pages\ManagerDashboard;
use App\Filament\Resources\ClientMeetingResource;
use App\Filament\Resources\ClientResource;
use App\Filament\Resources\DeploymentResource;
use App\Filament\Resources\IntegrationResource;
use App\Filament\Resources\PmConnectionResource;
use App\Filament\Resources\SystemPromptResource;
use App\Filament\Resources\UserResource;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\Integration;
use App\Models\McpAuditLog;
use App\Models\McpContentProposal;
use App\Models\McpUsageDailyRollup;
use App\Models\Role;
use App\Models\SystemPrompt;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Policies\ClientPolicy;
use App\Policies\IntegrationPolicy;
use App\Policies\UserPolicy;
use App\Services\ApprovalService;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpUsageTracker;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use App\Services\Mcp\Rules\McpContentProposalValidator;
use App\Services\Mcp\TranspartsPilotConfigurationBuilder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemPromptSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

class McpPhase4aUsabilitySecurityAndPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private Client $transpart;

    private Client $otherClient;

    private Integration $transpartIntegration;

    private Integration $otherIntegration;

    private User $internalAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'app.env' => 'production',
            'mcp.enabled' => true,
            'mcp.allow_external_customers' => false,
            'mcp.approved_pilot_client_slugs' => ['transpart', 'other-store'],
            'mcp.writes_enabled' => false,
            'mcp.read_only_mode' => true,
        ]);

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SystemPromptSeeder::class);

        $this->ensurePassportKeysAndPersonalClient();

        $this->internalAdmin = User::factory()->create([
            'name' => 'Internal Operator',
            'email' => 'operator@technopath.co',
            'is_admin' => true,
        ]);
        $superRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        UserRoleAssignment::create([
            'user_id' => $this->internalAdmin->id,
            'role_id' => $superRole->id,
            'is_active' => true,
        ]);

        $this->transpart = Client::create([
            'name' => 'Transparts Warehouse',
            'slug' => 'transpart',
            'industry' => 'Aftermarket Auto Parts',
            'platform_type' => 'adobe_commerce',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
            'mcp_pilot_approved' => true,
            'mcp_proposals_enabled' => true,
            'mcp_writes_enabled' => false,
            'is_internal' => false,
        ]);

        $this->otherClient = Client::create([
            'name' => 'Other Storefront',
            'slug' => 'other-store',
            'industry' => 'Retail',
            'platform_type' => 'adobe_commerce',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
            'mcp_pilot_approved' => true,
            'mcp_proposals_enabled' => true,
            'mcp_writes_enabled' => false,
            'is_internal' => false,
        ]);

        $this->transpartIntegration = Integration::create([
            'client_id' => $this->transpart->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://transparts.example.test',
                'access_token' => 'SYNC-SECRET-TOKEN',
                'mcp_access_token' => 'READ-SECRET-TOKEN',
                'mcp_write_access_token' => 'WRITE-SECRET-TOKEN',
                'mcp_consumer_key' => 'READ-OAUTH-KEY',
                'mcp_consumer_secret' => 'READ-OAUTH-SECRET',
                'mcp_access_token_secret' => 'READ-OAUTH-TOKEN-SECRET',
                'admin_username' => 'legacy_sync_admin',
                'admin_password' => 'LEGACY-ADMIN-PASS',
            ],
            'last_sync_at' => now()->subHour(),
        ]);

        $this->otherIntegration = Integration::create([
            'client_id' => $this->otherClient->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://other-store.example.test',
                'mcp_access_token' => 'OTHER-READ-SECRET',
            ],
        ]);
    }

    public function test_external_user_rbac_and_multi_role_isolation_blocks_internal_resources_and_cross_tenant_access(): void
    {
        $clientUserRole = Role::where('name', Role::ROLE_CLIENT_USER)->firstOrFail();
        $custAdminRole = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();
        $poRole = Role::where('name', Role::ROLE_PRODUCT_OWNER)->firstOrFail();
        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();
        $approverRole = Role::where('name', Role::ROLE_MCP_CONTENT_APPROVER)->firstOrFail();
        $engineerRole = Role::where('name', Role::ROLE_ENGINEER)->firstOrFail();

        $systemPrompt = SystemPrompt::firstOrFail();

        // 1. External user with mixed customer + PO + MCP roles on Transparts only.
        $kellyMixed = User::factory()->create([
            'name' => 'Kelly Mixed Roles',
            'email' => 'kelly@transpartswarehouse.example',
            'is_admin' => false,
        ]);

        foreach ([$clientUserRole, $custAdminRole, $poRole, $proposerRole, $approverRole] as $role) {
            UserRoleAssignment::create([
                'user_id' => $kellyMixed->id,
                'role_id' => $role->id,
                'client_id' => $this->transpart->id,
                'is_active' => true,
            ]);
        }

        $this->assertFalse($kellyMixed->isInternalStaff());
        $this->assertTrue($kellyMixed->isClientOnly());
        $this->assertFalse($kellyMixed->isSuperAdmin());

        $this->actingAs($kellyMixed);

        // Internal dashboards, credentials, clients, prompts, and delivery resources MUST stay blocked.
        $this->assertFalse(IntegrationResource::canViewAny());
        $this->assertFalse(IntegrationResource::canCreate());
        $this->assertFalse(IntegrationResource::canEdit($this->transpartIntegration));
        $this->assertFalse(IntegrationResource::canDelete($this->transpartIntegration));
        $this->assertFalse((new IntegrationPolicy())->viewAny($kellyMixed));
        $this->assertFalse((new IntegrationPolicy())->view($kellyMixed, $this->transpartIntegration));
        $this->assertFalse(ClientResource::canViewAny());
        $this->assertFalse((new ClientPolicy())->viewAny($kellyMixed));
        $this->assertFalse((new ClientPolicy())->view($kellyMixed, $this->transpart));
        $this->assertFalse(ManagerDashboard::canAccess());
        $this->assertFalse(EngineerDashboard::canAccess());
        $this->assertFalse(AgencyDashboard::canAccess());
        $this->assertFalse(DeploymentResource::canViewAny());
        $this->assertFalse(PmConnectionResource::canViewAny());
        $this->assertFalse(ClientMeetingResource::canCreate());
        $this->assertFalse(SystemPromptResource::canViewAny());
        $this->assertFalse(SystemPromptResource::canEdit($systemPrompt));

        // Customer Admin CAN access tenant-scoped User management for own customer only, never internal roles or Client B.
        $this->assertTrue(UserResource::canViewAny());
        $this->assertTrue(UserPolicy::canAssignRole($kellyMixed, Role::ROLE_CLIENT_USER, $this->transpart->id));
        $this->assertFalse(UserPolicy::canAssignRole($kellyMixed, Role::ROLE_ENGINEER, $this->transpart->id));
        $this->assertFalse(UserPolicy::canAssignRole($kellyMixed, Role::ROLE_PRODUCT_OWNER, $this->transpart->id));
        $this->assertFalse(UserPolicy::canAssignRole($kellyMixed, Role::ROLE_CLIENT_USER, $this->otherClient->id));
        $this->assertFalse(UserPolicy::canAssignRole($kellyMixed, Role::ROLE_CLIENT_USER, null));

        // Cross-tenant isolation on MCP tools & self-approval block even when exception list includes user ID.
        $validator = new McpCatalogRuleValidator();
        $cfg = $validator->validateConfiguration([
            'rules' => [],
            'policy' => [
                'read_only_mode' => true,
                'proposals_enabled' => true,
                'internal_staff_only' => false,
                'allowed_store_views' => ['transparts'],
                'writable_store_views' => ['transparts'],
                'require_distinct_approver' => false,
                'self_approval_exception_user_ids' => [$kellyMixed->id],
            ],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::create([
            'client_id' => $this->transpart->id,
            'version' => 1,
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $cfg['knowledge'],
            'rules_json' => $cfg['rules'],
            'policy_json' => $cfg['policy'],
            'created_by' => $this->internalAdmin->id,
            'activated_by' => $this->internalAdmin->id,
            'activated_at' => now(),
        ]);

        $mcpAuth = app(McpAuthorizationService::class);
        $this->assertTrue($mcpAuth->isUserAuthorizedForClient($kellyMixed, $this->transpart));
        $this->assertFalse($mcpAuth->isUserAuthorizedForClient($kellyMixed, $this->otherClient));

        $ownProposal = McpContentProposal::create([
            'client_id' => $this->transpart->id,
            'integration_id' => $this->transpartIntegration->id,
            'proposal_type' => McpContentProposal::TYPE_CONTENT_UPDATE,
            'platform' => 'adobe_commerce',
            'sku' => 'BK107WS',
            'magento_product_id' => 5,
            'store_code' => 'transparts',
            'configuration_version' => 1,
            'status' => McpContentProposal::STATUS_PENDING_APPROVAL,
            'changed_fields_json' => ['short_description'],
            'before_values_json' => ['short_description' => 'Old'],
            'proposed_values_json' => ['short_description' => 'New'],
            'baseline_fingerprint' => 'abc',
            'validation_result_json' => ['valid' => true],
            'proposed_by_user_id' => $kellyMixed->id,
            'expires_at' => now()->addDays(2),
        ]);

        // External users must NEVER self-approve even if mistakenly added to self_approval_exception_user_ids.
        $this->assertFalse(ApprovalService::canApprove($kellyMixed, $ownProposal, 'mcp_content_proposal'));

        // Explicit internal staff role (engineer) DOES classify user as internal staff.
        $internalEngineer = User::factory()->create([
            'name' => 'Internal Engineer',
            'email' => 'eng@technopath.co',
            'is_admin' => false,
        ]);
        UserRoleAssignment::create([
            'user_id' => $internalEngineer->id,
            'role_id' => $engineerRole->id,
            'client_id' => $this->transpart->id,
            'is_active' => true,
        ]);
        $this->assertTrue($internalEngineer->isInternalStaff());
        $this->assertFalse($internalEngineer->isClientOnly());
        $this->actingAs($internalEngineer);
        $this->assertTrue(EngineerDashboard::canAccess());
    }

    public function test_bulk_get_product_details_supports_up_to_20_skus_with_single_sku_parity_and_cache_isolation(): void
    {
        $noor = $this->seedReadOnlyTranspartConfig();

        Http::fake([
            'https://transparts.example.test/rest/transparts/V1/products/BK107WS' => Http::response(
                $this->makeMagentoProduct(5, 'BK107WS', 'BK107WS - Kit', 171.67, 'First store desc'),
                200
            ),
            'https://transparts.example.test/rest/transparts/V1/products?*' => function ($request) {
                $query = (string) parse_url($request->url(), PHP_URL_QUERY);
                $items = [];
                if (str_contains($query, 'BK107WS')) {
                    $items[] = $this->makeMagentoProduct(5, 'BK107WS', 'BK107WS - Kit', 171.67, 'First store desc');
                }
                if (str_contains($query, 'BK149WS')) {
                    $items[] = $this->makeMagentoProduct(6, 'BK149WS', 'BK149WS - World Class Kit', 189.0, 'World Class desc');
                }
                if (str_contains($query, '36004B')) {
                    $items[] = $this->makeMagentoProduct(7, '36004B', '36004B Kit', 50.0, 'Bushing kit');
                }

                return Http::response(['items' => $items, 'total_count' => count($items)], 200);
            },
            'https://transparts.example.test/rest/norcal_trans/V1/products?*' => Http::response([
                'items' => [
                    $this->makeMagentoProduct(5, 'BK107WS', 'BK107WS - Norcal Kit', 175.0, 'Norcal desc'),
                ],
                'total_count' => 1,
            ], 200),
            'https://other-store.example.test/rest/all/V1/products?*' => Http::response([
                'items' => [
                    $this->makeMagentoProduct(99, 'BK107WS', 'Other Tenant SKU', 99.99, 'Other tenant'),
                ],
                'total_count' => 1,
            ], 200),
        ]);

        $token = $this->issueToken($noor, $this->transpart);

        // Read-only user sees all 11 read/diagnostic tools (bulk lookup merged into get_product_details; no 14th tool).
        $listResp = $this->withToken($token)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(200);
        $this->assertCount(11, $listResp->json('result.tools'));
        $this->assertContains('get_product_details', collect($listResp->json('result.tools'))->pluck('name')->all());

        // When proposal tools are enabled in policy and user holds explicit mcp_content_proposer assignment, all 13 tools register.
        $activeCfg = ClientMcpConfiguration::where('client_id', $this->transpart->id)->where('status', ClientMcpConfiguration::STATUS_ACTIVE)->firstOrFail();
        $policy = $activeCfg->policy_json;
        $policy['allowed_tools'] = McpCatalogRuleValidator::ALL_KNOWN_TOOLS;
        $activeCfg->update(['policy_json' => $policy]);
        Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");

        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();
        UserRoleAssignment::firstOrCreate(
            ['user_id' => $this->internalAdmin->id, 'role_id' => $proposerRole->id, 'client_id' => $this->transpart->id],
            ['is_active' => true],
        );

        $adminToken = $this->issueToken($this->internalAdmin, $this->transpart);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $adminListResp = $this->withToken($adminToken)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])
            ->assertStatus(200);
        $this->assertCount(13, $adminListResp->json('result.tools'));
        \Illuminate\Support\Facades\Auth::forgetGuards();

        // Single-SKU call first (populates transparts:BK107WS cache).
        $singleResp = $this->callTool($token, 'transpart', 'get_product_details', [
            'sku' => 'BK107WS',
            'store_code' => 'transparts',
        ])->assertStatus(200);
        $singleCompliance = $singleResp->json('result.structuredContent.rule_compliance');
        $singleProduct = $singleResp->json('result.structuredContent.product');

        // Batch call requesting BK107WS (cached!), BK149WS, and MISSING_SKU -> only 1 Magento GET for uncached SKUs.
        $batchResp = $this->callTool($token, 'transpart', 'get_product_details', [
            'skus' => ['BK107WS', 'BK149WS', 'MISSING_SKU', 'BK149WS'],
            'store_code' => 'transparts',
        ])->assertStatus(200);

        $batchResp->assertJsonPath('result.structuredContent.requested_count', 3)
            ->assertJsonPath('result.structuredContent.found_count', 2)
            ->assertJsonPath('result.structuredContent.error_count', 1)
            ->assertJsonPath('result.structuredContent.items.0.sku', 'BK107WS')
            ->assertJsonPath('result.structuredContent.items.1.sku', 'BK149WS')
            ->assertJsonPath('result.structuredContent.errors.0.sku', 'MISSING_SKU')
            ->assertJsonPath('result.structuredContent.errors.0.error_code', 'not_found');

        $this->assertSame($singleProduct, $batchResp->json('result.structuredContent.items.0.product'));
        $this->assertSame($singleCompliance, $batchResp->json('result.structuredContent.items.0.rule_compliance'));

        // Confirm another storefront & another tenant do NOT collide with cached BK107WS.
        $norcalResp = $this->callTool($token, 'transpart', 'get_product_details', [
            'skus' => ['BK107WS'],
            'store_code' => 'norcal_trans',
        ])->assertStatus(200);
        $this->assertSame('BK107WS - Norcal Kit', $norcalResp->json('result.structuredContent.items.0.product.name'));

        $otherUser = User::factory()->create(['email' => 'other@technopath.co', 'is_admin' => false]);
        $otherEngineerRole = Role::where('name', Role::ROLE_ENGINEER)->firstOrFail();
        UserRoleAssignment::create([
            'user_id' => $otherUser->id,
            'role_id' => $otherEngineerRole->id,
            'client_id' => $this->otherClient->id,
            'is_active' => true,
        ]);
        $otherToken = $this->issueToken($otherUser, $this->otherClient);
        $otherResp = $this->callTool($otherToken, 'other-store', 'get_product_details', [
            'skus' => ['BK107WS'],
        ])->assertStatus(200);
        $this->assertSame('Other Tenant SKU', $otherResp->json('result.structuredContent.items.0.product.name'));

        // Exact HTTP calls sent: 1 single transparts + 1 batch transparts + 1 norcal + 1 other-store = 4 total.
        Http::assertSentCount(4);

        // Reject >20 unique SKUs cleanly.
        $tooMany = array_map(static fn (int $i): string => "SKU-{$i}", range(1, 21));
        $overResp = $this->callTool($token, 'transpart', 'get_product_details', [
            'skus' => $tooMany,
            'store_code' => 'transparts',
        ]);
        $this->assertTrue(
            $overResp->getStatusCode() === 422 || (bool) $overResp->json('result.isError'),
            'Expected validation error when requesting >20 SKUs.'
        );
    }

    public function test_rate_limit_429_telemetry_is_recorded_separately_and_excluded_from_billable_invocations(): void
    {
        $noor = $this->seedReadOnlyTranspartConfig();
        $token = $this->issueToken($noor, $this->transpart);

        config([
            'mcp.rate_limits.requests_per_minute' => 2,
            'mcp.rate_limits.protocol_per_minute' => 10,
        ]);
        RateLimiter::clear("tools|{$noor->id}|{$this->transpart->id}");
        RateLimiter::clear("proto|{$noor->id}|{$this->transpart->id}");

        $this->callTool($token, 'transpart', 'ping', [])->assertStatus(200);
        $this->callTool($token, 'transpart', 'ping', [])->assertStatus(200);

        // 3rd tools/call in the same minute MUST return 429 and be logged in telemetry.
        $this->callTool($token, 'transpart', 'ping', [])->assertStatus(429);

        // Protocol traffic (tools/list) uses separate bucket and MUST NOT be blocked by tool exhaustion.
        $this->withToken($token)
            ->postJson('/mcp/transpart', ['jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/list'])
            ->assertStatus(200);

        $this->assertDatabaseHas('mcp_audit_logs', [
            'client_id' => $this->transpart->id,
            'user_id' => $noor->id,
            'tool_name' => 'ping',
            'status' => 'rate_limited',
            'http_status' => 429,
            'error_code' => 'rate_limited',
        ]);

        $tracker = app(McpUsageTracker::class);
        $summary = $tracker->summarizeForClient($this->transpart, 30);

        $this->assertSame(2, $summary['total_invocations']);
        $this->assertSame(2, $summary['billable_invocations']);
        $this->assertSame(0, $summary['total_errors']);
        $this->assertSame(1, $summary['total_throttled']);
        $this->assertSame(1, $summary['consumable_tools']['throttled']);
        $this->assertSame(0, $summary['protocol_traffic']['throttled']);

        // Connection diagnostics reflects the exact split.
        config(['mcp.rate_limits.requests_per_minute' => 10]);
        $diag = $this->callTool($token, 'transpart', 'connection_diagnostics', ['days' => 7])->assertStatus(200);
        $this->assertSame(1, $diag->json('result.structuredContent.usage_summary.total_throttled'));

        // Reconcile rollups deterministically from audit logs.
        McpUsageDailyRollup::query()->update(['invocation_count' => 99, 'throttled_count' => 0]);
        $tracker->reconcileRollupsFromAuditLogs($this->transpart);
        $rebuilt = $tracker->summarizeForClient($this->transpart, 30);
        $this->assertSame(3, $rebuilt['total_invocations']); // 2 pings + 1 diagnostics
        $this->assertSame(1, $rebuilt['total_throttled']);
    }

    public function test_category_pagination_full_tree_cache_breadcrumbs_and_parent_scoped_duplicate_detection(): void
    {
        $noor = $this->seedReadOnlyTranspartConfig();

        // Build 220 nodes under Ford + GM, with:
        // - Cross-parent "Rebuild Kits" under BOTH Ford (10) and GM (20) -> NOT a duplicate!
        // - Exact sibling duplicate "Brackets" under Ford (10) -> IS flagged!
        // - Suspected import-split sibling "Gaskets (/" under GM (20) -> IS flagged!
        $fordChildren = [
            ['id' => 101, 'parent_id' => 10, 'name' => 'Rebuild Kits', 'level' => 3, 'is_active' => true, 'product_count' => 12, 'children_data' => []],
            ['id' => 102, 'parent_id' => 10, 'name' => 'Brackets', 'level' => 3, 'is_active' => true, 'product_count' => 3, 'children_data' => []],
            ['id' => 103, 'parent_id' => 10, 'name' => 'Brackets ', 'level' => 3, 'is_active' => true, 'product_count' => 1, 'children_data' => []],
        ];
        for ($i = 200; $i < 310; $i++) {
            $fordChildren[] = ['id' => $i, 'parent_id' => 10, 'name' => "Ford Part {$i}", 'level' => 3, 'is_active' => true, 'product_count' => 2, 'children_data' => []];
        }

        $gmChildren = [
            ['id' => 501, 'parent_id' => 20, 'name' => 'Rebuild Kits', 'level' => 3, 'is_active' => true, 'product_count' => 8, 'children_data' => []],
            ['id' => 502, 'parent_id' => 20, 'name' => 'Gaskets (/', 'level' => 3, 'is_active' => true, 'product_count' => 0, 'children_data' => []],
        ];
        for ($i = 600; $i < 710; $i++) {
            $gmChildren[] = ['id' => $i, 'parent_id' => 20, 'name' => "GM Part {$i}", 'level' => 3, 'is_active' => true, 'product_count' => 1, 'children_data' => []];
        }

        Http::fake([
            'https://transparts.example.test/rest/transparts/V1/categories?*' => Http::response([
                'id' => 2,
                'parent_id' => 1,
                'name' => 'Default Category',
                'level' => 1,
                'is_active' => true,
                'product_count' => 500,
                'children_data' => [
                    ['id' => 10, 'parent_id' => 2, 'name' => 'Ford', 'level' => 2, 'is_active' => true, 'product_count' => 200, 'children_data' => $fordChildren],
                    ['id' => 20, 'parent_id' => 2, 'name' => 'GM', 'level' => 2, 'is_active' => true, 'product_count' => 200, 'children_data' => $gmChildren],
                ],
            ], 200),
        ]);

        $token = $this->issueToken($noor, $this->transpart);

        $p1 = $this->callTool($token, 'transpart', 'get_categories', [
            'store_code' => 'transparts',
            'view_mode' => 'flat',
            'page' => 1,
            'page_size' => 150,
            'include_duplicate_candidates' => true,
        ])->assertStatus(200);

        $p1->assertJsonPath('result.structuredContent.pagination.total_nodes', 228)
            ->assertJsonPath('result.structuredContent.pagination.returned_nodes', 150)
            ->assertJsonPath('result.structuredContent.pagination.has_more', true)
            ->assertJsonPath('result.structuredContent.pagination.next_page', 2)
            ->assertJsonPath('result.structuredContent.truncation.truncated_by_page_size', true)
            ->assertJsonPath('result.structuredContent.truncation.omitted_nodes', 78);

        $firstRebuildBreadcrumbs = collect($p1->json('result.structuredContent.nodes'))
            ->firstWhere('id', 101)['breadcrumb'] ?? '';
        $this->assertSame('Default Category > Ford > Rebuild Kits', $firstRebuildBreadcrumbs);

        $candidates = $p1->json('result.structuredContent.advisory_duplicate_candidates.candidates');
        $this->assertCount(2, $candidates);
        $types = collect($candidates)->pluck('candidate_type')->all();
        $this->assertContains('exact_sibling_duplicate', $types);
        $this->assertContains('suspected_import_split_sibling', $types);
        // Cross-parent "Rebuild Kits" MUST NOT appear as duplicate!
        $this->assertStringNotContainsString('Rebuild Kits', json_encode($candidates) ?: '');

        // Page 2 & subtree slice resolve cleanly from the single cached full store tree (still 1 HTTP call total!).
        $p2 = $this->callTool($token, 'transpart', 'get_categories', [
            'store_code' => 'transparts',
            'view_mode' => 'flat',
            'page' => 2,
            'page_size' => 150,
        ])->assertStatus(200);
        $p2->assertJsonPath('result.structuredContent.pagination.returned_nodes', 78)
            ->assertJsonPath('result.structuredContent.pagination.has_more', false);

        $subtree = $this->callTool($token, 'transpart', 'get_categories', [
            'store_code' => 'transparts',
            'root_category_id' => 20,
            'view_mode' => 'flat',
            'page' => 1,
            'page_size' => 200,
        ])->assertStatus(200);
        $subtree->assertJsonPath('result.structuredContent.pagination.total_nodes', 113);

        Http::assertSentCount(1);
    }

    public function test_three_tier_catalog_validator_pagebuilder_seo_advisory_spelling_and_transparts_v7_inconsistencies(): void
    {
        $this->seedReadOnlyTranspartConfig();

        // Run Transparts v7 preparation command in dry-run and --apply modes on SQLite :memory:.
        Artisan::call('mcp:prepare-transparts-v7', ['client' => 'transpart', '--json' => true]);
        $dry = json_decode(Artisan::output(), true);
        $this->assertFalse($dry['applied']);

        Artisan::call('mcp:prepare-transparts-v7', [
            'client' => 'transpart',
            '--apply' => true,
            '--actor-id' => $this->internalAdmin->id,
            '--json' => true,
        ]);
        $applied = json_decode(Artisan::output(), true);
        $this->assertTrue($applied['applied']);

        $v7 = ClientMcpConfiguration::query()->forClient($this->transpart->id)->active()->firstOrFail();
        $t5Note = (string) ($v7->knowledge_json['terminology']['Non-World Class vs. World Class (T5)'] ?? '');
        $this->assertStringContainsString('BK107WS', $t5Note);
        $this->assertStringContainsString('BK149WS', $t5Note);
        $this->assertStringContainsString('cannot distinguish', $t5Note);
        $this->assertTrue((bool) $v7->policy_json['require_distinct_approver']);
        $this->assertFalse((bool) $v7->policy_json['writes_enabled']);

        $validator = new McpCatalogRuleValidator();

        // 1. PageBuilder HTML passes mandatory validation cleanly while advisory catches typo + missing SEO; arbitrary div/script still fail.
        $pbRes = $validator->evaluateProductCompliance([
            'sku' => 'BK107WS',
            'name' => 'BK107WS - GM Chevy Ford T5 5 Speed Transmission Rebuild Kit',
            'type_id' => 'simple',
            'status' => 1,
            'visibility' => 4,
            'custom_attributes' => [
                'short_description' => '<p>T5 casting 13-52. Please idenitfy what you have!</p>',
                'description' => '<style>#html-body [data-pb-style=XYZ12]{margin:0}</style><div data-content-type="row" data-appearance="contained" data-element="main"><div data-content-type="html" data-pb-style="XYZ12"><p>Kit overview for 81-86 Camaro.</p></div></div>',
                'meta_title' => '',
                'meta_description' => '',
            ],
        ], $v7->rules_json, 'transparts');

        $this->assertTrue($pbRes['compliant']);
        $this->assertTrue($pbRes['pagebuilder_detected']);
        $this->assertSame(0, $pbRes['mandatory_failure_count']);
        $advRules = collect($pbRes['advisory_recommendations'])->pluck('rule')->all();
        $this->assertContains('seo_rules.missing_meta_title', $advRules);
        $this->assertContains('seo_rules.missing_meta_description', $advRules);
        $this->assertContains('terminology_rules.preferred_terms', $advRules);

        // Arbitrary non-PageBuilder <div> and <script> MUST fail mandatory validation.
        $badHtml = $validator->evaluateProductCompliance([
            'sku' => 'BK107WS',
            'name' => 'BK107WS Kit',
            'type_id' => 'simple',
            'status' => 1,
            'visibility' => 4,
            'custom_attributes' => [
                'description' => '<div class="plain-wrapper"><script>alert(1)</script></div>',
                'meta_title' => 'Valid Meta Title Here 1234567890',
                'meta_description' => str_repeat('Valid meta description ', 4),
            ],
        ], $v7->rules_json, 'transparts');
        $this->assertFalse($badHtml['compliant']);
        $mandatoryRules = collect($badHtml['mandatory_failures'])->pluck('rule')->all();
        $this->assertContains('description_formatting.forbidden_html_patterns', $mandatoryRules);
        $this->assertContains('description_formatting.allowed_html_tags', $mandatoryRules);

        // Visibility=1 configurable child with empty SEO is NOT flagged as missing SEO.
        $hiddenChild = $validator->evaluateProductCompliance([
            'sku' => 'BK107WS-CHILD',
            'name' => 'BK107WS-CHILD Variant',
            'type_id' => 'simple',
            'status' => 1,
            'visibility' => 1,
            'custom_attributes' => [],
        ], $v7->rules_json, 'transparts');
        $this->assertNotContains('seo_rules.missing_meta_title', collect($hiddenChild['advisory_recommendations'])->pluck('rule')->all());

        // 2. Proposal validator: spelling is advisory warning by default, mandatory only when customer sets flag.
        $propVal = new McpContentProposalValidator();
        $rawProduct = $this->makeMagentoProduct(5, 'BK107WS', 'BK107WS Kit', 171.67, '<p>Please idenitfy what you have!</p>');
        $defaultProp = $propVal->validate(['short_description' => '<p>Updated: idenitfy check</p>'], $rawProduct, $rawProduct, $v7->rules_json, $v7->policy_json, 'transparts');
        $this->assertTrue($defaultProp['valid']);
        $this->assertContains('terminology_rules.preferred_terms', collect($defaultProp['warnings'])->pluck('rule')->all());

        $strictRules = $v7->rules_json;
        $strictRules['terminology_rules']['enforce_preferred_terms_mandatory'] = true;
        $strictProp = $propVal->validate(['short_description' => '<p>Updated: idenitfy check</p>'], $rawProduct, $rawProduct, $strictRules, $v7->policy_json, 'transparts');
        $this->assertFalse($strictProp['valid']);
        $this->assertContains('terminology_rules.preferred_terms', collect($strictProp['blocking_errors'])->pluck('rule')->all());

        // 3. Replicate TPF-51 inconsistencies on R36008EF(4WD), R26008CS1, and 025903HP_DLX.
        $r36008 = $validator->evaluateProductCompliance([
            'sku' => 'R36008EF(4WD)',
            'name' => 'R36008EF (4WD) - Ford 4R100 Transmission Raybestos Deluxe Rebuild Kit 1998-Up 4WD F250 F350',
            'type_id' => 'simple',
            'status' => 1,
            'visibility' => 1,
            'custom_attributes' => [
                'short_description' => '<b>Year = 1998-2003</b><br>Ford 4R100 4WD Transmission Raybestos Deluxe Rebuild Kit 1998-UP',
                'description' => '<div data-content-type="html">Ford 4R100 4WD Transmission Raybestos Deluxe Rebuild Kit 1998-UP Has all your Alto Friction Plates, Steel Plates.</div>',
            ],
        ], $v7->rules_json, 'transparts');
        $brandConflict = collect($r36008['catalog_inconsistencies'])->firstWhere('rule', 'catalog_inconsistency.brand_conflict');
        $this->assertNotNull($brandConflict);
        $this->assertSame(['Raybestos'], $brandConflict['evidence']['title_brands']);
        $this->assertSame(['Alto'], $brandConflict['evidence']['conflicting_description_brands']);

        // Multi-brand title disclosing both brands in body produces ZERO false positive.
        $multiBrandOk = $validator->evaluateProductCompliance([
            'sku' => 'MULTI-BRAND-OK',
            'name' => 'MULTI-BRAND-OK Raybestos & Alto Combo Kit',
            'type_id' => 'simple',
            'status' => 1,
            'visibility' => 4,
            'custom_attributes' => [
                'description' => '<p>Combines Raybestos steels and Alto friction plates.</p>',
                'meta_title' => 'MULTI-BRAND-OK Raybestos & Alto Kit',
                'meta_description' => str_repeat('Verified multi-brand kit details. ', 3),
            ],
        ], $v7->rules_json, 'transparts');
        $this->assertNull(collect($multiBrandOk['catalog_inconsistencies'])->firstWhere('rule', 'catalog_inconsistency.brand_conflict'));

        Http::fake([
            'https://transparts.example.test/rest/transparts/V1/configurable-products/R26008CS1/children' => Http::response([
                $this->makeMagentoProduct(11, 'R26008CS1 (26160)', 'R26008CS1 26160 Kit', 1085.88, '<p>Kit</p>'),
                $this->makeMagentoProduct(12, 'R26008CS1 (26160G)', 'R26008CS1 26160G Kit', 339.80, '<p>Kit</p>'),
            ], 200),
            'https://transparts.example.test/rest/transparts/V1/configurable-products/R26008CS1/options/all' => Http::response([
                ['id' => 1, 'attribute_id' => '150', 'label' => 'Piston Style', 'values' => [['value_index' => 50], ['value_index' => 51]]],
            ], 200),
            'https://transparts.example.test/rest/transparts/V1/configurable-products/025903HP_DLX/children' => Http::response([
                $this->makeMagentoProduct(21, '025903HP_DLX-145', '025903HP_DLX (1970-1972) Master Kit', 299.0, '<p>Fits 1970-1972 models.</p>', [['attribute_code' => 'fitment_option', 'value' => '145']]),
                $this->makeMagentoProduct(22, '025903HP_DLX-146', '025903HP_DLX (1973-1981) Master Kit', 299.0, '<p>Fits 1973-1981 transmissions.</p>', [['attribute_code' => 'fitment_option', 'value' => '146']]),
                $this->makeMagentoProduct(23, '025903HP_DLX-147', '025903HP_DLX (1974-1981) Deluxe Kit', 299.0, '<p>Fits 1974-1981 transmissions.</p>', [['attribute_code' => 'fitment_option', 'value' => '147']]),
            ], 200),
            'https://transparts.example.test/rest/transparts/V1/configurable-products/025903HP_DLX/options/all' => Http::response([
                ['id' => 2, 'attribute_id' => '151', 'label' => 'Year Fitment', 'values' => [['value_index' => 145], ['value_index' => 146], ['value_index' => 147]]],
            ], 200),
            'https://transparts.example.test/rest/*/V1/products/attributes?*' => Http::response([
                'items' => [
                    [
                        'attribute_id' => 150,
                        'attribute_code' => 'piston_style',
                        'options' => [['value' => '50', 'label' => '26160'], ['value' => '51', 'label' => '26160G']],
                    ],
                    [
                        'attribute_id' => 151,
                        'attribute_code' => 'fitment_option',
                        'options' => [
                            ['value' => '145', 'label' => '1970-72'],
                            ['value' => '146', 'label' => '1973-76'],
                            ['value' => '147', 'label' => '1974-86'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $noor = User::where('email', 'noor@technopath.co')->firstOrFail();
        $token = $this->issueToken($noor, $this->transpart);

        $r26Resp = $this->callTool($token, 'transpart', 'get_configurable_product_children', [
            'sku' => 'R26008CS1',
            'store_code' => 'transparts',
        ])->assertStatus(200);
        $this->assertContains(
            'catalog_inconsistency.variation_price_spread',
            collect($r26Resp->json('result.structuredContent.rule_compliance.catalog_inconsistencies'))->pluck('rule')->all()
        );

        $dlxResp = $this->callTool($token, 'transpart', 'get_configurable_product_children', [
            'sku' => '025903HP_DLX',
            'store_code' => 'transparts',
        ])->assertStatus(200);
        $this->assertSame('1970-72', $dlxResp->json('result.structuredContent.children.0.variation_option_labels.fitment_option'));
        $dlxInconsistencies = collect($dlxResp->json('result.structuredContent.rule_compliance.catalog_inconsistencies'))
            ->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict');
        $this->assertNotNull($dlxInconsistencies);

        // Option 145 (1970-72 vs 1970-1972) MUST match; Options 146 & 147 MUST be detected as mismatches.
        $mismatchedSkus = collect($dlxInconsistencies['evidence']['mismatched_children'] ?? [])->pluck('child_sku')->all();
        $this->assertCount(2, $mismatchedSkus);
        $this->assertNotContains('025903HP_DLX-145', $mismatchedSkus);
        $this->assertContains('025903HP_DLX-146', $mismatchedSkus);
        $this->assertContains('025903HP_DLX-147', $mismatchedSkus);

        // Edge-case coverage: open-ended ranges, multi-fitment ranges, casting 13-52 & ambiguous numbers, and customer configurability.
        $edgeRes = $validator->evaluateProductCompliance(
            [
                'sku' => '025903HP_EDGE',
                'name' => '025903HP_EDGE Kit',
                'type_id' => 'configurable',
                'status' => 1,
                'visibility' => 4,
                'custom_attributes' => [],
            ],
            $v7->rules_json,
            'transparts',
            [
                // Abbreviated/open-ended match ('74-on vs 1974-up) + multiple ranges in copy matching option 1970-72 -> ZERO mismatch
                [
                    'sku' => 'EDGE-OK-OPEN',
                    'name' => 'Kit 1974-up',
                    'status' => 1,
                    'custom_attributes' => ['description' => '<p>Fits 74-on models; casting 13-52; Updated 2026-12-23; #10-24 screw.</p>'],
                    'variation_option_labels' => ['fitment_option' => "'74-on"],
                ],
                [
                    'sku' => 'EDGE-OK-MULTI',
                    'name' => 'Kit 1968-1969 & 1970-1972',
                    'status' => 1,
                    'custom_attributes' => ['description' => '<p>Fits 1968-1969 and 1970-1972.</p>'],
                    'variation_option_labels' => ['fitment_option' => '70-72'],
                ],
                // Open-ended vs bounded must flag mismatch
                [
                    'sku' => 'EDGE-OPEN-MISMATCH',
                    'name' => 'Kit 1974-1981',
                    'status' => 1,
                    'custom_attributes' => ['description' => '<p>Fits 1974-1981 only.</p>'],
                    'variation_option_labels' => ['fitment_option' => '1974-up'],
                ],
            ],
        );
        $edgeMismatches = collect($edgeRes['catalog_inconsistencies'])
            ->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict')['evidence']['mismatched_children'] ?? [];
        $this->assertSame(['EDGE-OPEN-MISMATCH'], array_column($edgeMismatches, 'child_sku'));

        // Neutral template leaves automotive year checking disabled by default for non-automotive customers (e.g. Cambro).
        $neutral = $validator->neutralTemplate();
        $this->assertFalse($neutral['rules']['catalog_inconsistency_rules']['check_variation_year_range_mismatch']);
        $nonAuto = $validator->evaluateProductCompliance(
            [
                'sku' => 'CAM-500',
                'name' => 'CAM-500 1973-1981 Tray',
                'type_id' => 'configurable',
                'status' => 1,
                'visibility' => 4,
                'custom_attributes' => ['description' => '<p>Commercial tray.</p>'],
            ],
            $neutral['rules'],
            'en_us',
            [[
                'sku' => 'CAM-500-A',
                'name' => 'CAM-500-A 1973-1981',
                'status' => 1,
                'custom_attributes' => ['description' => '<p>Fits 1973-1981 tray.</p>'],
                'variation_option_labels' => ['opt' => '1973-76'],
            ]],
        );
        $this->assertNull(collect($nonAuto['catalog_inconsistencies'])->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict'));
    }

    public function test_filament_integration_three_section_ui_redacts_secrets_and_preserves_encrypted_tokens_on_blank_edit(): void
    {
        $formFill = IntegrationResource::deserializeCredentials(
            ['integration_type' => IntegrationType::AdobeCommerce],
            $this->transpartIntegration->credentials_json,
            redactSecretsForBrowser: true,
        );

        // Zero secret values sent back to browser form fields.
        foreach ([
            'adobe_access_token',
            'adobe_mcp_access_token',
            'adobe_mcp_consumer_key',
            'adobe_mcp_consumer_secret',
            'adobe_mcp_access_token_secret',
            'adobe_mcp_write_access_token',
            'adobe_admin_password',
            'credentials_json',
        ] as $secretField) {
            $this->assertNull($formFill[$secretField], "Expected {$secretField} to be redacted to null.");
        }
        $this->assertSame('https://transparts.example.test', $formFill['adobe_base_url']);
        $this->assertSame('oauth1', $formFill['adobe_mcp_auth_mode']);
        $this->assertSame('bearer', $formFill['adobe_mcp_write_auth_mode']);

        // Submitting blank password inputs on edit MUST preserve existing encrypted tokens.
        $serialized = IntegrationResource::serializeCredentials([
            'integration_type' => 'adobe_commerce',
            'adobe_base_url' => 'https://transparts-new.example.test',
            'adobe_access_token' => '',
            'adobe_mcp_auth_mode' => 'oauth1',
            'adobe_mcp_access_token' => null,
            'adobe_mcp_write_auth_mode' => 'bearer',
            'adobe_mcp_write_access_token' => '',
        ], $this->transpartIntegration->credentials_json);

        $this->assertSame('https://transparts-new.example.test', $serialized['credentials_json']['base_url']);
        $this->assertSame('SYNC-SECRET-TOKEN', $serialized['credentials_json']['access_token']);
        $this->assertSame('READ-SECRET-TOKEN', $serialized['credentials_json']['mcp_access_token']);
        $this->assertSame('WRITE-SECRET-TOKEN', $serialized['credentials_json']['mcp_write_access_token']);
        $this->assertArrayNotHasKey('adobe_mcp_auth_mode', $serialized);

        // Rendering the actual Filament EditIntegration page MUST expose the 3 sections and ZERO raw secrets in HTML/Livewire snapshot.
        $pageResp = $this->actingAs($this->internalAdmin)
            ->get(IntegrationResource::getUrl('edit', ['record' => $this->transpartIntegration]))
            ->assertStatus(200);

        $html = (string) $pageResp->getContent();
        $this->assertStringContainsString('Existing Data Synchronization', $html);
        $this->assertStringContainsString('MCP Read-Only Access', $html);
        $this->assertStringContainsString('MCP Controlled Write Access', $html);

        foreach ([
            'SYNC-SECRET-TOKEN',
            'READ-SECRET-TOKEN',
            'WRITE-SECRET-TOKEN',
            'READ-OAUTH-KEY',
            'READ-OAUTH-SECRET',
            'READ-OAUTH-TOKEN-SECRET',
            'LEGACY-ADMIN-PASS',
        ] as $rawSecret) {
            $this->assertStringNotContainsString($rawSecret, $html);
        }
    }

    public function test_phase4a_acceptance_command_succeeds_with_reflection_tool_discovery_and_role_matrix(): void
    {
        $jp = User::forceCreate([
            'id' => 2,
            'name' => 'JP Operator',
            'email' => 'jp@technopath.co',
            'password' => bcrypt('secret'),
            'is_admin' => true,
        ]);
        $noor = User::forceCreate([
            'id' => 4,
            'name' => 'Noor ReadOnly',
            'email' => 'noor@technopath.co',
            'password' => bcrypt('secret'),
            'is_admin' => false,
        ]);
        $nick = User::forceCreate([
            'id' => 5,
            'name' => 'Nick Staff',
            'email' => 'nick@technopath.co',
            'password' => bcrypt('secret'),
            'is_admin' => false,
        ]);
        $kelly = User::forceCreate([
            'id' => 907,
            'name' => 'Kelly Customer',
            'email' => 'kelly@example.com',
            'password' => bcrypt('secret'),
            'is_admin' => false,
        ]);

        $superRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();
        $approverRole = Role::where('name', Role::ROLE_MCP_CONTENT_APPROVER)->firstOrFail();

        UserRoleAssignment::create(['user_id' => $jp->id, 'role_id' => $superRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $jp->id, 'role_id' => $proposerRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $jp->id, 'role_id' => $approverRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $noor->id, 'role_id' => $superRole->id, 'client_id' => null, 'is_active' => true]);

        $cfg = (new TranspartsPilotConfigurationBuilder())->buildV7Payload($this->transpart);
        $cfg['policy']['allowed_tools'] = array_values(array_unique(array_merge(
            (array) ($cfg['policy']['allowed_tools'] ?? []),
            ['propose_product_content_update', 'get_content_proposals'],
        )));
        ClientMcpConfiguration::create([
            'client_id' => $this->transpart->id,
            'version' => 7,
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $cfg['knowledge'],
            'rules_json' => $cfg['rules'],
            'policy_json' => $cfg['policy'],
            'created_by' => $jp->id,
            'activated_by' => $jp->id,
            'activated_at' => now(),
        ]);

        $this->transpartIntegration->update([
            'credentials_json' => [
                'base_url' => 'https://transparts.example.test',
                'access_token' => 'SYNC-SECRET-TOKEN',
                'mcp_access_token' => 'READ-SECRET-TOKEN',
                'mcp_auth_mode' => 'bearer',
            ],
        ]);

        $bk107 = $this->makeMagentoProduct(101, 'BK107WS', 'T5 BK107WS Kit', 129.99, '<p>Helpful to idenitfy T5 bearing kit.</p>');
        $bk149 = $this->makeMagentoProduct(102, 'BK149WS', 'T5 BK149WS World Class Kit', 159.99, '<p>Casting 13-52 World Class kit.</p>');
        $r26 = $this->makeMagentoProduct(103, 'R26008CS1', 'R26008CS1 Kit', 339.80, '<p>Rebuild kit.</p>');
        $r26['type_id'] = 'configurable';
        $hp = $this->makeMagentoProduct(104, '025903HP_DLX', '025903HP_DLX Kit', 299.00, '<p>TorqueFlite kit.</p>');
        $hp['type_id'] = 'configurable';
        $r36 = $this->makeMagentoProduct(
            105,
            'R36008EF(4WD)',
            'R36008EF (4WD) - Ford 4R100 Transmission Raybestos Deluxe Rebuild Kit 1998-Up 4WD F250 F350',
            459.07,
            '<b>Year = 1998-2003</b><br>Ford 4R100 4WD Transmission Raybestos Deluxe Rebuild Kit 1998-UP',
            [
                ['attribute_code' => 'description', 'value' => '<div data-content-type="html">Ford 4R100 4WD Transmission Raybestos Deluxe Rebuild Kit 1998-UP Has all your Alto Friction Plates, Steel Plates.</div>'],
            ],
        );

        $filler = [];
        for ($i = 1; $i <= 15; $i++) {
            $filler[] = $this->makeMagentoProduct(200 + $i, "SKU-FILL-{$i}", "Filler Kit SKU-FILL-{$i}", 50.0 + $i, '<p>Kit.</p>');
        }
        $allProducts = array_merge([$bk107, $bk149, $r26, $hp, $r36], $filler);

        $hpChildren = [
            $this->makeMagentoProduct(301, '025903HP_DLX-70-72', '025903HP_DLX 1970-1972', 299.00, '<p>Fits 1970-1972 applications.</p>', [
                ['attribute_code' => 'years', 'value' => '145'],
            ]),
            $this->makeMagentoProduct(302, '025903HP_DLX-73-76', '025903HP_DLX 1973-1981', 319.00, '<p>Fits 1973-1981 applications.</p>', [
                ['attribute_code' => 'years', 'value' => '146'],
            ]),
            $this->makeMagentoProduct(303, '025903HP_DLX-74-86', '025903HP_DLX 1974-1981', 329.00, '<p>Fits 1974-1981 applications.</p>', [
                ['attribute_code' => 'years', 'value' => '147'],
            ]),
        ];

        $categoryChildren = [];
        for ($c = 10; $c <= 220; $c++) {
            $categoryChildren[] = [
                'id' => $c,
                'parent_id' => 2,
                'name' => "Category {$c}",
                'is_active' => true,
                'position' => $c,
                'level' => 2,
                'product_count' => 1,
                'children_data' => [],
            ];
        }

        Http::fake([
            'https://transparts.example.test/rest/transparts/V1/products/BK107WS*' => Http::response($bk107, 200),
            'https://transparts.example.test/rest/transparts/V1/products/attributes*' => Http::response([
                'items' => [[
                    'attribute_id' => 180,
                    'attribute_code' => 'years',
                    'options' => [
                        ['value' => '145', 'label' => '1970-72'],
                        ['value' => '146', 'label' => '1973-76'],
                        ['value' => '147', 'label' => '1974-86'],
                    ],
                ]],
            ], 200),
            'https://transparts.example.test/rest/transparts/V1/products*' => Http::response([
                'items' => $allProducts,
                'total_count' => count($allProducts),
            ], 200),
            'https://transparts.example.test/rest/transparts/V1/categories*' => Http::response([
                'id' => 2,
                'parent_id' => 1,
                'name' => 'Default Category',
                'is_active' => true,
                'position' => 1,
                'level' => 1,
                'product_count' => 0,
                'children_data' => $categoryChildren,
            ], 200),
            'https://transparts.example.test/rest/transparts/V1/configurable-products/R26008CS1/children*' => Http::response([
                $this->makeMagentoProduct(401, 'R26008CS1-A', 'R26008CS1 A', 1085.88, '<p>Complete kit.</p>'),
                $this->makeMagentoProduct(402, 'R26008CS1-B', 'R26008CS1 B', 339.80, '<p>Standard kit.</p>'),
            ], 200),
            'https://transparts.example.test/rest/transparts/V1/configurable-products/R26008CS1/options/all*' => Http::response([], 200),
            'https://transparts.example.test/rest/transparts/V1/configurable-products/025903HP_DLX/children*' => Http::response($hpChildren, 200),
            'https://transparts.example.test/rest/transparts/V1/configurable-products/025903HP_DLX/options/all*' => Http::response([
                [
                    'id' => 1,
                    'attribute_id' => '180',
                    'label' => 'Years',
                    'position' => 0,
                    'values' => [
                        ['value_index' => 145],
                        ['value_index' => 146],
                        ['value_index' => 147],
                    ],
                ],
            ], 200),
        ]);

        $exitCode = Artisan::call('mcp:pilot-proposal', [
            'client' => $this->transpart->slug,
            '--phase4a-acceptance' => true,
            '--store' => 'transparts',
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $report = json_decode(Artisan::output(), true);
        $this->assertIsArray($report);
        $this->assertSame('success', $report['audit_status']);
        $this->assertSame(7, $report['active_config']['version']);
        $this->assertSame(13, $report['role_matrix']['2']['registered_tool_count']);
        $this->assertSame(11, $report['role_matrix']['4']['registered_tool_count']);
        $this->assertSame(0, $report['role_matrix']['5']['registered_tool_count']);
        $this->assertSame(0, $report['role_matrix']['907']['registered_tool_count']);
        $this->assertSame(20, $report['benchmarks']['batch_20_skus']['cold_found_count']);
        $this->assertGreaterThan(200, $report['benchmarks']['categories_pagination']['total_nodes']);
        $yearConflict = collect($report['025903hp_dlx_configurable']['inconsistencies'])
            ->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict');
        $this->assertIsArray($yearConflict);
        $mismatchedSkus = collect($yearConflict['evidence']['mismatched_children'] ?? [])->pluck('child_sku')->all();
        $this->assertCount(2, $mismatchedSkus);
        $this->assertNotContains('025903HP_DLX-70-72', $mismatchedSkus);
        $this->assertContains('025903HP_DLX-73-76', $mismatchedSkus);
        $this->assertContains('025903HP_DLX-74-86', $mismatchedSkus);

        $r36Conflict = collect($report['five_skus_validation']['R36008EF(4WD)']['catalog_inconsistencies'] ?? [])
            ->firstWhere('rule', 'catalog_inconsistency.brand_conflict');
        $this->assertIsArray($r36Conflict);
        $this->assertSame(['Raybestos'], $r36Conflict['evidence']['title_brands']);
        $this->assertSame(['Alto'], $r36Conflict['evidence']['conflicting_description_brands']);
    }

    private function seedReadOnlyTranspartConfig(): User
    {
        $noor = User::firstOrCreate(
            ['email' => 'noor@technopath.co'],
            ['name' => 'Noor ReadOnly', 'password' => bcrypt('secret'), 'is_admin' => false],
        );

        $engineerRole = Role::where('name', Role::ROLE_ENGINEER)->firstOrFail();
        UserRoleAssignment::firstOrCreate(
            ['user_id' => $noor->id, 'role_id' => $engineerRole->id, 'client_id' => $this->transpart->id],
            ['is_active' => true],
        );

        $validator = new McpCatalogRuleValidator();
        $cfg = $validator->validateConfiguration([
            'knowledge' => [
                'terminology' => [
                    'Non-World Class vs. World Class (T5)' => 'Casting 13-52 identifies Non-World Class.',
                ],
            ],
            'rules' => [
                'naming_conventions' => ['must_preserve_sku_in_name' => true],
                'description_formatting' => [
                    'allow_html' => true,
                    'allowed_html_tags' => ['p', 'ul', 'ol', 'li', 'strong', 'em', 'br'],
                    'forbidden_html_patterns' => ['<script', '<iframe', 'onerror='],
                ],
                'seo_rules' => ['flag_missing_on_visible_products' => true],
                'terminology_rules' => ['preferred_terms' => ['idenitfy' => 'identify']],
            ],
            'policy' => [
                'read_only_mode' => true,
                'proposals_enabled' => true,
                'writes_enabled' => false,
                'internal_staff_only' => true,
                'allowed_user_ids' => [$this->internalAdmin->id, $noor->id],
                'allowed_store_views' => ['transparts', 'norcal_trans'],
                'writable_store_views' => ['transparts'],
            ],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::create([
            'client_id' => $this->transpart->id,
            'version' => 6,
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $cfg['knowledge'],
            'rules_json' => $cfg['rules'],
            'policy_json' => $cfg['policy'],
            'created_by' => $this->internalAdmin->id,
            'activated_by' => $this->internalAdmin->id,
            'activated_at' => now(),
        ]);

        return $noor;
    }

    /**
     * @param  list<array{attribute_code: string, value: mixed}>  $extraCustom
     * @return array<string, mixed>
     */
    private function makeMagentoProduct(
        int $id,
        string $sku,
        string $name,
        float $price,
        string $shortDesc,
        array $extraCustom = [],
    ): array {
        return [
            'id' => $id,
            'sku' => $sku,
            'name' => $name,
            'type_id' => 'simple',
            'attribute_set_id' => 4,
            'price' => $price,
            'status' => 1,
            'visibility' => 4,
            'updated_at' => '2026-12-23 12:00:00',
            'custom_attributes' => array_merge([
                ['attribute_code' => 'short_description', 'value' => $shortDesc],
                ['attribute_code' => 'description', 'value' => '<p>Transmission rebuild kit.</p>'],
                ['attribute_code' => 'meta_title', 'value' => "{$name} | Transparts"],
                ['attribute_code' => 'meta_description', 'value' => str_repeat('Verified T5 transmission rebuild kit details. ', 2)],
            ], $extraCustom),
        ];
    }

    private function callTool(string $token, string $slug, string $toolName, array $arguments)
    {
        \Illuminate\Support\Facades\Auth::forgetGuards();

        return $this->withToken($token)->postJson("/mcp/{$slug}", [
            'jsonrpc' => '2.0',
            'id' => random_int(10, 999999),
            'method' => 'tools/call',
            'params' => [
                'name' => $toolName,
                'arguments' => $arguments,
            ],
        ]);
    }

    private function issueToken(User $user, Client $client): string
    {
        Passport::loadKeysFrom(storage_path());

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders();

        $redirect = 'https://claude.ai/api/mcp/auth_callback';
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Phase4A Test Client ' . $user->id,
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $oauthClientId = (string) $reg->json('client_id');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authGet = $this->actingAs($user, 'web')->get('/oauth/authorize?' . http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => "mcp:use mcp:client:{$client->slug}",
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'p4a-state-' . $client->slug . '-' . $user->id,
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

    private function ensurePassportKeysAndPersonalClient(): void
    {
        $privPath = storage_path('oauth-private.key');
        $pubPath = storage_path('oauth-public.key');

        if (! file_exists($privPath) || ! file_exists($pubPath)) {
            $keyPair = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            openssl_pkey_export($keyPair, $privatePem);
            $details = openssl_pkey_get_details($keyPair);
            file_put_contents($privPath, $privatePem);
            file_put_contents($pubPath, $details['key']);
            chmod($privPath, 0600);
            chmod($pubPath, 0644);
        }

        Passport::loadKeysFrom(storage_path());
    }
}
