<?php

declare(strict_types=1);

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
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use App\Services\Mcp\TranspartsPilotConfigurationBuilder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class McpPhase4a1RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected Client $transpart;

    protected User $jp;

    protected User $nour;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        config([
            'mcp.enabled' => true,
            'mcp.allow_external_customers' => true,
            'mcp.approved_pilot_client_slugs' => ['transpart'],
            'mcp.writes_enabled' => false,
            'mcp.rate_limits.requests_per_minute' => 60,
            'mcp.rate_limits.protocol_per_minute' => 120,
        ]);

        $this->transpart = Client::create([
            'name' => 'Transpart',
            'slug' => 'transpart',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
            'mcp_pilot_approved' => true,
            'mcp_proposals_enabled' => true,
            'mcp_writes_enabled' => false,
        ]);

        Integration::create([
            'client_id' => $this->transpart->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://transparts-magento.example.test',
                'access_token' => 'SYNC-SECRET',
                'mcp_access_token' => 'READ-SECRET',
            ],
            'last_sync_at' => now(),
        ]);

        $this->jp = User::factory()->create(['email' => 'jp@technopath.co', 'name' => 'JP', 'is_admin' => true]);
        $this->nour = User::factory()->create(['email' => 'nour@technopath.co', 'name' => 'Nour', 'is_admin' => false]);

        $saRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->firstOrFail();
        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();

        UserRoleAssignment::create(['user_id' => $this->jp->id, 'role_id' => $saRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->nour->id, 'role_id' => $analystRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->nour->id, 'role_id' => $proposerRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);

        $builder = new TranspartsPilotConfigurationBuilder();
        $v7 = $builder->createAndActivate($this->transpart, $this->jp);
        $v7Policy = $v7->policy_json;
        $v7Policy['allowed_user_ids'] = [$this->jp->id, $this->nour->id];
        $v7->policy_json = $v7Policy;
        $v7->save();
        Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");
        $builder->createAndActivateV8($this->transpart, $this->jp);
        Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");
    }

    private function issueToken(User $user, Client $client): string
    {
        Passport::loadKeysFrom(storage_path());

        $this->flushHeaders();
        Auth::forgetGuards();
        $this->app['session.store']->flush();

        $redirect = 'https://chatgpt.com/connector_platform_oauth_redirect';
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Remediation Test Client ' . $user->id . '-' . bin2hex(random_bytes(4)),
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        $oauthClientId = (string) $reg->json('client_id');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authGet = $this->actingAs($user, 'web')
            ->withSession(['password_hash_web' => $user->getAuthPassword()])
            ->get('/oauth/authorize?' . http_build_query([
                'client_id' => $oauthClientId,
                'redirect_uri' => $redirect,
                'response_type' => 'code',
                'scope' => "mcp:use mcp:client:{$client->slug}",
                'code_challenge' => $challenge,
                'code_challenge_method' => 'S256',
                'state' => 'remediation-state',
            ]))->assertStatus(200);

        preg_match('/name="auth_token"\s+value="([^"]+)"/', (string) $authGet->getContent(), $matches);

        $approve = $this->actingAs($user, 'web')
            ->withSession(['password_hash_web' => $user->getAuthPassword()])
            ->post('/oauth/authorize', [
                'auth_token' => $matches[1],
                'forge_client_slug' => $client->slug,
            ])->assertStatus(302);

        parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $cbQuery);

        Auth::forgetGuards();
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

    public function test_production_year_range_conflicts_are_not_masked_by_alternative_product_tables_across_both_mcp_endpoints(): void
    {
        $modulatorCrossRefBlock = '<p>If you need another modulator please see our other listings.</p>'
            . '<p>1964-72 - Screw in ( White Stripe)</p>'
            . '<p>1973-76 Push in (Dual W/ Red Stripe)</p>'
            . '<p>1974-86 Push in (Single W/Green Stripe)</p>'
            . '<p>1973-81 Push in (Single with Yellow Stripe)</p>';

        $dlxParent = [
            'id' => 1117,
            'sku' => '025903HP_DLX',
            'name' => '025903HP_DLX Deluxe Rebuild Kit',
            'type_id' => 'configurable',
            'price' => 0,
            'status' => 1,
            'visibility' => 4,
            'custom_attributes' => [
                ['attribute_code' => 'short_description', 'value' => '<p>C4 Transmission Rebuild Kit</p>'],
                ['attribute_code' => 'description', 'value' => '<p>Ford C4 deluxe kit.</p>'],
                ['attribute_code' => 'meta_title', 'value' => '025903HP_DLX Deluxe Rebuild Kit'],
                ['attribute_code' => 'meta_description', 'value' => 'Ford C4 deluxe rebuild kit with modulator options.'],
            ],
        ];

        $dlxC145 = [
            'id' => 2145,
            'sku' => '025903HP_DLX (26160)',
            'name' => '025903HP_DLX Deluxe Kit 1970-72',
            'type_id' => 'simple',
            'price' => 245.00,
            'status' => 1,
            'visibility' => 1,
            'custom_attributes' => [
                ['attribute_code' => 'years', 'value' => '145'],
                ['attribute_code' => 'short_description', 'value' => '<b>Year = 1970-1972</b><br>Fits 1970-72 C4 transmissions.'],
                ['attribute_code' => 'description', 'value' => '<p>Includes screw-in white stripe modulator for 1970-72.</p>' . $modulatorCrossRefBlock],
                ['attribute_code' => 'meta_title', 'value' => '025903HP_DLX (26160) 1970-72 Kit'],
                ['attribute_code' => 'meta_description', 'value' => 'Ford C4 1970-72 deluxe kit.'],
            ],
        ];

        $dlxC146 = [
            'id' => 2146,
            'sku' => '025903HP_DLX (26160Y)',
            'name' => '025903HP_DLX Deluxe Kit 1973-81',
            'type_id' => 'simple',
            'price' => 245.00,
            'status' => 1,
            'visibility' => 1,
            'custom_attributes' => [
                ['attribute_code' => 'years', 'value' => '146'],
                ['attribute_code' => 'short_description', 'value' => '<b>Year = 1973-1981</b><br>Fits 1973-81 C4 transmissions.'],
                ['attribute_code' => 'description', 'value' => '<p>For vehicles from 1973-81 casting 13-52 reference.</p>' . $modulatorCrossRefBlock],
                ['attribute_code' => 'meta_title', 'value' => '025903HP_DLX (26160Y) 1973-81 Kit'],
                ['attribute_code' => 'meta_description', 'value' => 'Ford C4 1973-81 deluxe kit.'],
            ],
        ];

        $dlxC147 = [
            'id' => 2147,
            'sku' => '025903HP_DLX (26160G)',
            'name' => '025903HP_DLX Deluxe Kit 1974-81',
            'type_id' => 'simple',
            'price' => 245.00,
            'status' => 1,
            'visibility' => 1,
            'custom_attributes' => [
                ['attribute_code' => 'years', 'value' => '147'],
                ['attribute_code' => 'short_description', 'value' => '<b>Year = 1974-1981</b><br>Fits 1974-81 C4 transmissions.'],
                ['attribute_code' => 'description', 'value' => '<p>For vehicles from 1974-81.</p>' . $modulatorCrossRefBlock],
                ['attribute_code' => 'meta_title', 'value' => '025903HP_DLX (26160G) 1974-81 Kit'],
                ['attribute_code' => 'meta_description', 'value' => 'Ford C4 1974-81 deluxe kit.'],
            ],
        ];

        $r26Parent = [
            'id' => 3100,
            'sku' => 'R26008CS1',
            'name' => 'R26008CS1 C4 Super Kit',
            'type_id' => 'configurable',
            'price' => 0,
            'status' => 1,
            'visibility' => 4,
            'custom_attributes' => [
                ['attribute_code' => 'short_description', 'value' => '<p>Ford C4 1970-81 rebuild kit.</p>'],
                ['attribute_code' => 'description', 'value' => '<p>High performance C4 rebuild kit.</p>'],
                ['attribute_code' => 'meta_title', 'value' => 'R26008CS1 Kit'],
                ['attribute_code' => 'meta_description', 'value' => 'Ford C4 super rebuild kit.'],
            ],
        ];

        $r26Match = [
            'id' => 3101,
            'sku' => 'R26008CS1 (26160)',
            'name' => 'R26008CS1 C4 Super Kit 1970-72',
            'type_id' => 'simple',
            'price' => 339.80,
            'status' => 1,
            'visibility' => 1,
            'custom_attributes' => [
                ['attribute_code' => 'years', 'value' => '145'],
                ['attribute_code' => 'short_description', 'value' => '<b>Year = 1970-1972</b><br>Fits 1970-72.'],
                ['attribute_code' => 'description', 'value' => '<p>Includes 1970-72 white stripe screw-in modulator; fits the Ford C4 1970-81 series.</p>' . $modulatorCrossRefBlock],
                ['attribute_code' => 'meta_title', 'value' => 'R26008CS1 (26160) 1970-72'],
                ['attribute_code' => 'meta_description', 'value' => 'Ford C4 1970-72 kit.'],
            ],
        ];

        $r26Conflict = [
            'id' => 3102,
            'sku' => 'R26008CS1 (26160G)',
            'name' => 'R26008CS1 C4 Super Kit 1974-81',
            'type_id' => 'simple',
            'price' => 1085.88,
            'status' => 1,
            'visibility' => 1,
            'custom_attributes' => [
                ['attribute_code' => 'years', 'value' => '147'],
                ['attribute_code' => 'short_description', 'value' => '<b>Year = 1974-1981</b><br>Fits 1974-81.'],
                ['attribute_code' => 'description', 'value' => '<p>Super kit 1974-81; fits the Ford C4 1970-81.</p>' . $modulatorCrossRefBlock],
                ['attribute_code' => 'meta_title', 'value' => 'R26008CS1 (26160G) 1974-81'],
                ['attribute_code' => 'meta_description', 'value' => 'Ford C4 1974-81 kit.'],
            ],
        ];

        Http::fake(function (HttpClientRequest $request) use ($dlxParent, $dlxC145, $dlxC146, $dlxC147, $r26Parent, $r26Match, $r26Conflict) {
            $url = $request->url();

            if (str_contains($url, '/V1/store/storeViews')) {
                return Http::response([['id' => 1, 'code' => 'transparts', 'name' => 'Transparts', 'is_active' => true]], 200);
            }
            if (str_contains($url, '/V1/products/025903HP_DLX')) {
                return Http::response($dlxParent, 200);
            }
            if (str_contains($url, '/V1/configurable-products/025903HP_DLX/children')) {
                return Http::response([$dlxC145, $dlxC146, $dlxC147], 200);
            }
            if (str_contains($url, '/V1/configurable-products/025903HP_DLX/options/all')) {
                return Http::response([[
                    'id' => 1,
                    'attribute_id' => '373',
                    'label' => 'Year',
                    'values' => [['value_index' => 145], ['value_index' => 146], ['value_index' => 147]],
                ]], 200);
            }
            if (str_contains($url, '/V1/products/R26008CS1')) {
                return Http::response($r26Parent, 200);
            }
            if (str_contains($url, '/V1/configurable-products/R26008CS1/children')) {
                return Http::response([$r26Match, $r26Conflict], 200);
            }
            if (str_contains($url, '/V1/configurable-products/R26008CS1/options/all')) {
                return Http::response([[
                    'id' => 2,
                    'attribute_id' => '373',
                    'label' => 'Year',
                    'values' => [['value_index' => 145], ['value_index' => 147]],
                ]], 200);
            }
            if (str_contains($url, '/V1/products/attributes?')) {
                return Http::response(['items' => [[
                    'attribute_id' => 373,
                    'attribute_code' => 'years',
                    'options' => [
                        ['value' => '145', 'label' => '1970-72 White Stripe Screw In'],
                        ['value' => '146', 'label' => '1973-76 Yellow Stripe Push In'],
                        ['value' => '147', 'label' => '1974-86 Green Stripe Push In'],
                    ],
                ]]], 200);
            }
            if (str_contains($url, '/V1/products?')) {
                $decoded = urldecode($url);
                if (str_contains($decoded, '025903HP_DLX')) {
                    return Http::response(['items' => [$dlxParent, $dlxC145, $dlxC146, $dlxC147]], 200);
                }
                if (str_contains($decoded, 'R26008CS1')) {
                    return Http::response(['items' => [$r26Parent, $r26Match, $r26Conflict]], 200);
                }
            }

            return Http::response([], 404);
        });

        $token = $this->issueToken($this->nour, $this->transpart);

        foreach (['get_product_details', 'get_configurable_product_children'] as $toolName) {
            $dlxArgs = ['sku' => '025903HP_DLX', 'store_code' => 'transparts'];
            if ($toolName === 'get_product_details') {
                $dlxArgs['include_variations'] = true;
            }

            $dlxResp = $this->withToken($token)->postJson('/mcp/transpart', [
                'jsonrpc' => '2.0',
                'id' => 10,
                'method' => 'tools/call',
                'params' => ['name' => $toolName, 'arguments' => $dlxArgs],
            ])->assertStatus(200);

            $dlxIncs = collect($dlxResp->json('result.structuredContent.rule_compliance.catalog_inconsistencies'));
            $fitment = $dlxIncs->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict');
            $this->assertNotNull($fitment, "Expected fitment_year_conflict from {$toolName} for 025903HP_DLX.");

            $mismatched = collect($fitment['evidence']['mismatched_children'] ?? []);
            $mismatchedSkus = $mismatched->pluck('child_sku')->all();
            $this->assertNotContains('025903HP_DLX (26160)', $mismatchedSkus);
            $this->assertContains('025903HP_DLX (26160Y)', $mismatchedSkus);
            $this->assertContains('025903HP_DLX (26160G)', $mismatchedSkus);

            $c26160Y = $mismatched->firstWhere('child_sku', '025903HP_DLX (26160Y)');
            $this->assertContains('name', $c26160Y['conflicting_fields'] ?? []);
            $this->assertContains('short_description', $c26160Y['conflicting_fields'] ?? []);
            $this->assertNotEmpty($c26160Y['excluded_alternative_reference_ranges'] ?? []);

            $r26Args = ['sku' => 'R26008CS1', 'store_code' => 'transparts'];
            if ($toolName === 'get_product_details') {
                $r26Args['include_variations'] = true;
            }

            $r26Resp = $this->withToken($token)->postJson('/mcp/transpart', [
                'jsonrpc' => '2.0',
                'id' => 11,
                'method' => 'tools/call',
                'params' => ['name' => $toolName, 'arguments' => $r26Args],
            ])->assertStatus(200);

            $r26Incs = collect($r26Resp->json('result.structuredContent.rule_compliance.catalog_inconsistencies'));
            $this->assertNotNull($r26Incs->firstWhere('rule', 'catalog_inconsistency.variation_price_spread'));
            $r26Fitment = $r26Incs->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict');
            $this->assertNotNull($r26Fitment, "Expected fitment_year_conflict from {$toolName} for R26008CS1.");

            $r26Skus = collect($r26Fitment['evidence']['mismatched_children'] ?? [])->pluck('child_sku')->all();
            $this->assertNotContains('R26008CS1 (26160)', $r26Skus);
            $this->assertContains('R26008CS1 (26160G)', $r26Skus);
        }
    }

    public function test_broad_conversational_phrases_do_not_suppress_copy_and_ambiguous_or_configured_rules_work(): void
    {
        $validator = new McpCatalogRuleValidator();

        $customConfig = $validator->validateConfiguration([
            'rules' => [
                'attribute_mappings' => ['fitment_years' => 'fitment_span'],
                'catalog_inconsistency_rules' => [
                    'enabled' => true,
                    'check_variation_year_range_mismatch' => true,
                    'check_metadata_year_range_mismatch' => true,
                    'structured_fitment_attributes' => ['fitment_span'],
                    // Broad single word "another" must be ignored; multi-word explicit phrase is honored.
                    'alternative_reference_phrases' => ['another', 'compare other variants below'],
                ],
            ],
        ]);

        // 1. Conversational "another" / "if you need" / "if you have a" in name or short copy must NEVER suppress a conflict.
        $res = $validator->evaluateProductCompliance(
            ['sku' => 'GEN-PARENT', 'name' => 'Generic Kit', 'type_id' => 'configurable', 'custom_attributes' => []],
            $customConfig['rules'],
            'default',
            [
                [
                    'sku' => 'GEN-CONFLICT-BROAD-WORDS',
                    'name' => 'Kit 1973-81',
                    'status' => 1,
                    'custom_attributes' => [
                        'fitment_span' => '1973-81',
                        'short_description' => '<p>If you need another bracket or if you have a 1973-81 model, use this kit.</p>',
                        'description' => '<p>If you have a 1973-76 vehicle, another listing may mention 1973-76.</p>',
                    ],
                    'variation_option_labels' => ['year' => '1973-76'],
                ],
                [
                    'sku' => 'GEN-MULTI-RANGE-OK',
                    'name' => "Multi-Range Kit 70-72 & '74-on",
                    'status' => 1,
                    'custom_attributes' => [
                        'fitment_span' => '1970-1972 / 1974-up',
                        'short_description' => '<p>Fits 1970-72 and 1974-up (casting 13-52).</p>',
                        'description' => '<p>Compare other variants below: 1965-69, 1968-73.</p>',
                    ],
                    'variation_option_labels' => ['year' => '1970-72'],
                ],
                [
                    'sku' => 'GEN-AMBIGUOUS-FALLBACK',
                    'name' => 'Universal Kit',
                    'status' => 1,
                    'custom_attributes' => [
                        'short_description' => '<p>No years here.</p>',
                        'description' => '<p>Compare other variants below: 1973-76 or 1974-86.</p>',
                    ],
                    'variation_option_labels' => ['year' => '1973-76'],
                ],
            ],
        );

        $fitment = collect($res['catalog_inconsistencies'])->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict');
        $this->assertNotNull($fitment);
        $mismatched = collect($fitment['evidence']['mismatched_children'] ?? []);
        $skus = $mismatched->pluck('child_sku')->all();

        // GEN-CONFLICT-BROAD-WORDS flagged independently on name, structured_attributes, short_description (NOT masked by description!)
        $this->assertContains('GEN-CONFLICT-BROAD-WORDS', $skus);
        $broadEntry = $mismatched->firstWhere('child_sku', 'GEN-CONFLICT-BROAD-WORDS');
        $this->assertContains('name', $broadEntry['conflicting_fields']);
        $this->assertContains('structured_attributes', $broadEntry['conflicting_fields']);
        $this->assertContains('short_description', $broadEntry['conflicting_fields']);

        // Legitimate multi-range open-ended + abbreviated fitment passes
        $this->assertNotContains('GEN-MULTI-RANGE-OK', $skus);

        // When description is the sole source with cross-reference ambiguity, surface for human review rather than silent pass!
        $this->assertContains('GEN-AMBIGUOUS-FALLBACK', $skus);
        $this->assertTrue((bool) ($mismatched->firstWhere('child_sku', 'GEN-AMBIGUOUS-FALLBACK')['ambiguous_reference_context'] ?? false));
    }

    public function test_authenticated_mcp_initialize_041_and_tools_list_schemas_and_dry_run_safeguards(): void
    {
        $token = $this->issueToken($this->nour, $this->transpart);

        $initResp = $this->withToken($token)->postJson('/mcp/transpart', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'schema-test', 'version' => '1.0'],
            ],
        ])->assertStatus(200);

        $initResp->assertJsonPath('result.serverInfo.version', '0.4.1')
            ->assertJsonPath('result.capabilities.tools.listChanged', false);

        $listResp = $this->withToken($token)->postJson('/mcp/transpart', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => new \stdClass(),
        ])->assertStatus(200);

        $tools = collect($listResp->json('result.tools'));
        $this->assertCount(13, $tools);
        $this->assertNull($listResp->json('result.nextCursor'));

        $detailsSchema = $tools->firstWhere('name', 'get_product_details')['inputSchema'] ?? [];
        $this->assertArrayHasKey('sku', $detailsSchema['properties'] ?? []);
        $this->assertArrayHasKey('skus', $detailsSchema['properties'] ?? []);
        $this->assertSame([], $detailsSchema['required'] ?? []);

        $proposeSchema = $tools->firstWhere('name', 'propose_product_content_update')['inputSchema'] ?? [];
        $this->assertSame(['sku'], $proposeSchema['required'] ?? []);
        $this->assertArrayHasKey('text_replacements', $proposeSchema['properties'] ?? []);
        $this->assertArrayHasKey('proposed_fields', $proposeSchema['properties'] ?? []);

        // Verify mutually exclusive input validation error on supplying BOTH modes.
        $bothResp = $this->withToken($token)->postJson('/mcp/transpart', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'propose_product_content_update',
                'arguments' => [
                    'sku' => 'BK107WS',
                    'store_code' => 'transparts',
                    'text_replacements' => [['field' => 'short_description', 'find' => 'a', 'replace' => 'b']],
                    'proposed_fields' => ['short_description' => '<p>abc</p>'],
                ],
            ],
        ])->assertStatus(200);

        $this->assertTrue((bool) ($bothResp->json('result.isError') ?? false));

        // Verify 20-SKU cap enforcement (>20 rejected cleanly)
        $tooManySkus = array_map(static fn (int $i): string => "SKU-{$i}", range(1, 21));
        $capResp = $this->withToken($token)->postJson('/mcp/transpart', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'get_product_details',
                'arguments' => ['skus' => $tooManySkus, 'store_code' => 'transparts'],
            ],
        ])->assertStatus(200);

        $this->assertTrue((bool) ($capResp->json('result.isError') ?? false));
    }
}
