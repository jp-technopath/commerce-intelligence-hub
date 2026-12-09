<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\FindingCategory;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\FindingValence;
use App\Enums\ImpactNature;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Enums\SyncStatus;
use App\Jobs\EvaluateClientObjectivesJob;
use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceOrder;
use App\Models\Finding;
use App\Models\Integration;
use App\Models\SyncLog;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Intelligence\BusinessObjectiveEvaluator;
use App\Services\Intelligence\FindingDashboardCacheService;
use App\Services\Intelligence\ObjectiveOverlapResolver;
use App\Services\Metrics\OrderQualificationResult;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class ObjectiveFinalReadinessLifecycleAndOverlapTest extends TestCase
{
    use RefreshDatabase;

    private function makeClient(string $name = 'Readiness Client', string $tz = 'America/New_York', string $currency = 'USD'): array
    {
        $client = Client::create([
            'name'          => $name,
            'platform_type' => 'Magento 2',
            'status'        => ClientStatus::Active,
            'timezone'      => $tz,
            'settings_json' => ['currency' => $currency],
        ]);

        $adobe = Integration::create([
            'client_id'        => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'name'             => "Adobe {$name}",
            'status'           => IntegrationStatus::Active,
        ]);

        SyncLog::create([
            'integration_id'    => $adobe->id,
            'status'            => SyncStatus::Success,
            'started_at'        => '2026-12-10 05:30:00',
            'completed_at'      => '2026-12-10 06:00:00',
            'records_processed' => 100,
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
        string $currency = 'USD',
        float $coreDeposit = 0.0
    ): CommerceOrder {
        return CommerceOrder::create([
            'client_id'                    => $client->id,
            'integration_id'               => $integration->id,
            'source'                       => 'adobe_commerce',
            'source_order_id'              => "final_{$seq}",
            'source_increment_id'          => "FR-{$seq}",
            'order_status'                 => 'complete',
            'customer_identity_hash'       => hash('sha256', "acct_{$client->id}_{$accountNo}"),
            'canonical_account_id'         => "client_{$client->id}:cid_{$accountNo}",
            'order_date'                   => $orderDateUtc,
            'collected_at'                 => $orderDateUtc,
            'gross_revenue'                => round($net + $coreDeposit, 2),
            'net_revenue'                  => $net,
            'qualifying_order_value'       => $net,
            'canceled_revenue'             => 0.0,
            'refunded_revenue'             => 0.0,
            'outstanding_core_deposit'     => $coreDeposit,
            'qualification_classification' => OrderQualificationResult::CLASS_QUALIFIED_PAID,
            'is_valid'                     => true,
            'currency'                     => $currency,
        ]);
    }

    private function makePerfFinding(
        Client $client,
        string $objKey,
        string $periodKey,
        string $wStart,
        string $wEnd,
        float $impact,
        FindingValence $valence = FindingValence::Positive,
        ImpactNature $nature = ImpactNature::ObservedGrowthAboveBaseline
    ): Finding {
        return Finding::create([
            'client_id'                => $client->id,
            'source_type'              => 'business_objective',
            'source_id'                => $objKey,
            'finding_type'             => 'business_objective.' . $objKey,
            'finding_pillar'           => FindingPillar::BusinessPerformance,
            'finding_valence'          => $valence,
            'objective_uid'            => "obj_{$client->id}_{$objKey}",
            'objective_key'            => $objKey,
            'objective_dedupe_key'     => hash('sha256', "{$client->id}|{$objKey}|{$periodKey}|positive_milestone"),
            'finding_category'         => FindingCategory::Revenue,
            'severity'                 => FindingSeverity::Medium,
            'title'                    => "{$objKey} ({$periodKey})",
            'description'              => "Period {$wStart}..{$wEnd}",
            'estimated_revenue_impact' => $impact,
            'impact_nature'            => $nature,
            'status'                   => FindingStatus::New,
            'is_customer_visible'      => true,
            'confidence_score'         => 0.90,
            'priority_score'           => 80.0,
            'detected_at'              => now(),
            'evidence_json'            => [
                'currency'     => 'USD',
                'window_start' => $wStart,
                'window_end'   => $wEnd,
                'metric_key'   => 'commerce.qualified_net_revenue',
            ],
            'metadata_json'            => [
                'strategic_goal' => 'Storewide Revenue Growth',
                'objective_key'  => $objKey,
                'window_start'   => $wStart,
                'window_end'     => $wEnd,
            ],
        ]);
    }

    public function test_goldkamp_sustained_milestone_combines_october_and_november_totals_and_breakdowns(): void
    {
        [$client, $adobe] = $this->makeClient('GoldKamp Sustained Test', 'America/New_York', 'USD');

        // Oct 2025 = $29,298.30 ; Nov 2025 = $30,334.54 => Combined = $59,632.84
        $this->addOrder($client, $adobe, '2025-10-15 15:00:00', 29298.30, 'gk_oct25', 1);
        $this->addOrder($client, $adobe, '2025-11-15 15:00:00', 30334.54, 'gk_nov25', 2);

        // Oct 2026 NY ($60,815.08): $60,567.96 mid-month + $247.12 NY late-Oct-31 orders (#19250/$33.72 & #19251/$213.40) at 2026-11-01 UTC
        $this->addOrder($client, $adobe, '2026-10-15 15:00:00', 60567.96, 'gk_oct26a', 3);
        $this->addOrder($client, $adobe, '2026-11-01 01:55:14', 33.72, 'gk_oct26b', 4);
        $this->addOrder($client, $adobe, '2026-11-01 03:40:33', 213.40, 'gk_oct26c', 5);

        // Nov 2026 NY ($75,401.12) => Combined = $136,216.20, YoY = +$76,583.36 (+128.43%)
        $this->addOrder($client, $adobe, '2026-11-15 15:00:00', 75401.12, 'gk_nov26', 6);

        ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 3,
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => [
                'schema_version'         => '3.0',
                'performance_objectives' => [[
                    'key'            => 'gk_sustained_growth_2m',
                    'name'           => '2-Month Sustained Growth Milestone (+25% Operational Benchmark)',
                    'enabled'        => true,
                    'objective_type' => 'sustained_milestone',
                    'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
                    'alignment'      => ['strategic_goal' => 'Storewide Revenue Growth'],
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
                    'target' => ['mode' => 'percentage_lift_over_baseline', 'value' => 25, 'tolerance_basis' => 'baseline_growth_pct_points'],
                    'finding_emission' => ['emit_positive' => true, 'emit_negative' => false],
                ]],
            ],
        ]);

        /** @var BusinessObjectiveEvaluator $evaluator */
        $evaluator = app(BusinessObjectiveEvaluator::class);
        $evaluator->evaluateClient($client, [
            'as_of' => CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'),
        ]);

        $snap = ClientBusinessObjectiveSnapshot::where('client_id', $client->id)
            ->where('objective_key', 'gk_sustained_growth_2m')
            ->firstOrFail();

        $this->assertSame('2026-10..2026-11', $snap->period_key);
        $this->assertSame('2026-10-01', $snap->window_start->toDateString());
        $this->assertSame('2026-11-30', $snap->window_end->toDateString());
        $this->assertEqualsWithDelta(136216.20, (float) $snap->actual_value, 0.01);
        $this->assertEqualsWithDelta(59632.84, (float) $snap->baseline_value, 0.01);
        $this->assertEqualsWithDelta(76583.36, (float) $snap->delta_amount, 0.01);
        $this->assertEqualsWithDelta(128.43, (float) $snap->delta_pct, 0.05);
        // Target = $59,632.84 * 1.25 = $74,541.05 -> progress = 136216.20 / 74541.05 = 182.74%
        $this->assertEqualsWithDelta(74541.05, (float) $snap->target_value, 0.05);
        $this->assertEqualsWithDelta(182.74, (float) $snap->target_achievement_pct, 0.1);

        $finding = Finding::where('client_id', $client->id)
            ->where('objective_key', 'gk_sustained_growth_2m')
            ->firstOrFail();

        $this->assertEqualsWithDelta(76583.36, (float) $finding->estimated_revenue_impact, 0.01);
        $this->assertStringContainsString('$76,583.36', $finding->title . ' ' . $finding->description);
        $this->assertStringContainsString('$31,516.78', $finding->description);
        $this->assertStringContainsString('$45,066.58', $finding->description);

        $breakdown = $finding->evidence_json['period_breakdown'] ?? [];
        $this->assertCount(2, $breakdown);
        $this->assertEqualsWithDelta(31516.78, (float) $breakdown[0]['delta_amount'], 0.01);
        $this->assertEqualsWithDelta(45066.58, (float) $breakdown[1]['delta_amount'], 0.01);
    }

    public function test_weighted_interval_scheduling_dp_covers_identical_nested_partial_and_disjoint_intervals(): void
    {
        /** @var ObjectiveOverlapResolver $resolver */
        $resolver = app(ObjectiveOverlapResolver::class);

        // (a) Identical windows: keep single highest delta without summing both
        [$cSame] = $this->makeClient('Identical Client');
        $fSame1 = $this->makePerfFinding($cSame, 'obj_a', '2026-11', '2026-11-01', '2026-11-30', 45066.58);
        $fSame2 = $this->makePerfFinding($cSame, 'obj_b', '2026-11', '2026-11-01', '2026-11-30', 38000.00);
        $sameSummary = $resolver->computeNonAdditiveSummary(collect([$fSame1, $fSame2]));
        $this->assertEqualsWithDelta(45066.58, $sameSummary['envelope_amount'], 0.01);
        $this->assertEqualsWithDelta(83066.58, $sameSummary['naive_sum_amount'], 0.01);
        $this->assertTrue($sameSummary['has_overlap']);

        // (b) Nested windows: Oct + Nov ($76,583.36) inside Oct..Nov ($76,583.36) inside Jan..Dec YTD ($126,773.79)
        [$cNest] = $this->makeClient('Nested Client');
        $fOct = $this->makePerfFinding($cNest, 'oct_goal', '2026-10', '2026-10-01', '2026-10-31', 31516.78);
        $fNov = $this->makePerfFinding($cNest, 'nov_goal', '2026-11', '2026-11-01', '2026-11-30', 45066.58);
        $f2m  = $this->makePerfFinding($cNest, 'sust_2m', '2026-10..2026-11', '2026-10-01', '2026-11-30', 76583.36);
        $fYtd = $this->makePerfFinding($cNest, 'ytd_2026', '2026-01-01..2026-12-08', '2026-01-01', '2026-12-08', 126773.79);
        $nestSummary = $resolver->computeNonAdditiveSummary(collect([$fOct, $fNov, $f2m, $fYtd]));
        $this->assertEqualsWithDelta(126773.79, $nestSummary['envelope_amount'], 0.01);
        $this->assertSame([$fYtd->id], $nestSummary['representative_finding_ids']);
        $this->assertTrue($nestSummary['has_overlap']);

        // (c) Partially overlapping 3-window bridge: outer disjoint pair ($31,516.78 + $45,066.58 = $76,583.36) beats middle bridge ($60,000.00)
        [$cPartialA] = $this->makeClient('Partial Outer Beats Bridge');
        $p1 = $this->makePerfFinding($cPartialA, 'oct', '2026-10', '2026-10-01', '2026-10-31', 31516.78);
        $pMid = $this->makePerfFinding($cPartialA, 'bridge', '2026-10-15..2026-11-15', '2026-10-15', '2026-11-15', 60000.00);
        $p2 = $this->makePerfFinding($cPartialA, 'nov', '2026-11', '2026-11-01', '2026-11-30', 45066.58);
        $partialOuter = $resolver->computeNonAdditiveSummary(collect([$p1, $pMid, $p2]));
        $this->assertEqualsWithDelta(76583.36, $partialOuter['envelope_amount'], 0.01);
        $this->assertEqualsCanonicalizing([$p1->id, $p2->id], $partialOuter['representative_finding_ids']);
        $this->assertTrue($partialOuter['has_overlap']);

        // Partially overlapping reverse case: stronger middle bridge ($85,000) beats outer pair ($30,000 + $40,000)
        [$cPartialB] = $this->makeClient('Partial Bridge Wins');
        $b1 = $this->makePerfFinding($cPartialB, 'oct', '2026-10', '2026-10-01', '2026-10-31', 30000.00);
        $bMid = $this->makePerfFinding($cPartialB, 'bridge', '2026-10-15..2026-11-15', '2026-10-15', '2026-11-15', 85000.00);
        $b2 = $this->makePerfFinding($cPartialB, 'nov', '2026-11', '2026-11-01', '2026-11-30', 40000.00);
        $partialBridge = $resolver->computeNonAdditiveSummary(collect([$b1, $bMid, $b2]));
        $this->assertEqualsWithDelta(85000.00, $partialBridge['envelope_amount'], 0.01);
        $this->assertSame([$bMid->id], $partialBridge['representative_finding_ids']);
        $this->assertTrue($partialBridge['has_overlap']);

        // (d) Disjoint windows sum cleanly with zero overlap suppression
        [$cDisjoint] = $this->makeClient('Disjoint Client');
        $d1 = $this->makePerfFinding($cDisjoint, 'm1', '2026-09', '2026-09-01', '2026-09-30', 12000.00);
        $d2 = $this->makePerfFinding($cDisjoint, 'm2', '2026-11', '2026-11-01', '2026-11-30', 45066.58);
        $disjointSummary = $resolver->computeNonAdditiveSummary(collect([$d1, $d2]));
        $this->assertEqualsWithDelta(57066.58, $disjointSummary['envelope_amount'], 0.01);
        $this->assertFalse($disjointSummary['has_overlap']);
    }

    public function test_transpart_six_metric_distinction_daily_progression_and_isolation(): void
    {
        // --- 1. Transpart 6-Metric Verification ($880 core deposit excluded from net revenue) ---
        [$transpart, $tpAdobe] = $this->makeClient('Transpart LLC', 'America/New_York', 'USD');
        $this->addOrder($transpart, $tpAdobe, '2025-11-12 15:00:00', 165000.00, 'tp_nov25', 10, 'USD', 0.0);
        $this->addOrder($transpart, $tpAdobe, '2026-11-12 15:00:00', 194331.78, 'tp_nov26', 11, 'USD', 880.0);
        // QTD Dec orders (2025 Q4 + 2026 Q4 daily progression)
        $this->addOrder($transpart, $tpAdobe, '2025-10-02 15:00:00', 150000.00, 'tp_oct25', 12, 'USD', 0.0);
        $this->addOrder($transpart, $tpAdobe, '2025-12-08 15:00:00', 10000.00, 'tp_dec25', 12, 'USD', 0.0);
        $this->addOrder($transpart, $tpAdobe, '2026-10-15 15:00:00', 160000.00, 'tp_oct26', 13, 'USD', 0.0);
        $this->addOrder($transpart, $tpAdobe, '2026-12-08 15:00:00', 12000.00, 'tp_dec26_8', 13, 'USD', 0.0);
        $this->addOrder($transpart, $tpAdobe, '2026-12-09 15:00:00', 5000.00, 'tp_dec26_9', 14, 'USD', 0.0);

        ClientFindingConfiguration::create([
            'client_id'          => $transpart->id,
            'version'            => 3,
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => [
                'schema_version'         => '3.0',
                'performance_objectives' => [
                    [
                        'key'            => 'tp_nov_growth',
                        'name'           => 'Monthly Net Revenue Target (+10% YoY)',
                        'enabled'        => true,
                        'objective_type' => 'target_progress',
                        'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
                        'alignment'      => ['strategic_goal' => 'Storewide Revenue Growth'],
                        'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
                        'measurement_period' => ['type' => 'calendar_month', 'closed_periods_only' => true],
                        'baseline'       => ['mode' => 'prior_year_same_period'],
                        'baseline_sufficiency' => ['min_baseline_value' => 15000, 'min_baseline_orders' => 1, 'min_coverage_days' => 365],
                        'materiality_gates'    => ['min_current_orders' => 1, 'min_absolute_delta_amount' => 5000, 'min_positive_current_value' => 20000],
                        'target' => ['mode' => 'percentage_lift_over_baseline', 'value' => 10, 'tolerance_basis' => 'baseline_growth_pct_points'],
                        'finding_emission' => ['emit_positive' => true, 'emit_negative' => true],
                    ],
                    [
                        'key'            => 'tp_qtd_pace',
                        'name'           => 'Q4 Revenue Pace',
                        'enabled'        => true,
                        'objective_type' => 'target_progress',
                        'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
                        'alignment'      => ['strategic_goal' => 'Storewide Revenue Growth'],
                        'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
                        'measurement_period' => ['type' => 'calendar_quarter', 'closed_periods_only' => false],
                        'baseline'       => ['mode' => 'prior_year_same_period'],
                        'baseline_sufficiency' => ['min_baseline_value' => 15000, 'min_baseline_orders' => 1, 'min_coverage_days' => 365],
                        'materiality_gates'    => ['min_current_orders' => 1, 'min_absolute_delta_amount' => 5000, 'min_positive_current_value' => 20000],
                        'target' => ['mode' => 'percentage_lift_over_baseline', 'value' => 10, 'pacing_model' => 'linear_elapsed_days', 'tolerance_basis' => 'paced_target_ratio'],
                        'finding_emission' => ['emit_positive' => false, 'emit_negative' => false],
                    ],
                    [
                        'key'            => 'tp_draft_simulation_only',
                        'name'           => 'Draft Partnership Target',
                        'enabled'        => true,
                        'objective_type' => 'target_progress',
                        'origin'         => ['type' => 'discussion_draft', 'verification_status' => 'discussion_draft_unconfirmed'],
                        'alignment'      => ['strategic_goal' => 'Draft Goal'],
                        'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
                        'measurement_period' => ['type' => 'calendar_month', 'closed_periods_only' => true],
                        'baseline'       => ['mode' => 'prior_year_same_period'],
                        'target'         => ['mode' => 'percentage_lift_over_baseline', 'value' => 40],
                    ],
                ],
            ],
        ]);

        // Historical replay & draft_simulation must never become active scorecards
        /** @var BusinessObjectiveEvaluator $evaluator */
        $evaluator = app(BusinessObjectiveEvaluator::class);
        $evaluator->evaluateClient($transpart, [
            'as_of'           => CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'),
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_RECON,
        ]);
        $evaluator->evaluateClient($transpart, [
            'as_of'           => CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'),
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_DRAFT_SIMULATION,
        ]);
        $this->assertSame(
            0,
            ClientBusinessObjectiveSnapshot::where('client_id', $transpart->id)->where('is_active_scorecard', true)->count()
        );

        // Live evaluation Day 1 (Dec 9 UTC = closed Dec 8 NY) -> then Day 2 (Dec 10 UTC = closed Dec 9 NY)
        $evaluator->evaluateClient($transpart, [
            'as_of'           => CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'),
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_LIVE,
        ]);
        $evaluator->evaluateClient($transpart, [
            'as_of'           => CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'),
            'evaluation_mode' => BusinessObjectiveEvaluator::MODE_LIVE,
        ]);

        $qtdActive = ClientBusinessObjectiveSnapshot::where('client_id', $transpart->id)
            ->where('objective_key', 'tp_qtd_pace')
            ->where('is_active_scorecard', true)
            ->firstOrFail();
        $this->assertStringEndsWith('2026-12-09', $qtdActive->period_key);
        $this->assertEqualsWithDelta(371331.78, (float) $qtdActive->actual_value, 0.01);
        $this->assertSame(
            1,
            ClientBusinessObjectiveSnapshot::where('client_id', $transpart->id)
                ->where('objective_key', 'tp_qtd_pace')
                ->where('is_active_scorecard', true)
                ->count()
        );

        $tpSnap = ClientBusinessObjectiveSnapshot::where('client_id', $transpart->id)
            ->where('objective_key', 'tp_nov_growth')
            ->where('is_active_scorecard', true)
            ->firstOrFail();

        $this->assertEqualsWithDelta(194331.78, (float) $tpSnap->actual_value, 0.01);
        $this->assertEqualsWithDelta(165000.00, (float) $tpSnap->baseline_value, 0.01);
        $this->assertEqualsWithDelta(29331.78, (float) $tpSnap->delta_amount, 0.01);
        $this->assertEqualsWithDelta(17.78, (float) $tpSnap->delta_pct, 0.05);
        $this->assertEqualsWithDelta(181500.00, (float) $tpSnap->target_value, 0.01);
        $this->assertEqualsWithDelta(107.07, (float) $tpSnap->target_achievement_pct, 0.05);

        $admin = User::factory()->create(['is_admin' => true]);
        Auth::login($admin);
        /** @var FindingDashboardCacheService $cache */
        $cache = app(FindingDashboardCacheService::class);
        $scorecards = $cache->getObjectiveScorecards($transpart, $admin);
        // Draft simulation objective is strictly excluded from live scorecards (2 live objectives only)
        $this->assertCount(2, $scorecards);
        $sc = collect($scorecards)->firstWhere('objective_key', 'tp_nov_growth');
        $this->assertNotNull($sc);
        $this->assertSame('USD', $sc['currency_code']);
        $this->assertStringStartsWith('$', $sc['formatted_actual']);
        $this->assertEqualsWithDelta(12831.78, (float) $sc['variance_vs_target_amount'], 0.02);
        $this->assertEqualsWithDelta(7.07, (float) $sc['variance_vs_target_pct'], 0.05);
        $this->assertEqualsWithDelta(107.07, (float) $sc['target_progress_pct'], 0.05);

        // Unauthorized client-scoped user (assigned to another client) cannot access unassigned client's scorecards
        [$otherClient] = $this->makeClient('Unrelated Client');
        $clientRole = Role::firstOrCreate(['name' => Role::ROLE_CLIENT_USER], ['display_name' => 'Client User', 'is_system' => true]);
        $otherUser = User::factory()->create(['is_admin' => false, 'email' => 'client@external.example']);
        UserRoleAssignment::create([
            'user_id'   => $otherUser->id,
            'role_id'   => $clientRole->id,
            'client_id' => $otherClient->id,
            'is_active' => true,
        ]);
        $this->assertSame([], $cache->getObjectiveScorecards(null, $otherUser));
        $this->expectException(AuthorizationException::class);
        $cache->getObjectiveScorecards($transpart, $otherUser);
    }

    public function test_cambro_eur_immutable_revision_dedupe_and_config_rollback(): void
    {
        [$cambro, $cbAdobe] = $this->makeClient('Cambro Europe', 'America/New_York', 'EUR');
        $this->addOrder($cambro, $cbAdobe, '2025-11-05 15:00:00', 20000.00, 'cb_nov25', 20, 'EUR');
        $nov26Order = $this->addOrder($cambro, $cbAdobe, '2026-11-10 15:00:00', 13000.00, 'cb_nov26_a', 21, 'EUR');
        $this->addOrder($cambro, $cbAdobe, '2026-11-15 15:00:00', 13000.00, 'cb_nov26_b', 22, 'EUR');
        $this->addOrder($cambro, $cbAdobe, '2026-11-20 15:00:00', 12000.00, 'cb_nov26_c', 23, 'EUR');

        ClientFindingConfiguration::create([
            'client_id'          => $cambro->id,
            'version'            => 1,
            'status'             => ClientFindingConfiguration::STATUS_ARCHIVED,
            'configuration_json' => ['schema_version' => '2.0', 'rules' => []],
        ]);
        $v2 = ClientFindingConfiguration::create([
            'client_id'          => $cambro->id,
            'version'            => 2,
            'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            'activated_at'       => now(),
            'configuration_json' => [
                'schema_version'         => '3.0',
                'performance_objectives' => [[
                    'key'            => 'cb_monthly_eur',
                    'name'           => 'Monthly Revenue Benchmark',
                    'enabled'        => true,
                    'objective_type' => 'baseline_growth',
                    'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
                    'alignment'      => ['strategic_goal' => 'European Revenue Performance'],
                    'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
                    'measurement_period' => ['type' => 'calendar_month', 'closed_periods_only' => true],
                    'baseline'       => ['mode' => 'prior_year_same_period'],
                    'baseline_sufficiency' => ['min_baseline_value' => 15000, 'min_baseline_orders' => 1, 'min_coverage_days' => 365],
                    'materiality_gates'    => ['min_current_orders' => 1, 'min_absolute_delta_amount' => 5000, 'min_positive_current_value' => 20000],
                    'target' => ['mode' => 'percentage_lift_over_baseline', 'value' => 10, 'tolerance_basis' => 'baseline_growth_pct_points'],
                    'finding_emission' => ['emit_positive' => true, 'emit_negative' => false],
                ]],
            ],
        ]);

        /** @var BusinessObjectiveEvaluator $evaluator */
        $evaluator = app(BusinessObjectiveEvaluator::class);
        // 1. Initial evaluation at T1
        $evaluator->evaluateClient($cambro, [
            'as_of' => CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'),
        ]);
        $snap1 = ClientBusinessObjectiveSnapshot::where('client_id', $cambro->id)->firstOrFail();
        $origEvalAt = $snap1->evaluated_at->toDateTimeString();
        $this->assertSame(1, (int) $snap1->revision_number);
        $this->assertSame('EUR', $snap1->currency_code);

        // 2. Re-run unchanged source data at T2 -> Revision 1 preserved, evaluated_at immutable, last_verified_at updated, 0 duplicate findings
        $evaluator->evaluateClient($cambro, [
            'as_of' => CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'),
        ]);
        $snap1->refresh();
        $this->assertSame($origEvalAt, $snap1->evaluated_at->toDateTimeString());
        $this->assertNotNull($snap1->last_verified_at);
        $this->assertSame(1, ClientBusinessObjectiveSnapshot::where('client_id', $cambro->id)->count());
        $this->assertSame(1, Finding::where('client_id', $cambro->id)->count());

        // 3. Reconciled source order adjustment (-€3,000 refund on cb_nov26_a: €13k -> €10k, total €35k) -> Revision 2 created, Revision 1 remains immutable, still 1 finding via objective_dedupe_key
        $nov26Order->update(['net_revenue' => 10000.00, 'qualifying_order_value' => 10000.00, 'refunded_revenue' => 3000.00]);
        $evaluator->evaluateClient($cambro, [
            'as_of' => CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'),
        ]);

        $revisions = ClientBusinessObjectiveSnapshot::where('client_id', $cambro->id)
            ->where('objective_key', 'cb_monthly_eur')
            ->orderBy('revision_number')
            ->get();
        $this->assertCount(2, $revisions);
        $this->assertFalse((bool) $revisions[0]->is_active_scorecard);
        $this->assertEqualsWithDelta(38000.00, (float) $revisions[0]->actual_value, 0.01);
        $this->assertTrue((bool) $revisions[1]->is_active_scorecard);
        $this->assertSame(2, (int) $revisions[1]->revision_number);
        $this->assertSame((int) $revisions[0]->id, (int) $revisions[1]->supersedes_snapshot_id);
        $this->assertSame('source_data_reconciled', $revisions[1]->revision_reason);
        $this->assertEqualsWithDelta(35000.00, (float) $revisions[1]->actual_value, 0.01);
        $this->assertSame(1, Finding::where('client_id', $cambro->id)->count());
        $updatedFinding = Finding::where('client_id', $cambro->id)->firstOrFail();
        $this->assertEqualsWithDelta(15000.00, (float) $updatedFinding->estimated_revenue_impact, 0.01);

        // 4. Duplicate/retry job execution produces zero duplicate findings and implements ShouldBeUnique
        $job = new EvaluateClientObjectivesJob($cambro->id, '2026-12-10T12:00:00Z');
        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        app()->call([$job, 'handle']);
        $this->assertSame(1, Finding::where('client_id', $cambro->id)->count());

        // 5. DB unique constraint enforces no duplicate active finding dedupe key at storage layer too
        $threw = false;
        try {
            Finding::create([
                'client_id'            => $cambro->id,
                'source_type'          => 'business_objective',
                'source_id'            => 'cb_monthly_eur',
                'finding_type'         => 'business_objective.cb_monthly_eur',
                'finding_pillar'       => FindingPillar::BusinessPerformance,
                'finding_valence'      => FindingValence::Positive,
                'objective_key'        => 'cb_monthly_eur',
                'objective_dedupe_key' => $updatedFinding->objective_dedupe_key,
                'finding_category'     => FindingCategory::Revenue,
                'severity'             => FindingSeverity::Low,
                'title'                => 'Duplicate Attempt',
                'description'          => 'Must be rejected by unique index',
                'status'               => FindingStatus::New,
            ]);
        } catch (\Throwable) {
            $threw = true;
        }
        $this->assertTrue($threw, 'uq_findings_objective_dedupe must reject duplicate objective_dedupe_key');

        // 6. CLI command executes cleanly & config rollback to v1 clears live scorecards via syncActiveScorecards()
        $this->artisan('forge:objectives-evaluate', [
            '--client'  => $cambro->id,
            '--as-of'   => '2026-12-10T12:00:00Z',
            '--dry-run' => true,
        ])->assertExitCode(0);

        $v2->rollback();
        $this->assertSame(
            0,
            ClientBusinessObjectiveSnapshot::where('client_id', $cambro->id)->where('is_active_scorecard', true)->count()
        );
        // Rolling back to v1 deactivates Cambro's open Business Performance finding without deleting historical records
        $this->assertSame(2, ClientBusinessObjectiveSnapshot::where('client_id', $cambro->id)->count());
        $this->assertSame(FindingStatus::Dismissed, $updatedFinding->fresh()->status);
    }

    public function test_first_config_and_pre_archived_rollback_are_customer_scoped_and_client_portal_hides_unapproved_benchmarks(): void
    {
        [$firstClient, $firstAdobe] = $this->makeClient('First Config Client', 'America/New_York', 'USD');
        $this->addOrder($firstClient, $firstAdobe, '2025-11-05 15:00:00', 20000.00, 'fc_b1', 30);
        $this->addOrder($firstClient, $firstAdobe, '2026-11-05 15:00:00', 14000.00, 'fc_c1', 31);
        $this->addOrder($firstClient, $firstAdobe, '2026-11-10 15:00:00', 14000.00, 'fc_c2', 32);
        $this->addOrder($firstClient, $firstAdobe, '2026-11-15 15:00:00', 14000.00, 'fc_c3', 33);

        // Second customer whose active config and findings must remain untouched during rollback of firstClient
        [$otherClient, $otherAdobe] = $this->makeClient('Unrelated Customer', 'America/New_York', 'USD');
        $this->addOrder($otherClient, $otherAdobe, '2025-11-05 15:00:00', 20000.00, 'oc_b1', 40);
        $this->addOrder($otherClient, $otherAdobe, '2026-11-05 15:00:00', 14000.00, 'oc_c1', 41);
        $this->addOrder($otherClient, $otherAdobe, '2026-11-10 15:00:00', 14000.00, 'oc_c2', 42);
        $this->addOrder($otherClient, $otherAdobe, '2026-11-15 15:00:00', 14000.00, 'oc_c3', 43);

        $objDef = [[
            'key'            => 'bench_growth',
            'name'           => 'Proposed Growth Benchmark',
            'enabled'        => true,
            'objective_type' => 'baseline_growth',
            'origin'         => ['type' => 'operational_benchmark', 'verification_status' => 'operational_active'],
            'alignment'      => ['strategic_goal' => 'Revenue Growth'],
            'metric'         => ['key' => 'commerce.qualified_net_revenue', 'unit' => 'currency'],
            'measurement_period' => ['type' => 'calendar_month', 'closed_periods_only' => true],
            'baseline'       => ['mode' => 'prior_year_same_period'],
            'baseline_sufficiency' => ['min_baseline_value' => 10000, 'min_baseline_orders' => 1, 'min_coverage_days' => 365],
            'materiality_gates'    => ['min_current_orders' => 1, 'min_absolute_delta_amount' => 5000, 'min_positive_current_value' => 20000],
            'target' => ['mode' => 'percentage_lift_over_baseline', 'value' => 10],
            'finding_emission' => ['emit_positive' => true, 'emit_negative' => false],
        ]];

        // Simulate pre-archived v1 (like GoldKamp's historical v1) before activating v2
        ClientFindingConfiguration::create([
            'client_id'          => $firstClient->id,
            'version'            => 1,
            'status'             => ClientFindingConfiguration::STATUS_ARCHIVED,
            'configuration_json' => ['schema_version' => '1.0', 'rules' => []],
        ]);
        $firstV2 = ClientFindingConfiguration::create([
            'client_id'          => $firstClient->id,
            'version'            => 2,
            'status'             => ClientFindingConfiguration::STATUS_DRAFT,
            'configuration_json' => ['schema_version' => '3.0', 'performance_objectives' => $objDef],
        ]);
        $firstV2->activate();
        $firstV2Meta = $firstV2->fresh()->configuration_json['_meta'] ?? [];
        $this->assertArrayHasKey('previous_active_version', $firstV2Meta);
        $this->assertNull($firstV2Meta['previous_active_version']);

        // Unrelated client gets a true initial v1 config
        $otherV1 = ClientFindingConfiguration::create([
            'client_id'          => $otherClient->id,
            'version'            => 1,
            'status'             => ClientFindingConfiguration::STATUS_DRAFT,
            'configuration_json' => ['schema_version' => '3.0', 'performance_objectives' => $objDef],
        ]);
        $otherV1->activate();

        /** @var BusinessObjectiveEvaluator $evaluator */
        $evaluator = app(BusinessObjectiveEvaluator::class);
        $evaluator->evaluateClient($firstClient, ['as_of' => '2026-12-09 07:00:00']);
        $evaluator->evaluateClient($otherClient, ['as_of' => '2026-12-09 07:00:00']);

        // Internal admin sees 'Proposed Benchmark' with requires_business_approval=true; client-only user sees 0 unapproved benchmarks
        $admin = User::factory()->create(['is_admin' => true]);
        $clientRole = Role::firstOrCreate(['name' => Role::ROLE_CLIENT_USER], ['display_name' => 'Client User', 'is_system' => true]);
        $portalUser = User::factory()->create(['is_admin' => false, 'email' => 'portal@first.example']);
        UserRoleAssignment::create([
            'user_id'   => $portalUser->id,
            'role_id'   => $clientRole->id,
            'client_id' => $firstClient->id,
            'is_active' => true,
        ]);

        /** @var FindingDashboardCacheService $cache */
        $cache = app(FindingDashboardCacheService::class);
        $adminCards = $cache->getObjectiveScorecards($firstClient, $admin);
        $this->assertCount(1, $adminCards);
        $this->assertSame('Proposed Benchmark', $adminCards[0]['origin_badge']);
        $this->assertTrue($adminCards[0]['requires_business_approval']);
        $this->assertSame([], $cache->getObjectiveScorecards($firstClient, $portalUser));

        // Rollback firstClient v2 -> archived (v1 stays archived, 0 active configs, open finding dismissed, historical rows intact)
        $rolledBackTo = $firstV2->rollback();
        $this->assertNull($rolledBackTo);
        $this->assertSame(0, ClientFindingConfiguration::where('client_id', $firstClient->id)->active()->count());
        $this->assertSame([], $cache->getObjectiveScorecards($firstClient, $admin));
        $this->assertSame(1, ClientBusinessObjectiveSnapshot::where('client_id', $firstClient->id)->count());
        $this->assertSame(FindingStatus::Dismissed, Finding::where('client_id', $firstClient->id)->firstOrFail()->status);

        // Unrelated client's config, scorecard, and Open finding remain 100% untouched
        $this->assertSame(1, ClientFindingConfiguration::where('client_id', $otherClient->id)->active()->count());
        $this->assertCount(1, $cache->getObjectiveScorecards($otherClient, $admin));
        $this->assertSame(FindingStatus::New, Finding::where('client_id', $otherClient->id)->firstOrFail()->status);

        // Now rollback otherClient's initial v1 directly
        $this->assertNull($otherV1->rollback());
        $this->assertSame(0, ClientFindingConfiguration::where('client_id', $otherClient->id)->active()->count());
        $this->assertSame(FindingStatus::Dismissed, Finding::where('client_id', $otherClient->id)->firstOrFail()->status);
        $this->assertSame(1, ClientBusinessObjectiveSnapshot::where('client_id', $otherClient->id)->count());
    }
}
