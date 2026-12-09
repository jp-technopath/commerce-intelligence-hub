<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\FindingCategory;
use App\Enums\FindingOutcomeStatus;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\FindingValence;
use App\Enums\ImpactNature;
use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\Finding;
use App\Models\PmWorkItem;
use App\Models\RecommendationOutcome;
use App\Models\User;
use App\Services\Intelligence\FindingDashboardCacheService;
use App\Services\Intelligence\InitiativeAggregationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ObjectiveFinancialOverlapAndDashboardPerfTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create(['is_admin' => true]);
        Auth::login($user);

        return $user;
    }

    private function createPerfFinding(
        Client $client,
        string $objKey,
        string $periodKey,
        string $wStart,
        string $wEnd,
        ?float $impact,
        FindingValence $valence,
        ?ImpactNature $nature,
        string $goal = 'Storewide Revenue Growth'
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
            'finding_category'         => FindingCategory::Revenue,
            'severity'                 => FindingSeverity::Medium,
            'title'                    => "{$objKey} ({$periodKey})",
            'description'              => "Observed period {$wStart}..{$wEnd}",
            'estimated_revenue_impact' => $impact,
            'impact_nature'            => $nature,
            'status'                   => FindingStatus::New,
            'is_customer_visible'      => true,
            'confidence_score'         => 0.90,
            'priority_score'           => 80.0,
            'detected_at'              => now(),
            'evidence_json'            => [
                'currency'       => 'USD',
                'objective_key'  => $objKey,
                'objective_name' => $objKey,
                'period_key'     => $periodKey,
                'window_start'   => $wStart,
                'window_end'     => $wEnd,
                'actual_value'   => 100000.00,
                'baseline_value' => 70000.00,
                'delta_pct'      => 42.86,
                'orders_count'   => 120,
                'unique_accounts'=> 40,
            ],
            'metadata_json' => [
                'strategic_goal' => $goal,
                'objective_key'  => $objKey,
                'window_start'   => $wStart,
                'window_end'     => $wEnd,
            ],
        ]);
    }

    public function test_coexisting_overlapping_findings_use_broadest_envelope_and_keep_all_financial_buckets_segregated(): void
    {
        $user = $this->createSuperAdmin();
        $client = Client::create([
            'name'          => 'GoldKamp Overlap Test',
            'platform_type' => 'Magento 2',
            'status'        => ClientStatus::Active,
            'timezone'      => 'America/New_York',
        ]);

        // Coexisting positive Business Performance findings with overlapping windows:
        // Oct 2026 (+$31,269.66), Nov 2026 (+$45,313.70), 2-Month Sustained (+$76,583.36), YTD 2026 (+$126,773.79)
        // Naive sum would be $279,940.51; broadest non-overlapping YTD envelope MUST be $126,773.79!
        $this->createPerfFinding($client, 'monthly_yoy', '2026-10', '2026-10-01', '2026-10-31', 31269.66, FindingValence::Positive, ImpactNature::ObservedGrowthAboveBaseline);
        $this->createPerfFinding($client, 'monthly_yoy', '2026-11', '2026-11-01', '2026-11-30', 45313.70, FindingValence::Positive, ImpactNature::ObservedGrowthAboveBaseline);
        $this->createPerfFinding($client, 'sustained_2m', '2026-10..11', '2026-10-01', '2026-11-30', 76583.36, FindingValence::Positive, ImpactNature::ObservedGrowthAboveBaseline);
        $this->createPerfFinding($client, 'ytd_target', '2026-YTD', '2026-01-01', '2026-12-08', 126773.79, FindingValence::Positive, ImpactNature::ObservedGrowthAboveBaseline);

        // Informational performance telemetry MUST retain impact_nature = null (never DirectionalOpportunity)
        $infoFinding = $this->createPerfFinding($client, 'info_telemetry', '2026-Q4', '2026-10-01', '2026-12-08', null, FindingValence::Informational, null, 'Informational Objective Telemetry');

        // Separate commercial Winback + Growth + Risk findings to verify ZERO cross-pillar bleed
        $winbackFinding = Finding::create([
            'client_id'                => $client->id,
            'finding_type'             => 'opportunity.long_term_winback',
            'finding_pillar'           => FindingPillar::GrowthOpportunity,
            'finding_category'         => FindingCategory::Revenue,
            'severity'                 => FindingSeverity::High,
            'title'                    => 'Enterprise Winback: Sonoco',
            'estimated_revenue_impact' => 18500.00,
            'impact_nature'            => ImpactNature::HistoricalPurchasingEpisodeBenchmark,
            'status'                   => FindingStatus::Resolved,
            'resolved_at'              => now()->subDays(10),
            'resolution_notes'         => 'Outreach completed.',
            'outcome_status'           => FindingOutcomeStatus::OutcomeMeasured,
            'is_customer_visible'      => true,
            'confidence_score'         => 0.90,
            'priority_score'           => 85.0,
            'detected_at'              => now()->subDays(20),
            'evidence_json'            => ['currency' => 'USD'],
            'metadata_json'            => ['strategic_goal' => 'Enterprise Winback Campaign'],
        ]);

        RecommendationOutcome::create([
            'finding_id'                => $winbackFinding->id,
            'observed_revenue'          => 6400.00,
            'actual_incremental_impact' => 6400.00,
            'attribution_method'        => 'causal_holdout',
            'verified_at'               => now(),
        ]);

        app(FindingDashboardCacheService::class)->invalidateForClient($client->id);

        $allSummaries = app(FindingDashboardCacheService::class)->getInitiativeSummaries($client, null, $user);
        $perfInit = $allSummaries->firstWhere('strategic_goal', 'Storewide Revenue Growth');
        $winbackInit = $allSummaries->firstWhere('strategic_goal', 'Enterprise Winback Campaign');
        $infoInit = $allSummaries->firstWhere('strategic_goal', 'Informational Objective Telemetry');

        $this->assertNotNull($perfInit);
        $this->assertEquals(126773.79, $perfInit['primary_financial_value']);
        $this->assertSame('observed_growth_above_baseline', $perfInit['primary_financial_nature']);
        $this->assertTrue($perfInit['overlap_summary']['has_overlap']);
        $this->assertEquals(round(279940.51 - 126773.79, 2), $perfInit['overlap_summary']['deduplicated_amount_avoided']);
        $this->assertEquals(0.0, $perfInit['financial_metrics']['directional_opportunity']);
        $this->assertEquals(0.0, $perfInit['financial_metrics']['historical_reorder_value']);

        // Informational finding never coerces to directional_opportunity
        $infoDrill = app(InitiativeAggregationService::class)->getInitiativeDrillDown($infoInit['id'], $client, FindingPillar::BusinessPerformance->value, 1, 20, [], $user);
        $this->assertNull($infoDrill['accounts'][0]['impact_nature']);
        $this->assertNotSame('directional_opportunity', $infoInit['primary_financial_nature']);

        // Winback summary stays strictly isolated to HistoricalPurchasingEpisodeBenchmark and verified outcomes
        $this->assertNotNull($winbackInit);
        $this->assertEquals(18500.00, $winbackInit['primary_financial_value']);
        $this->assertSame('historical_purchasing_episode_benchmark', $winbackInit['primary_financial_nature']);
        $this->assertEquals(6400.00, $winbackInit['measured_outcome_summary']['value']);
    }

    public function test_positive_acknowledgment_requires_no_remediation_or_jira_and_dashboard_queries_zero_raw_commerce_tables(): void
    {
        $user = $this->createSuperAdmin();
        $client = Client::create([
            'name'          => 'Cambro Zero-Raw-Query Test',
            'platform_type' => 'Adobe Commerce',
            'status'        => ClientStatus::Active,
            'timezone'      => 'Europe/Berlin',
        ]);

        $posFinding = $this->createPerfFinding($client, 'cambro_q4', '2026-Q4', '2026-10-01', '2026-12-08', 18340.37, FindingValence::Positive, ImpactNature::ObservedGrowthAboveBaseline);
        $posFinding->update(['evidence_json' => array_merge($posFinding->evidence_json, ['currency' => 'EUR'])]);

        ClientBusinessObjectiveSnapshot::create([
            'client_id'                      => $client->id,
            'config_version'                 => 1,
            'config_hash'                    => sha1('cambro_q4'),
            'objective_uid'                  => "obj_{$client->id}_cambro_q4",
            'objective_key'                  => 'cambro_q4',
            'name'                           => 'Q4 Revenue Target (EUR)',
            'objective_type'                 => 'target_progress',
            'origin_type'                    => 'operational_benchmark',
            'verification_status'            => 'operational_active',
            'satisfaction_mode'              => 'single',
            'strategic_goal'                 => 'Storewide Revenue Growth',
            'metric_key'                     => 'commerce.qualified_net_revenue',
            'metric_unit'                    => 'currency',
            'currency_code'                  => 'EUR',
            'timezone'                       => 'Europe/Berlin',
            'evaluation_mode'                => 'live',
            'period_key'                     => '2026-Q4',
            'is_period_closed'               => false,
            'is_active_scorecard'            => true,
            'window_start'                   => '2026-10-01',
            'window_end'                     => '2026-12-08',
            'baseline_start'                 => '2025-10-01',
            'baseline_end'                   => '2025-12-31',
            'actual_value'                   => 47464.08,
            'baseline_value'                 => 29123.71,
            'target_value'                   => 36404.64,
            'delta_amount'                   => 18340.37,
            'delta_pct'                      => 62.97,
            'consecutive_qualifying_periods' => 1,
            'evaluation_state'               => 'exceeding',
            'valence'                        => FindingValence::Positive,
            'freshness_state'                => 'verified',
            'objective_definition_json'      => ['key' => 'cambro_q4', 'name' => 'Q4 Revenue Target (EUR)'],
            'evidence_summary_json'          => ['currency' => 'EUR'],
            'linked_finding_id'              => $posFinding->id,
            'as_of_at'                       => now(),
            'evaluated_at'                   => now(),
        ]);

        // Acknowledge positive achievement WITHOUT remediation notes or Jira creation
        $posFinding->acknowledgeAchievement($user, null, true);
        $posFinding->refresh();

        $this->assertSame(FindingStatus::Acknowledged, $posFinding->status);
        $this->assertSame(FindingOutcomeStatus::NotApplicable, $posFinding->outcome_status);
        $this->assertTrue((bool) ($posFinding->metadata_json['included_in_client_review'] ?? false));
        $this->assertSame(0, PmWorkItem::count());

        // Measure read-path queries across Scorecards, Initiative Summaries, and Drill-Down + Expandable Details
        app(FindingDashboardCacheService::class)->invalidateForClient($client->id);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $cache = app(FindingDashboardCacheService::class);
        $scorecards = $cache->getObjectiveScorecards($client, $user);
        $summaries = $cache->getInitiativeSummaries($client, FindingPillar::BusinessPerformance->value, $user);
        $drillDown = app(InitiativeAggregationService::class)->getInitiativeDrillDown(
            $summaries->first()['id'],
            $client,
            FindingPillar::BusinessPerformance->value,
            1,
            20,
            [$posFinding->id],
            $user
        );

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $rawCommerceQueries = array_filter($queries, static function (array $q): bool {
            $sql = strtolower($q['query'] ?? '');
            return str_contains($sql, 'commerce_orders') || str_contains($sql, 'commerce_metrics');
        });

        $this->assertCount(1, $scorecards);
        $this->assertStringContainsString('€47,464.08', $scorecards[0]['formatted_actual']);
        $this->assertCount(1, $drillDown['accounts']);
        $this->assertEmpty($rawCommerceQueries, 'Raw commerce queries: ' . json_encode(array_values(array_column($rawCommerceQueries, 'query'))));
    }
}
