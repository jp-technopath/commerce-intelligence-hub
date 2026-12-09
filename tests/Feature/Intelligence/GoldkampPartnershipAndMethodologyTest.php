<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\FindingPillar;
use App\Enums\FindingValence;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Enums\SyncStatus;
use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceOrder;
use App\Models\Finding;
use App\Models\Integration;
use App\Models\SyncLog;
use App\Services\Intelligence\BusinessObjectiveEvaluator;
use App\Services\Intelligence\FindingMetricRegistry;
use App\Services\Metrics\OrderQualificationResult;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoldkampPartnershipAndMethodologyTest extends TestCase
{
    use RefreshDatabase;

    private function createGoldkampFixture(bool $withErpAttribution = false): array
    {
        $client = Client::create([
            'name'          => 'GoldKamp Supply',
            'platform_type' => 'Magento 2, GA4, Clarity',
            'status'        => ClientStatus::Active,
            'timezone'      => 'America/New_York',
        ]);

        $adobe = Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'name'             => 'GoldKamp Magento 2',
            'status'           => IntegrationStatus::Active,
        ]);

        Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::GA4,
            'name'             => 'GoldKamp GA4',
            'status'           => IntegrationStatus::Active,
        ]);

        if ($withErpAttribution) {
            $client->update([
                'monitoring_config' => [
                    'erp_attribution' => [
                        'verified'            => true,
                        'methodology_agreed'  => true,
                    ],
                ],
            ]);
        }

        SyncLog::create([
            'integration_id'    => $adobe->id,
            'status'            => SyncStatus::Success,
            'started_at'        => '2026-12-09 05:30:00',
            'completed_at'      => '2026-12-09 06:00:00',
            'records_processed' => 150,
        ]);

        return ['client' => $client, 'adobe' => $adobe];
    }

    private function seedOrder(
        Client $client,
        Integration $integration,
        string $orderDate,
        float $netRevenue,
        string $seq,
        string $classification = OrderQualificationResult::CLASS_QUALIFIED_PAID,
        float $coreDeposit = 0.0,
        ?string $refundDate = null,
        ?string $collectedAt = null,
        bool $isValid = true,
        ?string $exclusionReason = null,
        ?float $grossOverride = null
    ): void {
        CommerceOrder::create([
            'client_id'                    => $client->id,
            'integration_id'               => $integration->id,
            'source'                       => 'adobe_commerce',
            'source_order_id'              => "ord_{$seq}",
            'source_increment_id'          => "INC-{$seq}",
            'order_status'                 => $isValid ? 'complete' : 'closed',
            'customer_identity_hash'       => hash('sha256', "cust_{$seq}"),
            'canonical_account_id'         => "client_{$client->id}:cid_{$seq}",
            'order_date'                   => $orderDate,
            'refund_date'                  => $refundDate,
            'collected_at'                 => $collectedAt ?? $orderDate,
            'gross_revenue'                => $grossOverride ?? ($netRevenue + $coreDeposit),
            'net_revenue'                  => $netRevenue,
            'qualifying_order_value'       => $netRevenue,
            'outstanding_core_deposit'     => $coreDeposit,
            'canceled_revenue'             => 0.0,
            'refunded_revenue'             => $refundDate ? ($grossOverride ?? $netRevenue) : 0.0,
            'qualification_classification' => $classification,
            'exclusion_reason'             => $exclusionReason,
            'is_valid'                     => $isValid,
            'currency'                     => 'USD',
        ]);
    }

    private function makePartnershipObjective(float $scaleSmartPct, float $erpPct, string $tierKey, array $originOverride = []): array
    {
        return [
            'key'            => $tierKey,
            'name'           => "GoldKamp Partnership Tier ({$scaleSmartPct}% ScaleSmart OR {$erpPct}% ERP)",
            'enabled'        => true,
            'objective_type' => 'composite_commitment',
            'satisfaction_mode' => 'any_of',
            'origin'         => array_merge([
                'type'                => 'contractual_commitment',
                'verification_status' => 'confirmed_signed_contract',
                'contract_reference'  => 'Technopath_Goldkamp_Ecommerce_Growth_Partnership.docx',
            ], $originOverride),
            'alignment' => [
                'strategic_goal'     => 'ScaleSmart Ecommerce Growth Partnership',
                'jira_project_key'   => 'GOLD',
                'default_owner_role' => 'executive_sponsor',
            ],
            'measurement_period' => [
                'type'                 => 'engagement_window',
                'closed_periods_only'  => true,
                'pre_commencement_months' => 3,
                'engagement_months'    => 12,
                'commencement_date'    => '2025-12-01',
                'official_measurement_months' => [10, 11, 12],
                'annualization'        => ['enabled' => true, 'method' => 'months_12_ratio'],
            ],
            'baseline' => ['mode' => 'pre_commencement_3m'],
            'commitment_alternatives' => [
                [
                    'key'       => 'scalesmart_lift',
                    'label'     => "+{$scaleSmartPct}% ScaleSmart Revenue",
                    'metric_key'=> 'commerce.qualified_net_revenue',
                    'target'    => ['mode' => 'percentage_lift_over_baseline', 'value' => $scaleSmartPct],
                ],
                [
                    'key'       => 'internet_derived_erp',
                    'label'     => "+{$erpPct}% Internet-Derived Revenue (ERP)",
                    'metric_key'=> 'erp.internet_derived_net_revenue',
                    'target'    => ['mode' => 'percentage_lift_over_baseline', 'value' => $erpPct],
                ],
            ],
            'finding_emission' => [
                'emit_positive' => true,
                'emit_negative' => false,
            ],
        ];
    }

    public function test_goldkamp_any_of_partnership_tiers_evaluate_scalesmart_and_fail_closed_for_erp(): void
    {
        ['client' => $client, 'adobe' => $adobe] = $this->createGoldkampFixture(false);

        // Pre-commencement 3 complete calendar months (2025-09, 2025-10, 2025-11) totaling $90,000 ($360k annualized)
        $this->seedOrder($client, $adobe, '2025-09-15 15:00:00', 30000.00, 'b1');
        $this->seedOrder($client, $adobe, '2025-10-15 15:00:00', 30000.00, 'b2');
        $this->seedOrder($client, $adobe, '2025-11-15 15:00:00', 30000.00, 'b3');

        // Months 10-12 of 12-month engagement (2026-09, 2026-10, 2026-11) totaling $130,500 (+45.0% vs $90,000 -> +$522k vs $360k annualized)
        // Includes a PayPal settlement_unverified qualified order to verify inclusion + provenance breakdown
        $this->seedOrder($client, $adobe, '2026-09-12 15:00:00', 43000.00, 'm10');
        $this->seedOrder($client, $adobe, '2026-10-14 15:00:00', 43500.00, 'm11');
        $this->seedOrder(
            $client,
            $adobe,
            '2026-11-18 15:00:00',
            44000.00,
            'm12',
            OrderQualificationResult::CLASS_QUALIFIED_SETTLEMENT_UNVERIFIED
        );

        // ERP metric must refuse GA4/Magento substitution when unprovisioned
        $this->assertFalse(FindingMetricRegistry::isMetricAvailableForClient($client, 'erp.internet_derived_net_revenue'));
        $this->assertNull(FindingMetricRegistry::resolveMetric($client, 'erp.internet_derived_net_revenue', now()->subMonths(3), now()));

        $objectives = [
            $this->makePartnershipObjective(30, 15, 'growth_tier'),
            $this->makePartnershipObjective(40, 20, 'accelerated_tier'),
            $this->makePartnershipObjective(50, 25, 'enterprise_tier'),
        ];

        $cfg = ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 1,
            'schema_version'     => '3.0',
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => [
                'schema_version'         => '3.0',
                'rules'                  => [],
                'performance_objectives' => $objectives,
            ],
        ]);

        // Evaluate after Months 10-12 closed (Nov 30 EST -> Dec 1+ UTC; using 2026-12-09 07:00 UTC)
        $evaluator = app(BusinessObjectiveEvaluator::class);
        $res = $evaluator->evaluateClient($client, [
            'as_of'           => '2026-12-09 07:00:00',
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_LIVE,
        ]);

        $this->assertSame('completed', $res['status']);
        $this->assertCount(3, $res['snapshots']);

        $byKey = collect($res['snapshots'])->keyBy('objective_key');

        // Growth (+30% OR +15%) and Accelerated (+40% OR +20%) SATISFIED by +45% ScaleSmart even though ERP is unprovisioned
        $this->assertSame('achieved', $byKey['growth_tier']['evaluation_state']);
        $this->assertSame('positive', $byKey['growth_tier']['valence']);
        $this->assertEquals(360000.00, $byKey['growth_tier']['annualized_baseline_value']);
        $this->assertEquals(522000.00, $byKey['growth_tier']['annualized_actual_value']);

        $this->assertSame('achieved', $byKey['accelerated_tier']['evaluation_state']);
        $this->assertSame('positive', $byKey['accelerated_tier']['valence']);

        // Enterprise (+50% OR +25%): ScaleSmart is +45% (<50%) and ERP is not_measurable => MUST fail closed as not_measurable, NOT shortfall!
        $this->assertSame('not_measurable', $byKey['enterprise_tier']['evaluation_state']);
        $this->assertSame('informational', $byKey['enterprise_tier']['valence']);
        $erpAlt = collect($byKey['enterprise_tier']['alternatives_json'])->firstWhere('key', 'internet_derived_erp');
        $this->assertSame('not_measurable', $erpAlt['status']);
        $this->assertStringContainsString('Magento/GA4 is not substituted', $erpAlt['reason']);

        // Verify PayPal settlement_unverified order remained included & tracked in ScaleSmart provenance
        $scaleAlt = collect($byKey['growth_tier']['alternatives_json'])->firstWhere('key', 'scalesmart_lift');
        $this->assertEquals(44000.00, $scaleAlt['current_stats']['paypal_settlement_unverified']['net_revenue']);

        // Ensure positive Growth & Accelerated findings were created (without causal claims), and 0 findings for unmeasurable Enterprise tier
        $this->assertSame(2, $res['findings_created']);
        $findings = Finding::where('client_id', $client->id)->where('finding_pillar', FindingPillar::BusinessPerformance->value)->get();
        $this->assertCount(2, $findings);
        $this->assertTrue($findings->every(fn (Finding $f) => $f->finding_valence === FindingValence::Positive));
    }

    public function test_unconfirmed_discussion_draft_cannot_emit_live_findings_and_runs_only_in_draft_simulation(): void
    {
        ['client' => $client, 'adobe' => $adobe] = $this->createGoldkampFixture(false);

        $this->seedOrder($client, $adobe, '2025-09-15 15:00:00', 25000.00, 'd1');
        $this->seedOrder($client, $adobe, '2025-10-15 15:00:00', 25000.00, 'd2');
        $this->seedOrder($client, $adobe, '2025-11-15 15:00:00', 25000.00, 'd3');
        $this->seedOrder($client, $adobe, '2026-09-15 15:00:00', 40000.00, 'd4');
        $this->seedOrder($client, $adobe, '2026-10-15 15:00:00', 40000.00, 'd5');
        $this->seedOrder($client, $adobe, '2026-11-15 15:00:00', 40000.00, 'd6');

        $draftObjective = $this->makePartnershipObjective(30, 15, 'goldkamp_draft_partnership', [
            'type'                => 'discussion_draft',
            'verification_status' => 'discussion_draft_unconfirmed',
        ]);
        $draftObjective['enabled'] = false;

        ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 1,
            'schema_version'     => '3.0',
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => [
                'schema_version'         => '3.0',
                'rules'                  => [],
                'performance_objectives' => [$draftObjective],
            ],
        ]);

        $evaluator = app(BusinessObjectiveEvaluator::class);

        // Live evaluation MUST skip unconfirmed discussion drafts
        $liveRes = $evaluator->evaluateClient($client, [
            'as_of'           => '2026-12-09 07:00:00',
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_LIVE,
        ]);
        $this->assertSame(0, $liveRes['snapshots_count']);
        $this->assertSame(0, Finding::where('client_id', $client->id)->count());

        // draft_simulation evaluates and records non-live scorecard WITHOUT activating scorecard or emitting findings
        $simRes = $evaluator->evaluateClient($client, [
            'as_of'           => '2026-12-09 07:00:00',
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_DRAFT_SIMULATION,
        ]);
        $this->assertSame(1, $simRes['snapshots_count']);
        $this->assertSame(0, $simRes['findings_created']);
        $this->assertSame('draft_simulated', $simRes['snapshots'][0]['evaluation_state']);
        $this->assertSame([], $simRes['activated_snapshot_ids']);
        $this->assertSame(0, ClientBusinessObjectiveSnapshot::activeScorecards()->where('client_id', $client->id)->count());
    }

    public function test_engagement_ramp_months_stay_informational_until_official_measurement_window_and_transpart_core_deposit_is_tracked(): void
    {
        $client = Client::create([
            'name'          => 'Transpart Industrial',
            'platform_type' => 'Adobe Commerce',
            'status'        => ClientStatus::Active,
            'timezone'      => 'America/Chicago',
            'monitoring_config' => [
                'core_deposit_settings' => [
                    'deduct_outstanding_from_merchandise_revenue' => true,
                ],
            ],
        ]);
        $adobe = Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'name'             => 'Transpart Adobe',
            'status'           => IntegrationStatus::Active,
        ]);
        SyncLog::create([
            'integration_id'    => $adobe->id,
            'status'            => SyncStatus::Success,
            'started_at'        => '2026-06-05 05:30:00',
            'completed_at'      => '2026-06-05 06:00:00',
            'records_processed' => 80,
        ]);

        // Pre-commencement 3m (Sep-Nov 2025)
        $this->seedOrder($client, $adobe, '2025-10-10 15:00:00', 50000.00, 'tp1', OrderQualificationResult::CLASS_QUALIFIED_PAID, 1000.00);
        // Ramp month (May 2026 = month 6 of 12 before Months 10-12 Sep-Nov 2026) with $1,250 core deposit deducted from $81,250 gross -> $80,000 net merchandise
        $this->seedOrder($client, $adobe, '2026-05-12 15:00:00', 80000.00, 'tp2', OrderQualificationResult::CLASS_QUALIFIED_PAID, 1250.00);

        $obj = $this->makePartnershipObjective(30, 15, 'tp_engagement');
        $evaluator = app(BusinessObjectiveEvaluator::class);
        $res = $evaluator->evaluateClient($client, [
            'as_of'               => '2026-06-05 07:00:00',
            'evaluation_mode'     => BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_RECON,
            'objectives_override' => [$obj],
        ]);

        $snap = $res['snapshots'][0];
        $this->assertSame('in_ramp_period', $snap['evaluation_state']);
        $this->assertSame('informational', $snap['valence']);
        $this->assertFalse($snap['is_period_closed']);
        $this->assertSame(0, $res['findings_created']);

        // Confirm core deposit deduction provenance was recorded on actual measurement
        $provenance = $evaluator->measureMetricWithProvenance(
            $client,
            'commerce.qualified_net_revenue',
            CarbonImmutable::parse('2026-05-01 00:00:00', 'America/Chicago')->utc(),
            CarbonImmutable::parse('2026-05-31 23:59:59', 'America/Chicago')->utc(),
            BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_RECON,
            CarbonImmutable::parse('2026-06-05 07:00:00', 'UTC')
        );
        $this->assertEquals(80000.00, $provenance['value']);
        $this->assertEquals(1250.00, $provenance['core_deposit_deducted']);
    }
}
