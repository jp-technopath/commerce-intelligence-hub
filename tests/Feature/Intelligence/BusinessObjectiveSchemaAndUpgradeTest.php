<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\ClientFindingConfiguration;
use App\Models\Integration;
use App\Services\Intelligence\FindingConfigurationService;
use App\Services\Intelligence\FindingConfigurationValidator;
use App\Services\Intelligence\FindingMetricRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessObjectiveSchemaAndUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_destructive_v3_upgrade_preserves_rules_detectors_and_cambro_builtin_setting(): void
    {
        $client = Client::create([
            'name'              => 'Cambro NonDestructive Check',
            'platform_type'     => 'Adobe Commerce, GA, Clarity',
            'status'            => ClientStatus::Active,
            'monitoring_config' => [
                'disable_builtin_detectors' => true,
                'order_settings' => [
                    'eligible_statuses'              => ['complete', 'processing'],
                    'allow_invoiced_pending_payment' => true,
                ],
            ],
        ]);

        Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'name'             => 'Adobe EU',
            'status'           => IntegrationStatus::Active,
        ]);
        Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::GA4,
            'name'             => 'GA4',
            'status'           => IntegrationStatus::Active,
        ]);

        $v1Json = [
            'schema_version'            => '1.0',
            'client'                    => ['id' => $client->id, 'name' => $client->name],
            'disable_builtin_detectors' => true,
            'rules' => [
                [
                    'key'         => 'conversion_rate_drop',
                    'name'        => 'GA4 Conversion Rate Drop (30d)',
                    'enabled'     => true,
                    'metric_a'    => 'ga4.conversion_rate',
                    'operator'    => 'percentage_change',
                    'threshold'   => -15,
                    'period_days' => 30,
                    'severity'    => 'critical',
                ],
            ],
            'opportunity_detectors' => [
                [
                    'key'                 => 'opportunity.replenishment_cadence',
                    'name'                => 'Custom Replenishment Override',
                    'enabled'             => false,
                    'business_objectives' => ['strategic_goal' => 'Cambro EU Retention'],
                ],
            ],
        ];

        ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 1,
            'schema_version'     => '1.0',
            'rules_count'        => 1,
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => $v1Json,
        ]);

        $service = new FindingConfigurationService();
        $v3 = $service->buildNonDestructiveV3Upgrade($client, [
            [
                'key'            => 'cambro_q4_eur_target',
                'name'           => 'Q4 Qualified Revenue Target (EUR)',
                'enabled'        => true,
                'objective_type' => 'target_progress',
                'origin'         => [
                    'type'                => 'operational_benchmark',
                    'verification_status' => 'operational_active',
                    'service_package'     => 'Adobe Commerce Enterprise Retainer',
                ],
                'alignment' => [
                    'strategic_goal'     => 'European Digital Commerce Growth',
                    'jira_project_key'   => 'CMBR2',
                    'default_owner_role' => 'ecommerce_operations',
                ],
                'metric' => ['key' => 'commerce.qualified_net_revenue'],
                'measurement_period' => [
                    'type'                 => 'calendar_quarter',
                    'closed_periods_only'  => false,
                    'evaluation_frequency' => 'daily',
                ],
                'baseline' => ['mode' => 'prior_year_same_period'],
                'target'   => [
                    'mode'                    => 'absolute_amount',
                    'value'                   => 55000.00,
                    'pacing_model'            => 'linear_elapsed_days',
                    'tolerance_basis'         => 'paced_target_ratio',
                    'exceeding_threshold_pct' => 10.0,
                    'on_track_tolerance_pct'  => -8.0,
                    'shortfall_threshold_pct' => -15.0,
                ],
            ],
        ]);

        $diff = $service->diffConfigurations($v1Json, $v3);
        $this->assertSame('1.0 -> 3.0', $diff['schema_version_change']);
        $this->assertTrue($diff['rules_preserved_intact']);
        $this->assertTrue($diff['detectors_preserved_intact']);
        $this->assertTrue($diff['disable_builtin_preserved']);
        $this->assertSame([], $diff['rules_removed']);
        $this->assertSame([], $diff['detectors_removed']);
        $this->assertSame(['cambro_q4_eur_target'], $diff['objectives_added']);
        $this->assertTrue($v3['disable_builtin_detectors']);
        $this->assertSame('complete', $v3['order_settings']['eligible_statuses'][0]);

        $valRes = (new FindingConfigurationValidator())->validate($client, $v3);
        $this->assertTrue($valRes['is_valid'], implode("\n", $valRes['errors']));
    }

    public function test_validator_enforces_metric_unit_pacing_and_draft_governance_guards(): void
    {
        $client = Client::create([
            'name'   => 'Validation Guard Client',
            'status' => ClientStatus::Active,
        ]);

        Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'name'             => 'Adobe',
            'status'           => IntegrationStatus::Active,
        ]);

        $validator = new FindingConfigurationValidator();

        // 1. Reject cumulative revenue pacing on AOV (ratio metric) + operational masquerading as contractual + enabled discussion draft
        $badPayload = [
            'schema_version' => '3.0',
            'client'         => ['id' => $client->id, 'name' => $client->name],
            'rules'          => [],
            'performance_objectives' => [
                [
                    'key'            => 'bad_aov_pacing',
                    'name'           => 'Invalid AOV Cumulative Pacing',
                    'enabled'        => true,
                    'objective_type' => 'target_progress',
                    'origin'         => [
                        'type'                => 'operational_benchmark',
                        'verification_status' => 'confirmed_contractual', // Invalid: operational cannot be confirmed_contractual
                    ],
                    'alignment'      => ['strategic_goal' => 'AOV Goal'],
                    'metric'         => ['key' => 'commerce.qualified_aov'],
                    'measurement_period' => [
                        'type'          => 'calendar_month',
                        'annualization' => ['enabled' => true, 'method' => 'months_12_ratio'], // Invalid on AOV
                    ],
                    'baseline' => [
                        'mode'                  => 'prior_year_same_period',
                        'annual_baseline_basis' => 'partial_ytd', // Invalid: never derive annual target from partial YTD
                    ],
                    'target'   => [
                        'mode'                    => 'absolute_amount',
                        'value'                   => 900,
                        'pacing_model'            => 'linear_elapsed_days', // Invalid on AOV
                        'on_track_tolerance_pct'  => -5.0, // Missing tolerance_basis!
                    ],
                ],
                [
                    'key'            => 'enabled_draft_forbidden',
                    'name'           => 'Draft Activated Improperly',
                    'enabled'        => true,
                    'objective_type' => 'baseline_growth',
                    'origin'         => [
                        'type'                => 'discussion_draft',
                        'verification_status' => 'discussion_draft_unconfirmed',
                    ],
                    'alignment'          => ['strategic_goal' => 'Draft Goal'],
                    'metric'             => ['key' => 'commerce.qualified_net_revenue'],
                    'measurement_period' => ['type' => 'calendar_month'],
                    'baseline'           => ['mode' => 'prior_year_same_period'],
                    'target'             => ['mode' => 'percentage_lift_over_baseline', 'value' => 30.0],
                ],
            ],
        ];

        $res = $validator->validate($client, $badPayload);
        $this->assertFalse($res['is_valid']);
        $errorBlob = implode("\n", $res['errors']);
        $this->assertStringContainsString('cannot be applied to non-additive percentage/average metrics', $errorBlob);
        $this->assertStringContainsString('annualization cannot be enabled for ratio/percentage/average metrics', $errorBlob);
        $this->assertStringContainsString('operational_benchmark cannot claim verification_status "confirmed_contractual"', $errorBlob);
        $this->assertStringContainsString('target.tolerance_basis is required', $errorBlob);
        $this->assertStringContainsString('partial prior-year YTD period', $errorBlob);
        $this->assertStringContainsString('unconfirmed discussion drafts cannot set enabled=true', $errorBlob);

        // 2. ERP metric is never substituted with Adobe/GA4; returns null when unavailable
        $this->assertNull(
            FindingMetricRegistry::resolveMetric($client, 'erp.internet_derived_net_revenue', now()->subDays(30), now())
        );
    }
}
