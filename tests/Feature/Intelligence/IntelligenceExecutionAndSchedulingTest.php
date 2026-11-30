<?php

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\ConnectedAccountStatus;
use App\Enums\FindingCategory;
use App\Enums\FindingExecutionStatus;
use App\Enums\FindingOutcomeStatus;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\SyncStatus;
use App\Jobs\Security\ApplyKeyRotationEnvelopeJob;
use App\Jobs\Security\PrepareKeyRotationEnvelopeJob;
use App\Models\Client;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceCustomerIdentityMapping;
use App\Models\CommerceCustomerPurchaseFact;
use App\Models\CommerceOrder;
use App\Models\ConnectedAccount;
use App\Models\DetectorExecutionLog;
use App\Models\Finding;
use App\Models\FindingStatusTransition;
use App\Models\Integration;
use App\Models\PmConnection;
use App\Models\SyncLog;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use App\Services\Intelligence\BusinessOpportunityEngine;
use App\Services\Intelligence\CustomerPurchaseAnalysisService;
use App\Services\Intelligence\DataQualification\HistoricalCoverageEvaluator;
use App\Services\Intelligence\DetectorExecutionTracker;
use App\Services\Intelligence\Detectors\AccountContractionDetector;
use App\Services\Intelligence\Detectors\B2bAccountReactivationDetector;
use App\Services\Intelligence\Detectors\LongTermWinbackDetector;
use App\Services\Intelligence\Detectors\ReplenishmentCadenceDetector;
use App\Services\Intelligence\DTOs\OpportunityFindingData;
use App\Services\Intelligence\OpportunityCoordinator;
use App\Services\Intelligence\OpportunityExplanationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IntelligenceExecutionAndSchedulingTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-11-29 12:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        DetectorExecutionTracker::resetSchemaCache();
        app(CustomerPurchaseAnalysisService::class)->clearCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createCommerceClient(string $name, array $monitoringConfig = []): array
    {
        $client = Client::create([
            'name'              => $name,
            'industry'          => 'industrial_supply',
            'platform_type'     => 'Magento',
            'status'            => ClientStatus::Active,
            'timezone'          => 'America/New_York',
            'monitoring_config' => $monitoringConfig,
        ]);

        $integration = Integration::create([
            'client_id'        => $client->id,
            'integration_type' => 'adobe_commerce',
            'status'           => 'active',
            'config_json'      => [],
        ]);

        return [$client, $integration];
    }

    private function seedSyncLog(
        Integration $integration,
        Carbon $from,
        Carbon $to,
        SyncStatus $status = SyncStatus::Success
    ): SyncLog {
        return SyncLog::create([
            'integration_id' => $integration->id,
            'status'         => $status,
            'started_at'     => $to->copy()->subMinutes(5),
            'completed_at'   => $to->copy(),
            'metadata_json'  => [
                'date_range' => [
                    'created_from' => $from->toDateString(),
                    'to'           => $to->toDateString(),
                ],
            ],
        ]);
    }

    private function seedOrderAndFact(
        Client $client,
        Integration $integration,
        string $hash,
        ?string $canonicalId,
        array $daysAgoList,
        float $perOrderNet = 350.0,
        bool $isRegistered = true
    ): CommerceCustomerPurchaseFact {
        sort($daysAgoList); // ascending daysAgo -> desc chronological
        $daysChrono = array_reverse($daysAgoList);

        $firstAt = $this->now->copy()->subDays($daysChrono[0]);
        $latestAt = $this->now->copy()->subDays(end($daysChrono));

        foreach ($daysChrono as $idx => $daysAgo) {
            CommerceOrder::create([
                'client_id'              => $client->id,
                'integration_id'         => $integration->id,
                'source'                 => 'magento',
                'source_order_id'        => "ord_{$client->id}_" . substr($hash, 0, 8) . "_{$idx}_{$daysAgo}",
                'customer_identity_hash' => $hash,
                'canonical_account_id'   => $canonicalId,
                'registered_customer_id' => $canonicalId ? str_replace('cid_', '', $canonicalId) : null,
                'order_date'             => $this->now->copy()->subDays($daysAgo),
                'net_revenue'            => $perOrderNet,
                'is_valid'               => true,
            ]);
        }

        return CommerceCustomerPurchaseFact::create([
            'client_id'                  => $client->id,
            'customer_identity_hash'     => $hash,
            'canonical_account_id'       => $canonicalId,
            'customer_id'                => $canonicalId ? str_replace('cid_', '', $canonicalId) : null,
            'first_valid_order_at'       => $firstAt,
            'latest_valid_order_at'      => $latestAt,
            'lifetime_valid_order_count' => count($daysChrono),
            'lifetime_net_revenue'       => round(count($daysChrono) * $perOrderNet, 2),
            'is_registered_customer'     => $isRegistered,
        ]);
    }

    public function test_sparse_historical_orders_across_ingestion_gap_do_not_unlock_180d_or_365d_detectors(): void
    {
        [$client, $integration] = $this->createCommerceClient('Transpart Regression Test');

        // Only recent 121 days are verified in SyncLogs
        $this->seedSyncLog($integration, $this->now->copy()->subDays(121), $this->now->copy()->subHours(2));

        // Seed 22 filler buyers within recent 120d coverage
        for ($i = 1; $i <= 22; $i++) {
            $h = hash('sha256', "tp_filler_{$i}");
            $this->seedOrderAndFact($client, $integration, $h, "cid_{$i}", [95, 65, 35, 10], 250.0);
        }

        // Add 5 sparse legacy orders 2019-2023 across a ~990-day unverified ingestion gap
        for ($s = 1; $s <= 5; $s++) {
            $sh = hash('sha256', "tp_sparse_{$s}");
            $this->seedOrderAndFact($client, $integration, $sh, "cid_sparse_{$s}", [1100 + ($s * 250)], 400.0);
        }

        // Account overdue for replenishment inside verified 120d window (~21d median, 31d since last -> overdue, maxDormancy 52d)
        $repHash = hash('sha256', 'tp_replenish_candidate');
        $this->seedOrderAndFact($client, $integration, $repHash, 'cid_rep_1', [115, 94, 73, 52, 31], 600.0);

        $evaluator = app(HistoricalCoverageEvaluator::class);
        $coverage = $evaluator->evaluate($client, $this->now);

        $this->assertTrue($coverage['is_verified']);
        $this->assertTrue($coverage['has_ingestion_gaps']);
        $this->assertLessThan(180, $coverage['verified_coverage_days']);
        $this->assertGreaterThan(1000, $coverage['raw_order_span_days']);

        $engine = app(BusinessOpportunityEngine::class);
        $result = $engine->evaluateClient($client, true);

        $byKey = collect($result['detector_summaries'])->keyBy('detector_key');

        // 30d Replenishment runs and detects our account-level reorder candidate
        $this->assertSame('success', $byKey[ReplenishmentCadenceDetector::KEY]['status']);
        $this->assertGreaterThanOrEqual(1, $byKey[ReplenishmentCadenceDetector::KEY]['raw_count']);

        // 180d & 365d detectors MUST skip due to < 180d / < 365d verified coverage despite 2019 orders
        $this->assertSame('skipped', $byKey[B2bAccountReactivationDetector::KEY]['status']);
        $this->assertStringContainsString('insufficient_verified_coverage', (string) $byKey[B2bAccountReactivationDetector::KEY]['skip_reason']);

        $this->assertSame('skipped', $byKey[AccountContractionDetector::KEY]['status']);
        $this->assertStringContainsString('insufficient_verified_coverage', (string) $byKey[AccountContractionDetector::KEY]['skip_reason']);

        $this->assertSame('skipped', $byKey[LongTermWinbackDetector::KEY]['status']);
        $this->assertStringContainsString('insufficient_verified_coverage', (string) $byKey[LongTermWinbackDetector::KEY]['skip_reason']);
    }

    public function test_verified_continuous_sync_coverage_with_quiet_zero_order_period_passes_180d_gate(): void
    {
        [$client, $integration] = $this->createCommerceClient('Quiet Period Wholesale');

        // Sync verified continuously across 215 days
        $this->seedSyncLog($integration, $this->now->copy()->subDays(215), $this->now->copy()->subHours(1));

        // Orders only in recent 100 days (legitimate zero-order quiet period earlier in the 215d window)
        for ($i = 1; $i <= 22; $i++) {
            $this->seedOrderAndFact($client, $integration, hash('sha256', "qp_{$i}"), "cid_qp_{$i}", [95, 60, 20], 300.0);
        }

        $result = app(BusinessOpportunityEngine::class)->evaluateClient($client, true);
        $this->assertSame('completed', $result['status']);
        $this->assertGreaterThanOrEqual(180, $result['historical_coverage']['verified_coverage_days']);

        $byKey = collect($result['detector_summaries'])->keyBy('detector_key');
        $this->assertSame('success', $byKey[B2bAccountReactivationDetector::KEY]['status']);
        $this->assertSame('success', $byKey[AccountContractionDetector::KEY]['status']);
        $this->assertSame('skipped', $byKey[LongTermWinbackDetector::KEY]['status']); // Needs 365d
    }

    public function test_unverified_zero_coverage_client_fails_closed(): void
    {
        [$client] = $this->createCommerceClient('Unverified Store');

        // Zero orders and zero verified backfill/sync history (e.g. non-commerce USG/Create Pharmacy)
        $result = app(BusinessOpportunityEngine::class)->evaluateClient($client, false, [
            'enforce_sync_freshness' => false,
            'record_execution_log'   => true,
        ]);

        $this->assertSame('skipped_insufficient_data', $result['status']);
        $this->assertFalse($result['historical_coverage']['is_verified']);
        $this->assertDatabaseHas('detector_execution_logs', [
            'client_id'    => $client->id,
            'detector_key' => ReplenishmentCadenceDetector::KEY,
            'status'       => 'skipped',
            'skip_reason'  => 'insufficient_data_or_unverified_coverage',
        ]);
    }

    public function test_account_level_replenishment_framing_never_asserts_product_depletion(): void
    {
        [$client, $integration] = $this->createCommerceClient('Replenishment Copy Test');
        $this->seedSyncLog($integration, $this->now->copy()->subDays(140), $this->now->copy()->subHours(1));

        for ($i = 1; $i <= 22; $i++) {
            $this->seedOrderAndFact($client, $integration, hash('sha256', "rc_f_{$i}"), "cid_rc_f_{$i}", [90, 60, 30, 5], 250.0);
        }
        $targetHash = hash('sha256', 'rc_target_account');
        $this->seedOrderAndFact($client, $integration, $targetHash, 'cid_rc_target', [110, 88, 66, 44, 30], 750.0);

        $result = app(BusinessOpportunityEngine::class)->evaluateClient($client, true);
        $rep = collect($result['findings'])->firstWhere('detector_key', ReplenishmentCadenceDetector::KEY);

        $this->assertNotNull($rep);
        $this->assertFalse($rep['evidence']['has_product_level_evidence']);
        $this->assertSame('account_level_order_headers', $rep['evidence']['cadence_basis']);
        $this->assertStringNotContainsStringIgnoringCase('inventory', $rep['title'] . ' ' . $rep['description']);
        $this->assertStringNotContainsStringIgnoringCase('depleted', $rep['title'] . ' ' . $rep['description']);

        $finding = new Finding([
            'client_id'                => $client->id,
            'finding_type'             => 'opportunity',
            'source_id'                => ReplenishmentCadenceDetector::KEY,
            'finding_pillar'           => FindingPillar::GrowthOpportunity,
            'finding_category'         => FindingCategory::Revenue,
            'severity'                 => FindingSeverity::Medium,
            'title'                    => $rep['title'],
            'description'              => $rep['description'],
            'estimated_revenue_impact' => $rep['estimated_revenue_impact'],
            'impact_assumptions_json'  => $rep['impact_assumptions'],
            'evidence_json'            => $rep['evidence'],
            'metadata_json'            => $rep['metadata'],
        ]);

        $explanation = app(OpportunityExplanationService::class)->explainFinding($finding);
        $this->assertSame('Recurring Account Reorder Cadence', $explanation['opportunity_type']);
        $this->assertStringContainsString('account-level order cadence', $explanation['concise_explanation']);
        $this->assertStringContainsString('product-level SKU replenishment not verified', $explanation['concise_explanation']);
        $this->assertFalse($explanation['expandable_details']['has_product_level_evidence']);
        $this->assertSame('account_level_order_headers', $explanation['expandable_details']['cadence_basis']);
        $this->assertStringContainsString('does not assert specific product SKU depletion', $explanation['expandable_details']['cadence_methodology']);
    }

    public function test_frequency_scheduling_and_sync_freshness_safeguards(): void
    {
        [$client, $integration] = $this->createCommerceClient('Frequency Gate Store');

        ClientFindingConfiguration::create([
            'client_id'          => $client->id,
            'version'            => 1,
            'schema_version'     => '2.0',
            'status'             => 'active',
            'rules_count'        => 0,
            'configuration_json' => [
                'schema_version'        => '2.0',
                'rules'                 => [],
                'opportunity_detectors' => [
                    ['key' => ReplenishmentCadenceDetector::KEY, 'name' => 'Replenishment', 'enabled' => true, 'evaluation_frequency' => 'daily'],
                    ['key' => B2bAccountReactivationDetector::KEY, 'name' => 'Reactivation', 'enabled' => true, 'evaluation_frequency' => 'weekly'],
                    ['key' => AccountContractionDetector::KEY, 'name' => 'Contraction', 'enabled' => true, 'evaluation_frequency' => 'monthly'],
                    ['key' => LongTermWinbackDetector::KEY, 'name' => 'Winback', 'enabled' => true, 'evaluation_frequency' => 'monthly'],
                ],
            ],
        ]);

        $this->seedSyncLog($integration, $this->now->copy()->subDays(400), $this->now->copy()->subHours(2), SyncStatus::Success);
        for ($i = 1; $i <= 22; $i++) {
            $this->seedOrderAndFact($client, $integration, hash('sha256', "fq_{$i}"), "cid_fq_{$i}", [390, 200, 30], 300.0);
        }

        // Seed yesterday live success for daily, 2 days ago for weekly/monthly
        DetectorExecutionLog::create([
            'client_id'            => $client->id,
            'detector_key'         => ReplenishmentCadenceDetector::KEY,
            'detector_group'       => 'business_opportunity',
            'execution_mode'       => 'live',
            'evaluation_frequency' => 'daily',
            'status'               => 'success',
            'started_at'           => $this->now->copy()->subDay(),
            'completed_at'         => $this->now->copy()->subDay(),
        ]);
        DetectorExecutionLog::create([
            'client_id'            => $client->id,
            'detector_key'         => B2bAccountReactivationDetector::KEY,
            'detector_group'       => 'business_opportunity',
            'execution_mode'       => 'live',
            'evaluation_frequency' => 'weekly',
            'status'               => 'success',
            'started_at'           => $this->now->copy()->subDays(2),
            'completed_at'         => $this->now->copy()->subDays(2),
        ]);
        DetectorExecutionLog::create([
            'client_id'            => $client->id,
            'detector_key'         => AccountContractionDetector::KEY,
            'detector_group'       => 'business_opportunity',
            'execution_mode'       => 'live',
            'evaluation_frequency' => 'monthly',
            'status'               => 'success',
            'started_at'           => $this->now->copy()->subDays(10),
            'completed_at'         => $this->now->copy()->subDays(10),
        ]);

        $res = app(BusinessOpportunityEngine::class)->evaluateClient($client, false, [
            'respect_frequency'      => true,
            'enforce_sync_freshness' => true,
            'publish_new_candidates' => false,
            'record_execution_log'   => true,
        ]);

        $byKey = collect($res['detector_summaries'])->keyBy('detector_key');
        $this->assertSame('success', $byKey[ReplenishmentCadenceDetector::KEY]['status']);
        $this->assertSame('skipped', $byKey[B2bAccountReactivationDetector::KEY]['status']);
        $this->assertStringContainsString('frequency_weekly_not_due', (string) $byKey[B2bAccountReactivationDetector::KEY]['skip_reason']);
        $this->assertSame('skipped', $byKey[AccountContractionDetector::KEY]['status']);
        $this->assertStringContainsString('frequency_monthly_not_due', (string) $byKey[AccountContractionDetector::KEY]['skip_reason']);
        $this->assertSame('success', $byKey[LongTermWinbackDetector::KEY]['status']);

        // Failed latest sync must block scheduled execution when enforce_sync_freshness = true
        $this->seedSyncLog($integration, $this->now->copy()->subDays(1), $this->now->copy()->subMinutes(10), SyncStatus::Failed);
        $blocked = app(BusinessOpportunityEngine::class)->evaluateClient($client, false, [
            'respect_frequency'      => true,
            'enforce_sync_freshness' => true,
            'publish_new_candidates' => false,
            'record_execution_log'   => true,
        ]);

        $this->assertSame('skipped_stale_or_failed_sync', $blocked['status']);
        $this->assertDatabaseHas('detector_execution_logs', [
            'client_id'    => $client->id,
            'detector_key' => LongTermWinbackDetector::KEY,
            'status'       => 'skipped',
            'skip_reason'  => 'latest_commerce_sync_failed',
        ]);
    }

    public function test_canonical_lifecycle_preserves_approvals_jira_and_handles_reorders_and_dismissals(): void
    {
        $manager = User::create([
            'name'     => 'Reviewer',
            'email'    => 'reviewer@technopath.test',
            'password' => bcrypt('secret-test-pw'),
            'role'     => 'admin',
        ]);

        [$client, $integration] = $this->createCommerceClient('Cambro Lifecycle Test');
        $this->seedSyncLog($integration, $this->now->copy()->subDays(450), $this->now->copy()->subHour());

        for ($i = 1; $i <= 22; $i++) {
            $this->seedOrderAndFact($client, $integration, hash('sha256', "lc_f_{$i}"), "cid_lc_f_{$i}", [390, 260, 120, 15], 200.0);
        }

        // 1. Existing Approved/Jira-linked finding with legacy pre-HMAC hash mapped to cid_existing via mapping table
        $newHmacExisting = hash('sha256', 'hmac_existing_account');
        $legacyHashExisting = hash('sha256', 'legacy_email_hash_existing');
        $this->seedOrderAndFact($client, $integration, $newHmacExisting, 'cid_existing', [300, 270, 240, 120], 2000.0);

        CommerceCustomerIdentityMapping::create([
            'client_id'            => $client->id,
            'canonical_account_id' => 'cid_existing',
            'identity_type'        => 'source_identity_hash',
            'identity_value'       => $legacyHashExisting,
            'is_active'            => true,
            'confidence_score'     => 1.0,
        ]);

        $approvedFinding = Finding::create([
            'client_id'                => $client->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity,
            'finding_category'         => FindingCategory::Revenue,
            'source_type'              => 'detector',
            'source_id'                => B2bAccountReactivationDetector::KEY,
            'fingerprint'              => 'legacy_fp_existing_1',
            'account_identity_hash'    => $legacyHashExisting,
            'title'                    => 'Legacy Approved Reactivation',
            'description'              => 'Original finding',
            'severity'                 => FindingSeverity::High,
            'confidence_score'         => 0.85,
            'priority_score'           => 75.0,
            'estimated_revenue_impact' => 1800.0,
            'status'                   => FindingStatus::Approved,
            'approved_by_user_id'      => $manager->id,
            'approved_at'              => $this->now->copy()->subDays(5),
            'responsible_user_id'      => $manager->id,
            'metadata_json'            => ['jira_issue_key' => 'OPS-42'],
            'evidence_json'            => ['days_since_last_order' => 105, 'latest_order_at' => $this->now->copy()->subDays(110)->toDateTimeString()],
            'detected_at'              => $this->now->copy()->subDays(10),
        ]);

        // 2. Open finding whose customer reordered 2 days ago (like Cambro #267)
        $reorderedHash = hash('sha256', 'hmac_reordered_account');
        $this->seedOrderAndFact($client, $integration, $reorderedHash, 'cid_reordered', [300, 250, 150, 2], 1200.0);

        $reorderedFinding = Finding::create([
            'client_id'                => $client->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity,
            'finding_category'         => FindingCategory::Revenue,
            'source_type'              => 'detector',
            'source_id'                => B2bAccountReactivationDetector::KEY,
            'fingerprint'              => 'fp_reordered_account',
            'account_identity_hash'    => $reorderedHash,
            'title'                    => 'Reordered Account Finding',
            'description'              => 'Placed new order post detection',
            'severity'                 => FindingSeverity::High,
            'confidence_score'         => 0.85,
            'priority_score'           => 70.0,
            'estimated_revenue_impact' => 1200.0,
            'status'                   => FindingStatus::UnderReview,
            'metadata_json'            => [],
            'evidence_json'            => ['days_since_last_order' => 148, 'latest_order_at' => $this->now->copy()->subDays(150)->toDateTimeString()],
            'detected_at'              => $this->now->copy()->subDays(20),
        ]);

        // 3. Manually dismissed finding for an account that still qualifies on same episode (no newer order) -> MUST stay suppressed
        $dismissedHash = hash('sha256', 'hmac_dismissed_same_ep');
        $this->seedOrderAndFact($client, $integration, $dismissedHash, 'cid_dismissed', [300, 270, 240, 115], 2000.0);
        $dismissedFp = app(\App\Services\Intelligence\OpportunityCoordinator::class)
            ->generateFingerprint($client->id, B2bAccountReactivationDetector::KEY, $dismissedHash);

        Finding::create([
            'client_id'                => $client->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity,
            'finding_category'         => FindingCategory::Revenue,
            'source_type'              => 'detector',
            'source_id'                => B2bAccountReactivationDetector::KEY,
            'fingerprint'              => $dismissedFp,
            'account_identity_hash'    => $dismissedHash,
            'title'                    => 'Manually Dismissed Same Episode',
            'description'              => 'Dismissed by sales',
            'severity'                 => FindingSeverity::Medium,
            'confidence_score'         => 0.80,
            'priority_score'           => 65.0,
            'estimated_revenue_impact' => 1600.0,
            'status'                   => FindingStatus::Dismissed,
            'dismissed_by_user_id'     => $manager->id,
            'dismissed_at'             => $this->now->copy()->subDays(30),
            'dismissed_reason'         => 'not_applicable_to_account',
            'evidence_json'            => ['latest_order_at' => $this->now->copy()->subDays(115)->toDateTimeString()],
            'detected_at'              => $this->now->copy()->subDays(35),
        ]);

        // 4. Held newly qualifying candidate (publish_new_candidates = false should hold it)
        $newQualHash = hash('sha256', 'hmac_brand_new_qual');
        $this->seedOrderAndFact($client, $integration, $newQualHash, 'cid_brand_new', [330, 300, 270, 95], 1700.0);

        $engine = app(BusinessOpportunityEngine::class);
        $res = $engine->evaluateClient($client, false, [
            'respect_frequency'      => false,
            'enforce_sync_freshness' => true,
            'publish_new_candidates' => false,
            'record_execution_log'   => true,
        ]);

        // Approved finding refreshed WITHOUT touching approval/assignment/Jira or duplicating
        $approvedFinding->refresh();
        $this->assertSame(FindingStatus::Approved, $approvedFinding->status);
        $this->assertSame($manager->id, $approvedFinding->approved_by_user_id);
        $this->assertSame($manager->id, $approvedFinding->responsible_user_id);
        $this->assertSame('OPS-42', $approvedFinding->metadata_json['jira_issue_key']);
        $this->assertTrue($approvedFinding->evidence_json['observation_refreshed']);
        $this->assertSame('cid_existing', $approvedFinding->evidence_json['canonical_account_id']);

        // Reordered finding auto-closed via Dismissed + FindingStatusTransition (not recovered revenue)
        $reorderedFinding->refresh();
        $this->assertSame(FindingStatus::Dismissed, $reorderedFinding->status);
        $this->assertSame('customer_reordered_naturally', $reorderedFinding->dismissed_reason);
        $this->assertSame(FindingOutcomeStatus::Dismissed, $reorderedFinding->outcome_status);
        $this->assertDatabaseHas('finding_status_transitions', [
            'finding_id'        => $reorderedFinding->id,
            'to_status'         => FindingStatus::Dismissed->value,
            'transition_source' => 'system_lifecycle_revalidation',
            'notes'             => 'customer_reordered_naturally',
        ]);

        // Same-episode manual dismissal stays suppressed; new backlog candidate held unpublished
        $this->assertGreaterThanOrEqual(1, $res['suppressed_count']);
        $this->assertSame(0, $res['created_count']);
        $this->assertGreaterThanOrEqual(1, $res['held_new_count']);
        $this->assertDatabaseMissing('findings', ['account_identity_hash' => $newQualHash]);

        // 5. Legitimate future recurrence: cid_dismissed places a newer order, then lapses past cadence again + cooldown
        $newerOrderAt = $this->now->copy()->subDays(95);
        CommerceOrder::create([
            'client_id'              => $client->id,
            'integration_id'         => $integration->id,
            'source'                 => 'magento',
            'source_order_id'        => 'ord_future_recurrence_after_dismissal',
            'customer_identity_hash' => $dismissedHash,
            'canonical_account_id'   => 'cid_dismissed',
            'registered_customer_id' => 'dismissed',
            'order_date'             => $newerOrderAt,
            'net_revenue'            => 1600.0,
            'is_valid'               => true,
        ]);
        CommerceCustomerPurchaseFact::where('client_id', $client->id)
            ->where('customer_identity_hash', $dismissedHash)
            ->update([
                'latest_valid_order_at'      => $newerOrderAt,
                'lifetime_valid_order_count' => 5,
                'lifetime_net_revenue'       => 8000.0,
            ]);
        app(CustomerPurchaseAnalysisService::class)->clearCache();

        $resRecur = $engine->evaluateClient($client, false, [
            'respect_frequency'      => false,
            'enforce_sync_freshness' => true,
            'publish_new_candidates' => true,
            'record_execution_log'   => false,
        ]);

        $this->assertGreaterThanOrEqual(1, $resRecur['created_count']);
        $this->assertSame(2, Finding::where('client_id', $client->id)->where('account_identity_hash', $dismissedHash)->count());
    }

    public function test_pm_connection_fails_closed_on_undecryptable_tempo_token(): void
    {
        [$client] = $this->createCommerceClient('PM Guard Client');

        $pm = PmConnection::create([
            'client_id'          => $client->id,
            'provider'           => 'jira',
            'name'               => 'Jira + Tempo',
            'configuration_json' => ['tempo_api_token' => 'eyJpdiI6fakeInvalidCiphertextPayload'],
            'is_active'          => true,
        ]);

        $this->assertNull($pm->tempo_api_token);
    }

    public function test_apply_key_rotation_envelope_job_rotates_foreign_key_ciphertexts_without_dirty_check_crash(): void
    {
        $foreignEncrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');

        $hmacPlain = bin2hex(random_bytes(32));
        $tempoPlain = 'tempo_tok_' . bin2hex(random_bytes(16));
        $oauthPlain = ['access_token' => 'jira_tok_' . bin2hex(random_bytes(8)), 'refresh_token' => 'ref_123'];

        $client = Client::create([
            'name'              => 'Key Rotation Client',
            'industry'          => 'industrial_supply',
            'platform_type'     => 'Magento',
            'status'            => ClientStatus::Active,
            'timezone'          => 'UTC',
            'monitoring_config' => ['identity_hmac_key' => $foreignEncrypter->encryptString($hmacPlain)],
        ]);

        $pm = PmConnection::create([
            'client_id'          => $client->id,
            'provider'           => 'jira',
            'name'               => 'Jira + Tempo',
            'configuration_json' => ['tempo_api_token' => $foreignEncrypter->encryptString($tempoPlain)],
            'is_active'          => true,
        ]);

        $user = User::create([
            'name'     => 'Key Rotation User',
            'email'    => 'kr_user@technopath.test',
            'password' => bcrypt('secret-test-pw'),
            'role'     => 'admin',
        ]);

        $caId = DB::table('connected_accounts')->insertGetId([
            'user_id'          => $user->id,
            'provider'         => 'jira',
            'credentials_json' => $foreignEncrypter->encryptString(json_encode($oauthPlain, JSON_UNESCAPED_SLASHES)),
            'status'           => ConnectedAccountStatus::Active->value,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        // Pre-rotation fails closed on unreadable ConnectedAccount and Tempo token under current APP_KEY
        $this->assertNull(PmConnection::findOrFail($pm->id)->tempo_api_token);

        $envelopeId = 'env-test-rotation-001';
        (new PrepareKeyRotationEnvelopeJob($envelopeId))->handle();

        $envelope = Cache::get("forge:key_reencrypt_envelope:{$envelopeId}");
        $this->assertIsArray($envelope);
        $pubKey = base64_decode($envelope['public_key'], true);

        $sampleCid = '4242';
        $expectedHash = hash_hmac('sha256', 'cid:' . $sampleCid, $hmacPlain);

        $sealedItems = [
            [
                'type'          => 'client_hmac',
                'id'            => $client->id,
                'sealed_b64'    => base64_encode(sodium_crypto_box_seal($hmacPlain, $pubKey)),
                'verify_cid'    => $sampleCid,
                'expected_hash' => $expectedHash,
            ],
            [
                'type'       => 'pm_tempo_token',
                'id'         => $pm->id,
                'sealed_b64' => base64_encode(sodium_crypto_box_seal($tempoPlain, $pubKey)),
            ],
            [
                'type'       => 'connected_account_array',
                'id'         => $caId,
                'sealed_b64' => base64_encode(sodium_crypto_box_seal(json_encode($oauthPlain, JSON_UNESCAPED_SLASHES), $pubKey)),
            ],
        ];

        $job = new ApplyKeyRotationEnvelopeJob($envelopeId, $sealedItems);
        $job->handle(
            app(\App\Services\Configuration\ClientConfigurationManager::class),
            app(\App\Services\Security\CustomerIdentityHasher::class)
        );

        $receipt = Cache::get("forge:key_reencrypt_result:{$envelopeId}");
        $this->assertSame('success', $receipt['status']);
        $this->assertSame(['client_hmac' => 1, 'pm_tempo_token' => 1, 'connected_account_array' => 1], $receipt['counts']);
        $this->assertSame([$client->id], $receipt['hmac_hash_verified_clients']);

        $freshClient = Client::findOrFail($client->id);
        $this->assertSame($hmacPlain, Crypt::decryptString($freshClient->monitoring_config['identity_hmac_key']));
        $this->assertSame($tempoPlain, PmConnection::findOrFail($pm->id)->tempo_api_token);
        $this->assertSame($oauthPlain, ConnectedAccount::findOrFail($caId)->credentials_json);
    }

    public function test_dense_orders_without_source_ingestion_coverage_fail_closed(): void
    {
        [$client, $integration] = $this->createCommerceClient('Dense Unsynced Tenant');

        // Seed 240 days of dense orders across multiple accounts WITHOUT any SyncLog or backfill interval
        for ($i = 1; $i <= 24; $i++) {
            $hash = hash('sha256', "unsynced_{$i}");
            $this->seedOrderAndFact($client, $integration, $hash, "cid_unsynced_{$i}", [240, 200, 160, 120, 80, 40, 10], 500.0);
        }

        $coverage = app(HistoricalCoverageEvaluator::class)->evaluate($client, $this->now);

        $this->assertFalse($coverage['is_verified']);
        $this->assertSame('unverified_missing_source_ingestion', $coverage['status']);
        $this->assertSame('fail_closed_insufficient_evidence', $coverage['coverage_method']);
        $this->assertSame(0, $coverage['verified_coverage_days']);
        $this->assertGreaterThanOrEqual(220, $coverage['raw_order_span_days']);

        $result = app(BusinessOpportunityEngine::class)->evaluateClient($client, true);
        $this->assertSame('skipped_insufficient_data', $result['status']);
    }

    public function test_dense_orders_clamped_to_recent_sync_ingestion_range(): void
    {
        [$client, $integration] = $this->createCommerceClient('Partially Synced Tenant');

        // Dense 400-day historical order table, but ONLY the most recent 35 days have verified SyncLog ingestion
        $this->seedSyncLog($integration, $this->now->copy()->subDays(35), $this->now->copy()->subMinutes(15));

        for ($i = 1; $i <= 25; $i++) {
            $hash = hash('sha256', "dense_clamped_{$i}");
            $this->seedOrderAndFact(
                $client,
                $integration,
                $hash,
                "cid_dc_{$i}",
                [400, 360, 320, 280, 240, 200, 160, 120, 80, 45, 25, 10],
                450.0
            );
        }

        $coverage = app(HistoricalCoverageEvaluator::class)->evaluate($client, $this->now);

        $this->assertTrue($coverage['is_verified']);
        $this->assertTrue($coverage['has_ingestion_gaps']);
        $this->assertSame('verified_source_ingestion_bounded_by_gap', $coverage['coverage_method']);
        $this->assertLessThanOrEqual(36, $coverage['verified_coverage_days']);
        $this->assertGreaterThanOrEqual(380, $coverage['raw_order_span_days']);

        $res = app(BusinessOpportunityEngine::class)->evaluateClient($client, true);
        $byKey = collect($res['detector_summaries'])->keyBy('detector_key');
        $this->assertSame('skipped', $byKey[B2bAccountReactivationDetector::KEY]['status']);
        $this->assertSame('skipped', $byKey[AccountContractionDetector::KEY]['status']);
        $this->assertSame('skipped', $byKey[LongTermWinbackDetector::KEY]['status']);
    }

    public function test_manual_shadow_runs_do_not_advance_frequency_gates(): void
    {
        [$client, $integration] = $this->createCommerceClient('Shadow Frequency Isolation Tenant');
        $this->seedSyncLog($integration, $this->now->copy()->subDays(450), $this->now->copy()->subMinutes(10));

        for ($i = 1; $i <= 22; $i++) {
            $this->seedOrderAndFact($client, $integration, hash('sha256', "sf_{$i}"), "cid_sf_{$i}", [380, 340, 300, 250, 190, 130, 70, 20], 400.0);
        }

        // Record explicit 'shadow' execution logs for daily, weekly, and monthly detectors right now
        foreach ([
            ReplenishmentCadenceDetector::KEY,
            B2bAccountReactivationDetector::KEY,
            AccountContractionDetector::KEY,
            LongTermWinbackDetector::KEY,
        ] as $detKey) {
            DetectorExecutionLog::create([
                'client_id'           => $client->id,
                'detector_key'        => $detKey,
                'execution_mode'      => 'shadow',
                'status'              => 'success',
                'started_at'          => $this->now->copy()->subMinutes(5),
                'completed_at'        => $this->now->copy()->subMinutes(4),
                'raw_candidates'      => 1,
                'suppressed_count'    => 0,
                'persisted_count'     => 0,
            ]);
        }

        $tracker = app(DetectorExecutionTracker::class);
        $this->assertTrue($tracker->isDue($client, ReplenishmentCadenceDetector::KEY, 'daily', $this->now)['is_due']);
        $this->assertTrue($tracker->isDue($client, B2bAccountReactivationDetector::KEY, 'weekly', $this->now)['is_due']);
        $this->assertTrue($tracker->isDue($client, AccountContractionDetector::KEY, 'weekly', $this->now)['is_due']);
        $this->assertTrue($tracker->isDue($client, LongTermWinbackDetector::KEY, 'monthly', $this->now)['is_due']);
    }

    public function test_corroborate_historical_identity_mapping_rejects_first_order_only_and_accepts_multi_factor_series(): void
    {
        $coordinator = app(OpportunityCoordinator::class);

        // 1. Matching first_valid_order_at alone MUST reject
        $weak = $coordinator->corroborateHistoricalIdentityMapping(
            [
                'customer_id'                => null,
                'first_valid_order_at'       => '2025-11-11 08:25:15',
                'latest_valid_order_at'      => '2026-04-01 10:00:00',
                'lifetime_valid_order_count' => 1,
                'lifetime_net_revenue'       => 250.00,
            ],
            [
                'customer_id'                => null,
                'first_valid_order_at'       => '2025-11-11 08:25:15',
                'latest_valid_order_at'      => '2026-04-01 10:00:00',
                'lifetime_valid_order_count' => 1,
                'lifetime_net_revenue'       => 250.00,
            ],
            [
                'tenant_matching_count_and_revenue'  => 1,
                'orders_share_single_verified_email' => true,
            ]
        );
        $this->assertFalse($weak['corroborated']);
        $this->assertSame('rejected_insufficient_corroboration', $weak['method']);

        // 2. Multi-order 6-factor guest series MUST corroborate cleanly
        $guestSeries = $coordinator->corroborateHistoricalIdentityMapping(
            [
                'customer_id'                => null,
                'first_valid_order_at'       => '2025-11-11 08:25:15',
                'latest_valid_order_at'      => '2026-03-04 14:43:39',
                'lifetime_valid_order_count' => 3,
                'lifetime_net_revenue'       => 2177.13,
            ],
            [
                'customer_id'                => null,
                'first_valid_order_at'       => '2025-11-11 08:25:15',
                'latest_valid_order_at'      => '2026-03-04 14:43:39',
                'lifetime_valid_order_count' => 3,
                'lifetime_net_revenue'       => 2177.13,
            ],
            [
                'tenant_matching_count_and_revenue'  => 1,
                'orders_share_single_verified_email' => true,
                'distinct_hmac_hashes_across_orders' => 1,
                'finding_evidence_match'             => true,
            ]
        );
        $this->assertTrue($guestSeries['corroborated']);
        $this->assertSame('corroborated_historical_purchase_series', $guestSeries['method']);

        // 3. Registered customer_id corroborated by order history MUST corroborate cleanly
        $registered = $coordinator->corroborateHistoricalIdentityMapping(
            [
                'customer_id'                => '812',
                'first_valid_order_at'       => '2025-05-01 09:00:00',
                'lifetime_valid_order_count' => 4,
            ],
            [
                'customer_id'                => '812',
                'first_valid_order_at'       => '2025-05-01 09:00:00',
                'lifetime_valid_order_count' => 5,
            ],
            [
                'source_order_ids_match' => true,
            ]
        );
        $this->assertTrue($registered['corroborated']);
        $this->assertSame('corroborated_source_customer_id_and_orders', $registered['method']);
    }

    public function test_publish_reviewed_opportunities_command_preview_confirmation_guard_and_idempotency(): void
    {
        [$client, $integration] = $this->createCommerceClient('Controlled Publication Client', [
            'intelligence_detectors' => [
                'detectors' => [
                    ['key' => B2bAccountReactivationDetector::KEY, 'enabled' => true],
                    ['key' => AccountContractionDetector::KEY, 'enabled' => false],
                    ['key' => LongTermWinbackDetector::KEY, 'enabled' => false],
                    ['key' => ReplenishmentCadenceDetector::KEY, 'enabled' => false],
                ],
            ],
        ]);
        $this->seedSyncLog($integration, $this->now->copy()->subDays(450), $this->now->copy()->subMinutes(10));

        for ($i = 1; $i <= 21; $i++) {
            $this->seedOrderAndFact($client, $integration, hash('sha256', "pub_base_{$i}"), "cid_pb_{$i}", [360, 270, 180, 90, 20], 450.0);
        }
        $candidateHash = hash('sha256', 'pub_reactivation_candidate');
        $this->seedOrderAndFact($client, $integration, $candidateHash, 'cid_pub_1', [300, 270, 240, 125], 1500.0);

        // 1. Preview creates zero findings
        $this->artisan('forge:publish-reviewed-opportunities', [
            '--client' => [$client->id],
            '--format' => 'json',
        ])->assertExitCode(0);
        $this->assertSame(0, Finding::where('client_id', $client->id)->count());

        // 2. Refuses --apply without --confirm-reviewed
        $this->artisan('forge:publish-reviewed-opportunities', [
            '--client' => [$client->id],
            '--apply'  => true,
        ])->assertExitCode(1);
        $this->assertSame(0, Finding::where('client_id', $client->id)->count());

        // 3. Confirmed --apply creates finding cleanly in New with null approval/assignment/Jira
        $this->artisan('forge:publish-reviewed-opportunities', [
            '--client'           => [$client->id],
            '--apply'            => true,
            '--confirm-reviewed' => true,
            '--format'           => 'json',
        ])->assertExitCode(0);

        $created = Finding::where('client_id', $client->id)
            ->where('account_identity_hash', $candidateHash)
            ->firstOrFail();

        $this->assertSame(FindingStatus::New, $created->status);
        $this->assertNull($created->approved_by_user_id);
        $this->assertNull($created->responsible_user_id);
        $this->assertNull($created->pm_work_item_id);
        $countAfterFirstApply = Finding::where('client_id', $client->id)->count();

        // 4. Second confirmed --apply is strictly idempotent (zero duplicates)
        $this->artisan('forge:publish-reviewed-opportunities', [
            '--client'           => [$client->id],
            '--apply'            => true,
            '--confirm-reviewed' => true,
            '--format'           => 'json',
        ])->assertExitCode(0);
        $this->assertSame($countAfterFirstApply, Finding::where('client_id', $client->id)->count());

        // 5. VerifyIntegrationOwnershipJob runs cleanly and returns sanitized endpoint hosts only
        (new \App\Jobs\Security\VerifyIntegrationOwnershipJob('audit-test-001'))->handle();
        $ownershipAudit = Cache::get(\App\Jobs\Security\VerifyIntegrationOwnershipJob::CACHE_KEY);
        $this->assertSame('verified_clean', $ownershipAudit['status']);
        $this->assertSame(0, $ownershipAudit['cross_tenant_order_mismatches']);
    }

    public function test_cambro_eur_source_currency_formatting_across_detectors_explanations_and_refresh(): void
    {
        \App\Support\CommerceCurrency::clearCache();
        [$client, $integration] = $this->createCommerceClient('Cambro EUR Client');
        $this->seedSyncLog($integration, $this->now->copy()->subDays(450), $this->now->copy()->subMinutes(10));

        // Seed 21 baseline buyers + 1 reactivation account in EUR
        for ($i = 1; $i <= 21; $i++) {
            $hash = hash('sha256', "eur_base_{$i}");
            foreach ([360, 270, 180, 90, 20] as $dAgo) {
                CommerceOrder::create([
                    'client_id'              => $client->id,
                    'integration_id'         => $integration->id,
                    'source'                 => 'magento',
                    'source_order_id'        => "eur_b_{$i}_{$dAgo}",
                    'customer_identity_hash' => $hash,
                    'canonical_account_id'   => "cid_eur_{$i}",
                    'registered_customer_id' => "eur_{$i}",
                    'order_date'             => $this->now->copy()->subDays($dAgo),
                    'net_revenue'            => 450.0,
                    'currency'               => 'EUR',
                    'is_valid'               => true,
                ]);
            }
            CommerceCustomerPurchaseFact::create([
                'client_id'                  => $client->id,
                'customer_identity_hash'     => $hash,
                'canonical_account_id'       => "cid_eur_{$i}",
                'customer_id'                => "eur_{$i}",
                'first_valid_order_at'       => $this->now->copy()->subDays(360),
                'latest_valid_order_at'      => $this->now->copy()->subDays(20),
                'lifetime_valid_order_count' => 5,
                'lifetime_net_revenue'       => 2250.0,
                'is_registered_customer'     => true,
            ]);
        }

        $targetHash = hash('sha256', 'eur_reactivation_target');
        foreach ([320, 290, 260, 125] as $dAgo) {
            CommerceOrder::create([
                'client_id'              => $client->id,
                'integration_id'         => $integration->id,
                'source'                 => 'magento',
                'source_order_id'        => "eur_t_{$dAgo}",
                'customer_identity_hash' => $targetHash,
                'canonical_account_id'   => 'cid_eur_target',
                'registered_customer_id' => 'eur_target',
                'order_date'             => $this->now->copy()->subDays($dAgo),
                'net_revenue'            => 600.0,
                'currency'               => 'EUR',
                'is_valid'               => true,
            ]);
        }
        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $client->id,
            'customer_identity_hash'     => $targetHash,
            'canonical_account_id'       => 'cid_eur_target',
            'customer_id'                => 'eur_target',
            'first_valid_order_at'       => $this->now->copy()->subDays(320),
            'latest_valid_order_at'      => $this->now->copy()->subDays(125),
            'lifetime_valid_order_count' => 4,
            'lifetime_net_revenue'       => 2400.0,
            'is_registered_customer'     => true,
        ]);

        // Legacy Finding initially stored with $ prose
        $fp = app(OpportunityCoordinator::class)->generateFingerprint($client->id, B2bAccountReactivationDetector::KEY, $targetHash);
        $finding = Finding::create([
            'client_id'                => $client->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity,
            'finding_category'         => FindingCategory::Customer,
            'source_type'              => 'detector',
            'source_id'                => B2bAccountReactivationDetector::KEY,
            'fingerprint'              => $fp,
            'account_identity_hash'    => $targetHash,
            'title'                    => 'Old Title',
            'description'              => 'Old $600 description',
            'severity'                 => FindingSeverity::Medium,
            'confidence_score'         => 0.90,
            'priority_score'           => 80.0,
            'estimated_revenue_impact' => 600.0,
            'impact_nature'            => 'historical_reorder_value',
            'status'                   => FindingStatus::New,
            'detected_at'              => $this->now->copy()->subDays(5),
        ]);

        app(BusinessOpportunityEngine::class)->evaluateClient($client, false, [
            'respect_frequency'      => false,
            'enforce_sync_freshness' => false,
            'publish_new_candidates' => false,
            'record_execution_log'   => false,
        ]);

        $finding->refresh();
        $this->assertStringContainsString('€600', $finding->description);
        $this->assertStringNotContainsString('$', $finding->description);
        $this->assertSame('EUR', $finding->evidence_json['currency'] ?? null);
        $this->assertFalse($finding->impact_assumptions_json['is_guaranteed'] ?? true);

        $exp = app(OpportunityExplanationService::class)->explainFinding($finding);
        $this->assertSame('EUR', $exp['currency']);
        $this->assertSame('€', $exp['currency_symbol']);
        $this->assertStringContainsString('€600.00', $exp['concise_explanation']);
        $this->assertStringNotContainsString('$', $exp['concise_explanation']);

        $initiatives = \App\Services\Security\ClientScopeContext::forClient(
            $client,
            fn () => app(\App\Services\Intelligence\InitiativeAggregationService::class)->getInitiatives($client)
        );
        $this->assertNotEmpty($initiatives);
        $init = $initiatives->first();
        $this->assertSame('EUR', $init['currency']);
        $this->assertSame('€', $init['currency_symbol']);
        $this->assertStringContainsString('€', (string) $init['formatted_relationship_value']);
    }

    public function test_failed_clarity_sync_does_not_advance_source_window_or_generate_unsupported_observations(): void
    {
        [$client] = $this->createCommerceClient('Clarity Freshness Guard Client', [
            'disable_builtin_detectors' => false,
        ]);

        $clarity = Integration::create([
            'client_id'        => $client->id,
            'integration_type' => 'clarity',
            'status'           => 'active',
            'config_json'      => [],
        ]);

        // Latest BehavioralMetric is 2 days ago (2026-11-28 relative to 2026-11-30), followed by failed Clarity syncs
        \App\Models\BehavioralMetric::create([
            'client_id'     => $client->id,
            'date'          => $this->now->copy()->subDays(2)->toDateString(),
            'source'        => 'clarity',
            'traffic'       => 621,
            'script_errors' => 397,
        ]);
        \App\Models\BehavioralMetric::create([
            'client_id'     => $client->id,
            'date'          => $this->now->copy()->subDays(5)->toDateString(),
            'source'        => 'clarity',
            'traffic'       => 769,
            'script_errors' => 27,
        ]);

        SyncLog::create([
            'integration_id' => $clarity->id,
            'status'         => SyncStatus::Failed,
            'started_at'     => $this->now->copy()->subHours(2),
            'completed_at'   => $this->now->copy()->subHours(2)->addSeconds(30),
            'error_message'  => 'cURL error 28: Operation timed out after 30001 milliseconds',
        ]);

        $staleEnd = $this->now->copy()->subDays(2)->toDateString();
        $staleStart = $this->now->copy()->subDays(4)->toDateString();
        $existingScript = Finding::create([
            'client_id'        => $client->id,
            'finding_type'     => 'technical.script_error',
            'finding_pillar'   => FindingPillar::TechnicalHealth,
            'finding_category' => FindingCategory::Technical,
            'source_type'      => 'sitewide',
            'source_id'        => 'clarity_script_errors',
            'fingerprint'      => "{$client->id}:technical.script_error:sitewide:clarity_script_errors:ep_20261107",
            'title'            => 'Storewide JavaScript error rate increased (+808.5% per monitored session)',
            'description'      => 'Verified Nov 28 Clarity observation.',
            'severity'         => FindingSeverity::High,
            'status'           => FindingStatus::UnderReview,
            'detected_at'      => $this->now->copy()->subDays(10),
            'evidence_json'    => [
                'sources'             => ['clarity'],
                'error_count'         => 437,
                'monitored_sessions'  => 1370,
                'source_window_start' => $staleStart,
                'source_window_end'   => $staleEnd,
            ],
            'metadata_json'    => [
                'episode_id'          => 'ep_20261107',
                'base_scope_key'      => "{$client->id}:technical.script_error:sitewide:clarity_script_errors",
                'source_window_start' => $staleStart,
                'source_window_end'   => $staleEnd,
                'last_observed_at'    => "{$staleEnd}T23:59:59+00:00",
                'observation_history' => [['observed_at' => $staleEnd, 'source_window_end' => $staleEnd]],
            ],
        ]);

        app(\App\Services\Intelligence\ChangeDetectionEngine::class)->run($client);

        $existingScript->refresh();
        $this->assertSame($staleEnd, $existingScript->metadata_json['source_window_end'] ?? null);
        $this->assertSame("{$staleEnd}T23:59:59+00:00", $existingScript->metadata_json['last_observed_at'] ?? null);
        $this->assertSame(437, $existingScript->evidence_json['error_count'] ?? null);
        $this->assertCount(1, $existingScript->metadata_json['observation_history'] ?? []);
        $this->assertSame(1, Finding::where('client_id', $client->id)->where('finding_type', 'technical.script_error')->count());
    }

    public function test_episode_candidate_hold_and_approved_manifest_guard_hold_failed_candidate_without_blocking_valid_batch(): void
    {
        $approvedHash = hash('sha256', 'manifest_approved_account');
        $heldHash = hash('sha256', 'held_412d_account');
        $unreviewedHash = hash('sha256', 'unreviewed_not_in_manifest');

        [$client, $integration] = $this->createCommerceClient('Manifest & Hold Client', [
            'intelligence_detectors' => [
                'detectors' => [
                    ['key' => ReplenishmentCadenceDetector::KEY, 'enabled' => true],
                    ['key' => B2bAccountReactivationDetector::KEY, 'enabled' => false],
                    ['key' => AccountContractionDetector::KEY, 'enabled' => false],
                    ['key' => LongTermWinbackDetector::KEY, 'enabled' => false],
                ],
            ],
            'held_opportunity_candidates' => [
                [
                    'canonical_account_id'      => 'cid_held_412d',
                    'detector_key'              => ReplenishmentCadenceDetector::KEY,
                    'episode_latest_order_date' => $this->now->copy()->subDays(412)->toDateString(),
                    'reason'                    => 'held_insufficient_recurring_intervals',
                    'active'                    => true,
                ],
            ],
        ]);
        $this->seedSyncLog($integration, $this->now->copy()->subDays(1200), $this->now->copy()->subMinutes(10));

        for ($i = 1; $i <= 21; $i++) {
            $this->seedOrderAndFact($client, $integration, hash('sha256', "mh_fill_{$i}"), "cid_mhf_{$i}", [360, 270, 180, 90, 20], 300.0);
        }

        // Approved regular reorder candidate (interval=30d, last=29d)
        $this->seedOrderAndFact($client, $integration, $approvedHash, 'cid_approved_rep', [149, 119, 89, 59, 29], 500.0);
        // Unreviewed regular reorder candidate NOT placed in approved manifest
        $this->seedOrderAndFact($client, $integration, $unreviewedHash, 'cid_unreviewed_rep', [149, 119, 89, 59, 29], 450.0);
        // Held 412d 2-interval candidate (1120 - 810 - 412 -> median=405, last=412)
        $this->seedOrderAndFact($client, $integration, $heldHash, 'cid_held_412d', [1120, 810, 412], 270.0);

        $approvedFp = app(OpportunityCoordinator::class)->generateFingerprint($client->id, ReplenishmentCadenceDetector::KEY, $approvedHash);
        $manifestPath = storage_path('app/private/test_approved_manifest_' . uniqid() . '.json');
        @mkdir(dirname($manifestPath), 0700, true);
        file_put_contents($manifestPath, json_encode([
            [
                'client_id'            => $client->id,
                'detector_key'         => ReplenishmentCadenceDetector::KEY,
                'canonical_account_id' => 'cid_approved_rep',
                'fingerprint'          => $approvedFp,
                'latest_order_date'    => $this->now->copy()->subDays(29)->toDateString(),
            ],
        ]));

        try {
            $this->artisan('forge:publish-reviewed-opportunities', [
                '--client'           => [$client->id],
                '--manifest'         => $manifestPath,
                '--apply'            => true,
                '--confirm-reviewed' => true,
                '--format'           => 'json',
            ])->assertExitCode(0);
        } finally {
            @unlink($manifestPath);
        }

        // Approved candidate published cleanly; held & unreviewed candidates remain unpublished
        $this->assertDatabaseHas('findings', ['client_id' => $client->id, 'account_identity_hash' => $approvedHash]);
        $this->assertDatabaseMissing('findings', ['client_id' => $client->id, 'account_identity_hash' => $heldHash]);
        $this->assertDatabaseMissing('findings', ['client_id' => $client->id, 'account_identity_hash' => $unreviewedHash]);

        // Live automated run with publish_new_candidates = true MUST keep held candidate excluded for the same 2025 episode
        app(BusinessOpportunityEngine::class)->evaluateClient($client, false, [
            'respect_frequency'      => false,
            'enforce_sync_freshness' => false,
            'publish_new_candidates' => true,
            'record_execution_log'   => false,
        ]);

        $this->assertDatabaseMissing('findings', ['client_id' => $client->id, 'account_identity_hash' => $heldHash]);
        $this->assertDatabaseHas('findings', ['client_id' => $client->id, 'account_identity_hash' => $unreviewedHash]);
    }
}
