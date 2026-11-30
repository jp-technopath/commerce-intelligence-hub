<?php

namespace Tests\Feature\Intelligence;

use App\Enums\ClientStatus;
use App\Enums\FindingCategory;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\ImpactNature;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Filament\Pages\BusinessDashboard;
use App\Filament\Resources\FindingResource;
use App\Filament\Widgets\BusinessInitiativesOverviewWidget;
use App\Models\Client;
use App\Models\CommerceCustomerIdentityMapping;
use App\Models\CommerceCustomerPurchaseFact;
use App\Models\CommerceOrder;
use App\Models\Finding;
use App\Models\Integration;
use App\Models\Role;
use App\Models\SyncLog;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Intelligence\AccountFindingIdentityAcceptanceValidator;
use App\Services\Intelligence\BusinessOpportunityEngine;
use App\Services\Intelligence\CanonicalCustomerIdentityDisplayService;
use App\Services\Intelligence\CustomerPurchaseFactsReconciler;
use App\Services\Intelligence\InitiativeAggregationService;
use App\Services\Intelligence\OpportunityExplanationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerIdentityDisplayRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected Client $clientA;
    protected Client $clientB;
    protected Integration $integrationA;
    protected Integration $integrationB;
    protected User $superAdmin;
    protected User $clientAOnlyUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        CanonicalCustomerIdentityDisplayService::clearCache();

        $this->clientA = Client::create([
            'name'              => 'Tenant Alpha',
            'industry'          => 'Industrial Supply',
            'platform_type'     => 'Magento',
            'status'            => ClientStatus::Active,
            'monitoring_config' => [
                'customer_identity' => [
                    'hmac_key' => bin2hex(random_bytes(16)),
                ],
            ],
        ]);

        $this->clientB = Client::create([
            'name'              => 'Tenant Beta',
            'industry'          => 'Equipment',
            'platform_type'     => 'Magento',
            'status'            => ClientStatus::Active,
            'monitoring_config' => [
                'customer_identity' => [
                    'hmac_key' => bin2hex(random_bytes(16)),
                ],
            ],
        ]);

        $this->integrationA = Integration::create([
            'client_id'        => $this->clientA->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status'           => IntegrationStatus::Active,
        ]);

        $this->integrationB = Integration::create([
            'client_id'        => $this->clientB->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status'           => IntegrationStatus::Active,
        ]);

        SyncLog::create([
            'client_id'      => $this->clientA->id,
            'integration_id' => $this->integrationA->id,
            'sync_type'      => 'adobe_commerce',
            'status'         => 'success',
            'completed_at'   => now()->subHour(),
        ]);

        $this->superAdmin = User::factory()->create([
            'name'     => 'Platform Admin',
            'email'    => 'admin@technopath.co',
            'is_admin' => true,
        ]);
        $superAdminRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->first();
        UserRoleAssignment::create([
            'user_id'   => $this->superAdmin->id,
            'role_id'   => $superAdminRole->id,
            'is_active' => true,
        ]);

        $this->clientAOnlyUser = User::factory()->create([
            'name'     => 'Alpha Analyst',
            'email'    => 'analyst@alpha.test',
            'is_admin' => false,
        ]);
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->first();
        UserRoleAssignment::create([
            'user_id'   => $this->clientAOnlyUser->id,
            'role_id'   => $analystRole->id,
            'client_id' => $this->clientA->id,
            'is_active' => true,
        ]);
    }

    public function test_legacy_pre_hmac_hash_findings_restore_identity_and_order_traceability_across_all_four_detectors(): void
    {
        $detectors = [
            'opportunity.long_term_winback',
            'opportunity.b2b_account_reactivation',
            'opportunity.replenishment_cadence',
            'risk.account_contraction',
        ];

        $findings = [];
        foreach ($detectors as $idx => $detectorKey) {
            $cid = (string) (700 + $idx);
            $canId = "client_{$this->clientA->id}:cid_{$cid}";
            $legacyHash = hash('sha256', "legacy_pre_hmac_{$idx}");
            $currentHmacHash = hash('sha256', "current_hmac_{$idx}");

            CommerceCustomerIdentityMapping::create([
                'client_id'            => $this->clientA->id,
                'canonical_account_id' => $canId,
                'identity_type'        => 'source_identity_hash',
                'identity_value'       => $legacyHash,
                'confidence'           => 'authoritative',
                'is_active'            => true,
            ]);

            CommerceCustomerPurchaseFact::create([
                'client_id'                  => $this->clientA->id,
                'customer_identity_hash'     => $currentHmacHash,
                'canonical_account_id'       => $canId,
                'customer_id'                => $cid,
                'customer_email'             => "buyer{$idx}@company{$idx}.test",
                'customer_name'              => "Alex Buyer{$idx}",
                'company_name'               => "Acme Corp {$idx}",
                'first_valid_order_at'       => now()->subDays(400),
                'latest_valid_order_at'      => now()->subDays(220),
                'lifetime_valid_order_count' => 4,
                'lifetime_net_revenue'       => 8000.00,
                'is_registered_customer'     => true,
            ]);

            CommerceOrder::create([
                'client_id'              => $this->clientA->id,
                'integration_id'         => $this->integrationA->id,
                'source'                 => 'adobe_commerce',
                'source_order_id'        => (string) (5000 + $idx),
                'source_increment_id'    => '1300090' . $idx,
                'order_status'           => 'complete',
                'customer_identity_hash' => $currentHmacHash,
                'canonical_account_id'   => $canId,
                'registered_customer_id' => $cid,
                'customer_email'         => "buyer{$idx}@company{$idx}.test",
                'customer_name'          => "Alex Buyer{$idx}",
                'company_name'           => "Acme Corp {$idx}",
                'order_date'             => now()->subDays(220),
                'gross_revenue'          => 2000.00,
                'net_revenue'            => 2000.00,
                'currency'               => 'USD',
                'is_valid'               => true,
            ]);

            $shortLegacy = substr($legacyHash, 0, 8);
            $findings[$detectorKey] = Finding::create([
                'client_id'                => $this->clientA->id,
                'finding_type'             => 'opportunity',
                'finding_pillar'           => $detectorKey === 'risk.account_contraction'
                    ? FindingPillar::BusinessRisk->value
                    : FindingPillar::GrowthOpportunity->value,
                'finding_category'         => FindingCategory::Customer->value,
                'source_type'              => 'detector',
                'source_id'                => $detectorKey,
                'fingerprint'              => hash('sha256', "fp_{$detectorKey}_{$idx}"),
                'account_identity_hash'    => $legacyHash,
                'title'                    => "Test Finding: Registered Account #{$shortLegacy} (220d inactive)",
                'description'              => "Account Registered Account #{$shortLegacy} lapsed.",
                'severity'                 => FindingSeverity::High->value,
                'status'                   => FindingStatus::New->value,
                'confidence_score'         => 0.90,
                'estimated_revenue_impact' => 2000.00,
                'impact_nature'            => ImpactNature::HistoricalPurchasingEpisodeBenchmark->value,
                'detected_at'              => now()->subDays(5),
                'metadata_json'            => [
                    'account_label'        => "Registered Account #{$shortLegacy}",
                    'canonical_account_id' => $canId,
                ],
                'evidence_json'            => [
                    'detector_version'         => '2.1.0-method-d',
                    'evaluated_at'             => now()->toIso8601String(),
                    'days_since_last_purchase' => 220,
                    'days_since_last_order'    => 220,
                    'median_interval_days'     => 60,
                    'cadence_threshold_days'   => 181,
                    'effective_min_dormancy'   => 181,
                    'days_overdue'             => 39,
                    'baseline_spend'           => 4000.00,
                    'eval_spend'               => 1500.00,
                    'decline_amount'           => 2500.00,
                    'decline_pct'              => 62.5,
                    'canonical_account_id'     => $canId,
                ],
            ]);
        }

        $initiatives = app(InitiativeAggregationService::class)->getInitiatives($this->clientA, null, $this->clientAOnlyUser);
        $accountsById = $initiatives->flatMap(fn ($i) => $i['accounts'])->keyBy('finding_id');
        $resolver = app(CanonicalCustomerIdentityDisplayService::class);

        $this->actingAs($this->clientAOnlyUser);
        foreach ($detectors as $idx => $detectorKey) {
            $fid = $findings[$detectorKey]->id;
            $row = $accountsById->get($fid);

            $this->assertNotNull($row, "Expected finding {$detectorKey} in initiatives");
            $this->assertSame("Acme Corp {$idx} (Alex Buyer{$idx})", $row['primary_name']);
            $this->assertSame("buyer{$idx}@company{$idx}.test", $row['customer_email']);
            $this->assertSame((string) (700 + $idx), $row['customer_id']);
            $this->assertSame('1300090' . $idx, $row['latest_order_increment_id']);
            $this->assertStringNotContainsString('Registered Account #', $resolver->formatFindingTitle($findings[$detectorKey]));
            $this->assertStringNotContainsString('Registered Account #', $resolver->formatFindingDescription($findings[$detectorKey]));
        }
    }

    public function test_contact_requiring_review_preserves_recorded_email_and_multi_contact_provenance(): void
    {
        $canId = "client_{$this->clientA->id}:cid_912";
        $hash = hash('sha256', 'multi_contact_912');

        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->clientA->id,
            'customer_identity_hash'     => $hash,
            'canonical_account_id'       => $canId,
            'customer_id'                => '912',
            'customer_email'             => 'purchasing@blendtest.example',
            'customer_name'              => 'Jordan Latest',
            'company_name'               => 'BlendTest Supply',
            'first_valid_order_at'       => now()->subDays(600),
            'latest_valid_order_at'      => now()->subDays(250),
            'lifetime_valid_order_count' => 2,
            'lifetime_net_revenue'       => 3500.00,
            'is_registered_customer'     => true,
        ]);

        // Older contact (alphabetically earlier)
        CommerceOrder::create([
            'client_id'              => $this->clientA->id,
            'integration_id'         => $this->integrationA->id,
            'source'                 => 'adobe_commerce',
            'source_order_id'        => '6001',
            'source_increment_id'    => '130006001',
            'order_status'           => 'complete',
            'customer_identity_hash' => $hash,
            'canonical_account_id'   => $canId,
            'registered_customer_id' => '912',
            'customer_email'         => 'purchasing@blendtest.example',
            'customer_name'          => 'Aaron Earlier',
            'company_name'           => 'BlendTest Supply',
            'order_date'             => now()->subDays(500),
            'gross_revenue'          => 1500.00,
            'net_revenue'            => 1500.00,
            'currency'               => 'USD',
            'is_valid'               => true,
        ]);

        // Latest order contact
        CommerceOrder::create([
            'client_id'              => $this->clientA->id,
            'integration_id'         => $this->integrationA->id,
            'source'                 => 'adobe_commerce',
            'source_order_id'        => '6002',
            'source_increment_id'    => '130006002',
            'order_status'           => 'complete',
            'customer_identity_hash' => $hash,
            'canonical_account_id'   => $canId,
            'registered_customer_id' => '912',
            'customer_email'         => 'purchasing@blendtest.example',
            'customer_name'          => 'Jordan Latest',
            'company_name'           => 'BlendTest Supply',
            'order_date'             => now()->subDays(250),
            'gross_revenue'          => 2000.00,
            'net_revenue'            => 2000.00,
            'currency'               => 'USD',
            'is_valid'               => true,
        ]);

        $finding = Finding::create([
            'client_id'                => $this->clientA->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Customer->value,
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'fp_multi_912'),
            'account_identity_hash'    => $hash,
            'title'                    => 'Long-Term Winback Opportunity: Registered Account #' . substr($hash, 0, 8),
            'description'              => 'Account inactive.',
            'severity'                 => FindingSeverity::High->value,
            'status'                   => FindingStatus::New->value,
            'estimated_revenue_impact' => 1750.00,
            'impact_nature'            => ImpactNature::HistoricalPurchasingEpisodeBenchmark->value,
            'detected_at'              => now()->subDays(2),
            'evidence_json'            => [
                'detector_version'         => '2.1.0-method-d',
                'evaluated_at'             => now()->toIso8601String(),
                'days_since_last_purchase' => 250,
                'median_interval_days'     => 100,
                'cadence_threshold_days'   => 200,
                'effective_min_dormancy'   => 200,
                'days_overdue'             => 50,
                'canonical_account_id'     => $canId,
            ],
        ]);

        $this->actingAs($this->clientAOnlyUser);

        $explanation = app(OpportunityExplanationService::class)->explainFinding($finding);
        $this->assertSame('requires_review', $explanation['contact_status']);
        $this->assertSame('Contact Requiring Review', $explanation['contact_badge']);
        $this->assertFalse($explanation['contact_is_verified']);
        $this->assertTrue($explanation['has_conflicting_contacts']);
        $this->assertCount(2, $explanation['historical_contacts']);

        Livewire::test(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => $this->clientA->id])
            ->call('openDrillDown', "init_{$this->clientA->id}_enterprise-winback-campaign")
            ->assertSee('BlendTest Supply (Jordan Latest)')
            ->assertSee('purchasing@blendtest.example')
            ->assertSee('Contact Requiring Review')
            ->assertSee('2 Historical Contacts')
            ->assertSee('Aaron Earlier')
            ->assertSee('130006002');

        Livewire::test(\App\Filament\Resources\FindingResource\Pages\ViewFinding::class, ['record' => $finding->getRouteKey()])
            ->assertSee('Customer Identification & Source Traceability')
            ->assertSee('Qualifying Source Orders')
            ->assertSee('BlendTest Supply')
            ->assertSee('Jordan Latest')
            ->assertSee('purchasing@blendtest.example')
            ->assertSee('130006002');
    }

    public function test_guest_account_displays_guest_email_and_explicit_missing_attribute_explanation(): void
    {
        $guestEmail = 'guest.buyer@restaurant.example';
        $canId = "client_{$this->clientA->id}:guest_" . hash('sha256', $guestEmail);
        $guestHash = hash('sha256', 'guest_only_' . $guestEmail);

        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->clientA->id,
            'customer_identity_hash'     => $guestHash,
            'canonical_account_id'       => $canId,
            'customer_id'                => null,
            'customer_email'             => $guestEmail,
            'customer_name'              => null,
            'company_name'               => null,
            'first_valid_order_at'       => now()->subDays(150),
            'latest_valid_order_at'      => now()->subDays(70),
            'lifetime_valid_order_count' => 2,
            'lifetime_net_revenue'       => 1800.00,
            'is_registered_customer'     => false,
        ]);

        CommerceOrder::create([
            'client_id'              => $this->clientA->id,
            'integration_id'         => $this->integrationA->id,
            'source'                 => 'adobe_commerce',
            'source_order_id'        => '7001',
            'source_increment_id'    => '220007001',
            'order_status'           => 'complete',
            'customer_identity_hash' => $guestHash,
            'canonical_account_id'   => $canId,
            'registered_customer_id' => null,
            'customer_email'         => $guestEmail,
            'customer_name'          => null,
            'company_name'           => null,
            'order_date'             => now()->subDays(70),
            'gross_revenue'          => 900.00,
            'net_revenue'            => 900.00,
            'currency'               => 'USD',
            'is_valid'               => true,
        ]);

        $finding = Finding::create([
            'client_id'                => $this->clientA->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Customer->value,
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.b2b_account_reactivation',
            'fingerprint'              => hash('sha256', 'fp_guest_7001'),
            'account_identity_hash'    => $guestHash,
            'title'                    => 'Provisional Account Inactivity: Wholesale Account #' . substr($guestHash, 0, 8),
            'description'              => 'Account Wholesale Account #' . substr($guestHash, 0, 8) . ' has not ordered in 70 days.',
            'severity'                 => FindingSeverity::Medium->value,
            'status'                   => FindingStatus::New->value,
            'estimated_revenue_impact' => 900.00,
            'impact_nature'            => ImpactNature::DirectionalOpportunity->value,
            'detected_at'              => now()->subDay(),
            'evidence_json'            => [
                'detector_version'         => '2.0.0',
                'evaluated_at'             => now()->toIso8601String(),
                'days_since_last_purchase' => 70,
                'cadence_threshold_days'   => 45,
                'days_overdue'             => 25,
                'canonical_account_id'     => $canId,
            ],
        ]);

        $this->actingAs($this->clientAOnlyUser);
        $display = app(CanonicalCustomerIdentityDisplayService::class)->resolveForFinding($finding);

        $this->assertTrue($display['is_guest_account']);
        $this->assertSame($guestEmail, $display['guest_purchasing_email']);
        $this->assertSame("Guest Buyer · {$guestEmail}", $display['primary_name']);
        $this->assertSame('220007001', $display['latest_order_increment_id']);
        $this->assertStringContainsString('not recorded at guest checkout', $display['missing_attributes_note']);
    }

    public function test_reconciliation_and_opportunity_reevaluation_preserve_identity_and_status_without_pii_duplication(): void
    {
        // Seed 22 accounts so BusinessOpportunityEngine coverage & >= 20 customer threshold pass
        $firstOrderAt = now()->subDays(450);
        for ($i = 1; $i <= 21; $i++) {
            $h = hash('sha256', "filler_{$i}");
            $c = "client_{$this->clientA->id}:cid_" . (1000 + $i);
            CommerceOrder::create([
                'client_id'              => $this->clientA->id,
                'integration_id'         => $this->integrationA->id,
                'source'                 => 'adobe_commerce',
                'source_order_id'        => (string) (8000 + $i),
                'source_increment_id'    => '8000' . $i,
                'order_status'           => 'complete',
                'customer_identity_hash' => $h,
                'canonical_account_id'   => $c,
                'registered_customer_id' => (string) (1000 + $i),
                'customer_email'         => "filler{$i}@filler.test",
                'customer_name'          => "Filler {$i}",
                'company_name'           => "Filler Co {$i}",
                'order_date'             => $i === 1 ? $firstOrderAt : now()->subDays(10),
                'gross_revenue'          => 100.00,
                'net_revenue'            => 100.00,
                'currency'               => 'USD',
                'is_valid'               => true,
            ]);
        }

        $targetCid = '2222';
        $canId = "client_{$this->clientA->id}:cid_{$targetCid}";
        $hmacHash = hash('sha256', 'target_hmac_2222');
        $legacyHash = hash('sha256', 'target_legacy_2222');

        CommerceCustomerIdentityMapping::create([
            'client_id'            => $this->clientA->id,
            'canonical_account_id' => $canId,
            'identity_type'        => 'source_identity_hash',
            'identity_value'       => $legacyHash,
            'confidence'           => 'authoritative',
            'is_active'            => true,
        ]);

        // Create 3 historical orders (older contact = Aaron, latest = Zoe)
        foreach ([
            ['day' => 420, 'name' => 'Aaron Older', 'inc' => '130009991'],
            ['day' => 360, 'name' => 'Aaron Older', 'inc' => '130009992'],
            ['day' => 300, 'name' => 'Zoe Latest',  'inc' => '130009993'],
        ] as $idx => $o) {
            CommerceOrder::create([
                'client_id'              => $this->clientA->id,
                'integration_id'         => $this->integrationA->id,
                'source'                 => 'adobe_commerce',
                'source_order_id'        => (string) (9991 + $idx),
                'source_increment_id'    => $o['inc'],
                'order_status'           => 'complete',
                'customer_identity_hash' => $hmacHash,
                'canonical_account_id'   => $canId,
                'registered_customer_id' => $targetCid,
                'customer_email'         => 'zoe.latest@targetcorp.test',
                'customer_name'          => $o['name'],
                'company_name'           => 'Target Corp',
                'order_date'             => now()->subDays($o['day']),
                'gross_revenue'          => 5000.00,
                'net_revenue'            => 5000.00,
                'currency'               => 'USD',
                'is_valid'               => true,
            ]);
        }

        // Reconcile facts — must select Zoe Latest (newest valid order), NOT Aaron Older (alphabetical MAX)
        $rec = app(CustomerPurchaseFactsReconciler::class)->reconcileClient($this->clientA, false);
        $this->assertTrue($rec['is_balanced']);
        $fact = CommerceCustomerPurchaseFact::where('client_id', $this->clientA->id)
            ->where('canonical_account_id', $canId)
            ->first();
        $this->assertNotNull($fact);
        $this->assertSame('Zoe Latest', $fact->customer_name);

        // Existing Approved finding on legacy hash must retain its ID, status, and canonical identity on re-evaluation
        $existingFinding = Finding::create([
            'client_id'                => $this->clientA->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Customer->value,
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'fp_legacy_winback_2222'),
            'account_identity_hash'    => $legacyHash,
            'title'                    => 'Long-Term Winback Opportunity: Registered Account #' . substr($legacyHash, 0, 8),
            'description'              => 'Legacy snapshot',
            'severity'                 => FindingSeverity::High->value,
            'status'                   => FindingStatus::Approved->value,
            'approved_by_user_id'      => $this->superAdmin->id,
            'approved_at'              => now()->subDays(2),
            'estimated_revenue_impact' => 5000.00,
            'impact_nature'            => ImpactNature::HistoricalPurchasingEpisodeBenchmark->value,
            'detected_at'              => now()->subDays(10),
            'metadata_json'            => ['canonical_account_id' => $canId],
            'evidence_json'            => ['canonical_account_id' => $canId],
        ]);

        $summary = app(BusinessOpportunityEngine::class)->evaluateClient($this->clientA, false, [
            'publish_new_candidates' => false,
            'record_execution_log'   => false,
        ]);

        $this->assertSame('completed', $summary['status']);
        $this->assertSame(1, Finding::where('client_id', $this->clientA->id)->where('source_id', 'opportunity.long_term_winback')->count());

        $existingFinding->refresh();
        $this->assertSame(FindingStatus::Approved, $existingFinding->status);
        $this->assertSame($this->superAdmin->id, $existingFinding->approved_by_user_id);
        $this->assertSame($canId, $existingFinding->evidence_json['canonical_account_id'] ?? null);
        $this->assertArrayNotHasKey('customer_email', $existingFinding->evidence_json ?? []);
        $this->assertArrayNotHasKey('customer_email', $existingFinding->metadata_json ?? []);

        $this->actingAs($this->clientAOnlyUser);
        $display = app(CanonicalCustomerIdentityDisplayService::class)->resolveForFinding($existingFinding);
        $this->assertSame('Target Corp (Zoe Latest)', $display['primary_name']);
        $this->assertSame('zoe.latest@targetcorp.test', $display['customer_email']);
        $this->assertSame('2222', $display['customer_id']);
    }

    public function test_tenant_isolation_blocks_cross_tenant_resolution_for_identical_cid_and_email(): void
    {
        $sharedEmail = 'shared.buyer@multitenant.example';
        $hashA = hash('sha256', 'a_' . $sharedEmail);
        $hashB = hash('sha256', 'b_' . $sharedEmail);

        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->clientA->id,
            'customer_identity_hash'     => $hashA,
            'canonical_account_id'       => "client_{$this->clientA->id}:cid_50",
            'customer_id'                => '50',
            'customer_email'             => $sharedEmail,
            'customer_name'              => 'Alice Alpha',
            'company_name'               => 'Alpha Buyer Co',
            'first_valid_order_at'       => now()->subDays(120),
            'latest_valid_order_at'      => now()->subDays(30),
            'lifetime_valid_order_count' => 3,
            'lifetime_net_revenue'       => 3000.00,
            'is_registered_customer'     => true,
        ]);

        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->clientB->id,
            'customer_identity_hash'     => $hashB,
            'canonical_account_id'       => "client_{$this->clientB->id}:cid_50",
            'customer_id'                => '50',
            'customer_email'             => $sharedEmail,
            'customer_name'              => 'Bob Beta',
            'company_name'               => 'Beta Buyer Co',
            'first_valid_order_at'       => now()->subDays(120),
            'latest_valid_order_at'      => now()->subDays(30),
            'lifetime_valid_order_count' => 3,
            'lifetime_net_revenue'       => 3000.00,
            'is_registered_customer'     => true,
        ]);

        $findingA = Finding::create([
            'client_id'                => $this->clientA->id,
            'finding_type'             => 'opportunity',
            'finding_category'         => FindingCategory::Customer->value,
            'severity'                 => FindingSeverity::Medium->value,
            'source_id'                => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'iso_a'),
            'account_identity_hash'    => $hashA,
            'title'                    => 'Tenant A Winback',
            'status'                   => FindingStatus::New->value,
        ]);

        $findingB = Finding::create([
            'client_id'                => $this->clientB->id,
            'finding_type'             => 'opportunity',
            'finding_category'         => FindingCategory::Customer->value,
            'severity'                 => FindingSeverity::Medium->value,
            'source_id'                => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'iso_b'),
            'account_identity_hash'    => $hashB,
            'title'                    => 'Tenant B Winback',
            'status'                   => FindingStatus::New->value,
        ]);

        $resolver = app(CanonicalCustomerIdentityDisplayService::class);
        $this->actingAs($this->clientAOnlyUser);

        $resolvedA = $resolver->resolveForFinding($findingA);
        $this->assertSame('Alpha Buyer Co (Alice Alpha)', $resolvedA['primary_name']);
        $this->assertStringNotContainsString('Beta', $resolvedA['display_label']);

        $this->expectException(AuthorizationException::class);
        $resolver->resolveForFinding($findingB);
    }

    public function test_permanent_identity_acceptance_validator_and_authorization_surfaces(): void
    {
        $goodHash = hash('sha256', 'good@acme.example');
        $anonHash = hash('sha256', 'unresolved_anon');

        CommerceCustomerPurchaseFact::create([
            'client_id'                  => $this->clientA->id,
            'customer_identity_hash'     => $goodHash,
            'canonical_account_id'       => "client_{$this->clientA->id}:cid_888",
            'customer_id'                => '888',
            'customer_email'             => 'buyer@acme.example',
            'customer_name'              => 'Dana Buyer',
            'company_name'               => 'Acme Precision Inc',
            'first_valid_order_at'       => now()->subDays(220),
            'latest_valid_order_at'      => now()->subDays(45),
            'lifetime_valid_order_count' => 3,
            'lifetime_net_revenue'       => 8400.00,
            'is_registered_customer'     => true,
        ]);

        CommerceOrder::create([
            'client_id'              => $this->clientA->id,
            'integration_id'         => $this->integrationA->id,
            'source'                 => 'adobe_commerce',
            'source_order_id'        => 'ord-888',
            'source_increment_id'    => '10000888',
            'order_status'           => 'complete',
            'customer_identity_hash' => $goodHash,
            'canonical_account_id'   => "client_{$this->clientA->id}:cid_888",
            'registered_customer_id' => '888',
            'customer_email'         => 'buyer@acme.example',
            'customer_name'          => 'Dana Buyer',
            'company_name'           => 'Acme Precision Inc',
            'order_date'             => now()->subDays(45),
            'gross_revenue'          => 2800.00,
            'net_revenue'            => 2800.00,
            'currency'               => 'USD',
            'is_valid'               => true,
        ]);

        $goodFinding = Finding::create([
            'client_id'                => $this->clientA->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Customer->value,
            'severity'                 => FindingSeverity::High->value,
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'good_fp'),
            'account_identity_hash'    => $goodHash,
            'title'                    => 'Long-Term Winback Opportunity: Registered Account #' . substr($goodHash, 0, 8),
            'description'              => 'Test benchmark',
            'status'                   => FindingStatus::New->value,
            'estimated_revenue_impact' => 2800.00,
            'impact_nature'            => ImpactNature::HistoricalPurchasingEpisodeBenchmark->value,
            'detected_at'              => now()->subDay(),
            'evidence_json'            => ['canonical_account_id' => "client_{$this->clientA->id}:cid_888"],
        ]);

        // Unexplained anonymous finding (no fact, no order, anonymous hash) must FAIL permanent acceptance gate
        $badFinding = Finding::create([
            'client_id'                => $this->clientA->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Customer->value,
            'severity'                 => FindingSeverity::Medium->value,
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'bad_fp'),
            'account_identity_hash'    => $anonHash,
            'title'                    => 'Long-Term Winback Opportunity: Registered Account #' . substr($anonHash, 0, 8),
            'status'                   => FindingStatus::New->value,
            'estimated_revenue_impact' => 900.00,
            'detected_at'              => now()->subDay(),
        ]);

        $validator = app(AccountFindingIdentityAcceptanceValidator::class);
        $passResult = $validator->validateFindings(collect([$goodFinding]));
        $this->assertTrue($passResult['passed']);
        $this->assertSame(1, $passResult['identified_count']);
        $this->assertSame(1, $passResult['with_email_count']);
        $this->assertSame(1, $passResult['with_source_ref_count']);

        $failResult = $validator->validateFindings(collect([$goodFinding, $badFinding]));
        $this->assertFalse($failResult['passed']);
        $this->assertSame(1, $failResult['violations_count']);
        $this->assertSame($badFinding->id, $failResult['violations'][0]['finding_id']);

        // Remove bad finding before checking portfolio acceptance and relationship value labeling
        $badFinding->delete();

        $clientBFinding = Finding::create([
            'client_id'                => $this->clientB->id,
            'finding_type'             => 'opportunity',
            'finding_pillar'           => FindingPillar::GrowthOpportunity->value,
            'finding_category'         => FindingCategory::Customer->value,
            'severity'                 => FindingSeverity::High->value,
            'source_type'              => 'detector',
            'source_id'                => 'opportunity.long_term_winback',
            'fingerprint'              => hash('sha256', 'clientb_fp'),
            'account_identity_hash'    => hash('sha256', 'clientb@beta.example'),
            'title'                    => 'Client B Confidential Winback',
            'status'                   => FindingStatus::New->value,
            'estimated_revenue_impact' => 4500.00,
            'detected_at'              => now()->subDay(),
        ]);

        // Verify Relationship Value definition clarifies prior spend vs modeled opportunity
        $this->actingAs($this->superAdmin);
        $initiatives = app(InitiativeAggregationService::class)->getInitiatives($this->clientA);
        $winbackInit = $initiatives->firstWhere('strategic_goal', 'Enterprise Winback Campaign');
        $this->assertNotNull($winbackInit);
        $this->assertStringContainsString('prior realized spend', strtolower((string) ($winbackInit['relationship_value_definition'] ?? '')));

        // Verify restricted user authorization across FindingResource, BusinessDashboard, and URL modal properties
        $this->actingAs($this->clientAOnlyUser);

        $scopedIds = FindingResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($goodFinding->id, $scopedIds);
        $this->assertNotContains($clientBFinding->id, $scopedIds);
        $this->assertTrue($this->clientAOnlyUser->can('view', $goodFinding));
        $this->assertFalse($this->clientAOnlyUser->can('view', $clientBFinding));

        $dashboard = new BusinessDashboard();
        $dashboard->selectedClientId = $this->clientB->id;
        $this->assertNull($dashboard->getSelectedClientProperty());
        $this->assertFalse($dashboard->canViewFindings());

        $widget = new BusinessInitiativesOverviewWidget();
        $widget->auditFindingId = $clientBFinding->id;
        $this->assertNull($widget->getActiveFindingCustomerDisplay());
    }
}
