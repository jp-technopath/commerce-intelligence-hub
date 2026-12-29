<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\Integration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Mcp\McpUsageTracker;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Tests\TestCase;

class McpPhase2MagentoCatalogToolsTest extends TestCase
{
    use RefreshDatabase;

    protected Client $cambro;

    protected Client $transpart;

    protected User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        config([
            'mcp.enabled' => true,
            'mcp.allow_external_customers' => false,
            'mcp.approved_pilot_client_slugs' => ['cambro', 'transpart'],
        ]);

        $this->operator = User::factory()->create([
            'name' => 'Pilot Operator',
            'email' => 'pilot@technopath.co',
            'is_admin' => false,
        ]);

        $productOwnerRole = Role::where('name', Role::ROLE_PRODUCT_OWNER)->firstOrFail();

        $this->cambro = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
            'notes' => 'CONFIDENTIAL INTERNAL BILLING NOTE DO NOT EXPOSE',
            'business_context' => 'Foodservice commercial equipment manufacturer with configurable product lines.',
            'business_profile_json' => ['segment' => 'commercial_foodservice'],
        ]);

        $this->transpart = Client::create([
            'name' => 'Transpart',
            'slug' => 'transpart',
            'platform_type' => 'Magento',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
            'business_context' => 'Heavy-duty transmission and drivetrain aftermarket distributor.',
        ]);

        foreach ([$this->cambro, $this->transpart] as $c) {
            UserRoleAssignment::create([
                'user_id' => $this->operator->id,
                'role_id' => $productOwnerRole->id,
                'client_id' => $c->id,
                'is_active' => true,
            ]);
        }

        Integration::create([
            'client_id' => $this->cambro->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://cambro-magento.example.test',
                'mcp_access_token' => 'CAMBRO-MCP-READ-SECRET',
                'access_token' => 'CAMBRO-SYNC-SECRET',
            ],
            'last_sync_at' => now(),
        ]);

        Integration::create([
            'client_id' => $this->transpart->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://transparts-magento.example.test',
                'mcp_access_token' => 'TRANSPARTS-MCP-READ-SECRET',
            ],
            'last_sync_at' => now(),
        ]);

        $validator = new McpCatalogRuleValidator();

        // Publish Cambro-specific rules: configurable variation attributes, allowed HTML tags, store restrictions.
        $cambroValid = $validator->validateConfiguration([
            'knowledge' => [
                'catalog_summary' => 'Cambro uses configurable parents for size and color variations.',
                'variation_guidance' => 'Inspect parent SKU before child SKUs.',
            ],
            'rules' => [
                'product_structure' => [
                    'supported_product_types' => ['simple', 'configurable'],
                    'configurable_requires_variation_attributes' => true,
                    'variation_attribute_codes' => ['color'],
                    'require_parent_child_sku_prefix_match' => true,
                ],
                'description_formatting' => [
                    'allow_html' => true,
                    'allowed_html_tags' => ['p', 'ul', 'li', 'strong'],
                    'forbidden_html_patterns' => ['<script'],
                ],
                'required_attributes' => [
                    'global' => ['nsf_listed'],
                    'by_product_type' => [],
                    'by_attribute_set_id' => [],
                ],
                'store_view_requirements' => [
                    'default_store_view_code' => 'en_us',
                    'allowed_store_view_codes' => ['default', 'en_us'],
                    'store_specific_required_attributes' => ['en_us' => ['short_description']],
                ],
            ],
            'policy' => [
                'read_only_mode' => true,
                'allowed_store_views' => ['default', 'en_us'],
                'max_page_size' => 15,
            ],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::create([
            'client_id' => $this->cambro->id,
            'version' => 1,
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $cambroValid['knowledge'],
            'rules_json' => $cambroValid['rules'],
            'policy_json' => $cambroValid['policy'],
            'created_by' => $this->operator->id,
            'activated_by' => $this->operator->id,
            'activated_at' => now(),
        ]);

        // Publish Transparts-specific rules: SKU regex + OEM/fitment attribute mappings.
        $transValidated = $validator->validateConfiguration([
            'knowledge' => [
                'fitment_guidance' => 'Match OEM cross references before quoting.',
            ],
            'rules' => [
                'naming_conventions' => [
                    'sku_regex' => '/^TP-[0-9]{4,}$/',
                ],
                'attribute_mappings' => [
                    'oem_part_number' => 'oem_xref',
                    'fitment' => 'vehicle_fitment',
                ],
                'required_attributes' => [
                    'global' => ['oem_xref', 'vehicle_fitment'],
                ],
            ],
            'policy' => [
                'read_only_mode' => true,
                'max_page_size' => 25,
            ],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::create([
            'client_id' => $this->transpart->id,
            'version' => 1,
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $transValidated['knowledge'],
            'rules_json' => $transValidated['rules'],
            'policy_json' => $transValidated['policy'],
            'created_by' => $this->operator->id,
            'activated_by' => $this->operator->id,
            'activated_at' => now(),
        ]);
    }

    public function test_cambro_configurable_store_views_rules_cache_and_metering_split_work_end_to_end(): void
    {
        Http::fake([
            'https://cambro-magento.example.test/rest/all/V1/store/websites' => Http::response([
                ['id' => 1, 'code' => 'base', 'name' => 'Cambro US', 'default_group_id' => 1],
            ], 200),
            'https://cambro-magento.example.test/rest/all/V1/store/storeGroups' => Http::response([
                ['id' => 1, 'code' => 'main_store', 'name' => 'Cambro Foodservice', 'website_id' => 1, 'root_category_id' => 2, 'default_store_id' => 1],
            ], 200),
            'https://cambro-magento.example.test/rest/all/V1/store/storeViews' => Http::response([
                ['id' => 1, 'code' => 'en_us', 'name' => 'English US', 'website_id' => 1, 'store_group_id' => 1, 'is_active' => true],
                ['id' => 2, 'code' => 'fr_fr', 'name' => 'French (Restricted)', 'website_id' => 1, 'store_group_id' => 1, 'is_active' => true],
            ], 200),
            'https://cambro-magento.example.test/rest/en_us/V1/products?*' => Http::response([
                'total_count' => 1,
                'items' => [
                    [
                        'id' => 100,
                        'sku' => 'CAM-100',
                        'name' => 'Camwear Food Pan Configurable',
                        'type_id' => 'configurable',
                        'attribute_set_id' => 9,
                        'price' => 45.5,
                        'status' => 1,
                        'visibility' => 4,
                        'updated_at' => '2026-12-20 10:00:00',
                    ],
                ],
            ], 200),
            'https://cambro-magento.example.test/rest/en_us/V1/products/CAM-100' => Http::response([
                'id' => 100,
                'sku' => 'CAM-100',
                'name' => 'Camwear Food Pan Configurable',
                'type_id' => 'configurable',
                'attribute_set_id' => 9,
                'price' => 45.5,
                'status' => 1,
                'visibility' => 4,
                'custom_attributes' => [
                    ['attribute_code' => 'description', 'value' => '<p>Heavy duty pan</p><script>bad()</script>'],
                    ['attribute_code' => 'short_description', 'value' => 'Food pan'],
                ],
                'extension_attributes' => [
                    'category_links' => [['category_id' => '12', 'position' => 0]],
                    'configurable_product_options' => [['attribute_id' => '93', 'label' => 'Color', 'values' => [['value_index' => 1]]]],
                ],
            ], 200),
            'https://cambro-magento.example.test/rest/en_us/V1/configurable-products/CAM-100/children' => Http::response([
                ['id' => 101, 'sku' => 'CAM-100-BLK', 'name' => 'Camwear Black', 'type_id' => 'simple', 'price' => 45.5, 'status' => 1, 'visibility' => 1, 'custom_attributes' => [['attribute_code' => 'color', 'value' => 'Black']]],
                ['id' => 102, 'sku' => 'CAM-100-BLU', 'name' => 'Camwear Blue', 'type_id' => 'simple', 'price' => 45.5, 'status' => 1, 'visibility' => 1, 'custom_attributes' => [['attribute_code' => 'color', 'value' => 'Blue']]],
            ], 200),
            'https://cambro-magento.example.test/rest/en_us/V1/configurable-products/CAM-100/options/all' => Http::response([
                ['id' => 1, 'attribute_id' => '93', 'label' => 'Color', 'position' => 0, 'values' => [['value_index' => 10], ['value_index' => 11]]],
            ], 200),
            'https://cambro-magento.example.test/rest/all/V1/products/attribute-sets/sets/list?*' => Http::response([
                'items' => [['attribute_set_id' => 9, 'attribute_set_name' => 'Foodservice Containers', 'entity_type_id' => 4]],
            ], 200),
            'https://cambro-magento.example.test/rest/all/V1/products/attributes/nsf_listed' => Http::response([
                'attribute_id' => 210,
                'attribute_code' => 'nsf_listed',
                'frontend_input' => 'boolean',
                'default_frontend_label' => 'NSF Listed',
                'is_required' => true,
                'is_user_defined' => true,
                'options' => [['value' => '1', 'label' => 'Yes']],
            ], 200),
            'https://cambro-magento.example.test/rest/en_us/V1/categories?*' => Http::response([
                'id' => 2,
                'parent_id' => 1,
                'name' => 'Default Category',
                'level' => 1,
                'is_active' => true,
                'product_count' => 10,
                'children_data' => [
                    ['id' => 12, 'parent_id' => 2, 'name' => 'Food Pans', 'level' => 2, 'is_active' => true, 'product_count' => 5, 'children_data' => []],
                ],
            ], 200),
        ]);

        $token = $this->issueTokenForClient($this->cambro);

        // Protocol traffic: tools/list dynamically returns all 11 tools and is NOT counted as consumable usage.
        $listResp = $this->withToken($token)
            ->postJson('/mcp/cambro', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(200);
        $toolNames = collect($listResp->json('result.tools'))->pluck('name')->all();
        $this->assertContains('get_customer_context_and_rules', $toolNames);
        $this->assertContains('get_configurable_product_children', $toolNames);
        $this->assertCount(11, $toolNames);

        // 1. Customer context excludes internal notes & confirms shared business_context reuse.
        $ctxResp = $this->callMcpTool($token, 'cambro', 'get_customer_context_and_rules', []);
        $this->assertStringNotContainsString('CONFIDENTIAL INTERNAL BILLING NOTE', (string) $ctxResp->getContent());
        $this->assertStringNotContainsString('CAMBRO-MCP-READ-SECRET', (string) $ctxResp->getContent());
        $ctxResp->assertJsonPath('result.structuredContent.configuration_version', 1)
            ->assertJsonPath('result.structuredContent.knowledge.shared_business_context', 'Foodservice commercial equipment manufacturer with configurable product lines.')
            ->assertJsonPath('result.structuredContent.safety_posture.write_operations_enabled', false);

        // 2. Store hierarchy filters out disallowed store view 'fr_fr'.
        $storeResp = $this->callMcpTool($token, 'cambro', 'get_store_hierarchy', []);
        $storeCodes = collect($storeResp->json('result.structuredContent.store_views'))->pluck('code')->all();
        $this->assertSame(['en_us'], $storeCodes);

        // 3. Disallowed store_code is rejected server-side without firing Magento HTTP calls.
        $badStoreResp = $this->callMcpTool($token, 'cambro', 'search_products', ['store_code' => 'fr_fr']);
        $this->assertTrue((bool) ($badStoreResp->json('result.isError') ?? false));

        // 4. Product search returns bounded paginated results and uses cache on repeat call.
        $this->callMcpTool($token, 'cambro', 'search_products', ['sku_prefix' => 'CAM-'])
            ->assertJsonPath('result.structuredContent.items.0.sku', 'CAM-100')
            ->assertJsonPath('result.structuredContent.store_code', 'en_us');
        $this->callMcpTool($token, 'cambro', 'search_products', ['sku_prefix' => 'CAM-']);

        // 5. Product details evaluates HTML & required attributes deterministically.
        $detailResp = $this->callMcpTool($token, 'cambro', 'get_product_details', ['sku' => 'CAM-100']);
        $detailResp->assertJsonPath('result.structuredContent.rule_compliance.compliant', false)
            ->assertJsonPath('result.structuredContent._content_trust', 'untrusted_external_catalog_data');
        $violationRules = collect($detailResp->json('result.structuredContent.rule_compliance.violations'))->pluck('rule')->all();
        $this->assertContains('required_attributes', $violationRules);
        $this->assertContains('description_formatting.allowed_html_tags', $violationRules);
        $this->assertContains('description_formatting.forbidden_html_patterns', $violationRules);

        // 6. Configurable children + options.
        $this->callMcpTool($token, 'cambro', 'get_configurable_product_children', ['sku' => 'CAM-100'])
            ->assertJsonPath('result.structuredContent.pagination.total_children', 2)
            ->assertJsonPath('result.structuredContent.children.0.sku', 'CAM-100-BLK')
            ->assertJsonPath('result.structuredContent.variation_options.0.label', 'Color');

        // 7. Attributes & sets + categories.
        $this->callMcpTool($token, 'cambro', 'get_attributes_and_sets', ['attribute_code' => 'nsf_listed'])
            ->assertJsonPath('result.structuredContent.attributes.0.attribute_code', 'nsf_listed');
        $this->callMcpTool($token, 'cambro', 'get_categories', ['max_depth' => 2])
            ->assertJsonPath('result.structuredContent.tree.children.0.name', 'Food Pans');

        // Confirm exact outbound GET count (3 store + 1 search [cached on 2nd] + 1 detail + 2 configurable + 1 child-metadata batch + 2 attrs/sets + 1 categories = 11; step 6 hits cache).
        Http::assertSentCount(11);
        Http::assertSent(fn (HttpClientRequest $req): bool => $req->hasHeader('Authorization', 'Bearer CAMBRO-MCP-READ-SECRET'));

        // Verify telemetry split: 9 consumable calls (8 successes + 1 store policy error) vs 1 protocol call (tools/list).
        $summary = app(McpUsageTracker::class)->summarizeForClient($this->cambro, 30);
        $this->assertSame(9, $summary['total_invocations']);
        $this->assertSame(8, $summary['total_successes']);
        $this->assertSame(1, $summary['total_errors']);
        $this->assertSame(9, $summary['consumable_tools']['commerce_invocations']);
        $this->assertSame(1, $summary['protocol_traffic']['invocations']);
        $this->assertSame(11, $summary['upstream_api']['outbound_api_calls']);
        $this->assertGreaterThanOrEqual(1, $summary['upstream_api']['cache_hits']);
        $this->assertSame(0, app(McpUsageTracker::class)->summarizeForClient($this->transpart, 30)['total_invocations']);
    }

    public function test_transparts_sku_regex_attribute_mappings_and_inventory_msi_with_legacy_fallback(): void
    {
        Http::fake([
            'https://transparts-magento.example.test/rest/all/V1/products/OLD-BAD-SKU' => Http::response([
                'id' => 50,
                'sku' => 'OLD-BAD-SKU',
                'name' => 'Torque Converter',
                'type_id' => 'simple',
                'attribute_set_id' => 4,
                'price' => 199.99,
                'custom_attributes' => [
                    ['attribute_code' => 'oem_xref', 'value' => 'OEM-8844'],
                    ['attribute_code' => 'vehicle_fitment', 'value' => '2018-2024 Ford F-250'],
                ],
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/inventory/source-items?*' => Http::response([
                'items' => [
                    ['sku' => 'TP-1001', 'source_code' => 'ohio_wh', 'quantity' => 14, 'status' => 1],
                ],
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/stockItems/TP-2002' => Http::response([
                'sku' => 'TP-2002',
                'qty' => 7,
                'is_in_stock' => true,
                'min_qty' => 1,
                'manage_stock' => true,
                'backorders' => 0,
            ], 200),
        ]);

        $token = $this->issueTokenForClient($this->transpart);

        $detail = $this->callMcpTool($token, 'transpart', 'get_product_details', ['sku' => 'OLD-BAD-SKU']);
        $detail->assertJsonPath('result.structuredContent.rule_compliance.mapped_attributes.oem_part_number', 'OEM-8844')
            ->assertJsonPath('result.structuredContent.rule_compliance.mapped_attributes.fitment', '2018-2024 Ford F-250')
            ->assertJsonPath('result.structuredContent.rule_compliance.compliant', false)
            ->assertJsonPath('result.structuredContent.rule_compliance.violations.0.rule', 'naming_conventions.sku_regex');

        $inv = $this->callMcpTool($token, 'transpart', 'get_product_inventory', ['skus' => ['TP-1001', 'TP-2002']]);
        $inv->assertJsonPath('result.structuredContent.sku_count', 2)
            ->assertJsonPath('result.structuredContent.items.0.mode', 'msi_source_items')
            ->assertJsonPath('result.structuredContent.items.0.total_quantity', 14)
            ->assertJsonPath('result.structuredContent.items.1.mode', 'legacy_stock_fallback')
            ->assertJsonPath('result.structuredContent.items.1.total_quantity', 7);
    }

    protected function callMcpTool(string $token, string $slug, string $toolName, array $args)
    {
        return $this->withToken($token)
            ->postJson("/mcp/{$slug}", [
                'jsonrpc' => '2.0',
                'id' => random_int(100, 99999),
                'method' => 'tools/call',
                'params' => [
                    'name' => $toolName,
                    'arguments' => $args === [] ? (object) [] : $args,
                ],
            ])
            ->assertStatus(200);
    }

    protected function issueTokenForClient(Client $client): string
    {
        Passport::loadKeysFrom(storage_path());

        $redirect = 'https://claude.ai/api/mcp/auth_callback';
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Phase2 Test Client',
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $oauthClientId = (string) $reg->json('client_id');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authGet = $this->actingAs($this->operator)->get('/oauth/authorize?' . http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => "mcp:use mcp:client:{$client->slug}",
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'p2-state-' . $client->slug,
        ]))->assertStatus(200);

        preg_match('/name="auth_token"\s+value="([^"]+)"/', (string) $authGet->getContent(), $matches);

        $approve = $this->actingAs($this->operator)->post('/oauth/authorize', [
            'auth_token' => $matches[1],
            'forge_client_slug' => $client->slug,
        ])->assertStatus(302);

        parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $cbQuery);

        $tok = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClientId,
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
            'code' => $cbQuery['code'],
        ])->assertStatus(200);

        return (string) $tok->json('access_token');
    }
}
