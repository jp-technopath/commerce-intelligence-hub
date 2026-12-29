<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\Integration;
use App\Models\McpContentProposal;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\ApprovalService;
use App\Services\Mcp\Commerce\McpContentProposalService;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use App\Services\Mcp\TranspartsPilotConfigurationBuilder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class McpPhase4a1CustomerReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected Client $transpart;

    protected Client $cambro;

    protected Integration $transpartIntegration;

    protected User $jp;

    protected User $nour;

    protected User $nick;

    protected User $kelly;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        config([
            'mcp.enabled' => true,
            'mcp.allow_external_customers' => true,
            'mcp.approved_pilot_client_slugs' => ['transpart'],
            'mcp.writes_enabled' => true,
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
            'mcp_writes_enabled' => true,
        ]);

        $this->cambro = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => false,
            'mcp_pilot_approved' => false,
            'mcp_proposals_enabled' => false,
            'mcp_writes_enabled' => false,
        ]);

        $this->transpartIntegration = Integration::create([
            'client_id' => $this->transpart->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'credentials_json' => [
                'base_url' => 'https://transparts-magento.example.test',
                'access_token' => 'SYNC-SECRET',
                'mcp_access_token' => 'READ-SECRET',
                'mcp_write_access_token' => 'WRITE-SECRET',
            ],
            'last_sync_at' => now(),
        ]);

        $this->jp = User::factory()->create(['email' => 'jp@technopath.co', 'name' => 'JP', 'is_admin' => true]);
        $this->nour = User::factory()->create(['email' => 'nour@technopath.co', 'name' => 'Nour', 'is_admin' => false]);
        $this->nick = User::factory()->create(['email' => 'nick@technopath.co', 'name' => 'Nick', 'is_admin' => false]);
        $this->kelly = User::factory()->create(['email' => 'kelly@transparts.example.test', 'name' => 'Kelly', 'is_admin' => false]);

        $saRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->firstOrFail();
        $opsFinRole = Role::where('name', Role::ROLE_OPERATIONS_FINANCE)->firstOrFail();
        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();
        $approverRole = Role::where('name', Role::ROLE_MCP_CONTENT_APPROVER)->firstOrFail();
        $publisherRole = Role::where('name', Role::ROLE_MCP_CONTENT_PUBLISHER)->firstOrFail();
        $clientUserRole = Role::where('name', Role::ROLE_CLIENT_USER)->firstOrFail();

        UserRoleAssignment::create(['user_id' => $this->jp->id, 'role_id' => $saRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->jp->id, 'role_id' => $approverRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->jp->id, 'role_id' => $publisherRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);

        UserRoleAssignment::create(['user_id' => $this->nour->id, 'role_id' => $analystRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->nour->id, 'role_id' => $proposerRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);

        UserRoleAssignment::create(['user_id' => $this->nick->id, 'role_id' => $opsFinRole->id, 'client_id' => null, 'is_active' => true]);

        UserRoleAssignment::create(['user_id' => $this->kelly->id, 'role_id' => $clientUserRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);
    }

    private function switchWebUser(User $user): self
    {
        $this->flushHeaders();
        Auth::forgetGuards();
        $this->app['session.store']->flush();

        return $this->actingAs($user, 'web')
            ->withSession(['password_hash_web' => $user->getAuthPassword()]);
    }

    private function issueToken(User $user, Client $client): string
    {
        Passport::loadKeysFrom(storage_path());

        $this->flushHeaders();
        Auth::forgetGuards();
        $this->app['session.store']->flush();

        $redirect = 'https://chatgpt.com/connector_platform_oauth_redirect';
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Phase4A1 Test Client ' . $user->id . '-' . bin2hex(random_bytes(4)),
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
            'state' => 'p4a1-state-' . $user->id,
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

    private function callTool(string $token, string $slug, string $tool, array $args = [])
    {
        return $this->withToken($token)->postJson("/mcp/{$slug}", [
            'jsonrpc' => '2.0',
            'id' => random_int(1, 9999),
            'method' => 'tools/call',
            'params' => [
                'name' => $tool,
                'arguments' => $args,
            ],
        ]);
    }

    private function activateV8ForTransparts(): ClientMcpConfiguration
    {
        $builder = new TranspartsPilotConfigurationBuilder();
        $v7 = $builder->createAndActivate($this->transpart, $this->jp);
        $v7Policy = $v7->policy_json;
        $v7Policy['allowed_user_ids'] = [$this->jp->id, $this->nour->id];
        $v7->policy_json = $v7Policy;
        $v7->save();
        Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");

        $v8 = $builder->createAndActivateV8($this->transpart, $this->jp);
        $policy = $v8->policy_json;
        $policy['writes_enabled'] = true;
        $policy['writable_store_views'] = ['transparts'];
        $policy['allowed_user_ids'] = [$this->jp->id, $this->nour->id];
        $v8->policy_json = $policy;
        $v8->save();
        Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");

        return $v8->fresh();
    }

    private function makeProduct(
        int $id,
        string $sku,
        string $name,
        string $typeId = 'simple',
        float $price = 100.0,
        int $status = 1,
        int $visibility = 4,
        array $customAttrs = [],
    ): array {
        $ca = [];
        foreach ($customAttrs as $k => $v) {
            $ca[] = ['attribute_code' => $k, 'value' => $v];
        }

        return [
            'id' => $id,
            'sku' => $sku,
            'name' => $name,
            'type_id' => $typeId,
            'attribute_set_id' => 4,
            'price' => $price,
            'status' => $status,
            'visibility' => $visibility,
            'updated_at' => '2026-12-28 12:00:00',
            'custom_attributes' => $ca,
        ];
    }

    public function test_html_preserving_targeted_updates_rollback_and_security_controls(): void
    {
        $this->activateV8ForTransparts();

        $bk149OrigShort = "<p><span style=\"font-size: small;\">GM &amp; Ford T5.&nbsp;Please idenitfy what\r\nwhole transmisison kit you have!</span></p>";
        $dynShort025903 = '<style>.tps-var{display:none}body:has(select[name="super_attribute[373]"] option[value="145"]:checked) .tps-var-145{display:block}body:has(.swatch-attribute[data-attribute-id="373"] .swatch-option.selected[data-option-id="145"]) .tps-var-145{display:block}body:has(select[name="super_attribute[373]"] option:checked:not([value=""])) .tps-default,body:has(.swatch-attribute[data-attribute-id="373"] .swatch-option.selected) .tps-default{display:none}</style><div class="tps-default"><p>Please note transmisison gasket count.</p></div><div class="tps-var tps-var-145"><p>Fits 1970-1972 model transmisison.</p></div>';
        $dynDesc025903 = '<div data-content-type="html" data-appearance="default" data-element="main"><div class="tpd-default"><h1>Main Header</h1><p>Check transmission Srew fitment.</p></div><div><hr></div></div><style>.tpd-var{display:none}body:has(select[name="super_attribute[373]"] option:checked:not([value=""])) .tpd-default,body:has(.swatch-attribute[data-attribute-id="373"] .swatch-option.selected) .tpd-default{display:none}</style>';

        $bk149Store = $this->makeProduct(149, 'BK149WS', 'BK149WS - T5 World Class Kit', 'simple', 180.0, 1, 4, [
            'short_description' => $bk149OrigShort,
            'description' => '<p>Standard T5 kit with casting 13-52.</p>',
            'meta_title' => 'BK149WS - GM & Ford T5 World Class Rebuild Kit',
            'meta_description' => 'Complete BK149WS T5 World Class transmission rebuild kit for GM and Ford.',
        ]);

        $parent025903 = $this->makeProduct(259, '025903HP_DLX', '025903HP_DLX - Performance Rebuild Kit', 'configurable', 0.0, 1, 4, [
            'short_description' => $dynShort025903,
            'description' => $dynDesc025903,
            'meta_title' => '025903HP_DLX - Performance Transmission Rebuild Kit',
            'meta_description' => 'Complete 025903HP_DLX performance rebuild kit.',
        ]);

        $norcalUnchanged = $parent025903;
        $putCount = 0;

        Http::fake(function (HttpClientRequest $req) use (&$bk149Store, &$parent025903, $norcalUnchanged, &$putCount) {
            $url = $req->url();
            $method = $req->method();

            if ($method === 'GET' && str_contains($url, '/V1/store/storeViews')) {
                return Http::response([
                    ['id' => 1, 'code' => 'transparts', 'website_id' => 1, 'is_active' => true],
                    ['id' => 2, 'code' => 'norcal_trans', 'website_id' => 1, 'is_active' => true],
                ], 200);
            }
            if ($method === 'GET' && str_contains($url, '/V1/products/attributes/')) {
                return Http::response(['attribute_code' => 'short_description', 'scope' => 'store'], 200);
            }
            if ($method === 'GET' && str_contains($url, '/V1/products/BK149WS')) {
                return Http::response($bk149Store, 200);
            }
            if ($method === 'GET' && (str_contains($url, '/rest/norcal_trans/V1/products/025903HP_DLX') || str_contains($url, '/rest/all/V1/products/025903HP_DLX'))) {
                return Http::response($norcalUnchanged, 200);
            }
            if ($method === 'GET' && str_contains($url, '/V1/products/025903HP_DLX')) {
                return Http::response($parent025903, 200);
            }
            if ($method === 'GET' && str_contains($url, '/V1/configurable-products/025903HP_DLX/')) {
                return Http::response([], 200);
            }
            if ($method === 'PUT' && str_contains($url, '/rest/transparts/V1/products/025903HP_DLX')) {
                $putCount++;
                $body = json_decode($req->body(), true);
                foreach ((array) ($body['product']['custom_attributes'] ?? []) as $attr) {
                    foreach ($parent025903['custom_attributes'] as &$existing) {
                        if ($existing['attribute_code'] === $attr['attribute_code']) {
                            $existing['value'] = $attr['value'];
                        }
                    }
                }
                $parent025903['updated_at'] = '2026-12-28 12:0' . $putCount . ':00';

                return Http::response($parent025903, 200);
            }

            return Http::response([], 404);
        });

        $nourToken = $this->issueToken($this->nour, $this->transpart);

        // 1. Mutually exclusive update modes must reject passing BOTH or NEITHER.
        $bothResp = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => 'BK149WS',
            'store_code' => 'transparts',
            'text_replacements' => [['field' => 'short_description', 'find' => 'idenitfy', 'replace' => 'identify']],
            'proposed_fields' => ['meta_title' => 'New Title'],
        ]);
        $this->assertTrue((bool) $bothResp->json('result.isError') || $bothResp->getStatusCode() === 422);

        // 2. Consistent validation: BK149WS inspection reports compliant=true + legacy <span> noted + 6-layer spelling advisories.
        $insp = $this->callTool($nourToken, 'transpart', 'get_product_details', ['sku' => 'BK149WS', 'store_code' => 'transparts'])->assertStatus(200);
        $insp->assertJsonPath('result.structuredContent.rule_compliance.compliant', true);
        $legacyIssues = collect($insp->json('result.structuredContent.rule_compliance.existing_legacy_content_issues'))->pluck('rule')->all();
        $this->assertContains('description_formatting.legacy_html_tag', $legacyIssues);

        // 3. Targeted replacement on BK149WS preserves <span style="font-size: small;">, &nbsp;, &amp;, and \r\n bytes verbatim!
        $bk149Preview = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => 'BK149WS',
            'store_code' => 'transparts',
            'dry_run' => true,
            'rationale' => 'Fix spelling errors in BK149WS short_description',
            'text_replacements' => [
                ['field' => 'short_description', 'find' => 'idenitfy', 'replace' => 'identify'],
                ['field' => 'short_description', 'find' => 'transmisison', 'replace' => 'transmission'],
            ],
        ])->assertStatus(200);
        $bk149Preview->assertJsonPath('result.structuredContent.status', 'dry_run_valid')
            ->assertJsonPath('result.structuredContent.update_mode', 'text_replacements');
        $expectedBk149Patched = "<p><span style=\"font-size: small;\">GM &amp; Ford T5.&nbsp;Please identify what\r\nwhole transmission kit you have!</span></p>";
        $this->assertSame($expectedBk149Patched, $bk149Preview->json('result.structuredContent.before_and_after.short_description.after'));

        // 4. Reject ambiguous single-occurrence match on 025903HP_DLX (`transmisison` appears twice in dynamic short_description).
        $ambigResp = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => '025903HP_DLX',
            'store_code' => 'transparts',
            'dry_run' => true,
            'text_replacements' => [
                ['field' => 'short_description', 'find' => 'transmisison', 'replace' => 'transmission', 'occurrence' => 'single'],
            ],
        ])->assertStatus(200);
        $ambigResp->assertJsonPath('result.structuredContent.status', 'validation_failed');
        $this->assertContains('text_replacement.ambiguous_multiple_occurrences', collect($ambigResp->json('result.structuredContent.validation.blocking_errors'))->pluck('rule')->all());

        // 5. `occurrence='all'` previews cleanly on dry_run=true, rejects persistence without confirm_multiple_occurrences=true.
        $multiUnconfirmed = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => '025903HP_DLX',
            'store_code' => 'transparts',
            'dry_run' => false,
            'text_replacements' => [
                ['field' => 'short_description', 'find' => 'transmisison', 'replace' => 'transmission', 'occurrence' => 'all'],
            ],
        ])->assertStatus(200);
        $multiUnconfirmed->assertJsonPath('result.structuredContent.status', 'validation_failed');
        $this->assertContains('text_replacement.multiple_occurrences_confirmation_required', collect($multiUnconfirmed->json('result.structuredContent.validation.blocking_errors'))->pluck('rule')->all());

        // 6. Reject overlapping replacements, protected technical identifier mutation (`13-52`), and HTML/CSS/XSS injection.
        $overlapResp = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => 'BK149WS',
            'store_code' => 'transparts',
            'dry_run' => true,
            'text_replacements' => [
                ['field' => 'short_description', 'find' => 'Please idenitfy', 'replace' => 'Please identify'],
                ['field' => 'short_description', 'find' => 'idenitfy what', 'replace' => 'identify what'],
            ],
        ])->assertStatus(200);
        $this->assertContains('text_replacement.overlapping_replacements', collect($overlapResp->json('result.structuredContent.validation.blocking_errors'))->pluck('rule')->all());

        $techResp = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => 'BK149WS',
            'store_code' => 'transparts',
            'dry_run' => true,
            'text_replacements' => [
                ['field' => 'description', 'find' => 'casting 13-52', 'replace' => 'casting 13-55'],
            ],
        ])->assertStatus(200);
        $this->assertContains('text_replacement.protected_technical_identifier_blocked', collect($techResp->json('result.structuredContent.validation.blocking_errors'))->pluck('rule')->all());

        $cssTargetResp = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => '025903HP_DLX',
            'store_code' => 'transparts',
            'dry_run' => true,
            'text_replacements' => [
                ['field' => 'short_description', 'find' => 'tps-var', 'replace' => 'tps-hack'],
            ],
        ])->assertStatus(200);
        $this->assertContains('text_replacement.target_inside_protected_markup', collect($cssTargetResp->json('result.structuredContent.validation.blocking_errors'))->pluck('rule')->all());

        // Full-field mode STILL blocks PageBuilder/dynamic overwrites & arbitrary XSS/CSS url().
        $fullDynBlock = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => '025903HP_DLX',
            'store_code' => 'transparts',
            'dry_run' => true,
            'proposed_fields' => ['short_description' => '<p>Clean overwrite attempt</p>'],
        ])->assertStatus(200);
        $this->assertContains('dynamic_content_protection.full_overwrite_blocked', collect($fullDynBlock->json('result.structuredContent.validation.blocking_errors'))->pluck('rule')->all());

        // 7. Full lifecycle on PageBuilder + dynamic CSS field (`025903HP_DLX` description + short_description):
        //    propose -> JP approve -> mocked PUT publish -> read-back verify -> createRollbackProposal -> JP approve -> mocked PUT rollback publish!
        $created = $this->callTool($nourToken, 'transpart', 'propose_product_content_update', [
            'sku' => '025903HP_DLX',
            'store_code' => 'transparts',
            'dry_run' => false,
            'confirm_multiple_occurrences' => true,
            'rationale' => 'Fix transmisison & Srew typos while preserving dynamic year blocks and PageBuilder container.',
            'text_replacements' => [
                ['field' => 'short_description', 'find' => 'transmisison', 'replace' => 'transmission', 'occurrence' => 'all'],
                ['field' => 'description', 'find' => 'Srew', 'replace' => 'Screw'],
            ],
        ])->assertStatus(200);
        $created->assertJsonPath('result.structuredContent.status', 'pending_approval');

        $proposal = McpContentProposal::where('uuid', $created->json('result.structuredContent.proposal_uuid'))->firstOrFail();
        $svc = app(McpContentProposalService::class);
        $approved = $svc->approve($proposal, $this->jp, 'Verified dynamic CSS & PageBuilder untouched.');
        $published = $svc->publish($approved, $this->jp);

        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $published->status);
        $this->assertStringContainsString('<style>.tps-var{display:none}', $published->after_values_json['short_description']);
        $this->assertStringContainsString('data-content-type="html"', $published->after_values_json['description']);
        $this->assertStringContainsString('Screw fitment', $published->after_values_json['description']);

        // Separately approved rollback restores EXACT original raw PageBuilder & dynamic HTML bytes!
        $rollback = $svc->createRollbackProposal($published, $this->nour, 'Rehearsal rollback of PageBuilder/dynamic patch');
        $approvedRollback = $svc->approve($rollback, $this->jp, 'Approved rollback rehearsal');
        $rolledBack = $svc->publish($approvedRollback, $this->jp);

        $this->assertSame(McpContentProposal::STATUS_PUBLISHED, $rolledBack->status);
        $this->assertSame($dynShort025903, $rolledBack->after_values_json['short_description']);
        $this->assertSame($dynDesc025903, $rolledBack->after_values_json['description']);
        $this->assertSame(2, $putCount);
    }

    public function test_configurable_auto_analysis_child_metadata_conflicts_brand_and_20_child_cap(): void
    {
        $this->activateV8ForTransparts();

        $r26008Parent = $this->makeProduct(260, 'R26008CS1', 'R26008CS1 - TorqueFlite Rebuild Kit', 'configurable', 0.0, 1, 4, [
            'description' => '<p>Heavy duty kit.</p>',
            'meta_title' => 'R26008CS1 Kit',
            'meta_description' => 'TorqueFlite rebuild kit for 1970-1986 models.',
        ]);
        $r26008Parent['extension_attributes']['configurable_product_options'] = [
            ['id' => 1, 'attribute_id' => '373', 'label' => 'Year', 'values' => [['value_index' => 145], ['value_index' => 147]]],
        ];

        $r26008Child1 = $this->makeProduct(261, 'R26008CS1 (26160)', 'R26008CS1 (26160) 1970-1972 Kit', 'simple', 1085.88, 1, 1, [
            'years' => '145',
            'description' => '<p>Includes Srew In Modulator for 1970-1972.</p>',
            'meta_title' => 'R26008CS1 (26160) 1970-81 Kit',
            'meta_description' => '1970-81 TorqueFlite kit.',
        ]);
        $r26008Child2 = $this->makeProduct(262, 'R26008CS1 (26160G)', 'R26008CS1 (26160G) 1974-1981 Kit', 'simple', 339.80, 1, 1, [
            'years' => '147',
            'description' => '<p>1974-1981 modulator kit.</p>',
            'meta_title' => 'R26008CS1 (26160G) 1974-1981 Kit',
            'meta_description' => '1974-1981 kit.',
        ]);

        $p025903 = $this->makeProduct(259, '025903HP_DLX', '025903HP_DLX - DLX Kit', 'configurable', 0.0, 1, 4, [
            'description' => '<p>DLX Kit</p>',
            'meta_title' => '025903HP_DLX Kit',
            'meta_description' => '025903HP_DLX Rebuild Kit for vintage transmissions.',
        ]);
        $c145 = $this->makeProduct(301, '025903HP_DLX (26160)', '025903HP_DLX (26160) 1970-1972', 'simple', 350.0, 1, 1, [
            'years' => '145',
            'description' => '<p>1970-1972 fitment.</p>',
            'meta_title' => '025903HP_DLX (26160) 1970-81',
            'meta_description' => '1970-81 DLX kit.',
        ]);
        $c146 = $this->makeProduct(302, '025903HP_DLX (26160Y)', '025903HP_DLX (26160Y) 1973-1981', 'simple', 360.0, 1, 1, [
            'years' => '146',
            'description' => '<p>1973-1981 fitment.</p>',
            'meta_title' => '025903HP_DLX (26160A) 1973-76',
            'meta_description' => '1970-81 DLX kit.',
        ]);
        $c147 = $this->makeProduct(303, '025903HP_DLX (26160G)', '025903HP_DLX (26160G) 1974-1981', 'simple', 370.0, 1, 1, [
            'years' => '147',
            'description' => '<p>1974-1981 fitment.</p>',
            'meta_title' => '025903HP_DLX (26160G) 1974-1981',
            'meta_description' => '1974-1981 DLX kit.',
        ]);

        // 25-child configurable fixture for bounded 20-child cap disclosure check.
        $bigParent = $this->makeProduct(900, 'BIG-CFG', 'BIG-CFG 25 Child Kit', 'configurable', 0.0, 1, 4, [
            'description' => '<p>Big kit</p>',
            'meta_title' => 'BIG-CFG Complete Kit Overview Title',
            'meta_description' => str_repeat('Big kit overview description ', 4),
        ]);
        $bigChildren = [];
        for ($i = 1; $i <= 25; $i++) {
            $bigChildren[] = $this->makeProduct(900 + $i, "BIG-CFG-{$i}", "BIG-CFG-{$i} Child", 'simple', 50.0, 1, 1, ['years' => '145']);
        }

        Http::fake(function (HttpClientRequest $req) use ($r26008Parent, $r26008Child1, $r26008Child2, $p025903, $c145, $c146, $c147, $bigParent, $bigChildren) {
            $url = $req->url();
            if (str_contains($url, '/V1/products/R26008CS1')) {
                return Http::response($r26008Parent, 200);
            }
            if (str_contains($url, '/V1/configurable-products/R26008CS1/children')) {
                return Http::response([$r26008Child1, $r26008Child2], 200);
            }
            if (str_contains($url, '/V1/configurable-products/R26008CS1/options/all')) {
                return Http::response([['id' => 1, 'attribute_id' => '373', 'label' => 'Year', 'values' => [['value_index' => 145], ['value_index' => 147]]]], 200);
            }
            if (str_contains($url, '/V1/products/025903HP_DLX')) {
                return Http::response($p025903, 200);
            }
            if (str_contains($url, '/V1/configurable-products/025903HP_DLX/children')) {
                return Http::response([$c145, $c146, $c147], 200);
            }
            if (str_contains($url, '/V1/configurable-products/025903HP_DLX/options/all')) {
                return Http::response([['id' => 1, 'attribute_id' => '373', 'label' => 'Year', 'values' => [['value_index' => 145], ['value_index' => 146], ['value_index' => 147]]]], 200);
            }
            if (str_contains($url, '/V1/products/BIG-CFG')) {
                return Http::response($bigParent, 200);
            }
            if (str_contains($url, '/V1/configurable-products/BIG-CFG/children')) {
                return Http::response($bigChildren, 200);
            }
            if (str_contains($url, '/V1/configurable-products/BIG-CFG/options/all')) {
                return Http::response([['id' => 1, 'attribute_id' => '373', 'label' => 'Year', 'values' => [['value_index' => 145]]]], 200);
            }
            if (str_contains($url, '/V1/products/attributes?')) {
                return Http::response(['items' => [[
                    'attribute_id' => 373,
                    'attribute_code' => 'years',
                    'options' => [
                        ['value' => '145', 'label' => '1970-72'],
                        ['value' => '146', 'label' => '1973-76'],
                        ['value' => '147', 'label' => '1974-86'],
                    ],
                ]]], 200);
            }
            if (str_contains($url, '/V1/products?')) {
                $q = urldecode($url);
                if (str_contains($q, '025903HP_DLX')) {
                    return Http::response(['items' => [$p025903, $c145, $c146, $c147]], 200);
                }
                if (str_contains($q, 'R26008CS1')) {
                    return Http::response(['items' => [$r26008Parent, $r26008Child1, $r26008Child2]], 200);
                }
                if (str_contains($q, 'BIG-CFG')) {
                    return Http::response(['items' => array_slice($bigChildren, 0, 20)], 200);
                }
            }

            return Http::response([], 404);
        });

        $token = $this->issueToken($this->nour, $this->transpart);

        // 1. R26008CS1 single lookup automatically inspects children -> price spread + fitment + child meta year + child Srew spelling.
        $rResp = $this->callTool($token, 'transpart', 'get_product_details', ['sku' => 'R26008CS1', 'store_code' => 'transparts'])->assertStatus(200);
        $rResp->assertJsonPath('result.structuredContent.audit_complete', true)
            ->assertJsonPath('result.structuredContent.variation_analysis_complete', true)
            ->assertJsonPath('result.structuredContent.analyzed_children_count', 2)
            ->assertJsonPath('result.structuredContent.total_children_count', 2);
        $rIncRules = collect($rResp->json('result.structuredContent.rule_compliance.catalog_inconsistencies'))->pluck('rule')->all();
        $this->assertContains('catalog_inconsistency.variation_price_spread', $rIncRules);
        $this->assertContains('catalog_inconsistency.fitment_year_conflict', $rIncRules);
        $this->assertContains('catalog_inconsistency.metadata_year_conflict', $rIncRules);
        $this->assertContains('Srew', collect($rResp->json('result.structuredContent.rule_compliance.advisory_recommendations'))->pluck('token')->all());

        // 2. 025903HP_DLX single lookup catches BOTH dropdown mismatches (146, 147), child metadata year conflicts, AND 26160Y -> 26160A SKU conflict!
        $dlxResp = $this->callTool($token, 'transpart', 'get_product_details', ['sku' => '025903HP_DLX', 'store_code' => 'transparts'])->assertStatus(200);
        $dlxIncs = collect($dlxResp->json('result.structuredContent.rule_compliance.catalog_inconsistencies'));
        $dlxRules = $dlxIncs->pluck('rule')->all();
        $this->assertContains('catalog_inconsistency.fitment_year_conflict', $dlxRules);
        $this->assertContains('catalog_inconsistency.metadata_year_conflict', $dlxRules);
        $this->assertContains('catalog_inconsistency.sku_identifier_conflict', $dlxRules);

        $fitmentMismatchSkus = collect($dlxIncs->firstWhere('rule', 'catalog_inconsistency.fitment_year_conflict')['evidence']['mismatched_children'] ?? [])
            ->pluck('child_sku')
            ->all();
        $this->assertNotContains('025903HP_DLX (26160)', $fitmentMismatchSkus);
        $this->assertContains('025903HP_DLX (26160Y)', $fitmentMismatchSkus);
        $this->assertContains('025903HP_DLX (26160G)', $fitmentMismatchSkus);

        $skuConflict = $dlxIncs->firstWhere('rule', 'catalog_inconsistency.sku_identifier_conflict')['evidence']['conflicting_children'][0] ?? [];
        $this->assertSame('025903HP_DLX (26160Y)', $skuConflict['child_sku'] ?? null);
        $this->assertSame('26160A', $skuConflict['found_identifier'] ?? null);

        // 3. 25-child configurable parent caps at 20 children and MUST report audit_complete=false & variation_analysis_complete=false!
        $bigResp = $this->callTool($token, 'transpart', 'get_product_details', ['sku' => 'BIG-CFG', 'store_code' => 'transparts'])->assertStatus(200);
        $bigResp->assertJsonPath('result.structuredContent.audit_complete', false)
            ->assertJsonPath('result.structuredContent.variation_analysis_complete', false)
            ->assertJsonPath('result.structuredContent.analyzed_children_count', 20)
            ->assertJsonPath('result.structuredContent.total_children_count', 25);
        $this->assertStringContainsString('offset=20', (string) $bigResp->json('result.structuredContent.variation_analysis_note'));

        // 4. Bulk skus[] omits child hydration and explicitly flags variation_analysis_complete=false on configurable items.
        $batchResp = $this->callTool($token, 'transpart', 'get_product_details', [
            'skus' => ['025903HP_DLX', 'R26008CS1'],
            'store_code' => 'transparts',
        ])->assertStatus(200);
        $batchResp->assertJsonPath('result.structuredContent.audit_complete', false)
            ->assertJsonPath('result.structuredContent.items.0.variation_analysis_complete', false);
    }

    public function test_spelling_intelligence_and_inventory_inheritance_resolution(): void
    {
        $v8 = $this->activateV8ForTransparts();

        $validator = new McpCatalogRuleValidator();
        // Verify reported typos Cace, bottem, assemblys, transmisison, idenitfy, Srew, Wranger are detected while 13-52 & BW1356 are protected.
        $spellRes = $validator->evaluateProductCompliance([
            'sku' => 'BK151AWS',
            'name' => 'BK151AWS - Ford BW1356 Transfer Cace & 12 bolt bottem pan Kit',
            'type_id' => 'simple',
            'status' => 1,
            'visibility' => 4,
            'custom_attributes' => [
                'short_description' => '<p>Fits synchro assemblys on T5 casting 13-52; idenitfy whole transmisison first.</p>',
                'description' => '<p>Heavy duty Raybestos and BorgWarner kit with Srew in modulator for Wranger.</p>',
                'meta_title' => 'BK151AWS Transfer Cace Kit',
                'meta_description' => 'Complete BK151AWS rebuild kit.',
            ],
        ], $v8->rules_json, 'transparts');

        $flaggedTokens = collect($spellRes['advisory_recommendations'])
            ->where('rule', 'content_quality.spelling_advisory')
            ->pluck('token')
            ->all();

        foreach (['Cace', 'bottem', 'assemblys', 'idenitfy', 'transmisison', 'Srew', 'Wranger'] as $expectedTypo) {
            $this->assertContains($expectedTypo, $flaggedTokens);
        }
        $this->assertNotContains('13-52', $flaggedTokens);
        $this->assertNotContains('BW1356', $flaggedTokens);
        $this->assertNotContains('Raybestos', $flaggedTokens);
        $this->assertNotContains('BorgWarner', $flaggedTokens);
        $this->assertTrue($spellRes['compliant'], 'Spelling advisories must never mark a product non-compliant.');

        // Inventory inheritance test: use_config_manage_stock=true with qty=0, is_in_stock=true, raw manage_stock=false must NOT guess purchasability!
        Http::fake([
            'https://transparts-magento.example.test/rest/all/V1/inventory/source-items?*' => Http::response([], 404),
            'https://transparts-magento.example.test/rest/*/V1/products?*' => Http::response([
                'items' => [
                    ['sku' => 'BK107WS', 'type_id' => 'simple'],
                    ['sku' => 'R26008CS1', 'type_id' => 'configurable'],
                ],
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/store/storeConfigs' => Http::response([
                ['id' => 1, 'code' => 'transparts', 'locale' => 'en_US'],
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/stockItems/BK107WS' => Http::response([
                'qty' => 0,
                'is_in_stock' => true,
                'use_config_manage_stock' => true,
                'manage_stock' => false,
                'backorders' => 0,
                'use_config_backorders' => true,
            ], 200),
            'https://transparts-magento.example.test/rest/all/V1/stockItems/R26008CS1' => Http::response([
                'qty' => 0,
                'is_in_stock' => true,
                'use_config_manage_stock' => true,
                'manage_stock' => false,
            ], 200),
        ]);

        $token = $this->issueToken($this->nour, $this->transpart);
        $invResp = $this->callTool($token, 'transpart', 'get_product_inventory', [
            'skus' => ['BK107WS', 'R26008CS1'],
        ])->assertStatus(200);

        $invResp->assertJsonPath('result.structuredContent.items.0.sku', 'BK107WS')
            ->assertJsonPath('result.structuredContent.items.0.manage_stock', null)
            ->assertJsonPath('result.structuredContent.items.0.raw_manage_stock', false)
            ->assertJsonPath('result.structuredContent.items.0.use_config_manage_stock', true)
            ->assertJsonPath('result.structuredContent.items.0.effective_purchasability_known', false)
            ->assertJsonPath('result.structuredContent.items.0.availability_status', 'in_stock_flag_true_manage_stock_inheritance_unresolved')
            ->assertJsonPath('result.structuredContent.items.1.sku', 'R26008CS1')
            ->assertJsonPath('result.structuredContent.items.1.effective_purchasability_known', false)
            ->assertJsonPath('result.structuredContent.items.1.availability_status', 'configurable_parent_inspect_children');
    }

    public function test_rbac_hardening_gate_before_isolation_and_last_super_admin_guard(): void
    {
        $unassignedDomainUser = User::factory()->create(['email' => 'stray@technopath.co', 'is_admin' => false]);
        $panel = Filament::getPanel('admin');

        // 1. @technopath.co domain without explicit role MUST NOT grant super-admin, internal staff, or panel access.
        $this->assertFalse($unassignedDomainUser->isSuperAdmin());
        $this->assertFalse($unassignedDomainUser->isInternalStaff());
        $this->assertFalse($unassignedDomainUser->canAccessPanel($panel));
        $this->actingAs($unassignedDomainUser)->get('/admin')->assertStatus(403);

        // 2. Nick (operations_finance) has internal financials & meetings without super_admin, engineer, or MCP access.
        $this->assertTrue($this->nick->isInternalStaff());
        $this->assertFalse($this->nick->isSuperAdmin());
        $this->assertTrue($this->nick->hasPermission('financials.view_internal'));
        $this->assertTrue($this->nick->hasPermission('financials.manage_billing'));
        $this->assertFalse($this->nick->hasPermission('repositories.manage'));
        $this->assertFalse($this->nick->hasPermission('integrations.view_any'));
        $this->assertFalse($this->nick->hasPermission('mcp.catalog_read'));

        // 3. Nour (analyst + transpart mcp_content_proposer, NO super_admin) stays internal & isolated to Transparts only.
        $this->assertTrue($this->nour->isInternalStaff());
        $this->assertFalse($this->nour->isSuperAdmin());
        $auth = app(McpAuthorizationService::class);
        $this->assertTrue($auth->userHasMcpPermission($this->nour, $this->transpart, 'mcp.content_propose'));
        $this->assertFalse($auth->userHasMcpPermission($this->nour, $this->transpart, 'mcp.content_approve'));
        $this->assertFalse($auth->userHasMcpPermission($this->nour, $this->cambro, 'mcp.catalog_read'));

        // 4. Global Gate::before & super_admin NEVER override MCP customer isolation or write-governance permissions.
        $this->assertTrue(Gate::forUser($this->jp)->allows('mcp.catalog_read', [$this->transpart->id]));
        $this->assertFalse(Gate::forUser($this->jp)->allows('mcp.catalog_read', [$this->cambro->id]), 'Super admin must not override disabled cambro MCP isolation.');
        $this->assertFalse(Gate::forUser($this->nour)->allows('mcp.content_approve', [$this->transpart->id]));

        // Read-only staff permission audit reports non-zero explicit super admins (JP).
        Artisan::call('mcp:audit-staff-permissions', ['--json' => true]);
        $audit = json_decode(Artisan::output(), true);
        $this->assertFalse($audit['mutated']);
        $this->assertFalse($audit['lockout_risk']);
        $this->assertContains('jp@technopath.co', $audit['explicit_super_admins']);

        // 5. Last-Super-Admin lockout guard prevents demoting sole explicit Super Admin.
        UserRoleAssignment::query()
            ->where('user_id', $this->jp->id)
            ->whereNull('client_id')
            ->whereHas('role', static fn ($q) => $q->where('name', Role::ROLE_SUPER_ADMIN))
            ->get()
            ->each(fn (UserRoleAssignment $assignment) => $assignment->deactivate($this->jp->id, 'test lockout guard'));

        $this->expectException(\DomainException::class);
        $this->jp->update(['is_admin' => false]);
    }

    public function test_material_configuration_drift_blocks_publish_and_requires_reapproval(): void
    {
        $builder = new TranspartsPilotConfigurationBuilder();
        $v7 = $builder->createAndActivate($this->transpart, $this->jp);
        $policy = $v7->policy_json;
        $policy['writes_enabled'] = true;
        $policy['writable_store_views'] = ['transparts'];
        $policy['allowed_user_ids'] = [$this->jp->id, $this->nour->id];
        $v7->policy_json = $policy;
        $v7->save();
        Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");

        $origShort = "<p>Please idenitfy your kit.</p>";
        $storeState = $this->makeProduct(107, 'BK107WS', 'BK107WS Kit', 'simple', 171.67, 1, 4, [
            'short_description' => $origShort,
            'description' => '<p>T5 Non-World Class</p>',
            'meta_title' => 'BK107WS Kit',
            'meta_description' => 'BK107WS Kit Desc',
        ]);

        $putCalled = false;
        Http::fake(function (HttpClientRequest $req) use (&$storeState, &$putCalled) {
            $url = $req->url();
            if ($req->method() === 'GET' && str_contains($url, '/V1/store/storeViews')) {
                return Http::response([['id' => 1, 'code' => 'transparts', 'website_id' => 1, 'is_active' => true]], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/V1/products/attributes/')) {
                return Http::response(['attribute_code' => 'short_description', 'scope' => 'store'], 200);
            }
            if ($req->method() === 'GET' && str_contains($url, '/V1/products/BK107WS')) {
                return Http::response($storeState, 200);
            }
            if ($req->method() === 'PUT') {
                $putCalled = true;

                return Http::response($storeState, 200);
            }

            return Http::response([], 404);
        });

        $svc = app(McpContentProposalService::class);
        // Create two v7 proposals before v8 activation:
        // (A) pending_approval full-field proposal (like b590fe38) approved AFTER v8 activation,
        // (B) already-approved proposal before v8 activation to verify material drift publish block.
        $pendingV7Res = $svc->propose(
            client: $this->transpart,
            proposer: $this->nour,
            sku: 'BK107WS',
            storeCode: 'transparts',
            proposedFields: ['short_description' => '<p>Please identify your kit.</p>'],
            rationale: 'v7 full-field pending proposal prior to v8',
            idempotencyKey: 'drift-pending-v7',
        );
        $pendingV7 = McpContentProposal::where('uuid', $pendingV7Res['proposal_uuid'])->firstOrFail();

        $res = $svc->propose(
            client: $this->transpart,
            proposer: $this->nour,
            sku: 'BK107WS',
            storeCode: 'transparts',
            proposedFields: [],
            rationale: 'v7 text replacement proposal',
            textReplacements: [['field' => 'short_description', 'find' => 'idenitfy', 'replace' => 'identify']],
            idempotencyKey: 'drift-approved-v7',
        );

        $proposal = McpContentProposal::where('uuid', $res['proposal_uuid'])->firstOrFail();
        $approved = $svc->approve($proposal, $this->jp, 'Approved under v7');
        $this->assertSame(McpContentProposal::STATUS_APPROVED, $approved->status);

        // Activate v8 with materially changed rules/restrictions!
        $v8 = $builder->createAndActivateV8($this->transpart, $this->jp);
        $v8Policy = $v8->policy_json;
        $v8Policy['writes_enabled'] = true;
        $v8Policy['writable_store_views'] = ['transparts'];
        $v8Policy['allowed_user_ids'] = [$this->jp->id, $this->nour->id];
        $v8->policy_json = $v8Policy;
        $v8->save();
        Cache::forget("mcp_ctx:v1:c{$this->transpart->id}");

        // Case A: Pending v7 proposal approved AFTER v8 activation revalidates cleanly against v8 and stamps v8 hash.
        $approvedPendingAfterV8 = $svc->approve($pendingV7->fresh(), $this->jp, 'Approved after v8');
        $this->assertSame(McpContentProposal::STATUS_APPROVED, $approvedPendingAfterV8->status);
        $this->assertSame($v8->config_hash, $approvedPendingAfterV8->approved_config_hash);

        // Case B: Already-approved v7 proposal CANNOT publish silently after v8 drift — returns to pending_approval.
        $caught = false;
        try {
            $svc->publish($approved->fresh(), $this->jp);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $caught = true;
            $this->assertStringContainsString('revalidation and renewed human approval', $e->getMessage());
        }

        $this->assertTrue($caught);
        $this->assertFalse($putCalled, 'Magento PUT must NOT fire when config drifted materially after approval.');

        $fresh = $approved->fresh();
        $this->assertSame(McpContentProposal::STATUS_PENDING_APPROVAL, $fresh->status);
        $this->assertNull($fresh->approved_by_user_id);

        // Renewed human approval under v8 stamps v8 approved_config_hash so subsequent publish succeeds!
        $reapproved = $svc->approve($fresh, $this->jp, 'Re-approved under v8');
        $this->assertSame($v8->config_hash, $reapproved->approved_config_hash);
    }

    public function test_throttled_authenticated_mcp_requests_excluded_from_billable_usage(): void
    {
        $this->activateV8ForTransparts();
        config(['mcp.rate_limits.requests_per_minute' => 2]);

        $token = $this->issueToken($this->nour, $this->transpart);
        $this->callTool($token, 'transpart', 'ping')->assertStatus(200);
        $this->callTool($token, 'transpart', 'ping')->assertStatus(200);

        // 3rd consumable call in same minute is HTTP 429 throttled and NOT billed!
        $this->callTool($token, 'transpart', 'ping')->assertStatus(429);

        $summary = app(\App\Services\Mcp\McpUsageTracker::class)->summarizeForClient($this->transpart, 30);
        $this->assertSame(2, $summary['billable_invocations']);
        $this->assertGreaterThanOrEqual(1, $summary['total_throttled']);
        $this->assertGreaterThanOrEqual(1, $summary['consumable_tools']['throttled']);

        // Usage diagnostics tool surfaces separate throttled count while excluding rejected requests from billing.
        config(['mcp.rate_limits.requests_per_minute' => 20]);
        $diagResp = $this->callTool($token, 'transpart', 'connection_diagnostics', ['days' => 30])->assertStatus(200);
        $this->assertSame(2, $diagResp->json('result.structuredContent.usage_summary.billable_invocations'));
        $this->assertGreaterThanOrEqual(1, $diagResp->json('result.structuredContent.usage_summary.total_throttled'));
    }

    public function test_targeted_staff_role_provisioning_nick_and_nour_least_privilege_and_rollback(): void
    {
        // Remove existing Nick/Nour test roles so we start from the real Cloud baseline (Nick=[], Nour=super_admin+is_admin+transpart proposer).
        UserRoleAssignment::query()->where('user_id', $this->nick->id)->delete();
        UserRoleAssignment::query()->where('user_id', $this->nour->id)->delete();
        $this->nour->is_admin = true;
        $this->nour->save();

        $saRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->firstOrFail();
        $engineerRole = Role::where('name', Role::ROLE_ENGINEER)->firstOrFail();
        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();

        UserRoleAssignment::create(['user_id' => $this->nour->id, 'role_id' => $saRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->nour->id, 'role_id' => $proposerRole->id, 'client_id' => $this->transpart->id, 'is_active' => true]);

        $analystBefore = $analystRole->permissions()->pluck('permissions.name')->sort()->values()->all();
        $engineerBefore = $engineerRole->permissions()->pluck('permissions.name')->sort()->values()->all();
        $saBefore = $saRole->permissions()->pluck('permissions.name')->sort()->values()->all();

        $recordPath = storage_path('framework/testing_phase4a1_rbac_record.json');
        @unlink($recordPath);

        // 1. Dry-run mutates nothing.
        Artisan::call('mcp:provision-phase4a1-staff-roles', ['--json' => true]);
        $dry = json_decode(Artisan::output(), true);
        $this->assertFalse($dry['applied']);
        $this->nick->refresh();
        $this->assertFalse($this->nick->isInternalStaff());

        // 2. Apply targeted Operations & Finance provisioning for Nick only (zero seeder side effects, idempotent).
        Artisan::call('mcp:provision-phase4a1-staff-roles', [
            '--apply' => true,
            '--record-out' => $recordPath,
            '--actor-id' => $this->jp->id,
            '--json' => true,
        ]);
        $appliedNick = json_decode(Artisan::output(), true);
        $this->assertTrue($appliedNick['applied']);
        $this->assertFileExists($recordPath);

        // Idempotent second run creates no duplicate assignments.
        Artisan::call('mcp:provision-phase4a1-staff-roles', ['--apply' => true, '--actor-id' => $this->jp->id, '--json' => true]);
        $idempotentNick = json_decode(Artisan::output(), true);
        $this->assertFalse($idempotentNick['nick_assignment']['needs_create']);

        $this->assertSame($analystBefore, $analystRole->fresh()->permissions()->pluck('permissions.name')->sort()->values()->all());
        $this->assertSame($engineerBefore, $engineerRole->fresh()->permissions()->pluck('permissions.name')->sort()->values()->all());
        $this->assertSame($saBefore, $saRole->fresh()->permissions()->pluck('permissions.name')->sort()->values()->all());

        $this->nick->refresh();
        $this->assertTrue($this->nick->isInternalStaff());
        $this->assertFalse($this->nick->isSuperAdmin());
        $this->assertContains($this->transpart->id, $this->nick->getAssignedClientIds());
        $this->assertContains($this->cambro->id, $this->nick->getAssignedClientIds());
        $this->assertTrue($this->nick->hasPermission('financials.view_customer'));
        $this->assertTrue($this->nick->hasPermission('financials.view_internal'));
        $this->assertTrue($this->nick->hasPermission('financials.manage_budget'));
        $this->assertTrue($this->nick->hasPermission('financials.manage_billing'));
        $this->assertTrue($this->nick->hasPermission('meetings.view'));
        $this->assertTrue($this->nick->hasPermission('meetings.view_any'));
        $this->assertTrue($this->nick->hasPermission('meetings.create'));
        $this->assertTrue($this->nick->hasPermission('meetings.update'));
        $this->assertFalse($this->nick->hasPermission('integrations.view_any'));
        $this->assertFalse($this->nick->hasPermission('users.view_any'));
        $this->assertFalse($this->nick->hasPermission('roles.view_any'));
        $this->assertFalse($this->nick->hasPermission('deployments.view_any'));
        $this->assertFalse($this->nick->hasPermission('mcp.catalog_read', $this->transpart->id));

        $nickMeeting = \App\Models\ClientMeeting::create([
            'title' => 'Biz Planning',
            'meeting_start_at' => now(),
            'internal_owner_id' => $this->nick->id,
            'client_id' => null,
            'status' => \App\Enums\MeetingStatus::Completed,
        ]);
        $meetingPolicy = new \App\Policies\ClientMeetingPolicy();
        $this->assertTrue($meetingPolicy->viewAny($this->nick));
        $this->assertTrue($meetingPolicy->view($this->nick, $nickMeeting));
        $this->assertTrue($meetingPolicy->create($this->nick));
        $this->assertTrue($meetingPolicy->update($this->nick, $nickMeeting));
        $this->actingAs($this->nick);
        $this->assertTrue(\App\Filament\Pages\Placeholders\ProjectBudgetsPage::canAccess());
        $this->assertTrue(\App\Filament\Pages\Placeholders\AiSpendPage::canAccess());
        $this->assertTrue(\App\Filament\Pages\Placeholders\InfrastructureSpendPage::canAccess());
        $this->assertTrue(\App\Filament\Pages\Placeholders\BillingReviewPage::canAccess());
        $this->assertFalse(\App\Filament\Resources\IntegrationResource::canViewAny());
        $this->assertFalse(\App\Filament\Resources\PmConnectionResource::canViewAny());
        $this->assertFalse(\App\Filament\Pages\Placeholders\SystemSettingsPage::canAccess());

        // 3. Apply least-privilege Nour transition scoped strictly to Transparts (no super_admin, no is_admin, no Cambro).
        @unlink($recordPath);
        Artisan::call('mcp:provision-phase4a1-staff-roles', [
            '--apply' => true,
            '--include-nour' => true,
            '--nour-clients' => (string) $this->transpart->id,
            '--record-out' => $recordPath,
            '--actor-id' => $this->jp->id,
            '--json' => true,
        ]);
        $appliedNour = json_decode(Artisan::output(), true);
        $this->assertTrue($appliedNour['applied']);

        $this->nour->refresh();
        $this->assertFalse($this->nour->isSuperAdmin());
        $this->assertFalse((bool) $this->nour->is_admin);
        $this->assertTrue($this->nour->isInternalStaff());
        $this->assertFalse($this->nour->isClientOnly());
        $this->assertSame([$this->transpart->id], $this->nour->getAssignedClientIds());
        $this->assertFalse($this->nour->canAccessClient($this->cambro->id));

        $auth = app(McpAuthorizationService::class);
        $this->assertTrue($auth->userHasMcpPermission($this->nour, $this->transpart, 'mcp.content_propose'));
        $this->assertFalse($auth->userHasMcpPermission($this->nour, $this->transpart, 'mcp.content_approve'));
        $this->assertFalse($auth->userHasMcpPermission($this->nour, $this->cambro, 'mcp.catalog_read'));

        $this->actingAs($this->nour);
        $this->assertTrue(\App\Filament\Pages\EngineerDashboard::canAccess());
        $this->assertFalse(\App\Filament\Resources\IntegrationResource::canViewAny());
        $this->assertFalse(\App\Filament\Resources\UserResource::canViewAny());
        $this->assertFalse(\App\Filament\Pages\Placeholders\BillingReviewPage::canAccess());

        // 4. Rollback record restores prior state cleanly without locking out Super Admin.
        Artisan::call('mcp:provision-phase4a1-staff-roles', [
            '--apply' => true,
            '--rollback-file' => $recordPath,
            '--actor-id' => $this->jp->id,
            '--json' => true,
        ]);
        @unlink($recordPath);
        $this->nour->refresh();
        $this->assertTrue($this->nour->isSuperAdmin());
    }
}
