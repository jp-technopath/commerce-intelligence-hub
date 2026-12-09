<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Enums\SyncStatus;
use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceOrder;
use App\Models\Integration;
use App\Models\SyncLog;
use App\Services\Intelligence\BusinessObjectiveEvaluator;
use App\Services\Intelligence\ObjectiveReportingClock;
use App\Services\Metrics\OrderQualificationResult;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ObjectiveEvaluationEdgeCasesAndVersioningTest extends TestCase
{
    use RefreshDatabase;

    private function makeClient(string $tz = 'America/New_York'): array
    {
        $client = Client::create([
            'name'          => 'EdgeCase Client',
            'platform_type' => 'Magento 2',
            'status'        => ClientStatus::Active,
            'timezone'      => $tz,
        ]);

        $adobe = Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'name'             => 'Adobe EdgeCase',
            'status'           => IntegrationStatus::Active,
        ]);

        return [$client, $adobe];
    }

    private function addOrder(
        Client $client,
        Integration $integration,
        string $orderDateUtc,
        float $net,
        string $seq,
        int $accountNo = 1,
        ?string $refundDateUtc = null,
        ?string $collectedAtUtc = null,
        bool $isValid = true,
        ?string $exclusionReason = null,
        ?float $grossOverride = null
    ): void {
        CommerceOrder::create([
            'client_id'                    => $client->id,
            'integration_id'               => $integration->id,
            'source'                       => 'adobe_commerce',
            'source_order_id'              => "edge_{$seq}",
            'source_increment_id'          => "E-{$seq}",
            'order_status'                 => $isValid ? 'complete' : 'closed',
            'customer_identity_hash'       => hash('sha256', "acct_{$accountNo}"),
            'canonical_account_id'         => "client_{$client->id}:cid_{$accountNo}",
            'order_date'                   => $orderDateUtc,
            'refund_date'                  => $refundDateUtc,
            'collected_at'                 => $collectedAtUtc ?? $orderDateUtc,
            'gross_revenue'                => $grossOverride ?? $net,
            'net_revenue'                  => $net,
            'qualifying_order_value'       => $net,
            'canceled_revenue'             => 0.0,
            'refunded_revenue'             => $refundDateUtc ? ($grossOverride ?? $net) : 0.0,
            'qualification_classification' => $isValid ? OrderQualificationResult::CLASS_QUALIFIED_PAID : 'excluded',
            'exclusion_reason'             => $exclusionReason,
            'is_valid'                     => $isValid,
            'currency'                     => 'USD',
        ]);
    }

    public function test_separates_baseline_sufficiency_from_materiality_gates_using_goldkamp_oct_nov_figures(): void
    {
        [$client, $adobe] = $this->makeClient('America/New_York');

        // GoldKamp Oct 2025 ($29,298.30) and Nov 2025 ($30,334.54) exceed $15,000 baseline sufficiency
        // even though they are below $40,000 current-period positive materiality gate!
        $this->addOrder($client, $adobe, '2025-10-15 15:00:00', 29298.30, 'oct25', 1);
        $this->addOrder($client, $adobe, '2025-11-15 15:00:00', 30334.54, 'nov25', 2);
        // Nov 2026 = $75,648.24 across 2 accounts (> $40k current materiality and +$45,313.70 delta)
        $this->addOrder($client, $adobe, '2026-11-10 15:00:00', 40000.00, 'nov26a', 3);
        $this->addOrder($client, $adobe, '2026-11-20 15:00:00', 35648.24, 'nov26b', 4);

        SyncLog::create([
            'integration_id'    => $adobe->id,
            'status'            => SyncStatus::Success,
            'started_at'        => '2026-12-09 05:30:00',
            'completed_at'      => '2026-12-09 06:00:00',
            'records_processed' => 4,
        ]);

        $obj = [
            'key'            => 'monthly_yoy_growth',
            'name'           => 'Monthly Revenue Growth vs Prior Year',
            'enabled'        => true,
            'objective_type' => 'baseline_growth',
            'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
            'alignment'      => ['strategic_goal' => 'Revenue Growth'],
            'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
            'measurement_period' => ['type' => 'calendar_month', 'closed_periods_only' => true],
            'baseline'       => ['mode' => 'prior_year_same_period'],
            'baseline_sufficiency' => [
                'min_baseline_value'  => 15000,
                'min_baseline_orders' => 1,
                'min_coverage_days'   => 365,
            ],
            'materiality_gates' => [
                'min_positive_current_value' => 40000,
                'min_absolute_delta_amount'  => 15000,
                'min_current_orders'         => 1,
                'sustained_confirmation'     => ['min_consecutive_periods' => 2, 'disjoint_windows_only' => true],
            ],
            'target' => ['mode' => 'percentage_lift_over_baseline', 'value' => 15, 'tolerance_basis' => 'baseline_growth_pct_points'],
            'finding_emission' => ['emit_positive' => true, 'emit_negative' => true],
        ];

        // Also seed Oct 2026 ($60,567.96) so 2 disjoint months (Oct + Nov 2026) satisfy sustained_confirmation = 2
        $this->addOrder($client, $adobe, '2026-10-12 15:00:00', 60567.96, 'oct26', 5);

        ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 1,
            'schema_version'     => '3.0',
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => ['schema_version' => '3.0', 'rules' => [], 'performance_objectives' => [$obj]],
        ]);

        $res = app(BusinessObjectiveEvaluator::class)->evaluateClient($client, [
            'as_of'           => '2026-12-09 07:00:00',
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_LIVE,
        ]);

        $snap = $res['snapshots'][0];
        $this->assertSame('exceeding', $snap['evaluation_state']);
        $this->assertSame('positive', $snap['valence']);
        $this->assertEquals(30334.54, $snap['baseline_value']);
        $this->assertEquals(75648.24, $snap['actual_value']);
        $this->assertSame(2, $snap['consecutive_qualifying_periods']);
    }

    public function test_ytd_three_part_separation_distinguishes_comparable_ytd_full_year_target_and_expected_paced_progress(): void
    {
        [$client, $adobe] = $this->makeClient('America/New_York');

        // 2025 Comparable Jan 5..Dec 8 = $460,000, Late Dec 9..31 = $52,577.91 => Full Year 2025 = $512,577.91
        $this->addOrder($client, $adobe, '2025-01-05 15:00:00', 100000.00, 'y25_a0', 1);
        $this->addOrder($client, $adobe, '2025-06-15 15:00:00', 360000.00, 'y25_a', 1);
        $this->addOrder($client, $adobe, '2025-12-20 15:00:00', 52577.91, 'y25_b', 2);
        // 2026 YTD Jan 1..Dec 8 = $586,773.79
        $this->addOrder($client, $adobe, '2026-11-15 15:00:00', 586773.79, 'y26_a', 3);

        SyncLog::create([
            'integration_id'    => $adobe->id,
            'status'            => SyncStatus::Success,
            'started_at'        => '2026-12-09 05:30:00',
            'completed_at'      => '2026-12-09 06:00:00',
            'records_processed' => 3,
        ]);

        $obj = [
            'key'            => 'ytd_annual_target',
            'name'           => '2026 Annual Qualified Revenue Target',
            'enabled'        => true,
            'objective_type' => 'target_progress',
            'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
            'alignment'      => ['strategic_goal' => 'Annual Growth'],
            'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
            'measurement_period' => ['type' => 'calendar_year_ytd', 'closed_periods_only' => false],
            'baseline'       => ['mode' => 'full_prior_year', 'comparable_ytd_mode' => 'prior_year_same_ytd_window'],
            'baseline_sufficiency' => ['min_baseline_value' => 100000, 'min_baseline_orders' => 1, 'min_coverage_days' => 300],
            'materiality_gates'    => ['min_current_orders' => 1, 'min_absolute_delta_amount' => 10000],
            'target' => [
                'mode'            => 'percentage_lift_over_baseline',
                'value'           => 15,
                'pacing_model'    => 'prior_year_seasonal_share',
                'tolerance_basis' => 'paced_target_ratio',
            ],
        ];

        $res = app(BusinessObjectiveEvaluator::class)->evaluateClient($client, [
            'as_of'               => '2026-12-09 07:00:00',
            'evaluation_mode'     => BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_RECON,
            'objectives_override' => [$obj],
        ]);

        $snap = $res['snapshots'][0];
        $this->assertEquals(512577.91, $snap['baseline_value']);
        $this->assertEquals(460000.00, $snap['comparable_ytd_baseline_value']);
        $this->assertEquals(round(512577.91 * 1.15, 2), $snap['target_value']); // $589,464.60 from FULL prior year!
        $this->assertEquals(round((589464.60) * (460000.00 / 512577.91), 2), $snap['expected_paced_value']);
        $this->assertEquals(round(((586773.79 - 460000.00) / 460000.00) * 100, 2), $snap['comparable_ytd_delta_pct']);
        $this->assertGreaterThan(10.0, $snap['paced_variance_pct']);
    }

    public function test_disjoint_rolling_windows_zero_baseline_whale_concentration_and_tz_boundary(): void
    {
        [$client, $adobe] = $this->makeClient('America/New_York');
        $clock = new ObjectiveReportingClock();

        // At 2026-12-10 02:05 UTC, it is 2026-12-09 21:05 EST in New York -> latest closed NY day MUST be 2026-12-08!
        $closedDay = $clock->latestClosedLocalDayEnd($client, CarbonImmutable::parse('2026-12-10 02:05:00', 'UTC'));
        $this->assertSame('2026-12-08', $closedDay->toDateString());

        // Rolling 30-day disjoint windows must NOT overlap
        $rollingWindows = $clock->resolveEvaluationWindows($client, [
            'measurement_period' => ['type' => 'rolling_days', 'rolling_days' => 30],
            'baseline'           => ['mode' => 'prior_year_same_period'],
            'materiality_gates'  => ['sustained_confirmation' => ['min_consecutive_periods' => 2]],
        ], CarbonImmutable::parse('2026-12-10 02:05:00', 'UTC'));

        $w0 = $rollingWindows['disjoint_windows'][0];
        $w1 = $rollingWindows['disjoint_windows'][1];
        $this->assertTrue($w1['end_local']->lt($w0['start_local']));

        // Test zero baseline -> insufficient_history without division by zero
        $this->addOrder($client, $adobe, '2026-11-15 15:00:00', 50000.00, 'zb1', 1);
        SyncLog::create([
            'integration_id'    => $adobe->id,
            'status'            => SyncStatus::Success,
            'started_at'        => '2026-12-09 05:30:00',
            'completed_at'      => '2026-12-09 06:00:00',
            'records_processed' => 1,
        ]);

        $zeroBaseObj = [
            'key'            => 'zero_base_test',
            'name'           => 'Zero Baseline Guard',
            'enabled'        => true,
            'objective_type' => 'baseline_growth',
            'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
            'alignment'      => ['strategic_goal' => 'Growth'],
            'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
            'measurement_period' => ['type' => 'calendar_month', 'closed_periods_only' => true],
            'baseline'       => ['mode' => 'prior_year_same_period'],
            'target'         => ['mode' => 'percentage_lift_over_baseline', 'value' => 15, 'tolerance_basis' => 'baseline_growth_pct_points'],
        ];

        $zeroRes = app(BusinessObjectiveEvaluator::class)->evaluateClient($client, [
            'as_of'               => '2026-12-09 07:00:00',
            'evaluation_mode'     => BusinessObjectiveEvaluator::MODE_LIVE,
            'objectives_override' => [$zeroBaseObj],
        ]);
        $this->assertSame('insufficient_history', $zeroRes['snapshots'][0]['evaluation_state']);
        $this->assertNull($zeroRes['snapshots'][0]['delta_pct']);

        // Test whale concentration blocking positive sustained finding
        $this->addOrder($client, $adobe, '2025-11-15 15:00:00', 25000.00, 'w_base', 9);
        $this->addOrder($client, $adobe, '2026-11-18 15:00:00', 45000.00, 'w_big', 10); // $45k out of $95k = 47.4% > 40% cap

        $whaleObj = $zeroBaseObj;
        $whaleObj['key'] = 'whale_guard';
        $whaleObj['baseline_sufficiency'] = ['min_baseline_value' => 10000, 'min_baseline_orders' => 1];
        $whaleObj['materiality_gates'] = [
            'min_current_orders'     => 1,
            'sustained_confirmation' => ['max_single_order_concentration_pct' => 40.0, 'min_unique_accounts' => 2],
        ];
        $whaleObj['finding_emission'] = ['emit_positive' => true];

        $whaleRes = app(BusinessObjectiveEvaluator::class)->evaluateClient($client, [
            'as_of'               => '2026-12-09 07:00:00',
            'evaluation_mode'     => BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_RECON,
            'objectives_override' => [$whaleObj],
        ]);
        $this->assertSame('on_track', $whaleRes['snapshots'][0]['evaluation_state']);
        $this->assertSame([], $whaleRes['snapshots'][0]['candidates_to_emit']);
    }

    public function test_versioned_snapshots_preserve_history_and_pit_replay_avoids_lookahead_bias(): void
    {
        [$client, $adobe] = $this->makeClient('America/New_York');

        $this->addOrder($client, $adobe, '2025-10-15 15:00:00', 20000.00, 'pit_b1', 1);
        // Order placed Nov 10, 2026 for $35,000, then FULLY REFUNDED on Nov 25, 2026!
        // At PIT cutoff Nov 15, 2026, refund has NOT happened yet so PIT includes $35k; Reconciled excludes it.
        $this->addOrder(
            client: $client,
            integration: $adobe,
            orderDateUtc: '2026-11-10 15:00:00',
            net: 0.00,
            seq: 'pit_ref',
            accountNo: 2,
            refundDateUtc: '2026-11-25 18:00:00',
            collectedAtUtc: '2026-11-11 04:00:00',
            isValid: false,
            exclusionReason: 'fully_refunded',
            grossOverride: 35000.00
        );
        $this->addOrder($client, $adobe, '2026-11-08 15:00:00', 22000.00, 'pit_ok', 3);

        SyncLog::create([
            'integration_id'    => $adobe->id,
            'status'            => SyncStatus::Success,
            'started_at'        => '2026-12-09 05:30:00',
            'completed_at'      => '2026-12-09 06:00:00',
            'records_processed' => 3,
        ]);

        $obj = [
            'key'            => 'versioned_obj',
            'name'           => 'Versioned Growth Objective',
            'enabled'        => true,
            'objective_type' => 'baseline_growth',
            'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
            'alignment'      => ['strategic_goal' => 'Growth'],
            'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
            'measurement_period' => ['type' => 'calendar_month', 'closed_periods_only' => false],
            'baseline'       => ['mode' => 'fixed_amount', 'amount' => 30000],
            'baseline_sufficiency' => ['min_baseline_value' => 10000, 'min_baseline_orders' => 1],
            'target'         => ['mode' => 'percentage_lift_over_baseline', 'value' => 15, 'tolerance_basis' => 'baseline_growth_pct_points'],
        ];

        $evaluator = app(BusinessObjectiveEvaluator::class);
        $pit = $evaluator->evaluateClient($client, [
            'as_of'               => '2026-11-15 12:00:00',
            'evaluation_mode'     => BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_PIT,
            'objectives_override' => [$obj],
        ]);
        $reconciled = $evaluator->evaluateClient($client, [
            'as_of'               => '2026-11-15 12:00:00',
            'evaluation_mode'     => BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_RECON,
            'objectives_override' => [$obj],
        ]);

        // PIT includes $35k pre-refund + $22k = $57k; Reconciled sees only $22k
        $this->assertEquals(57000.00, $pit['snapshots'][0]['actual_value']);
        $this->assertEquals(22000.00, $reconciled['snapshots'][0]['actual_value']);

        // Now test immutable versioned snapshot retention across v1 -> v2 active config change
        $cfgV1 = ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 1,
            'schema_version'     => '3.0',
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => ['schema_version' => '3.0', 'rules' => [], 'performance_objectives' => [$obj]],
        ]);

        $objV2 = $obj;
        $objV2['target']['value'] = 25;
        $evaluator->evaluateClient($client, ['as_of' => '2026-12-09 07:00:00', 'evaluation_mode' => BusinessObjectiveEvaluator::MODE_LIVE]);

        $cfgV2 = ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 2,
            'schema_version'     => '3.0',
            'status'             => ClientFindingConfiguration::STATUS_DRAFT,
            'configuration_json' => ['schema_version' => '3.0', 'rules' => [], 'performance_objectives' => [$objV2]],
        ]);
        $cfgV2->activate(null);

        $evaluator->evaluateClient($client, ['as_of' => '2026-12-09 07:00:00', 'evaluation_mode' => BusinessObjectiveEvaluator::MODE_LIVE]);

        $liveSnaps = ClientBusinessObjectiveSnapshot::where('client_id', $client->id)
            ->where('objective_key', 'versioned_obj')
            ->where('evaluation_mode', BusinessObjectiveEvaluator::MODE_LIVE)
            ->orderBy('config_version')
            ->get();

        // Both v1 and v2 immutable snapshots exist; only v2 is active scorecard
        $this->assertCount(2, $liveSnaps);
        $this->assertFalse((bool) $liveSnaps[0]->is_active_scorecard);
        $this->assertTrue((bool) $liveSnaps[1]->is_active_scorecard);
        $this->assertSame(2, $liveSnaps[1]->config_version);
    }
}
