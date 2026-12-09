<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\FindingPillar;
use App\Enums\FindingStatus;
use App\Models\Client;
use App\Models\ClientConfigurationAudit;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceMetric;
use App\Models\Finding;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Intelligence\FindingDashboardCacheService;
use App\Services\Intelligence\FindingRuleEvaluator;
use App\Services\Intelligence\FindingRulePreviewer;
use App\Services\Intelligence\InitiativeAggregationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ConfigurationGovernanceAndCurrencyFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
        app(FindingDashboardCacheService::class)->flushRequestMemo();
        app(InitiativeAggregationService::class)->flushRequestCache();
    }

    public function test_initiative_aggregation_ignores_archived_client_finding_configurations(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $client = Client::create([
            'name'   => 'GoldKamp Scope Check',
            'status' => ClientStatus::Active,
        ]);

        // Archived v1 configuration with a custom strategic_goal override
        ClientFindingConfiguration::create([
            'client_id'      => $client->id,
            'version'        => 1,
            'schema_version' => '2.0',
            'rules_count'    => 1,
            'status'         => ClientFindingConfiguration::STATUS_ARCHIVED,
            'configuration_json' => [
                'schema_version' => '2.0',
                'client'         => ['id' => $client->id, 'name' => $client->name],
                'rules'          => [],
                'opportunity_detectors' => [
                    'opportunity.replenishment_cadence' => [
                        'key' => 'opportunity.replenishment_cadence',
                        'name' => 'Archived Override',
                        'enabled' => true,
                        'business_objectives' => [
                            'strategic_goal' => 'Stale Archived Strategic Goal',
                        ],
                    ],
                ],
            ],
        ]);

        Finding::create([
            'client_id'        => $client->id,
            'finding_type'     => 'opportunity.replenishment_cadence',
            'source_id'        => 'opportunity.replenishment_cadence',
            'finding_pillar'   => FindingPillar::GrowthOpportunity,
            'finding_category' => 'Revenue',
            'title'            => 'Consumable Account #1',
            'description'      => 'Reorder candidate',
            'severity'         => 'medium',
            'status'           => FindingStatus::New,
            'detected_at'      => now(),
        ]);

        $summaries = app(InitiativeAggregationService::class)
            ->getInitiativeSummaries($client, null, $admin);

        $this->assertCount(1, $summaries);
        $this->assertSame('Consumable Reorder Capture', $summaries->first()['strategic_goal']);
        $this->assertNotSame('Stale Archived Strategic Goal', $summaries->first()['strategic_goal']);
    }

    public function test_config_activation_route_enforces_authorization_records_audit_and_invalidates_cache(): void
    {
        $client = Client::create([
            'name'   => 'Protected Tenant Co',
            'status' => ClientStatus::Active,
        ]);

        $otherClient = Client::create([
            'name'   => 'Unrelated Tenant Co',
            'status' => ClientStatus::Active,
        ]);

        $v1 = ClientFindingConfiguration::create([
            'client_id'      => $client->id,
            'version'        => 1,
            'schema_version' => '2.0',
            'rules_count'    => 0,
            'status'         => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'   => now()->subDay(),
            'configuration_json' => [
                'schema_version' => '2.0',
                'client'         => ['id' => $client->id, 'name' => $client->name],
                'rules'          => [],
            ],
        ]);

        $v2 = ClientFindingConfiguration::create([
            'client_id'      => $client->id,
            'version'        => 2,
            'schema_version' => '2.0',
            'rules_count'    => 0,
            'status'         => ClientFindingConfiguration::STATUS_DRAFT,
            'configuration_json' => [
                'schema_version' => '2.0',
                'client'         => ['id' => $client->id, 'name' => $client->name],
                'rules'          => [],
            ],
        ]);

        // Unassigned client_user attempting cross-tenant or unauthorized update must receive 403
        $clientUserRole = Role::where('name', 'client_user')->firstOrFail();
        $unassigned = User::factory()->create(['is_admin' => false]);
        UserRoleAssignment::create([
            'user_id'   => $unassigned->id,
            'role_id'   => $clientUserRole->id,
            'client_id' => $otherClient->id,
            'is_active' => true,
        ]);

        $this->actingAs($unassigned)
            ->post(route('clients.findings-config.activate', ['client' => $client->id, 'config' => $v2->id]))
            ->assertForbidden();

        // Viewer assigned to same client without clients.update permission must also receive 403
        $assignedReadOnly = User::factory()->create(['is_admin' => false]);
        UserRoleAssignment::create([
            'user_id'   => $assignedReadOnly->id,
            'role_id'   => $clientUserRole->id,
            'client_id' => $client->id,
            'is_active' => true,
        ]);

        $this->actingAs($assignedReadOnly)
            ->post(route('clients.findings-config.activate', ['client' => $client->id, 'config' => $v2->id]))
            ->assertForbidden();

        // Seed initial cache version token
        Cache::forever("forge:findings_cache_ver:c{$client->id}", '10_12345');

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)
            ->post(route('clients.findings-config.activate', ['client' => $client->id, 'config' => $v2->id]))
            ->assertRedirect();

        $this->assertSame(ClientFindingConfiguration::STATUS_ACTIVE, $v2->fresh()->status);
        $this->assertSame(ClientFindingConfiguration::STATUS_ARCHIVED, $v1->fresh()->status);

        $audit = ClientConfigurationAudit::where('client_id', $client->id)
            ->where('config_scope', 'client.finding_configuration')
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($admin->id, $audit->actor_user_id);
        $this->assertSame(1, $audit->before_json['version'] ?? null);
        $this->assertSame(2, $audit->after_json['version'] ?? null);

        $newVer = (string) Cache::get("forge:findings_cache_ver:c{$client->id}");
        $newSeq = (int) explode('_', $newVer)[0];
        $this->assertGreaterThan(10, $newSeq);
    }

    public function test_rule_evaluator_and_previewer_use_client_currency_symbol(): void
    {
        $eurClient = Client::create([
            'name'          => 'Cambro Euro Check',
            'platform_type' => 'Adobe Commerce',
            'currency'      => 'USD', // Intentionally differs from source order currency EUR (Cambro pattern)
            'status'        => ClientStatus::Active,
        ]);

        $eurIntegration = \App\Models\Integration::create([
            'client_id'        => $eurClient->id,
            'integration_type' => \App\Enums\IntegrationType::AdobeCommerce,
            'name'             => 'Cambro EU',
            'status'           => \App\Enums\IntegrationStatus::Active,
        ]);

        \App\Models\CommerceOrder::create([
            'client_id'       => $eurClient->id,
            'integration_id'  => $eurIntegration->id,
            'source'          => 'adobe_commerce',
            'source_order_id' => 'EUR-1001',
            'order_status'    => 'complete',
            'order_date'      => now()->subDays(2),
            'gross_revenue'   => 200.00,
            'net_revenue'     => 200.00,
            'currency'        => 'EUR',
            'is_valid'        => true,
        ]);
        \App\Support\CommerceCurrency::clearCache();

        for ($d = 1; $d <= 30; $d++) {
            $date = now()->subDays($d)->toDateString();
            CommerceMetric::create([
                'client_id'             => $eurClient->id,
                'source'                => 'ga4',
                'date'                  => $date,
                'revenue'               => 100.00,
                'orders'                => 2,
                'source_breakdown_json' => ['email' => 100.00],
            ]);
            CommerceMetric::create([
                'client_id' => $eurClient->id,
                'source'    => 'adobe_commerce',
                'date'      => $date,
                'revenue'   => 200.00,
                'orders'    => 2,
            ]);
        }

        $evaluator = new FindingRuleEvaluator();
        $created = $evaluator->evaluateRule($eurClient, [
            'key'         => 'eur_variance_test',
            'name'        => 'GA4 vs Commerce Variance',
            'enabled'     => true,
            'metric_a'    => 'ga4.revenue',
            'metric_b'    => 'adobe_commerce.revenue',
            'operator'    => 'percentage_difference',
            'threshold'   => 10,
            'period_days' => 30,
            'severity'    => 'medium',
        ]);

        $this->assertTrue($created);
        $finding = Finding::where('client_id', $eurClient->id)
            ->where('finding_type', 'eur_variance_test')
            ->firstOrFail();

        $this->assertStringContainsString('€', $finding->description);
        $this->assertStringNotContainsString('$', $finding->description);

        $preview = (new FindingRulePreviewer())->generatePreview([
            'client' => ['id' => $eurClient->id, 'name' => $eurClient->name],
            'rules'  => [[
                'key'           => 'eur_variance_test',
                'name'          => 'GA4 vs Commerce Variance',
                'enabled'       => true,
                'metric_a'      => 'ga4.revenue',
                'metric_b'      => 'adobe_commerce.revenue',
                'operator'      => 'percentage_difference',
                'threshold'     => 10,
                'period_days'   => 30,
                'severity'      => 'medium',
                'quality_gates' => ['minimum_revenue' => 1000],
            ]],
        ], 'EUR');

        $this->assertStringContainsString('€1,000.00', $preview[0]['plain_english']);
        $this->assertStringNotContainsString('$1,000.00', $preview[0]['plain_english']);
    }
}
