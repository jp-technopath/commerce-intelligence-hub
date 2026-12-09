<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\FindingCategory;
use App\Enums\FindingExecutionStatus;
use App\Enums\FindingOutcomeStatus;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\ImpactNature;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Filament\Resources\FindingResource\Pages\ListFindings;
use App\Filament\Widgets\BusinessInitiativesOverviewWidget;
use App\Jobs\EvaluateClientOpportunitiesJob;
use App\Models\BehavioralMetric;
use App\Models\Client;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceCustomerIdentityMapping;
use App\Models\CommerceCustomerPurchaseFact;
use App\Models\CommerceMetric;
use App\Models\CommerceOrder;
use App\Models\EmailMarketingMetric;
use App\Models\Finding;
use App\Models\Integration;
use App\Models\Recommendation;
use App\Models\RecommendationOutcome;
use App\Models\Role;
use App\Models\SyncLog;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Intelligence\AccountFindingIdentityAcceptanceValidator;
use App\Services\Intelligence\BusinessOpportunityEngine;
use App\Services\Intelligence\CanonicalCustomerIdentityDisplayService;
use App\Services\Intelligence\CustomerPurchaseAnalysisService;
use App\Services\Intelligence\DataQualification\FindingFreshnessService;
use App\Services\Intelligence\FindingDashboardCacheService;
use App\Services\Intelligence\InitiativeAggregationService;
use App\Services\Intelligence\OpportunityExplanationService;
use App\Services\Metrics\OrderQualificationPolicy;
use App\Services\Metrics\OrderQualificationResult;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class FindingsDashboardPerformanceAndSafeguardsTest extends TestCase
{
    use RefreshDatabase;

    protected Client $client;
    protected Integration $integration;
    protected User $superAdmin;
    protected User $scopedAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
        app(FindingDashboardCacheService::class)->flushRequestMemo();
        CanonicalCustomerIdentityDisplayService::clearCache();
        app(FindingFreshnessService::class)->flushCache();
        app(InitiativeAggregationService::class)->flushRequestCache();

        $this->client = Client::create([
            'name'              => 'PerfTest Commerce Co',
            'industry'          => 'B2B Industrial',
            'platform_type'     => 'Magento',
            'status'            => ClientStatus::Active,
            'currency'          => 'USD',
            'monitoring_config' => [
                'customer_identity' => [
                    'hmac_key' => bin2hex(random_bytes(16)),
                ],
            ],
        ]);

        $this->integration = Integration::create([
            'client_id'        => $this->client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status'           => IntegrationStatus::Active,
        ]);

        SyncLog::create([
            'integration_id' => $this->integration->id,
            'status'         => 'success',
            'started_at'     => now()->subHours(2),
            'completed_at'   => now()->subHours(1),
        ]);

        $this->superAdmin = User::factory()->create([
            'name'     => 'Super Admin',
            'email'    => 'superadmin@perftest.example',
            'is_admin' => true,
        ]);
        $superRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        UserRoleAssignment::create([
            'user_id'   => $this->superAdmin->id,
            'role_id'   => $superRole->id,
            'is_active' => true,
        ]);

        $this->scopedAdmin = User::factory()->create([
            'name'  => 'Client Admin',
            'email' => 'clientadmin@perftest.example',
        ]);
        $clientRole = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();
        UserRoleAssignment::create([
            'user_id'   => $this->scopedAdmin->id,
            'role_id'   => $clientRole->id,
            'client_id' => $this->client->id,
            'is_active' => true,
        ]);
    }

    public function test_financial_outcome_presentation_distinguishes_all_states_with_populated_outcomes_and_zero_n_plus_one(): void
    {
        // 1. Not yet measured (pending_execution on commercial opportunity)
        $unmeasured = $this->makeAccountFinding('h_unmeasured', 'not_yet_measured_co', [
            'status'         => FindingStatus::New->value,
            'outcome_status' => FindingOutcomeStatus::PendingExecution->value,
        ]);

        // 2. Not applicable (operational/technical finding)
        $operational = Finding::create([
            'client_id'        => $this->client->id,
            'finding_type'     => 'technical.script_error',
            'fingerprint'      => hash('sha256', 'tech_op_na'),
            'source_type'      => 'clarity',
            'source_id'        => 'technical.script_error',
            'finding_pillar'   => FindingPillar::TechnicalHealth->value,
            'finding_category' => FindingCategory::Technical->value,
            'severity'         => FindingSeverity::Medium->value,
            'status'           => FindingStatus::New->value,
            'outcome_status'   => FindingOutcomeStatus::PendingExecution->value,
            'title'            => 'Storefront Script Errors',
            'evidence_json'    => ['error_count' => 14, 'evaluated_at' => now()->toIso8601String()],
        ]);

        // 3. Missing evidence (marked outcome_measured with NO RecommendationOutcome row)
        $missingEvidence = $this->makeAccountFinding('h_missing', 'missing_ev', [
            'status'         => FindingStatus::Resolved->value,
            'outcome_status' => FindingOutcomeStatus::OutcomeMeasured->value,
        ]);

        // 4. Measured zero (populated RecommendationOutcome row with 0 orders / $0.00)
        $measuredZero = $this->makeAccountFinding('h_zero', 'measured_zero', [
            'status'         => FindingStatus::Resolved->value,
            'outcome_status' => FindingOutcomeStatus::NoOrdersObserved->value,
        ]);
        $recZero = Recommendation::create([
            'finding_id'          => $measuredZero->id,
            'recommendation_text' => 'Contact buyer',
            'priority'            => 1,
        ]);
        RecommendationOutcome::create([
            'recommendation_id'         => $recZero->id,
            'finding_id'                => $measuredZero->id,
            'implemented'               => true,
            'implemented_at'            => now()->subDays(31),
            'observed_revenue'          => 0.00,
            'actual_incremental_impact' => 0.00,
            'orders_count'              => 0,
            'is_zero_outcome'           => true,
            'attribution_method'        => 'before_after',
            'attribution_window_days'   => 30,
        ]);

        // 5. Measured positive with modeled incremental lift (NOT causally verified)
        $modeledPositive = $this->makeAccountFinding('h_modeled', 'modeled_positive', [
            'status'         => FindingStatus::Resolved->value,
            'outcome_status' => FindingOutcomeStatus::OutcomeMeasured->value,
        ]);
        $recModeled = Recommendation::create([
            'finding_id'          => $modeledPositive->id,
            'recommendation_text' => 'Winback outreach',
            'priority'            => 1,
        ]);
        RecommendationOutcome::create([
            'recommendation_id'         => $recModeled->id,
            'finding_id'                => $modeledPositive->id,
            'implemented'               => true,
            'implemented_at'            => now()->subDays(35),
            'observed_revenue'          => 4250.00,
            'actual_incremental_impact' => 1200.00,
            'orders_count'              => 2,
            'is_zero_outcome'           => false,
            'attribution_method'        => 'before_after',
            'verified_at'               => null,
            'attribution_window_days'   => 30,
        ]);

        // 6. Causally verified recovery
        $causalPositive = $this->makeAccountFinding('h_causal', 'causal_positive', [
            'status'         => FindingStatus::Resolved->value,
            'outcome_status' => FindingOutcomeStatus::OutcomeMeasured->value,
        ]);
        $recCausal = Recommendation::create([
            'finding_id'          => $causalPositive->id,
            'recommendation_text' => 'Holdout test outreach',
            'priority'            => 1,
        ]);
        RecommendationOutcome::create([
            'recommendation_id'         => $recCausal->id,
            'finding_id'                => $causalPositive->id,
            'implemented'               => true,
            'implemented_at'            => now()->subDays(35),
            'observed_revenue'          => 7500.00,
            'actual_incremental_impact' => 3100.00,
            'orders_count'              => 3,
            'is_zero_outcome'           => false,
            'attribution_method'        => 'causal_holdout',
            'verified_at'               => now()->subDay(),
            'attribution_window_days'   => 30,
        ]);

        /** @var OpportunityExplanationService $exp */
        $exp = app(OpportunityExplanationService::class);
        $findings = Finding::with(['outcomes', 'client'])->where('client_id', $this->client->id)->get()->keyBy('id');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $pUnmeasured = $exp->buildOutcomePresentation($findings[$unmeasured->id]);
        $pOperational = $exp->buildOutcomePresentation($findings[$operational->id]);
        $pMissing = $exp->buildOutcomePresentation($findings[$missingEvidence->id]);
        $pZero = $exp->buildOutcomePresentation($findings[$measuredZero->id]);
        $pModeled = $exp->buildOutcomePresentation($findings[$modeledPositive->id]);
        $pCausal = $exp->buildOutcomePresentation($findings[$causalPositive->id]);

        // Also assert model helpers use eager-loaded outcomes cleanly (0 outcome queries!)
        $this->assertNull($findings[$unmeasured->id]->getMeasuredObservedPostActionRevenue());
        $this->assertNull($findings[$missingEvidence->id]->getMeasuredObservedPostActionRevenue());
        $this->assertSame(0.0, $findings[$measuredZero->id]->getMeasuredObservedPostActionRevenue());
        $this->assertSame(4250.0, $findings[$modeledPositive->id]->getMeasuredObservedPostActionRevenue());
        $this->assertFalse($findings[$modeledPositive->id]->hasCausallyVerifiedRecovery());
        $this->assertTrue($findings[$causalPositive->id]->hasCausallyVerifiedRecovery());

        $outcomeQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'recommendation_outcomes'))
            ->count();
        DB::disableQueryLog();
        $this->assertSame(0, $outcomeQueries, 'Eager-loaded RecommendationOutcome presentation triggered N+1 queries.');

        $this->assertSame('not_yet_measured', $pUnmeasured['state']);
        $this->assertNull($pUnmeasured['observed_revenue']);

        $this->assertSame('not_applicable', $pOperational['state']);
        $this->assertNull($pOperational['observed_revenue']);

        $this->assertSame('missing_evidence', $pMissing['state']);
        $this->assertNull($pMissing['observed_revenue']);
        $this->assertFalse($pMissing['is_measured']);

        $this->assertSame('measured_zero', $pZero['state']);
        $this->assertSame(0.0, $pZero['observed_revenue']);
        $this->assertTrue($pZero['is_measured']);

        $this->assertSame('measured_positive', $pModeled['state']);
        $this->assertSame(4250.0, $pModeled['observed_revenue']);
        $this->assertSame(1200.0, $pModeled['modeled_lift']);
        $this->assertFalse($pModeled['is_causally_verified']);
        $this->assertSame('modeled_incremental_lift', $pModeled['verification_tier']);

        $this->assertSame('measured_positive', $pCausal['state']);
        $this->assertSame(7500.0, $pCausal['observed_revenue']);
        $this->assertSame(3100.0, $pCausal['modeled_lift']);
        $this->assertTrue($pCausal['is_causally_verified']);
        $this->assertSame('causally_verified', $pCausal['verification_tier']);
    }

    public function test_identity_parity_and_winback_summary_across_registered_guest_aliases_and_conflicting_contacts(): void
    {
        // Registered account with legacy hash alias + multi-contact conflict
        $legacyHash = hash('sha256', 'legacy_acme_' . uniqid());
        $currentHash = hash('sha256', 'curr_acme_' . uniqid());
        $canId = "client_{$this->client->id}:cid_8801";

        CommerceCustomerIdentityMapping::create([
            'client_id'            => $this->client->id,
            'identity_type'        => 'source_identity_hash',
            'identity_value'       => $legacyHash,
            'canonical_account_id' => $canId,
            'is_active'            => true,
        ]);
        CommerceCustomerIdentityMapping::create([
            'client_id'            => $this->client->id,
            'identity_type'        => 'source_identity_hash',
            'identity_value'       => $currentHash,
            'canonical_account_id' => $canId,
            'is_active'            => true,
        ]);

        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->client->id,
            'customer_identity_hash'     => $currentHash,
            'canonical_account_id'       => $canId,
            'customer_id'                => '8801',
            'customer_email'             => 'newbuyer@acme-ind.example',
            'customer_name'              => 'Jordan New',
            'company_name'               => 'Acme Industrial Co',
            'first_valid_order_at'       => now()->subDays(450),
            'latest_valid_order_at'      => now()->subDays(220),
            'lifetime_valid_order_count' => 4,
            'lifetime_net_revenue'       => 8400.00,
            'is_registered_customer'     => true,
        ]);

        // Historical conflicting orders (older Alice + newer Jordan) linked via alias & canonical_account_id
        foreach ([
            ['hash' => $legacyHash, 'days' => 450, 'amt' => 1400.00, 'name' => 'Alice Old', 'email' => 'alice@acme-ind.example', 'inc' => 'SO-1001'],
            ['hash' => $legacyHash, 'days' => 380, 'amt' => 2000.00, 'name' => 'Alice Old', 'email' => 'alice@acme-ind.example', 'inc' => 'SO-1002'],
            ['hash' => $currentHash, 'days' => 290, 'amt' => 2500.00, 'name' => 'Jordan New', 'email' => 'newbuyer@acme-ind.example', 'inc' => 'SO-1003'],
            ['hash' => $currentHash, 'days' => 220, 'amt' => 2500.00, 'name' => 'Jordan New', 'email' => 'newbuyer@acme-ind.example', 'inc' => 'SO-1004'],
        ] as $idx => $spec) {
            CommerceOrder::create([
                'client_id'              => $this->client->id,
                'integration_id'         => $this->integration->id,
                'source'                 => 'adobe_commerce',
                'source_order_id'        => '880' . $idx,
                'source_increment_id'    => $spec['inc'],
                'registered_customer_id' => '8801',
                'customer_identity_hash' => $spec['hash'],
                'canonical_account_id'   => $canId,
                'customer_email'         => $spec['email'],
                'customer_name'          => $spec['name'],
                'company_name'           => 'Acme Industrial Co',
                'order_status'           => 'complete',
                'order_date'             => now()->subDays($spec['days']),
                'gross_revenue'          => $spec['amt'],
                'net_revenue'            => $spec['amt'],
                'currency'               => 'USD',
                'is_valid'               => true,
            ]);
        }

        // Guest purchasing account
        $guestHash = hash('sha256', 'guest_cafe_' . uniqid());
        $guestCan = "client_{$this->client->id}:guest_" . substr($guestHash, 0, 12);
        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->client->id,
            'customer_identity_hash'     => $guestHash,
            'canonical_account_id'       => $guestCan,
            'customer_email'             => 'guest.buyer@cornercafe.example',
            'first_valid_order_at'       => now()->subDays(320),
            'latest_valid_order_at'      => now()->subDays(210),
            'lifetime_valid_order_count' => 2,
            'lifetime_net_revenue'       => 1650.00,
            'is_registered_customer'     => false,
        ]);
        CommerceOrder::create([
            'client_id'              => $this->client->id,
            'integration_id'         => $this->integration->id,
            'source'                 => 'adobe_commerce',
            'source_order_id'        => '9901',
            'source_increment_id'    => 'SO-9901',
            'customer_identity_hash' => $guestHash,
            'canonical_account_id'   => $guestCan,
            'customer_email'         => 'guest.buyer@cornercafe.example',
            'order_status'           => 'complete',
            'order_date'             => now()->subDays(210),
            'gross_revenue'          => 1650.00,
            'net_revenue'            => 1650.00,
            'currency'               => 'USD',
            'is_valid'               => true,
        ]);

        $regFinding = $this->makeAccountFinding($legacyHash, 'reg_legacy', [
            'title' => "Winback Opportunity: Registered Account #{$legacyHash}",
        ]);
        $guestFinding = $this->makeAccountFinding($guestHash, 'guest_acc', [
            'title' => "Winback Opportunity: Guest Account #{$guestHash}",
        ]);

        Auth::login($this->scopedAdmin);

        /** @var CanonicalCustomerIdentityDisplayService $displaySvc */
        $displaySvc = app(CanonicalCustomerIdentityDisplayService::class);
        $batch = $displaySvc->resolveBatchForFindings($this->client->id, collect([$regFinding, $guestFinding]), $this->scopedAdmin);

        // Compare precomputed winback_order_summary against direct CustomerPurchaseAnalysisService
        $directSummaries = app(CustomerPurchaseAnalysisService::class)->getWinbackOrderSummariesForHashes(
            $this->client->id,
            [$legacyHash, $guestHash],
            [$legacyHash => $canId, $guestHash => $guestCan]
        );

        $this->assertSame('Acme Industrial Co (Jordan New)', $batch[$regFinding->id]['primary_name']);
        $this->assertSame('8801', $batch[$regFinding->id]['customer_id']);
        $this->assertSame('newbuyer@acme-ind.example', $batch[$regFinding->id]['customer_email']);
        $this->assertTrue($batch[$regFinding->id]['has_conflicting_contacts']);
        $this->assertCount(2, $batch[$regFinding->id]['historical_contacts']);
        $this->assertSame('SO-1004', $batch[$regFinding->id]['latest_order_increment_id']);
        $this->assertSame($directSummaries[$legacyHash], $batch[$regFinding->id]['winback_order_summary']);

        $this->assertTrue($batch[$guestFinding->id]['is_guest_account']);
        $this->assertSame('guest.buyer@cornercafe.example', $batch[$guestFinding->id]['customer_email']);
        $this->assertSame('SO-9901', $batch[$guestFinding->id]['latest_order_increment_id']);
        $this->assertSame($directSummaries[$guestHash], $batch[$guestFinding->id]['winback_order_summary']);

        // Acceptance gate passes cleanly on portfolio
        $validator = app(AccountFindingIdentityAcceptanceValidator::class)->validateOpenPortfolio([$this->client->id]);
        $this->assertTrue($validator['passed']);
        $this->assertSame(0, $validator['anonymous_primary_count']);

        // Refreshing an existing finding never regresses to anonymous placeholder title
        $engine = app(BusinessOpportunityEngine::class);
        $ref = new \ReflectionMethod($engine, 'refreshExistingFinding');
        $ref->setAccessible(true);
        $dto = new \App\Services\Intelligence\DTOs\OpportunityFindingData(
            detectorKey: 'opportunity.long_term_winback',
            title: 'Winback Opportunity: Registered Account #' . substr($legacyHash, 0, 8),
            description: 'Account #' . substr($legacyHash, 0, 8) . ' inactive.',
            pillar: FindingPillar::GrowthOpportunity,
            category: FindingCategory::Revenue,
            severity: FindingSeverity::Medium,
            confidenceScore: 85.0,
            priorityScore: 88.0,
            targetRole: 'sales',
            accountIdentityHash: $legacyHash,
            accountLabel: 'Registered Account #' . substr($legacyHash, 0, 8),
            identityConfidence: 'verified_account',
            estimatedRevenueImpact: 500.00,
            impactNature: ImpactNature::HistoricalPurchasingEpisodeBenchmark->value,
            impactAssumptions: ['detector_version' => '2.1.0-method-d'],
            evidence: [
                'account_hash'             => $legacyHash,
                'canonical_account_id'     => $canId,
                'days_since_last_purchase' => 220,
                'median_interval_days'     => 70,
                'cadence_threshold_days'   => 180,
                'effective_min_dormancy'   => 180,
                'days_overdue'             => 40,
                'detector_version'         => '2.1.0-method-d',
                'evaluated_at'             => now()->toIso8601String(),
            ],
            metadata: ['detector_key' => 'opportunity.long_term_winback'],
            recommendedAction: 'Reach out to primary buyer.'
        );
        $ref->invoke($engine, $regFinding, $dto, $canId, now());
        $regFinding->refresh();
        $this->assertStringContainsString('Acme Industrial Co', $regFinding->title);
    }

    public function test_zero_read_time_analytical_calculations_and_revalidation_and_backfill_safety(): void
    {
        // Seed current telemetry + GA4 sync so $withFlatKeys is fresh without reading metrics at render time
        $ga4Int = Integration::create([
            'client_id'        => $this->client->id,
            'integration_type' => IntegrationType::GA4,
            'status'           => IntegrationStatus::Active,
        ]);
        SyncLog::create([
            'integration_id' => $ga4Int->id,
            'status'         => 'success',
            'started_at'     => now()->subHours(2),
            'completed_at'   => now()->subHour(),
        ]);
        CommerceMetric::create([
            'client_id' => $this->client->id,
            'source'    => 'ga4',
            'date'      => now()->subDay()->toDateString(),
            'revenue'   => 10000.00,
            'orders'    => 40,
        ]);
        CommerceMetric::create([
            'client_id' => $this->client->id,
            'source'    => 'adobe_commerce',
            'date'      => now()->subDay()->toDateString(),
            'revenue'   => 11500.00,
            'orders'    => 40,
        ]);

        // Operational platform_variance finding WITH flat keys vs missing diagnostics
        $withFlatKeys = Finding::create([
            'client_id'        => $this->client->id,
            'finding_type'     => 'attribution.platform_variance',
            'fingerprint'      => hash('sha256', 'op_flat_' . uniqid()),
            'source_type'      => 'change_detection',
            'source_id'        => 'attribution.platform_variance',
            'finding_pillar'   => FindingPillar::TechnicalHealth->value,
            'finding_category' => FindingCategory::Revenue->value,
            'severity'         => FindingSeverity::Medium->value,
            'status'           => FindingStatus::New->value,
            'title'            => 'GA4 vs Commerce variance',
            'evidence_json'    => [
                'variance_pct'        => 22.0,
                'variance_amount'     => 1500.0,
                'adobe_valid_count'   => 40,
                'matched_valid_count' => 32,
                'missing_in_ga4_count'=> 8,
                'evaluated_at'        => now()->toIso8601String(),
                'source_window_start' => now()->subDays(30)->toDateString(),
                'source_window_end'   => now()->subDay()->toDateString(),
            ],
        ]);

        // Historical conversion finding missing conversion_diagnostics and having NO analytics_metrics rows
        $missingHistoricalCvr = Finding::create([
            'client_id'        => $this->client->id,
            'finding_type'     => 'conversion_rate_drop',
            'fingerprint'      => hash('sha256', 'op_missing_cvr_' . uniqid()),
            'source_type'      => 'change_detection',
            'source_id'        => 'ga4_conversion_rate_decline_30d',
            'finding_pillar'   => FindingPillar::BusinessRisk->value,
            'finding_category' => FindingCategory::Conversion->value,
            'severity'         => FindingSeverity::High->value,
            'status'           => FindingStatus::New->value,
            'title'            => 'Conversion Rate Decline',
            'metadata_json'    => ['difference_pct' => -20.0, 'period_days' => 30, 'metric_a' => ['value' => 1.5]],
            'evidence_json'    => ['evaluated_at' => now()->subDays(15)->toIso8601String()],
        ]);

        Auth::login($this->scopedAdmin);

        /** @var InitiativeAggregationService $agg */
        $agg = app(InitiativeAggregationService::class);
        $agg->flushRequestCache();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $summaries = $agg->getInitiativeSummaries($this->client, null, $this->scopedAdmin);
        $full = $agg->getInitiatives($this->client, null, $this->scopedAdmin);
        $detail = $agg->getFindingExpandedDetails($missingHistoricalCvr->id, $this->scopedAdmin);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Zero RevenueReconciler / MetricsDiagnosticService full-window analytical queries during read path
        foreach ($queries as $q) {
            $sql = strtolower($q['query']);
            $this->assertStringNotContainsString('between ? and ?', $sql);
        }

        // Missing historical diagnostics must flag requires_revalidation = true (never fabricate present-day data)
        $cvrAccount = $full->flatMap(fn ($i) => $i['accounts'])->firstWhere('finding_id', $missingHistoricalCvr->id);
        $this->assertTrue($cvrAccount['requires_revalidation']);
        $this->assertTrue($detail['requires_revalidation']);

        // Flat keys mapped in memory without querying metrics
        $varAccount = $full->flatMap(fn ($i) => $i['accounts'])->firstWhere('finding_id', $withFlatKeys->id);
        $this->assertFalse($varAccount['requires_revalidation']);

        // Test idempotent, non-destructive backfill command: maps flat keys & marks unrecoverable finding for revalidation
        $exit = Artisan::call('forge:backfill-operational-diagnostics', ['--client_id' => $this->client->id]);
        $this->assertSame(0, $exit);

        $withFlatKeys->refresh();
        $missingHistoricalCvr->refresh();
        $this->assertSame(40, $withFlatKeys->evidence_json['reconciliation_summary']['adobe_valid_count']);
        $this->assertTrue($missingHistoricalCvr->evidence_json['requires_revalidation']);

        // Second run is 100% idempotent
        Artisan::call('forge:backfill-operational-diagnostics', ['--client_id' => $this->client->id]);
        $this->assertStringContainsString('total_updates=0', Artisan::output());
    }

    public function test_paginated_drilldown_and_on_demand_expansion(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $hash = hash('sha256', "page_acc_{$i}");
            CommerceCustomerPurchaseFact::create([
                'client_id'                  => $this->client->id,
                'customer_identity_hash'     => $hash,
                'canonical_account_id'       => "client_{$this->client->id}:cid_{$i}",
                'customer_id'                => (string) (5000 + $i),
                'customer_email'             => "buyer{$i}@pagetest.example",
                'company_name'               => "Paginated Co {$i}",
                'first_valid_order_at'       => now()->subDays(400),
                'latest_valid_order_at'      => now()->subDays(220),
                'lifetime_valid_order_count' => 3,
                'lifetime_net_revenue'       => 1500.00,
                'is_registered_customer'     => true,
            ]);
            $this->makeAccountFinding($hash, "paginated_{$i}", [
                'priority_score' => 100 - $i,
                'estimated_revenue_impact' => 500.00,
            ]);
        }

        $this->actingAs($this->scopedAdmin);
        $initId = "init_{$this->client->id}_enterprise-winback-campaign";

        $component = Livewire::test(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => $this->client->id])
            ->call('openDrillDown', $initId);

        $page1 = $component->instance()->selectedInitiative;
        $this->assertCount(20, $page1['accounts']);
        $this->assertSame(1, $page1['pagination']['current_page']);
        $this->assertSame(2, $page1['pagination']['total_pages']);
        $this->assertSame(25, $page1['pagination']['total_items']);
        $this->assertSame(12500.0, $page1['primary_financial_value']);
        $this->assertNull($page1['accounts'][0]['expandable_details']);

        $firstFindingId = $page1['accounts'][0]['finding_id'];
        $component->call('toggleExpandFinding', $firstFindingId);
        $expanded = $component->instance()->selectedInitiative;
        $this->assertIsArray($expanded['accounts'][0]['expandable_details']);
        $this->assertNull($expanded['accounts'][1]['expandable_details']);

        $component->call('gotoDrillDownPage', 2);
        $page2 = $component->instance()->selectedInitiative;
        $this->assertCount(5, $page2['accounts']);
        $this->assertSame(2, $page2['pagination']['current_page']);
        $this->assertSame(12500.0, $page2['primary_financial_value']);
    }

    public function test_cache_revalidates_revoked_permissions_catches_raw_db_writes_ages_with_clock_and_contains_zero_pii(): void
    {
        $secretEmail = 'confidential.buyer@secretvip.example';
        $secretCompany = 'TopSecret Defense Supply LLC';
        $hash = hash('sha256', 'pii_guard_' . uniqid());
        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->client->id,
            'customer_identity_hash'     => $hash,
            'canonical_account_id'       => "client_{$this->client->id}:cid_777",
            'customer_id'                => '777',
            'customer_email'             => $secretEmail,
            'customer_name'              => 'Secret Buyer',
            'company_name'               => $secretCompany,
            'first_valid_order_at'       => now()->subDays(400),
            'latest_valid_order_at'      => now()->subDays(220),
            'lifetime_valid_order_count' => 3,
            'lifetime_net_revenue'       => 6000.00,
            'is_registered_customer'     => true,
        ]);

        $finding = $this->makeAccountFinding($hash, 'cache_pii_test', [
            'status'         => FindingStatus::New->value,
            'priority_score' => 92,
        ]);

        // Also add a Clarity script error finding + telemetry to verify dynamic clock-aging freshness with 0 DB writes
        $clarityInt = Integration::create([
            'client_id'        => $this->client->id,
            'integration_type' => IntegrationType::Clarity,
            'status'           => IntegrationStatus::Active,
        ]);
        SyncLog::create([
            'integration_id' => $clarityInt->id,
            'status'         => 'success',
            'started_at'     => now()->subHours(2),
            'completed_at'   => now()->subHour(),
        ]);
        BehavioralMetric::create([
            'client_id'      => $this->client->id,
            'date'           => now()->subDay()->toDateString(),
            'total_sessions' => 500,
            'script_errors'  => 10,
        ]);
        Finding::create([
            'client_id'        => $this->client->id,
            'finding_type'     => 'technical.script_error',
            'fingerprint'      => hash('sha256', 'clock_aging_op'),
            'source_type'      => 'clarity',
            'source_id'        => 'technical.script_error',
            'finding_pillar'   => FindingPillar::TechnicalHealth->value,
            'finding_category' => FindingCategory::Technical->value,
            'severity'         => FindingSeverity::Medium->value,
            'status'           => FindingStatus::New->value,
            'title'            => 'Clarity Script Health',
            'evidence_json'    => [
                'error_count'        => 10,
                'source_window_start'=> now()->subDays(3)->toDateString(),
                'source_window_end'  => now()->subDay()->toDateString(),
                'evaluated_at'       => now()->toIso8601String(),
            ],
        ]);

        $this->actingAs($this->scopedAdmin);

        /** @var FindingDashboardCacheService $cacheService */
        $cacheService = app(FindingDashboardCacheService::class);
        $warmSummaries = $cacheService->getInitiativeSummaries($this->client, null, $this->scopedAdmin);
        $this->assertSame(1, $warmSummaries->firstWhere('strategic_goal', 'Enterprise Winback Campaign')['review_progress']['awaiting_review']);

        // 1. Assert ZERO PII stored in Livewire snapshot or cached arrays
        $lw = Livewire::test(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => $this->client->id]);
        $snapshotJson = json_encode($lw->snapshot);
        $this->assertStringNotContainsString($secretEmail, $snapshotJson);
        $this->assertStringNotContainsString($secretCompany, $snapshotJson);
        $serializedWarm = json_encode($warmSummaries->all());
        $this->assertStringNotContainsString($secretEmail, $serializedWarm);
        $this->assertStringNotContainsString($secretCompany, $serializedWarm);

        // 2. Raw DB::table() update (bypassing Eloquent observers!) immediately invalidates via SQL watermark
        DB::table('findings')->where('id', $finding->id)->update(['status' => FindingStatus::Approved->value]);
        $cacheService->flushRequestMemo();
        $afterRawUpdate = $cacheService->getInitiativeSummaries($this->client, null, $this->scopedAdmin);
        $winbackAfter = $afterRawUpdate->firstWhere('strategic_goal', 'Enterprise Winback Campaign');
        $this->assertSame(0, $winbackAfter['review_progress']['awaiting_review']);
        $this->assertSame(1, $winbackAfter['review_progress']['approved_or_assigned']);

        // 3. Dynamic clock aging: advance 10 days with ZERO DB writes -> operational finding becomes stale
        Carbon::setTestNow(now()->addDays(10));
        $cacheService->flushRequestMemo();
        $appAged = app(FindingFreshnessService::class);
        $appAged->flushCache();
        $agedSummaries = $cacheService->getInitiativeSummaries($this->client, null, $this->scopedAdmin);
        $techInit = $agedSummaries->firstWhere('pillar', 'technical_health');
        $this->assertSame(1, $techInit['stale_findings_count']);
        Carbon::setTestNow();

        // 4. Immediate permission revocation via raw DB::table() delete blocks subsequent cache read immediately
        DB::table('user_role_assignments')->where('user_id', $this->scopedAdmin->id)->delete();
        $cacheService->flushRequestMemo();

        $this->expectException(AuthorizationException::class);
        $cacheService->getInitiativeSummaries($this->client, null, $this->scopedAdmin);
    }

    public function test_paypal_unverified_settlement_remains_qualified_and_business_objectives_metadata_supported(): void
    {
        // Verify PayPal settlement-unverified orders stay qualified under OrderQualificationPolicy
        $payPalClient = Client::create([
            'name'              => 'PayPal Policy Client',
            'status'            => ClientStatus::Active,
            'monitoring_config' => [
                'order_settings' => [
                    'eligible_statuses'               => ['complete', 'processing', 'confirmed'],
                    'settlement_unverified_workflows' => [
                        'enabled'          => true,
                        'payment_methods'  => ['paypal_express'],
                        'allowed_statuses' => ['complete', 'processing', 'confirmed', 'paid_in_full'],
                        'allowed_states'   => ['processing', 'complete'],
                    ],
                ],
            ],
        ]);
        $policy = app(OrderQualificationPolicy::class);
        $result = $policy->evaluate([
            'created_at'          => '2026-12-01 12:00:00',
            'state'               => 'processing',
            'status'              => 'paid_in_full',
            'base_grand_total'    => 925.00,
            'base_total_invoiced' => 0.0,
            'base_total_paid'     => 0.0,
            'payment'             => [
                'method'                 => 'paypal_express',
                'base_amount_authorized' => 925.00,
            ],
            'items'               => [
                ['sku' => 'SKU-PP', 'qty_ordered' => 1, 'qty_shipped' => 1],
            ],
        ], $payPalClient);
        $this->assertTrue($result->isValid);
        $this->assertSame(OrderQualificationResult::CLASS_QUALIFIED_SETTLEMENT_UNVERIFIED, $result->classification);

        // Verify persisted Business Objectives strategic_goal groups cleanly with 0 extra queries
        Finding::create([
            'client_id'                => $this->client->id,
            'finding_type'             => 'objective.milestone_hit',
            'fingerprint'              => hash('sha256', 'bo_json_goal_test'),
            'source_type'              => 'json_objective',
            'source_id'                => 'objective.q4_gross_margin',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Revenue->value,
            'severity'                 => FindingSeverity::Low->value,
            'status'                   => FindingStatus::New->value,
            'estimated_revenue_impact' => 15000.00,
            'impact_nature'            => ImpactNature::DirectionalOpportunity->value,
            'title'                    => 'Q4 Margin Threshold Exceeded',
            'metadata_json'            => [
                'strategic_goal'   => 'Q4 Contractual Margin Target',
                'objective_status' => 'ahead_of_pace',
            ],
            'evidence_json'            => ['evaluated_at' => now()->toIso8601String()],
        ]);

        Auth::login($this->superAdmin);
        $summaries = app(InitiativeAggregationService::class)->getInitiativeSummaries($this->client, null, $this->superAdmin);
        $objInit = $summaries->firstWhere('strategic_goal', 'Q4 Contractual Margin Target');
        $this->assertNotNull($objInit);
        $this->assertSame(15000.0, $objInit['primary_financial_value']);
    }

    public function test_same_timestamp_updates_across_findings_outcomes_configs_and_synclogs_invalidate_immediately(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        try {
            $hash = hash('sha256', 'same_ts_' . uniqid());
            CommerceCustomerPurchaseFact::create([
                'client_id'                  => $this->client->id,
                'customer_identity_hash'     => $hash,
                'canonical_account_id'       => "client_{$this->client->id}:cid_888",
                'customer_id'                => '888',
                'customer_email'             => 'samets@example.com',
                'customer_name'              => 'Same TS Buyer',
                'company_name'               => 'Same TS Corp',
                'first_valid_order_at'       => now()->subDays(400),
                'latest_valid_order_at'      => now()->subDays(220),
                'lifetime_valid_order_count' => 3,
                'lifetime_net_revenue'       => 3000.00,
                'is_registered_customer'     => true,
            ]);

            $finding = $this->makeAccountFinding($hash, 'same_ts', [
                'status'           => FindingStatus::Resolved->value,
                'outcome_status'   => FindingOutcomeStatus::OutcomeMeasured->value,
                'severity'         => FindingSeverity::Medium->value,
                'confidence_score' => 0.70,
                'priority_score'   => 80,
            ]);

            $rec = Recommendation::create([
                'finding_id'          => $finding->id,
                'recommendation_text' => 'Same-second outcome test',
                'priority'            => 'high',
                'estimated_impact'    => 500.00,
            ]);
            $outcome = RecommendationOutcome::create([
                'recommendation_id' => $rec->id,
                'finding_id'        => $finding->id,
                'implemented'       => true,
                'implemented_at'    => now()->subDay(),
                'observed_revenue'  => 100.00,
                'verified_at'       => now(),
            ]);

            $syncLog = SyncLog::create([
                'integration_id' => $this->integration->id,
                'status'         => 'running',
                'started_at'     => now(),
            ]);

            /** @var FindingDashboardCacheService $cacheService */
            $cacheService = app(FindingDashboardCacheService::class);
            $this->actingAs($this->superAdmin);

            // Warm initial cache at 12:00:00
            $s1 = $cacheService->getInitiativeSummaries($this->client, null, $this->superAdmin);
            $this->assertSame(100.0, $s1->firstWhere('strategic_goal', 'Enterprise Winback Campaign')['measured_outcome_summary']['value']);

            $refMethod = new \ReflectionMethod($cacheService, 'fetchScopeWatermark');
            $refMethod->setAccessible(true);
            $wmBefore = $refMethod->invoke($cacheService, [$this->client->id]);

            // 1. Same-timestamp raw Finding field update (severity + confidence_score) changes watermark immediately
            DB::table('findings')->where('id', $finding->id)->update([
                'severity'         => FindingSeverity::Critical->value,
                'confidence_score' => 0.99,
            ]);
            $wmAfterFinding = $refMethod->invoke($cacheService, [$this->client->id]);
            $this->assertNotSame($wmBefore, $wmAfterFinding);

            // 2. Same-timestamp RecommendationOutcome update
            $outcome->update(['observed_revenue' => 450.00]);
            $cacheService->flushRequestMemo();
            $s3 = $cacheService->getInitiativeSummaries($this->client, null, $this->superAdmin);
            $this->assertSame(450.0, $s3->firstWhere('strategic_goal', 'Enterprise Winback Campaign')['measured_outcome_summary']['value']);

            // 3. Same-timestamp SyncLog in-place completion update via raw DB::table()
            DB::table('sync_logs')->where('id', $syncLog->id)->update([
                'status'       => 'completed',
                'completed_at' => now()->toDateTimeString(),
            ]);
            $wmAfterSync = $refMethod->invoke($cacheService, [$this->client->id]);
            DB::table('sync_logs')->where('id', $syncLog->id)->update(['status' => 'failed']);
            $wmAfterFail = $refMethod->invoke($cacheService, [$this->client->id]);
            $this->assertNotSame($wmAfterSync, $wmAfterFail);

            // 4. Same-timestamp ClientFindingConfiguration change invalidates via model listener
            $verBefore = Cache::get("forge:findings_cache_ver:c{$this->client->id}");
            ClientFindingConfiguration::create([
                'client_id'          => $this->client->id,
                'version'            => 1,
                'configuration_json' => ['rules' => []],
                'status'             => ClientFindingConfiguration::STATUS_ACTIVE,
            ]);
            $verAfter = Cache::get("forge:findings_cache_ver:c{$this->client->id}");
            $this->assertNotSame($verBefore, $verAfter);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_concurrent_read_compute_write_race_guard_prevents_stale_cache_overwrite(): void
    {
        $hash = hash('sha256', 'race_guard_' . uniqid());
        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->client->id,
            'customer_identity_hash'     => $hash,
            'canonical_account_id'       => "client_{$this->client->id}:cid_901",
            'customer_id'                => '901',
            'customer_email'             => 'race@example.com',
            'customer_name'              => 'Race Buyer',
            'first_valid_order_at'       => now()->subDays(400),
            'latest_valid_order_at'      => now()->subDays(220),
            'lifetime_valid_order_count' => 3,
            'lifetime_net_revenue'       => 2000.00,
            'is_registered_customer'     => true,
        ]);

        $finding = $this->makeAccountFinding($hash, 'race_guard', [
            'estimated_revenue_impact' => 500.00,
        ]);

        // Inject an aggregation service wrapper that simulates a concurrent mutation mid-compute
        $realAgg = app(InitiativeAggregationService::class);
        $racyAgg = new class ($realAgg, $finding->id, $this->client->id) extends InitiativeAggregationService {
            public bool $simulatedRace = false;

            public function __construct(
                private InitiativeAggregationService $inner,
                private int $findingId,
                private int $clientId
            ) {}

            public function getInitiativeSummaries(?Client $client = null, ?string $pillarFilter = null, ?User $actor = null): \Illuminate\Support\Collection
            {
                $result = $this->inner->getInitiativeSummaries($client, $pillarFilter, $actor);
                if (! $this->simulatedRace) {
                    $this->simulatedRace = true;
                    // Simulate another worker mutating the finding & invalidating the client mid-compute!
                    DB::table('findings')->where('id', $this->findingId)->update([
                        'estimated_revenue_impact' => 9999.00,
                    ]);
                    app(FindingDashboardCacheService::class)->invalidateForClient($this->clientId);
                }

                return $result;
            }
        };

        $cacheService = new FindingDashboardCacheService($racyAgg);
        $this->actingAs($this->superAdmin);

        // First read sees pre-race computed 500.00, BUT compare-and-verify MUST refuse to store that stale key
        $first = $cacheService->getInitiativeSummaries($this->client, null, $this->superAdmin);
        $this->assertSame(500.0, $first->firstWhere('strategic_goal', 'Enterprise Winback Campaign')['primary_financial_value']);

        // Second read must NOT get stale cached 500.00 — it must see the committed 9999.00 value
        $cacheService->flushRequestMemo();
        $second = $cacheService->getInitiativeSummaries($this->client, null, $this->superAdmin);
        $this->assertSame(9999.0, $second->firstWhere('strategic_goal', 'Enterprise Winback Campaign')['primary_financial_value']);
    }

    public function test_single_tenant_invalidation_isolation_bulk_jobs_and_artisan_preserve_unrelated_caches(): void
    {
        $clientB = Client::create([
            'name'          => 'Tenant B Isolation Co',
            'status'        => ClientStatus::Active,
            'platform_type' => 'Magento',
            'currency'      => 'EUR',
        ]);

        $hashA = hash('sha256', 'iso_a_' . uniqid());
        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->client->id,
            'customer_identity_hash'     => $hashA,
            'canonical_account_id'       => "client_{$this->client->id}:cid_11",
            'customer_id'                => '11',
            'customer_email'             => 'a@example.com',
            'customer_name'              => 'Tenant A Buyer',
            'first_valid_order_at'       => now()->subDays(400),
            'latest_valid_order_at'      => now()->subDays(220),
            'lifetime_valid_order_count' => 3,
            'lifetime_net_revenue'       => 2000.00,
            'is_registered_customer'     => true,
        ]);
        $findingA = $this->makeAccountFinding($hashA, 'iso_a');

        $hashB = hash('sha256', 'iso_b_' . uniqid());
        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $clientB->id,
            'customer_identity_hash'     => $hashB,
            'canonical_account_id'       => "client_{$clientB->id}:cid_22",
            'customer_id'                => '22',
            'customer_email'             => 'b@example.com',
            'customer_name'              => 'Tenant B Buyer',
            'first_valid_order_at'       => now()->subDays(400),
            'latest_valid_order_at'      => now()->subDays(220),
            'lifetime_valid_order_count' => 3,
            'lifetime_net_revenue'       => 2000.00,
            'is_registered_customer'     => true,
        ]);
        Finding::create([
            'client_id'                => $clientB->id,
            'finding_type'             => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'iso_b_fp_' . uniqid()),
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.long_term_winback',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Revenue->value,
            'severity'                 => FindingSeverity::Medium->value,
            'status'                   => FindingStatus::New->value,
            'account_identity_hash'    => $hashB,
            'estimated_revenue_impact' => 750.00,
            'impact_nature'            => ImpactNature::HistoricalPurchasingEpisodeBenchmark->value,
            'title'                    => 'Winback Opportunity: Tenant B',
        ]);

        // Unrelated app cache token that MUST NOT be wiped by targeted invalidation
        Cache::forever('adobe_token:3', 'precious_oauth_token');

        /** @var FindingDashboardCacheService $cacheService */
        $cacheService = app(FindingDashboardCacheService::class);
        $this->actingAs($this->superAdmin);

        // Warm All Customers, Client A, and Client B
        $cacheService->getInitiativeSummaries(null, null, $this->superAdmin);
        $cacheService->getInitiativeSummaries($this->client, null, $this->superAdmin);
        $cacheService->getInitiativeSummaries($clientB, null, $this->superAdmin);

        $verBBefore = Cache::get("forge:findings_cache_ver:c{$clientB->id}");

        // Invalidating Client A MUST NOT bump Client B's version token
        $cacheService->invalidateForClient($this->client->id);
        $this->assertSame($verBBefore, Cache::get("forge:findings_cache_ver:c{$clientB->id}"));
        $this->assertSame('precious_oauth_token', Cache::get('adobe_token:3'));

        // Verify batch approval invalidates Client A cache cleanly and updates progress
        Livewire::test(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => $this->client->id])
            ->call('openBatchApproveModal', "init_{$this->client->id}_enterprise-winback-campaign")
            ->call('confirmBatchApprove');
        $cacheService->flushRequestMemo();
        $afterBatch = $cacheService->getInitiativeSummaries($this->client, null, $this->superAdmin);
        $this->assertSame(1, $afterBatch->firstWhere('strategic_goal', 'Enterprise Winback Campaign')['review_progress']['approved_or_assigned']);

        // Targeted artisan invalidation preserves unrelated tokens while bumping Findings versions
        $verGlobalBefore = Cache::get('forge:findings_cache_ver:global');
        Artisan::call('forge:invalidate-findings-cache');
        $this->assertNotSame($verGlobalBefore, Cache::get('forge:findings_cache_ver:global'));
        $this->assertSame('precious_oauth_token', Cache::get('adobe_token:3'));

        // Verify scheduled job execution invalidates target client cache without touching Client B
        $verABeforeJob = Cache::get("forge:findings_cache_ver:c{$this->client->id}");
        $verBCheck = Cache::get("forge:findings_cache_ver:c{$clientB->id}");
        (new EvaluateClientOpportunitiesJob($this->client->id, true, false, false))
            ->handle(app(\App\Services\Intelligence\BusinessOpportunityEngine::class));
        $this->assertNotSame($verABeforeJob, Cache::get("forge:findings_cache_ver:c{$this->client->id}"));
        $this->assertSame($verBCheck, Cache::get("forge:findings_cache_ver:c{$clientB->id}"));

        // Live database revocation of users.is_admin = false blocks already-hydrated User immediately
        $flagOnlyAdmin = User::factory()->create([
            'name'     => 'Flag Only Admin',
            'email'    => 'flagonly@perftest.example',
            'is_admin' => true,
        ]);
        $flagWarm = $cacheService->getInitiativeSummaries($this->client, null, $flagOnlyAdmin);
        $this->assertNotEmpty($flagWarm);

        // Revoke users.is_admin directly in DB without calling unsetRelation or refreshing $flagOnlyAdmin
        DB::table('users')->where('id', $flagOnlyAdmin->id)->update(['is_admin' => false]);
        $cacheService->flushRequestMemo();
        $this->expectException(AuthorizationException::class);
        $cacheService->getInitiativeSummaries($this->client, null, $flagOnlyAdmin);
    }

    protected function makeAccountFinding(string $hash, string $suffix, array $overrides = []): Finding
    {
        return Finding::create(array_merge([
            'client_id'                => $this->client->id,
            'finding_type'             => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', "fp_{$suffix}_" . uniqid()),
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.long_term_winback',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Revenue->value,
            'severity'                 => FindingSeverity::Medium->value,
            'status'                   => FindingStatus::New->value,
            'account_identity_hash'    => $hash,
            'estimated_revenue_impact' => 500.00,
            'impact_nature'            => ImpactNature::HistoricalPurchasingEpisodeBenchmark->value,
            'title'                    => "Winback Opportunity: Account #{$suffix}",
            'evidence_json'            => [
                'detector_version'         => '2.1.0-method-d',
                'evaluated_at'             => now()->toIso8601String(),
                'days_since_last_purchase' => 220,
                'median_interval_days'     => 70,
                'cadence_threshold_days'   => 180,
                'effective_min_dormancy'   => 180,
                'days_overdue'             => 40,
            ],
        ], $overrides));
    }
}
