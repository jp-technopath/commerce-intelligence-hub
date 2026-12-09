<?php

namespace App\Services\Intelligence;

use App\Enums\FindingExecutionStatus;
use App\Enums\FindingOutcomeStatus;
use App\Enums\FindingStatus;
use App\Models\Client;
use App\Models\Finding;
use App\Models\FindingStatusTransition;
use App\Models\Integration;
use App\Models\SyncLog;
use App\Services\Intelligence\CanonicalCustomerIdentityDisplayService;
use App\Services\Intelligence\Contracts\OpportunityDetectorInterface;
use App\Services\Intelligence\DataQualification\IntegrationFreshnessTracker;
use App\Services\Intelligence\Detectors\AccountContractionDetector;
use App\Services\Intelligence\Detectors\B2bAccountReactivationDetector;
use App\Services\Intelligence\Detectors\LongTermWinbackDetector;
use App\Services\Intelligence\Detectors\ReplenishmentCadenceDetector;
use App\Services\Intelligence\DTOs\OpportunityFindingData;
use App\Services\VisibilityService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BusinessOpportunityEngine
{
    /**
     * @var array<OpportunityDetectorInterface>
     */
    protected array $detectors;

    protected DetectorExecutionTracker $executionTracker;

    public function __construct(
        protected CustomerPurchaseAnalysisService $analysisService,
        protected OpportunityCoordinator $coordinator,
        protected FindingConfigurationService $configService,
        protected IntegrationFreshnessTracker $freshnessTracker,
        ?array $detectors = null,
        ?DetectorExecutionTracker $executionTracker = null
    ) {
        $this->detectors = $detectors ?? [
            new B2bAccountReactivationDetector(),
            new ReplenishmentCadenceDetector(),
            new AccountContractionDetector(),
            new LongTermWinbackDetector(),
        ];
        $this->executionTracker = $executionTracker ?? app(DetectorExecutionTracker::class);
    }

    /**
     * Evaluate business opportunities for a client with frequency awareness,
     * sync-freshness gating, verified historical coverage validation, canonical
     * deduplication, full lifecycle revalidation, and execution logging.
     *
     * @param  array{
     *   respect_frequency?: bool,
     *   enforce_sync_freshness?: bool,
     *   publish_new_candidates?: bool,
     *   record_execution_log?: bool,
     *   execution_mode?: string
     * }  $options
     */
    public function evaluateClient(Client $client, bool $dryRun = false, array $options = []): array
    {
        $now = Carbon::now('UTC');
        $respectFrequency = (bool) ($options['respect_frequency'] ?? false);
        $enforceSyncFreshness = (bool) ($options['enforce_sync_freshness'] ?? false);
        $publishNewCandidates = (bool) ($options['publish_new_candidates'] ?? true);
        $executionMode = (string) ($options['execution_mode'] ?? ($dryRun ? 'shadow' : 'live'));
        $recordExecutionLog = (bool) ($options['record_execution_log'] ?? (! $dryRun));

        $summary = [
            'client_id'                  => $client->id,
            'client_name'                => $client->name,
            'status'                     => 'completed',
            'execution_mode'             => $executionMode,
            'publish_new_candidates'     => $publishNewCandidates,
            'raw_count'                  => 0,
            'coordinated_count'          => 0,
            'created_count'              => 0,
            'existing_qualifying_count'  => 0,
            'newly_qualifying_count'     => 0,
            'held_new_count'             => 0,
            'held_candidates'            => [],
            'no_longer_qualifying_count' => 0,
            'suppressed_count'           => 0,
            'freshness'                  => [],
            'historical_coverage'        => [],
            'source_sync'                => [],
            'detector_summaries'         => [],
            'findings'                   => [],
            'existing_qualifying'        => [],
            'no_longer_qualifying'       => [],
            'suppressed_candidates'      => [],
        ];

        if ($client->isInternal()) {
            $summary['status'] = 'skipped_internal_client';
            $summary['message'] = 'Internal or synthetic tenant excluded from customer-facing intelligence.';
            return $summary;
        }

        $lock = ! $dryRun ? Cache::lock("forge:opportunity_detect:client:{$client->id}", 300) : null;
        if ($lock && ! $lock->get()) {
            $summary['status'] = 'skipped_concurrent_lock';
            $summary['message'] = 'Concurrent opportunity evaluation already running for this client.';
            return $summary;
        }

        try {
            // 1. Source Synchronization & Data Freshness Safeguards
            $freshness = $this->freshnessTracker->evaluateFreshness($client, null, $now);
            $syncStatus = $this->inspectCommerceSyncReadiness($client);
            $summary['source_sync'] = $syncStatus;
            $summary['freshness'] = [
                'target_date'              => $freshness['target_evaluation_date'] ?? null,
                'is_business_day_complete' => $freshness['is_business_day_complete'] ?? true,
                'all_platforms_synchronized' => $freshness['all_platforms_synchronized'] ?? true,
                'timezone'                 => $freshness['client_timezone'] ?? $client->timezone,
                'delayed_integrations'     => $freshness['delayed_platforms'] ?? [],
                'latest_commerce_sync_id'  => $syncStatus['latest_sync_log_id'],
                'latest_commerce_sync_status' => $syncStatus['latest_sync_status'],
            ];

            $effectiveConfig = $this->configService->getEffectiveOpportunityConfiguration($client);

            if ($enforceSyncFreshness && ! $syncStatus['is_ready']) {
                $summary['status'] = 'skipped_stale_or_failed_sync';
                $summary['message'] = $syncStatus['reason'];

                if ($recordExecutionLog) {
                    foreach ($this->detectors as $detector) {
                        $detKey = $detector->key();
                        $detCfg = $effectiveConfig[$detKey] ?? ['enabled' => true];
                        $freq = (string) ($detCfg['evaluation_frequency'] ?? 'daily');
                        $this->executionTracker->record([
                            'client_id'            => $client->id,
                            'detector_key'         => $detKey,
                            'detector_group'       => 'business_opportunity',
                            'execution_mode'       => $executionMode,
                            'evaluation_frequency' => $freq,
                            'status'               => 'skipped',
                            'skip_reason'          => $syncStatus['reason'],
                            'source_sync_log_id'   => $syncStatus['latest_sync_log_id'],
                            'started_at'           => $now,
                            'completed_at'         => now(),
                            'next_due_at'          => $this->executionTracker->computeNextDueAt($freq, $now, $now),
                        ]);
                    }
                }

                return $summary;
            }

            // 2. Customer Purchasing Baselines & Verified Historical Source Coverage
            $this->analysisService->clearCache($client->id);
            $baselines = $this->analysisService->getDerivedClientBaselines($client);
            $coverage = $baselines['historical_coverage'] ?? [];
            $summary['historical_coverage'] = $coverage;

            if (! $baselines['has_data'] || $baselines['total_customers'] < 20 || empty($coverage['is_verified'])) {
                $summary['status'] = 'skipped_insufficient_data';
                $summary['message'] = ! empty($coverage) && empty($coverage['is_verified'])
                    ? ($coverage['rationale'] ?? 'Client lacks verified historical commerce source coverage.')
                    : 'Client lacks minimum transaction history (>= 20 customer facts) for purchasing analysis.';

                if ($recordExecutionLog) {
                    foreach ($this->detectors as $detector) {
                        $detKey = $detector->key();
                        $detCfg = $effectiveConfig[$detKey] ?? ['enabled' => true];
                        $freq = (string) ($detCfg['evaluation_frequency'] ?? 'daily');
                        $this->executionTracker->record([
                            'client_id'              => $client->id,
                            'detector_key'           => $detKey,
                            'detector_group'         => 'business_opportunity',
                            'execution_mode'         => $executionMode,
                            'evaluation_frequency'   => $freq,
                            'status'                 => 'skipped',
                            'skip_reason'            => 'insufficient_data_or_unverified_coverage',
                            'source_sync_log_id'     => $syncStatus['latest_sync_log_id'],
                            'verified_coverage_days' => (int) ($baselines['history_depth_days'] ?? 0),
                            'started_at'             => $now,
                            'completed_at'           => now(),
                            'next_due_at'            => $this->executionTracker->computeNextDueAt($freq, $now, $now),
                        ]);
                    }
                }

                return $summary;
            }

            // 3. Evaluate Eligible Detectors (Honoring Enabled Config, Coverage Depth, and Frequency)
            $rawFindings = collect();
            $executedDetectors = [];
            $detectorTelemetry = [];

            foreach ($this->detectors as $detector) {
                $detKey = $detector->key();
                $detectorConfig = $effectiveConfig[$detKey] ?? ['enabled' => true];
                $frequency = (string) ($detectorConfig['evaluation_frequency'] ?? 'daily');
                $requiredHistoryDays = $this->resolveMinHistoryDays($detKey, $detectorConfig);
                $verifiedCoverageDays = (int) ($baselines['history_depth_days'] ?? 0);

                $detectorTelemetry[$detKey] = [
                    'detector_key'           => $detKey,
                    'enabled'                => (bool) ($detectorConfig['enabled'] ?? true),
                    'evaluation_frequency'   => $frequency,
                    'required_history_days'  => $requiredHistoryDays,
                    'verified_coverage_days' => $verifiedCoverageDays,
                    'status'                 => 'pending',
                    'skip_reason'            => null,
                    'error_message'          => null,
                    'raw_count'              => 0,
                    'coordinated_count'      => 0,
                    'existing_qualifying'    => 0,
                    'newly_qualifying'       => 0,
                    'held_new_count'         => 0,
                    'no_longer_qualifying'   => 0,
                    'suppressed_count'       => 0,
                    'persisted_count'        => 0,
                    'updated_existing_count' => 0,
                    'dequalified_count'      => 0,
                    'next_due_at'            => $this->executionTracker->computeNextDueAt($frequency, $now, $now)->toIso8601String(),
                ];

                if (! ($detectorConfig['enabled'] ?? true)) {
                    $detectorTelemetry[$detKey]['status'] = 'skipped';
                    $detectorTelemetry[$detKey]['skip_reason'] = 'detector_disabled_in_config';
                    continue;
                }

                if (! $detector->isSupportedForClient($client)) {
                    $detectorTelemetry[$detKey]['status'] = 'skipped';
                    $detectorTelemetry[$detKey]['skip_reason'] = 'insufficient_customer_facts';
                    continue;
                }

                if ($verifiedCoverageDays < $requiredHistoryDays) {
                    $detectorTelemetry[$detKey]['status'] = 'skipped';
                    $detectorTelemetry[$detKey]['skip_reason'] = sprintf(
                        'insufficient_verified_coverage (%dd < %dd required)',
                        $verifiedCoverageDays,
                        $requiredHistoryDays
                    );
                    continue;
                }

                if ($respectFrequency) {
                    $dueCheck = $this->executionTracker->isDue($client, $detKey, $frequency, $now);
                    $detectorTelemetry[$detKey]['next_due_at'] = $dueCheck['next_due_at']->toIso8601String();
                    if (! $dueCheck['is_due']) {
                        $detectorTelemetry[$detKey]['status'] = 'skipped';
                        $detectorTelemetry[$detKey]['skip_reason'] = $dueCheck['reason'];
                        continue;
                    }
                }

                try {
                    $detStart = now();
                    $detectorResults = $detector->detect($client, $detectorConfig, $this->analysisService);
                    $rawFindings = $rawFindings->concat($detectorResults);
                    $executedDetectors[$detKey] = $detStart;
                    $detectorTelemetry[$detKey]['status'] = 'success';
                    $detectorTelemetry[$detKey]['raw_count'] = $detectorResults->count();
                } catch (\Throwable $e) {
                    $detectorTelemetry[$detKey]['status'] = 'failed';
                    $detectorTelemetry[$detKey]['error_message'] = $e->getMessage();
                    Log::error("Error executing opportunity detector [{$detKey}] for client [{$client->id}]: " . $e->getMessage(), [
                        'exception' => $e,
                    ]);
                }
            }

            $summary['raw_count'] = $rawFindings->count();

            // 4. Coordinate and De-Conflict Raw Opportunities Across Canonical Accounts
            $coordinatedFindings = $this->coordinator->coordinate($client, $rawFindings);
            $summary['coordinated_count'] = $coordinatedFindings->count();

            foreach ($coordinatedFindings as $cf) {
                if (isset($detectorTelemetry[$cf->detectorKey])) {
                    $detectorTelemetry[$cf->detectorKey]['coordinated_count']++;
                }
            }

            // 5. Lifecycle Classification (Existing Qualifying, Suppressed, Newly Qualifying)
            $lifecycleIndex = $this->coordinator->buildLifecycleIndex($client->id);
            $matchedOpenFindingIds = [];

            foreach ($coordinatedFindings as $data) {
                /** @var OpportunityFindingData $data */
                $detKey = $data->detectorKey;
                $classification = $this->coordinator->classifyCandidateLifecycle($client->id, $data, $lifecycleIndex, $now);
                $disposition = $classification['disposition'];
                $canonicalId = $classification['canonical_account_id'];

                if ($disposition === 'existing_qualifying') {
                    /** @var Finding $existingFinding */
                    $existingFinding = $classification['existing_finding'];
                    $matchedOpenFindingIds[$existingFinding->id] = true;
                    $summary['existing_qualifying_count']++;
                    if (isset($detectorTelemetry[$detKey])) {
                        $detectorTelemetry[$detKey]['existing_qualifying']++;
                    }

                    if (! $dryRun) {
                        $this->refreshExistingFinding($existingFinding, $data, $canonicalId, $now);
                        if (isset($detectorTelemetry[$detKey])) {
                            $detectorTelemetry[$detKey]['updated_existing_count']++;
                        }
                    }

                    $summary['existing_qualifying'][] = [
                        'finding_id'            => $existingFinding->id,
                        'status'                => $existingFinding->status?->value ?? $existingFinding->status,
                        'detector_key'          => $detKey,
                        'canonical_account_id'  => $canonicalId,
                        'account_label'         => $data->accountLabel,
                        'estimated_impact'      => $data->estimatedRevenueImpact,
                    ];

                    continue;
                }

                if ($disposition === 'suppressed') {
                    $summary['suppressed_count']++;
                    if (isset($detectorTelemetry[$detKey])) {
                        $detectorTelemetry[$detKey]['suppressed_count']++;
                    }
                    $summary['suppressed_candidates'][] = [
                        'detector_key'         => $detKey,
                        'canonical_account_id' => $canonicalId,
                        'account_label'        => $data->accountLabel,
                        'reason'               => $classification['suppression_reason'],
                        'related_finding_id'   => $classification['existing_finding']?->id,
                    ];
                    continue;
                }

                // Disposition === 'newly_qualifying'
                $holdRule = $this->matchHeldCandidateRule($client, $detKey, $canonicalId, $classification['persistence_fingerprint'], $data->evidence);
                if ($holdRule !== null) {
                    $summary['held_new_count']++;
                    if (isset($detectorTelemetry[$detKey])) {
                        $detectorTelemetry[$detKey]['held_new_count']++;
                    }
                    $summary['held_candidates'][] = [
                        'client_id'            => $client->id,
                        'detector_key'         => $detKey,
                        'canonical_account_id' => $canonicalId,
                        'fingerprint'          => $classification['persistence_fingerprint'],
                        'latest_order_at'      => $data->evidence['latest_order_at'] ?? null,
                        'hold_reason'          => (string) ($holdRule['reason'] ?? 'held_validation_exclusion'),
                    ];
                    $summary['findings'][] = array_merge($data->toArray(), [
                        'fingerprint'          => $classification['persistence_fingerprint'],
                        'canonical_account_id' => $canonicalId,
                        'created_id'           => null,
                        'publication_state'    => 'held_validation_exclusion',
                        'hold_reason'          => (string) ($holdRule['reason'] ?? 'held_validation_exclusion'),
                    ]);
                    continue;
                }

                $approvedFingerprints = is_array($options['approved_fingerprints'] ?? null) ? $options['approved_fingerprints'] : null;
                if ($approvedFingerprints !== null && ! $this->matchesApprovedManifestEntry($client->id, $detKey, $canonicalId, $classification['persistence_fingerprint'], $data->evidence, $approvedFingerprints)) {
                    $summary['held_new_count']++;
                    if (isset($detectorTelemetry[$detKey])) {
                        $detectorTelemetry[$detKey]['held_new_count']++;
                    }
                    $summary['held_candidates'][] = [
                        'client_id'            => $client->id,
                        'detector_key'         => $detKey,
                        'canonical_account_id' => $canonicalId,
                        'fingerprint'          => $classification['persistence_fingerprint'],
                        'latest_order_at'      => $data->evidence['latest_order_at'] ?? null,
                        'hold_reason'          => 'held_unreviewed_not_in_approved_batch',
                    ];
                    continue;
                }

                $summary['newly_qualifying_count']++;
                if (isset($detectorTelemetry[$detKey])) {
                    $detectorTelemetry[$detKey]['newly_qualifying']++;
                }

                $createdFinding = null;
                if (! $dryRun) {
                    if ($publishNewCandidates) {
                        $pillarVal = $data->pillar ?: FindingTypeRegistry::resolvePillarValue($detKey, $detKey);
                        $createdFinding = DB::transaction(function () use ($client, $detKey, $pillarVal, $data, $classification, $canonicalId, $now) {
                            $candidateFinding = Finding::create([
                                'client_id'                 => $client->id,
                                'finding_type'              => 'opportunity',
                                'finding_pillar'            => $pillarVal,
                                'finding_category'          => $data->category,
                                'source_type'               => 'detector',
                                'source_id'                 => $detKey,
                                'fingerprint'               => $classification['persistence_fingerprint'],
                                'account_identity_hash'     => $data->accountIdentityHash,
                                'title'                     => $data->title,
                                'description'               => $data->description,
                                'severity'                  => $data->severity,
                                'confidence_score'          => $data->confidenceScore,
                                'priority_score'            => $data->priorityScore,
                                'target_role'               => $data->targetRole,
                                'estimated_revenue_impact'  => $data->estimatedRevenueImpact,
                                'impact_nature'             => $data->impactNature,
                                'impact_assumptions_json'   => $data->impactAssumptions,
                                'evidence_json'             => array_merge($data->evidence, [
                                    'canonical_account_id' => $canonicalId,
                                ]),
                                'metadata_json'             => array_merge($data->metadata, [
                                    'recommended_action'   => $data->recommendedAction,
                                    'account_label'        => $data->accountLabel,
                                    'identity_confidence'  => $data->identityConfidence,
                                    'canonical_account_id' => $canonicalId,
                                ]),
                                'status'                    => FindingStatus::New,
                                'detected_at'               => $now,
                                'is_customer_visible'       => true,
                                'visibility_classification' => VisibilityService::CLASSIFICATION_CUSTOMER_VISIBLE,
                            ]);

                            if (! empty($candidateFinding->account_identity_hash)) {
                                $displayService = app(CanonicalCustomerIdentityDisplayService::class);
                                $display = $displayService->resolveForFinding($candidateFinding, enforceAuth: false);
                                $resolvedLabel = $display['primary_name'] ?: ($display['account_label'] ?? $data->accountLabel);
                                $meta = is_array($candidateFinding->metadata_json) ? $candidateFinding->metadata_json : [];
                                $ev = is_array($candidateFinding->evidence_json) ? $candidateFinding->evidence_json : [];

                                if (! CanonicalCustomerIdentityDisplayService::isAnonymousPlaceholderLabel($resolvedLabel)) {
                                    $meta['account_label'] = $resolvedLabel;
                                }
                                if (! empty($display['canonical_account_id'])) {
                                    $ev['canonical_account_id'] = $display['canonical_account_id'];
                                    $meta['canonical_account_id'] = $display['canonical_account_id'];
                                }

                                $candidateFinding->update([
                                    'title'         => $displayService->formatFindingTitle($candidateFinding, $display, enforceAuth: false),
                                    'description'   => $displayService->formatFindingDescription($candidateFinding, $display, enforceAuth: false),
                                    'evidence_json' => $ev,
                                    'metadata_json' => $meta,
                                ]);

                                $gate = app(AccountFindingIdentityAcceptanceValidator::class)->validateFindings(collect([$candidateFinding]));
                                if (empty($gate['passed'])) {
                                    Log::warning('BusinessOpportunityEngine: automated identity acceptance gate failed during creation; holding candidate.', [
                                        'client_id'            => $client->id,
                                        'detector_key'         => $detKey,
                                        'canonical_account_id' => $canonicalId,
                                        'violations'           => $gate['violations'] ?? [],
                                    ]);
                                    $candidateFinding->delete();
                                    return null;
                                }
                            }

                            return $candidateFinding;
                        });

                        if ($createdFinding !== null) {
                            $summary['created_count']++;
                            if (isset($detectorTelemetry[$detKey])) {
                                $detectorTelemetry[$detKey]['persisted_count']++;
                            }
                        } else {
                            $summary['held_new_count']++;
                            $summary['newly_qualifying_count'] = max(0, $summary['newly_qualifying_count'] - 1);
                            if (isset($detectorTelemetry[$detKey])) {
                                $detectorTelemetry[$detKey]['newly_qualifying'] = max(0, $detectorTelemetry[$detKey]['newly_qualifying'] - 1);
                                $detectorTelemetry[$detKey]['held_new_count']++;
                            }
                        }
                    } else {
                        $summary['held_new_count']++;
                        if (isset($detectorTelemetry[$detKey])) {
                            $detectorTelemetry[$detKey]['held_new_count']++;
                        }
                    }
                } else {
                    // Preserve dry-run created_count compatibility (count of modeled newly qualifying findings)
                    $summary['created_count']++;
                }

                $summary['findings'][] = array_merge($data->toArray(), [
                    'fingerprint'          => $classification['persistence_fingerprint'],
                    'canonical_account_id' => $canonicalId,
                    'created_id'           => $createdFinding?->id,
                    'publication_state'    => (! $dryRun && ! $publishNewCandidates) ? 'held_pending_review' : ($dryRun ? 'shadow_modeled' : 'persisted'),
                ]);
            }

            // 6. Revalidate Previously Open Findings for Executed Detectors That No Longer Qualify
            $openStatusesForRevalidation = FindingStatus::openValues();
            foreach ($lifecycleIndex['all_open_findings'] as $openFinding) {
                /** @var Finding $openFinding */
                $detKey = (string) ($openFinding->source_id ?? '');
                if (! isset($executedDetectors[$detKey])) {
                    continue; // Never de-qualify findings for detectors that did not execute cleanly
                }
                if (isset($matchedOpenFindingIds[$openFinding->id])) {
                    continue;
                }
                $statusVal = $openFinding->status instanceof FindingStatus ? $openFinding->status->value : (string) $openFinding->status;
                if (! in_array($statusVal, $openStatusesForRevalidation, true)) {
                    continue;
                }

                $profile = $openFinding->account_identity_hash
                    ? $this->analysisService->getCustomerAccountProfile($client, $openFinding->account_identity_hash, $now)
                    : null;

                $purchasedSince = ($profile && $openFinding->detected_at && ! empty($profile['latest_order_at']))
                    ? Carbon::parse($profile['latest_order_at'])->gt($openFinding->detected_at)
                    : false;

                $reason = $purchasedSince
                    ? 'customer_reordered_naturally'
                    : 'no_longer_qualifies_current_evaluation';

                $summary['no_longer_qualifying_count']++;
                if (isset($detectorTelemetry[$detKey])) {
                    $detectorTelemetry[$detKey]['no_longer_qualifying']++;
                }

                $summary['no_longer_qualifying'][] = [
                    'finding_id'            => $openFinding->id,
                    'previous_status'       => $statusVal,
                    'detector_key'          => $detKey,
                    'canonical_account_id'  => $lifecycleIndex['canonical_by_finding_id'][$openFinding->id] ?? ($profile['canonical_account_id'] ?? null),
                    'purchased_since'       => $purchasedSince,
                    'latest_order_at'       => $profile['latest_order_at'] ?? null,
                    'reason'                => $reason,
                ];

                if (! $dryRun) {
                    $this->closeDequalifiedFinding($openFinding, $reason, $profile, $now);
                    if (isset($detectorTelemetry[$detKey])) {
                        $detectorTelemetry[$detKey]['dequalified_count']++;
                    }
                }
            }

            // 7. Record Execution Telemetry (Skips, Successes, Failures, Next Due)
            $summary['detector_summaries'] = array_values($detectorTelemetry);

            if ($recordExecutionLog) {
                foreach ($detectorTelemetry as $detKey => $t) {
                    $this->executionTracker->record([
                        'client_id'              => $client->id,
                        'detector_key'           => $detKey,
                        'detector_group'         => 'business_opportunity',
                        'execution_mode'         => $executionMode,
                        'evaluation_frequency'   => $t['evaluation_frequency'],
                        'status'                 => $t['status'],
                        'skip_reason'            => $t['skip_reason'],
                        'error_message'          => $t['error_message'],
                        'qualifying_count'       => $t['existing_qualifying'] + $t['newly_qualifying'],
                        'suppressed_count'       => $t['suppressed_count'],
                        'persisted_count'        => $t['persisted_count'],
                        'updated_existing_count' => $t['updated_existing_count'],
                        'dequalified_count'      => $t['dequalified_count'],
                        'source_sync_log_id'     => $syncStatus['latest_sync_log_id'],
                        'verified_coverage_days' => $t['verified_coverage_days'],
                        'started_at'             => $executedDetectors[$detKey] ?? $now,
                        'completed_at'           => now(),
                        'next_due_at'            => Carbon::parse($t['next_due_at']),
                        'metadata_json'          => [
                            'held_new_count'         => $t['held_new_count'],
                            'publish_new_candidates' => $publishNewCandidates,
                            'coverage_status'        => $coverage['status'] ?? null,
                        ],
                    ]);
                }
            }

            return $summary;
        } finally {
            $lock?->release();
        }
    }

    /**
     * Check whether required commerce integration synchronization succeeded recently
     * before allowing automated opportunity evaluation.
     *
     * @return array{is_ready: bool, reason: ?string, latest_sync_log_id: ?int, latest_sync_status: ?string}
     */
    protected function inspectCommerceSyncReadiness(Client $client): array
    {
        $commerceIntegration = Integration::where('client_id', $client->id)
            ->whereIn('integration_type', ['adobe_commerce', 'shopify'])
            ->where('status', 'active')
            ->first();

        if (! $commerceIntegration) {
            return [
                'is_ready'           => false,
                'reason'             => 'no_active_commerce_integration',
                'latest_sync_log_id' => null,
                'latest_sync_status' => null,
            ];
        }

        $latestSync = SyncLog::where('integration_id', $commerceIntegration->id)
            ->latest('id')
            ->first();

        if (! $latestSync) {
            return [
                'is_ready'           => false,
                'reason'             => 'no_commerce_sync_log_recorded',
                'latest_sync_log_id' => null,
                'latest_sync_status' => null,
            ];
        }

        $statusVal = is_object($latestSync->status) ? $latestSync->status->value : (string) $latestSync->status;
        if ($statusVal !== 'success') {
            return [
                'is_ready'           => false,
                'reason'             => "latest_commerce_sync_{$statusVal}",
                'latest_sync_log_id' => $latestSync->id,
                'latest_sync_status' => $statusVal,
            ];
        }

        return [
            'is_ready'           => true,
            'reason'             => null,
            'latest_sync_log_id' => $latestSync->id,
            'latest_sync_status' => $statusVal,
        ];
    }

    protected function resolveMinHistoryDays(string $detectorKey, array $detectorConfig): int
    {
        $thresholds = $detectorConfig['thresholds'] ?? [];
        if (isset($thresholds['min_client_history_days'])) {
            return (int) $thresholds['min_client_history_days'];
        }

        return match ($detectorKey) {
            LongTermWinbackDetector::KEY        => 365,
            B2bAccountReactivationDetector::KEY => 180,
            AccountContractionDetector::KEY     => 180,
            ReplenishmentCadenceDetector::KEY   => 30,
            default                             => 30,
        };
    }

    /**
     * Refresh supporting evidence on an existing open finding while strictly preserving
     * managerial decisions, lifecycle statuses, assignments, and external Jira linkage.
     */
    protected function refreshExistingFinding(
        Finding $finding,
        OpportunityFindingData $data,
        ?string $canonicalId,
        Carbon $now
    ): void {
        DB::transaction(function () use ($finding, $data, $canonicalId, $now) {
            /** @var Finding $fresh */
            $fresh = Finding::where('id', $finding->id)->lockForUpdate()->firstOrFail();
            $oldMeta = is_array($fresh->metadata_json) ? $fresh->metadata_json : [];
            $oldEvidence = is_array($fresh->evidence_json) ? $fresh->evidence_json : [];
            $resolvedCanonical = $canonicalId
                ?: ($data->evidence['canonical_account_id'] ?? null)
                ?: ($oldEvidence['canonical_account_id'] ?? ($oldMeta['canonical_account_id'] ?? null));

            $history = is_array($oldMeta['observation_history'] ?? null) ? $oldMeta['observation_history'] : [];
            if (! empty($oldEvidence) && (($oldEvidence['days_since_last_order'] ?? null) !== ($data->evidence['days_since_last_order'] ?? null))) {
                $history[] = [
                    'evaluated_at'          => $oldEvidence['evaluated_at'] ?? $fresh->updated_at?->toIso8601String(),
                    'days_since_last_order' => $oldEvidence['days_since_last_order'] ?? null,
                    'order_count'           => $oldEvidence['order_count'] ?? null,
                ];
                $history = array_slice($history, -10);
            }

            $newEvidence = array_merge($oldEvidence, $data->evidence, [
                'canonical_account_id'  => $resolvedCanonical,
                'observation_refreshed' => true,
            ]);
            $newMeta = array_merge($oldMeta, $data->metadata, [
                'canonical_account_id' => $resolvedCanonical,
                'last_revalidated_at'  => $now->toIso8601String(),
                'observation_history'  => $history,
            ]);
            $newTitle = $data->title;
            $newDescription = $data->description;

            if (! empty($fresh->account_identity_hash)) {
                $displayService = app(CanonicalCustomerIdentityDisplayService::class);
                $tempFinding = clone $fresh;
                $tempFinding->title = $newTitle;
                $tempFinding->description = $newDescription;
                $tempFinding->evidence_json = $newEvidence;
                $tempFinding->metadata_json = $newMeta;

                $display = $displayService->resolveForFinding($tempFinding, enforceAuth: false);
                $resolvedLabel = $display['primary_name'] ?: ($display['account_label'] ?? ($newMeta['account_label'] ?? null));
                if ($resolvedLabel && ! CanonicalCustomerIdentityDisplayService::isAnonymousPlaceholderLabel((string) $resolvedLabel)) {
                    $newMeta['account_label'] = $resolvedLabel;
                }
                if (! empty($display['canonical_account_id'])) {
                    $newEvidence['canonical_account_id'] = $display['canonical_account_id'];
                    $newMeta['canonical_account_id'] = $display['canonical_account_id'];
                }
                $newTitle = $displayService->formatFindingTitle($tempFinding, $display, enforceAuth: false);
                $newDescription = $displayService->formatFindingDescription($tempFinding, $display, enforceAuth: false);

                $tempFinding->title = $newTitle;
                $tempFinding->description = $newDescription;
                $gate = app(AccountFindingIdentityAcceptanceValidator::class)->validateFindings(collect([$tempFinding]));
                if (empty($gate['passed'])) {
                    Log::warning('BusinessOpportunityEngine: identity acceptance gate blocked identity overwrite during refresh; preserving prior display attributes.', [
                        'finding_id' => $fresh->id,
                        'client_id'  => $fresh->client_id,
                        'violations' => $gate['violations'] ?? [],
                    ]);
                    $newTitle = $fresh->title;
                    $newDescription = $fresh->description;
                    if (! empty($oldMeta['account_label'])) {
                        $newMeta['account_label'] = $oldMeta['account_label'];
                    }
                    if (! empty($oldEvidence['canonical_account_id'])) {
                        $newEvidence['canonical_account_id'] = $oldEvidence['canonical_account_id'];
                    }
                }
            }

            $fresh->update([
                'title'                    => $newTitle,
                'description'              => $newDescription,
                'confidence_score'         => $data->confidenceScore,
                'priority_score'           => $data->priorityScore,
                'estimated_revenue_impact' => $data->estimatedRevenueImpact,
                'impact_assumptions_json'  => $data->impactAssumptions,
                'evidence_json'            => $newEvidence,
                'metadata_json'            => $newMeta,
            ]);
        });
    }

    /**
     * Transition an existing open finding that no longer qualifies to Dismissed while
     * preserving historical evidence, approvals, assignments, and Jira task linkage.
     */
    protected function closeDequalifiedFinding(
        Finding $finding,
        string $reason,
        ?array $profile,
        Carbon $now
    ): void {
        DB::transaction(function () use ($finding, $reason, $profile, $now) {
            /** @var Finding $fresh */
            $fresh = Finding::where('id', $finding->id)->lockForUpdate()->firstOrFail();
            $fromStatus = $fresh->status;
            $fromExec = $fresh->execution_status ?? FindingExecutionStatus::New;
            $fromOutcome = $fresh->outcome_status ?? FindingOutcomeStatus::PendingExecution;

            if ($fromStatus === FindingStatus::Dismissed || $fromStatus === FindingStatus::Ignored) {
                return;
            }

            $history = is_array($fresh->status_history_json) ? $fresh->status_history_json : [];
            $history[] = [
                'from_status'           => $fromStatus?->value,
                'to_status'             => FindingStatus::Dismissed->value,
                'from_execution_status' => $fromExec->value,
                'to_execution_status'   => FindingExecutionStatus::Dismissed->value,
                'from_outcome_status'   => $fromOutcome->value,
                'to_outcome_status'     => FindingOutcomeStatus::Dismissed->value,
                'changed_by_user_id'    => null,
                'changed_by_name'       => 'System Lifecycle Revalidation',
                'changed_at'            => $now->toIso8601String(),
                'notes'                 => $reason,
            ];

            $oldMeta = is_array($fresh->metadata_json) ? $fresh->metadata_json : [];
            $oldMeta['revalidation_audit'] = [
                'closed_at'        => $now->toIso8601String(),
                'reason'           => $reason,
                'latest_order_at'  => $profile['latest_order_at'] ?? null,
                'days_since_order' => $profile['days_since_last_order'] ?? null,
                'prior_status'     => $fromStatus?->value,
                'prior_evidence'   => $fresh->evidence_json,
            ];

            $fresh->update([
                'status'              => FindingStatus::Dismissed,
                'execution_status'    => FindingExecutionStatus::Dismissed,
                'outcome_status'      => FindingOutcomeStatus::Dismissed,
                'dismissed_at'        => $now,
                'dismissed_reason'    => $reason,
                'status_history_json' => $history,
                'metadata_json'       => $oldMeta,
            ]);

            FindingStatusTransition::create([
                'finding_id'            => $fresh->id,
                'from_status'           => $fromStatus,
                'to_status'             => FindingStatus::Dismissed,
                'from_execution_status' => $fromExec,
                'to_execution_status'   => FindingExecutionStatus::Dismissed,
                'from_outcome_status'   => $fromOutcome,
                'to_outcome_status'     => FindingOutcomeStatus::Dismissed,
                'user_id'               => null,
                'user_name'             => 'System Lifecycle Revalidation',
                'transition_source'     => 'system_lifecycle_revalidation',
                'notes'                 => $reason,
            ]);
        });
    }

    /**
     * Check client monitoring_config['held_opportunity_candidates'] for episode-scoped validation holds.
     *
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>|null
     */
    protected function matchHeldCandidateRule(
        Client $client,
        string $detectorKey,
        ?string $canonicalId,
        string $fingerprint,
        array $evidence
    ): ?array {
        $holds = $client->monitoring_config['held_opportunity_candidates'] ?? [];
        if (! is_array($holds) || empty($holds)) {
            return null;
        }

        $latestOrderDate = ! empty($evidence['latest_order_at'])
            ? substr((string) $evidence['latest_order_at'], 0, 10)
            : null;

        foreach ($holds as $rule) {
            if (! is_array($rule) || ($rule['active'] ?? true) === false) {
                continue;
            }
            if (! empty($rule['detector_key']) && (string) $rule['detector_key'] !== $detectorKey) {
                continue;
            }

            $targetMatched = false;
            if (! empty($rule['fingerprint']) && (string) $rule['fingerprint'] === $fingerprint) {
                $targetMatched = true;
            }
            if (! empty($rule['canonical_account_id']) && $canonicalId && (string) $rule['canonical_account_id'] === $canonicalId) {
                $targetMatched = true;
            }
            if (! $targetMatched) {
                continue;
            }

            // Hold applies only to the reviewed episode; if the customer places a newer order, re-evaluation unlocks naturally
            if (! empty($rule['episode_latest_order_date'])) {
                if ($latestOrderDate !== (string) $rule['episode_latest_order_date']) {
                    continue;
                }
            }

            return $rule;
        }

        return null;
    }

    /**
     * Verify a candidate strictly matches a reviewed & approved publication manifest entry.
     *
     * @param  array<string, mixed>  $evidence
     * @param  array<string, array<string, mixed>>  $approvedManifest
     */
    protected function matchesApprovedManifestEntry(
        int $clientId,
        string $detectorKey,
        ?string $canonicalId,
        string $fingerprint,
        array $evidence,
        array $approvedManifest
    ): bool {
        $entry = $approvedManifest[$fingerprint] ?? null;
        if (! is_array($entry)) {
            return false;
        }

        if (isset($entry['client_id']) && (int) $entry['client_id'] !== $clientId) {
            return false;
        }
        if (! empty($entry['detector_key']) && (string) $entry['detector_key'] !== $detectorKey) {
            return false;
        }
        if (! empty($entry['canonical_account_id']) && $canonicalId && (string) $entry['canonical_account_id'] !== $canonicalId) {
            return false;
        }
        if (! empty($entry['latest_order_date'])) {
            $actualDate = ! empty($evidence['latest_order_at'])
                ? substr((string) $evidence['latest_order_at'], 0, 10)
                : null;
            if ($actualDate !== (string) $entry['latest_order_date']) {
                return false;
            }
        }

        return true;
    }
}
