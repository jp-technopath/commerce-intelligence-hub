<?php

declare(strict_types=1);

namespace App\Services\Intelligence;

use App\Enums\FindingCategory;
use App\Enums\FindingOutcomeStatus;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\FindingValence;
use App\Enums\ImpactNature;
use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceOrder;
use App\Models\Finding;
use App\Models\Project;
use App\Services\Metrics\OrderQualificationResult;
use App\Support\CommerceCurrency;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deterministic, background-only evaluator for JSON-driven Business Performance Objectives.
 * Persists immutable versioned scorecards and emits findings only for material, sustained,
 * or actionable deviations—never on read-time dashboard requests.
 */
class BusinessObjectiveEvaluator
{
    public const MODE_LIVE                       = 'live';
    public const MODE_HISTORICAL_REPLAY_PIT      = 'historical_replay_pit';
    public const MODE_HISTORICAL_REPLAY_RECON    = 'historical_replay_reconciled';
    public const MODE_DRAFT_SIMULATION           = 'draft_simulation';

    public function __construct(
        protected ?ObjectiveReportingClock $clock = null,
        protected ?ObjectiveOverlapResolver $overlapResolver = null
    ) {
        $this->clock = $clock ?? new ObjectiveReportingClock();
        $this->overlapResolver = $overlapResolver ?? new ObjectiveOverlapResolver();
    }

    /**
     * Evaluate all applicable performance objectives for a single client.
     *
     * @param  array<string, mixed>  $options
     *   - as_of: CarbonInterface|string|null
     *   - evaluation_mode: live|historical_replay_pit|historical_replay_reconciled|draft_simulation
     *   - objectives_override: array<int, array<string, mixed>>|null
     *   - dry_run: bool
     * @return array<string, mixed>
     */
    public function evaluateClient(Client $client, array $options = []): array
    {
        if ($client->isInternal()) {
            return [
                'client_id'       => $client->id,
                'status'          => 'skipped_internal',
                'snapshots'       => [],
                'findings_created'=> 0,
                'findings_updated'=> 0,
            ];
        }

        $evaluationMode = (string) ($options['evaluation_mode'] ?? self::MODE_LIVE);
        $dryRun = ! empty($options['dry_run']);
        $asOfUtc = $this->parseAsOf($options['as_of'] ?? null);

        $pinnedConfig = ClientFindingConfiguration::forClient($client->id)
            ->active()
            ->orderByDesc('version')
            ->first();

        $objectives = $options['objectives_override']
            ?? ($pinnedConfig?->configuration_json['performance_objectives'] ?? []);

        if (empty($objectives) || ! is_array($objectives)) {
            return [
                'client_id'        => $client->id,
                'status'           => 'no_objectives_configured',
                'snapshots'        => [],
                'findings_created' => 0,
                'findings_updated' => 0,
            ];
        }

        $lock = Cache::lock("forge:objective_eval:client:{$client->id}", 60);

        return $lock->block(5, function () use ($client, $objectives, $pinnedConfig, $evaluationMode, $dryRun, $asOfUtc) {
            $results = [];
            $findingsCreated = 0;
            $findingsUpdated = 0;
            $activatedSnapshotIds = [];

            foreach ($objectives as $objective) {
                if (! is_array($objective) || empty($objective['key'])) {
                    continue;
                }

                $isDraft = ($objective['origin']['type'] ?? '') === 'discussion_draft'
                    || ($objective['origin']['verification_status'] ?? '') === 'discussion_draft_unconfirmed';

                // Draft objectives may never emit live findings; only evaluate in draft_simulation
                if ($isDraft && $evaluationMode !== self::MODE_DRAFT_SIMULATION) {
                    continue;
                }

                if (empty($objective['enabled']) && $evaluationMode !== self::MODE_DRAFT_SIMULATION) {
                    continue;
                }

                $eval = $this->evaluateSingleObjective(
                    client: $client,
                    objective: $objective,
                    pinnedConfig: $pinnedConfig,
                    asOfUtc: $asOfUtc,
                    evaluationMode: $evaluationMode
                );

                if (! $dryRun) {
                    $persisted = $this->persistEvaluationResult(
                        client: $client,
                        objective: $objective,
                        eval: $eval,
                        pinnedConfig: $pinnedConfig,
                        evaluationMode: $evaluationMode,
                        asOfUtc: $asOfUtc
                    );
                    $findingsCreated += $persisted['findings_created'];
                    $findingsUpdated += $persisted['findings_updated'];
                    if (! empty($persisted['snapshot_id']) && ! empty($persisted['is_active_scorecard'])) {
                        $activatedSnapshotIds[] = $persisted['snapshot_id'];
                    }
                    $eval['snapshot_id'] = $persisted['snapshot_id'] ?? null;
                    $eval['linked_finding_ids'] = $persisted['linked_finding_ids'] ?? [];
                }

                $results[] = $eval;
            }

            if (! $dryRun && ! empty($results) && $evaluationMode !== self::MODE_DRAFT_SIMULATION) {
                $this->overlapResolver->annotateClientOverlap((int) $client->id, $evaluationMode);
            }

            if (! $dryRun && $evaluationMode === self::MODE_LIVE) {
                DB::afterCommit(function () use ($client): void {
                    app(FindingDashboardCacheService::class)->invalidateForClient((int) $client->id);
                });
            }

            return [
                'client_id'              => $client->id,
                'client_name'            => $client->name,
                'evaluation_mode'        => $evaluationMode,
                'as_of_utc'              => $asOfUtc->toIso8601String(),
                'config_version'         => $pinnedConfig?->version ?? 0,
                'status'                 => 'completed',
                'snapshots_count'        => count($results),
                'activated_snapshot_ids' => $activatedSnapshotIds,
                'findings_created'       => $findingsCreated,
                'findings_updated'       => $findingsUpdated,
                'snapshots'              => $results,
            ];
        });
    }

    /**
     * Evaluate a single objective payload cleanly in memory before atomic DB persistence.
     *
     * @return array<string, mixed>
     */
    public function evaluateSingleObjective(
        Client $client,
        array $objective,
        ?ClientFindingConfiguration $pinnedConfig,
        CarbonImmutable $asOfUtc,
        string $evaluationMode
    ): array {
        $currency = CommerceCurrency::resolveForClient($client->id);
        $tz = $this->clock->resolveTimezone($client);
        $windows = $this->clock->resolveEvaluationWindows($client, $objective, $asOfUtc);
        $objType = (string) ($objective['objective_type'] ?? 'baseline_growth');
        $maxStaleness = (int) ($objective['quality_gates']['max_sync_staleness_hours'] ?? 36);

        $syncReadiness = $this->clock->checkPostCloseSyncReadiness(
            client: $client,
            windowEndUtc: $windows['end_utc'],
            isPeriodClosed: (bool) $windows['is_period_closed'],
            maxStalenessHours: $maxStaleness,
            asOf: $asOfUtc,
            evaluationMode: $evaluationMode
        );

        $configVersion = (int) ($pinnedConfig?->version ?? 0);
        $configHash = $this->computeObjectiveConfigHash($client, $objective);

        if ($objType === 'composite_commitment') {
            return $this->evaluateCompositeCommitment(
                client: $client,
                objective: $objective,
                windows: $windows,
                syncReadiness: $syncReadiness,
                configVersion: $configVersion,
                configHash: $configHash,
                currency: $currency,
                tz: $tz,
                asOfUtc: $asOfUtc,
                evaluationMode: $evaluationMode
            );
        }

        $metricKey = (string) ($objective['metric']['key'] ?? 'commerce.qualified_net_revenue');
        $semantics = FindingMetricRegistry::getMetricSemantics($metricKey);

        // Fail closed when primary metric is unprovisioned (e.g. ERP integration missing)
        if (! FindingMetricRegistry::isMetricAvailableForClient($client, $metricKey)) {
            return $this->buildUnmeasurableResult(
                client: $client,
                objective: $objective,
                windows: $windows,
                syncReadiness: $syncReadiness,
                configVersion: $configVersion,
                configHash: $configHash,
                metricKey: $metricKey,
                metricUnit: $semantics['unit'],
                currency: $currency,
                tz: $tz,
                reason: "Required authoritative metric [{$metricKey}] is not provisioned for {$client->name}; refusing platform substitution.",
                asOfUtc: $asOfUtc,
                evaluationMode: $evaluationMode
            );
        }

        // Fail closed if commerce sync is stale or awaiting period close
        if (! $syncReadiness['ready']) {
            return $this->buildStaleSyncResult(
                client: $client,
                objective: $objective,
                windows: $windows,
                syncReadiness: $syncReadiness,
                configVersion: $configVersion,
                configHash: $configHash,
                metricKey: $metricKey,
                metricUnit: $semantics['unit'],
                currency: $currency,
                tz: $tz,
                asOfUtc: $asOfUtc,
                evaluationMode: $evaluationMode
            );
        }

        // Measure current period + baseline stats
        $currentStats = $this->measureMetricWithProvenance(
            $client,
            $metricKey,
            $windows['start_utc'],
            $windows['end_utc'],
            $evaluationMode,
            $asOfUtc
        );

        $baselineCfg = $objective['baseline'] ?? [];
        $baselineMode = (string) ($baselineCfg['mode'] ?? 'prior_year_same_period');
        $baselineStats = $this->resolveBaselineStats(
            $client,
            $metricKey,
            $windows,
            $baselineCfg,
            $evaluationMode,
            $asOfUtc
        );

        // Optional comparable YTD baseline + seasonal prior-year full baseline for calendar_year_ytd
        $comparableBaselineStats = null;
        if (! empty($windows['comparable_baseline'])) {
            $comparableBaselineStats = $this->measureMetricWithProvenance(
                $client,
                $metricKey,
                $windows['comparable_baseline']['start_utc'],
                $windows['comparable_baseline']['end_utc'],
                $evaluationMode,
                $asOfUtc
            );
        }

        // Apply optional consistent annualization to both baseline and measurement
        $annCfg = $objective['measurement_period']['annualization'] ?? [];
        $annEnabled = ! empty($annCfg['enabled']) && $semantics['supports_annualization'];
        $actualAnnualized = null;
        $baselineAnnualized = null;
        $annMethod = (string) ($annCfg['method'] ?? 'months_12_ratio');

        if ($annEnabled && $currentStats['value'] !== null && $baselineStats['value'] !== null) {
            [$actualFactor, $baseFactor] = $this->computeAnnualizationFactors($windows, $annMethod);
            $actualAnnualized = round($currentStats['value'] * $actualFactor, 2);
            $baselineAnnualized = round($baselineStats['value'] * $baseFactor, 2);
        }

        // Check Baseline Sufficiency strictly separate from Current-Period Materiality
        $sufficiencyCheck = $this->checkBaselineSufficiency(
            $client,
            $objective['baseline_sufficiency'] ?? [],
            $baselineStats,
            $windows['baseline'] ?? null,
            $baselineMode,
            $evaluationMode,
            $asOfUtc
        );

        if (! $sufficiencyCheck['passed']) {
            return [
                'client_id'                      => $client->id,
                'config_version'                 => $configVersion,
                'config_hash'                    => $configHash,
                'objective_uid'                  => $this->objectiveUid($client->id, $objective['key']),
                'objective_key'                  => $objective['key'],
                'name'                           => $objective['name'],
                'objective_type'                 => $objType,
                'origin_type'                    => $objective['origin']['type'] ?? 'operational_benchmark',
                'verification_status'            => $objective['origin']['verification_status'] ?? 'operational_active',
                'satisfaction_mode'              => 'single',
                'strategic_goal'                 => $objective['alignment']['strategic_goal'],
                'default_pm_project_key'         => $objective['alignment']['jira_project_key'] ?? null,
                'responsible_role'               => $objective['alignment']['default_owner_role'] ?? 'account_manager',
                'responsible_user_id'            => $objective['alignment']['responsible_user_id'] ?? null,
                'metric_key'                     => $metricKey,
                'metric_unit'                    => $semantics['unit'],
                'currency_code'                  => $currency,
                'timezone'                       => $tz,
                'evaluation_mode'                => $evaluationMode,
                'period_key'                     => $windows['period_key'],
                'is_period_closed'               => (bool) $windows['is_period_closed'],
                'window_start'                   => $windows['start_local']->toDateString(),
                'window_end'                     => $windows['end_local']->toDateString(),
                'baseline_start'                 => ($windows['baseline']['start_local'] ?? null)?->toDateString(),
                'baseline_end'                   => ($windows['baseline']['end_local'] ?? null)?->toDateString(),
                'actual_value'                   => $currentStats['value'],
                'annualized_actual_value'        => $actualAnnualized,
                'baseline_value'                 => $baselineStats['value'],
                'annualized_baseline_value'      => $baselineAnnualized,
                'comparable_ytd_baseline_value'  => $comparableBaselineStats['value'] ?? null,
                'target_value'                   => null,
                'expected_paced_value'           => null,
                'delta_amount'                   => $baselineStats['value'] !== null ? round($currentStats['value'] - $baselineStats['value'], 2) : null,
                'delta_pct'                      => null,
                'comparable_ytd_delta_pct'       => null,
                'target_achievement_pct'         => null,
                'paced_variance_pct'             => null,
                'consecutive_qualifying_periods' => 0,
                'evaluation_state'               => 'insufficient_history',
                'valence'                        => FindingValence::Informational->value,
                'confidence_score'               => 0.50,
                'freshness_state'                => $syncReadiness['freshness_state'],
                'latest_source_sync_at'          => $syncReadiness['latest_sync_at'],
                'latest_source_data_date'        => $syncReadiness['latest_data_date'],
                'objective_definition_json'      => $objective,
                'alternatives_json'              => null,
                'evidence_summary_json'          => [
                    'metric_key'             => $metricKey,
                    'currency'               => $currency,
                    'timezone'               => $tz,
                    'window_start'           => $windows['start_local']->toDateString(),
                    'window_end'             => $windows['end_local']->toDateString(),
                    'baseline_sufficiency'   => $sufficiencyCheck,
                    'current_stats'          => $currentStats,
                    'baseline_stats'         => $baselineStats,
                    'sync_readiness'         => $this->serializeSyncReadiness($syncReadiness),
                ],
                'candidates_to_emit'             => [],
                'close_existing_open_findings'   => false,
            ];
        }

        // Compute baseline delta, target derivation, pacing, sustained disjoint check & materiality
        $actualVal = (float) $currentStats['value'];
        $baseVal = (float) $baselineStats['value'];
        $effectiveActual = $annEnabled && $actualAnnualized !== null ? $actualAnnualized : $actualVal;
        $effectiveBase = $annEnabled && $baselineAnnualized !== null ? $baselineAnnualized : $baseVal;

        $deltaAmount = round($actualVal - $baseVal, 2);
        $deltaPct = $effectiveBase > 0 ? round((($effectiveActual - $effectiveBase) / $effectiveBase) * 100, 2) : null;

        $compYtdBase = $comparableBaselineStats['value'] ?? null;
        $compYtdDeltaPct = ($compYtdBase !== null && $compYtdBase > 0)
            ? round((($actualVal - $compYtdBase) / $compYtdBase) * 100, 2)
            : null;
        $compYtdDeltaAmt = ($compYtdBase !== null) ? round($actualVal - $compYtdBase, 2) : null;

        $targetCfg = $objective['target'] ?? [];
        $targetCalc = $this->computeTargetAndPacing(
            $windows,
            $targetCfg,
            $effectiveBase,
            $effectiveActual,
            $baseVal,
            $compYtdBase,
            $actualVal
        );

        // Disjoint consecutive period count for baseline_growth / sustained_milestone
        $sustainedEval = $this->evaluateDisjointSustainedPeriods(
            $client,
            $metricKey,
            $objective,
            $windows,
            $targetCfg,
            $evaluationMode,
            $asOfUtc
        );

        // When sustained_milestone achieves consecutive periods, promote combined multi-period totals & bounds
        if ($objType === 'sustained_milestone' && ! empty($sustainedEval['combined'])) {
            $comb = $sustainedEval['combined'];
            $windows['period_key'] = $comb['period_key'];
            $windows['start_local'] = $comb['start_local'];
            $windows['end_local'] = $comb['end_local'];
            $windows['baseline'] = [
                'start_local' => $comb['baseline_start_local'],
                'end_local'   => $comb['baseline_end_local'],
                'start_utc'   => $comb['baseline_start_utc'],
                'end_utc'     => $comb['baseline_end_utc'],
            ];
            $currentStats = $comb['combined_current_stats'];
            $baselineStats = [
                'mode'         => $baselineMode,
                'value'        => $comb['baseline_value'],
                'orders_count' => $comb['baseline_orders_count'],
            ];
            $actualVal = (float) $comb['actual_value'];
            $baseVal = (float) $comb['baseline_value'];
            $effectiveActual = $actualVal;
            $effectiveBase = $baseVal;
            $deltaAmount = (float) $comb['delta_amount'];
            $deltaPct = $comb['delta_pct'];
            $targetCalc = $this->computeTargetAndPacing(
                $windows,
                $targetCfg,
                $effectiveBase,
                $effectiveActual,
                $baseVal,
                $compYtdBase,
                $actualVal
            );
        }

        $materialityCheck = $this->checkCurrentMateriality(
            $objective['materiality_gates'] ?? [],
            $currentStats,
            $compYtdDeltaAmt ?? $deltaAmount
        );

        // Classify State + Valence + Candidate Findings
        $classified = $this->classifyAndBuildFindings(
            client: $client,
            objective: $objective,
            windows: $windows,
            currentStats: $currentStats,
            baselineStats: $baselineStats,
            compYtdBase: $compYtdBase,
            compYtdDeltaPct: $compYtdDeltaPct,
            compYtdDeltaAmt: $compYtdDeltaAmt,
            deltaAmount: $deltaAmount,
            deltaPct: $deltaPct,
            targetCalc: $targetCalc,
            sustainedEval: $sustainedEval,
            materialityCheck: $materialityCheck,
            currency: $currency,
            evaluationMode: $evaluationMode
        );

        $evidenceSummary = [
            'metric_key'               => $metricKey,
            'metric_unit'              => $semantics['unit'],
            'currency'                 => $currency,
            'timezone'                 => $tz,
            'window_start'             => $windows['start_local']->toDateString(),
            'window_end'               => $windows['end_local']->toDateString(),
            'baseline_start'           => ($windows['baseline']['start_local'] ?? null)?->toDateString(),
            'baseline_end'             => ($windows['baseline']['end_local'] ?? null)?->toDateString(),
            'annualization'            => $annEnabled ? [
                'enabled'           => true,
                'method'            => $annMethod,
                'actual_annualized' => $actualAnnualized,
                'base_annualized'   => $baselineAnnualized,
            ] : ['enabled' => false],
            'comparable_ytd'           => $comparableBaselineStats ? [
                'start'           => $windows['comparable_baseline']['start_local']->toDateString(),
                'end'             => $windows['comparable_baseline']['end_local']->toDateString(),
                'baseline_value'  => $compYtdBase,
                'delta_amount'    => $compYtdDeltaAmt,
                'delta_pct'       => $compYtdDeltaPct,
            ] : null,
            'target_pacing'            => $targetCalc,
            'baseline_sufficiency'     => $sufficiencyCheck,
            'materiality_gates'        => $materialityCheck,
            'sustained_periods'        => $sustainedEval,
            'current_stats'            => $currentStats,
            'baseline_stats'           => $baselineStats,
            'sync_readiness'           => $this->serializeSyncReadiness($syncReadiness),
            'attribution_disclaimer'   => 'Observed commercial performance relative to baseline; causal attribution to specific campaigns or Technopath interventions is not assumed without independent attribution evidence.',
        ];

        return [
            'client_id'                      => $client->id,
            'config_version'                 => $configVersion,
            'config_hash'                    => $configHash,
            'objective_uid'                  => $this->objectiveUid($client->id, $objective['key']),
            'objective_key'                  => $objective['key'],
            'name'                           => $objective['name'],
            'objective_type'                 => $objType,
            'origin_type'                    => $objective['origin']['type'] ?? 'operational_benchmark',
            'verification_status'            => $objective['origin']['verification_status'] ?? 'operational_active',
            'satisfaction_mode'              => 'single',
            'strategic_goal'                 => $objective['alignment']['strategic_goal'],
            'default_pm_project_key'         => $objective['alignment']['jira_project_key'] ?? null,
            'responsible_role'               => $objective['alignment']['default_owner_role'] ?? 'account_manager',
            'responsible_user_id'            => $objective['alignment']['responsible_user_id'] ?? null,
            'metric_key'                     => $metricKey,
            'metric_unit'                    => $semantics['unit'],
            'currency_code'                  => $currency,
            'timezone'                       => $tz,
            'evaluation_mode'                => $evaluationMode,
            'period_key'                     => $windows['period_key'],
            'is_period_closed'               => (bool) $windows['is_period_closed'],
            'window_start'                   => $windows['start_local']->toDateString(),
            'window_end'                     => $windows['end_local']->toDateString(),
            'baseline_start'                 => ($windows['baseline']['start_local'] ?? null)?->toDateString(),
            'baseline_end'                   => ($windows['baseline']['end_local'] ?? null)?->toDateString(),
            'actual_value'                   => round($actualVal, 2),
            'annualized_actual_value'        => $actualAnnualized,
            'baseline_value'                 => round($baseVal, 2),
            'annualized_baseline_value'      => $baselineAnnualized,
            'comparable_ytd_baseline_value'  => $compYtdBase !== null ? round($compYtdBase, 2) : null,
            'target_value'                   => $targetCalc['target_value'],
            'expected_paced_value'           => $targetCalc['expected_paced_value'],
            'delta_amount'                   => $compYtdBase !== null ? $compYtdDeltaAmt : $deltaAmount,
            'delta_pct'                      => $compYtdBase !== null ? $compYtdDeltaPct : $deltaPct,
            'comparable_ytd_delta_pct'       => $compYtdDeltaPct,
            'target_achievement_pct'         => $targetCalc['target_achievement_pct'],
            'paced_variance_pct'             => $targetCalc['paced_variance_pct'],
            'consecutive_qualifying_periods' => $sustainedEval['consecutive_count'],
            'evaluation_state'               => $classified['evaluation_state'],
            'valence'                        => $classified['valence'],
            'confidence_score'               => $classified['confidence_score'],
            'freshness_state'                => $syncReadiness['freshness_state'],
            'latest_source_sync_at'          => $syncReadiness['latest_sync_at'],
            'latest_source_data_date'        => $syncReadiness['latest_data_date'],
            'objective_definition_json'      => $objective,
            'alternatives_json'              => null,
            'evidence_summary_json'          => $evidenceSummary,
            'candidates_to_emit'             => $classified['candidates'],
            'close_existing_open_findings'   => $classified['close_existing'],
        ];
    }

    /**
     * Evaluate multi-alternative contractual commitment (e.g. ANY_OF: ScaleSmart +X% OR Internet-derived ERP +Y%)
     * generically without substituting Magento/GA4 for unprovisioned ERP metrics.
     *
     * @return array<string, mixed>
     */
    protected function evaluateCompositeCommitment(
        Client $client,
        array $objective,
        array $windows,
        array $syncReadiness,
        int $configVersion,
        string $configHash,
        string $currency,
        string $tz,
        CarbonImmutable $asOfUtc,
        string $evaluationMode
    ): array {
        $satisfactionMode = (string) ($objective['satisfaction_mode'] ?? 'any_of');
        $alts = $objective['commitment_alternatives'] ?? [];
        $annCfg = $objective['measurement_period']['annualization'] ?? [];
        $annEnabled = ! empty($annCfg['enabled']);
        $annMethod = (string) ($annCfg['method'] ?? 'months_12_ratio');
        [$actualFactor, $baseFactor] = $annEnabled
            ? $this->computeAnnualizationFactors($windows, $annMethod)
            : [1.0, 1.0];

        $evaluatedAlts = [];
        $anyAchieved = false;
        $anyNotMeasurable = false;
        $allAchieved = true;
        $primaryAlt = null;

        foreach ($alts as $alt) {
            $mKey = (string) ($alt['metric_key'] ?? '');
            $sem = FindingMetricRegistry::getMetricSemantics($mKey);
            $altLabel = (string) ($alt['label'] ?? ($alt['key'] ?? $mKey));
            $altTargetPct = (float) ($alt['target']['value'] ?? 0.0);

            if (! FindingMetricRegistry::isMetricAvailableForClient($client, $mKey)) {
                $anyNotMeasurable = true;
                $allAchieved = false;
                $evaluatedAlts[] = [
                    'key'              => $alt['key'],
                    'label'            => $altLabel,
                    'metric_key'       => $mKey,
                    'status'           => 'not_measurable',
                    'measurable'       => false,
                    'target_pct'       => $altTargetPct,
                    'actual_value'     => null,
                    'baseline_value'   => null,
                    'annualized_actual'=> null,
                    'annualized_base'  => null,
                    'delta_pct'        => null,
                    'achieved'         => null,
                    'reason'           => 'Agreed ERP-based reporting and attribution methodology (including consistent treatment of ScaleSmart transactions) is not connected; Magento/GA4 is not substituted.',
                ];
                continue;
            }

            if (! $syncReadiness['ready']) {
                $anyNotMeasurable = true;
                $allAchieved = false;
                $evaluatedAlts[] = [
                    'key'        => $alt['key'],
                    'label'      => $altLabel,
                    'metric_key' => $mKey,
                    'status'     => 'stale_sync',
                    'measurable' => false,
                    'target_pct' => $altTargetPct,
                    'achieved'   => null,
                    'reason'     => $syncReadiness['reason'],
                ];
                continue;
            }

            $curStats = $this->measureMetricWithProvenance($client, $mKey, $windows['start_utc'], $windows['end_utc'], $evaluationMode, $asOfUtc);
            $baseStats = $this->resolveBaselineStats($client, $mKey, $windows, $alt['baseline'] ?? ($objective['baseline'] ?? []), $evaluationMode, $asOfUtc);

            $actVal = $curStats['value'];
            $baseVal = $baseStats['value'];
            $annAct = ($annEnabled && $actVal !== null) ? round($actVal * $actualFactor, 2) : $actVal;
            $annBase = ($annEnabled && $baseVal !== null) ? round($baseVal * $baseFactor, 2) : $baseVal;

            $effAct = $annAct ?? $actVal;
            $effBase = $annBase ?? $baseVal;

            $pct = ($effAct !== null && $effBase !== null && $effBase > 0)
                ? round((($effAct - $effBase) / $effBase) * 100, 2)
                : null;

            $met = $pct !== null && $pct >= $altTargetPct;
            if ($met) {
                $anyAchieved = true;
            } else {
                $allAchieved = false;
            }

            $altRow = [
                'key'               => $alt['key'],
                'label'             => $altLabel,
                'metric_key'        => $mKey,
                'status'            => $pct === null ? 'insufficient_history' : ($met ? 'threshold_met' : 'below_threshold'),
                'measurable'        => $pct !== null,
                'target_pct'        => $altTargetPct,
                'actual_value'      => $actVal,
                'baseline_value'    => $baseVal,
                'annualized_actual' => $annAct,
                'annualized_base'   => $annBase,
                'delta_pct'         => $pct,
                'achieved'          => $met,
                'current_stats'     => $curStats,
                'baseline_stats'    => $baseStats,
            ];
            $evaluatedAlts[] = $altRow;
            if ($primaryAlt === null) {
                $primaryAlt = $altRow;
            }
        }

        $isDraft = ($objective['origin']['type'] ?? '') === 'discussion_draft'
            || ($objective['origin']['verification_status'] ?? '') === 'discussion_draft_unconfirmed';
        $isClosed = (bool) $windows['is_period_closed'];
        $inRamp = ! empty($windows['in_ramp_period']);

        if ($isDraft || $evaluationMode === self::MODE_DRAFT_SIMULATION) {
            $state = 'draft_simulated';
            $valence = FindingValence::Informational->value;
        } elseif (! $syncReadiness['ready']) {
            $state = 'stale_sync';
            $valence = FindingValence::Informational->value;
        } elseif (! $isClosed) {
            $state = $inRamp ? 'in_ramp_period' : 'calibrating';
            $valence = FindingValence::Informational->value;
        } elseif ($satisfactionMode === 'any_of') {
            if ($anyAchieved) {
                $state = 'achieved';
                $valence = FindingValence::Positive->value;
            } elseif ($anyNotMeasurable) {
                $state = 'not_measurable';
                $valence = FindingValence::Informational->value;
            } else {
                $state = 'shortfall';
                $valence = FindingValence::Negative->value;
            }
        } else {
            if ($allAchieved && ! $anyNotMeasurable) {
                $state = 'achieved';
                $valence = FindingValence::Positive->value;
            } elseif ($anyNotMeasurable) {
                $state = 'not_measurable';
                $valence = FindingValence::Informational->value;
            } else {
                $state = 'shortfall';
                $valence = FindingValence::Negative->value;
            }
        }

        $candidates = [];
        // Emit finding only if confirmed live/replay (NEVER draft), closed, and clearly achieved or measurable shortfall
        if (! $isDraft && $evaluationMode !== self::MODE_DRAFT_SIMULATION && $isClosed && in_array($state, ['achieved', 'shortfall'], true)) {
            if ($state === 'achieved' && ! empty($objective['finding_emission']['emit_positive'])) {
                $winningAlt = collect($evaluatedAlts)->firstWhere('achieved', true) ?? $primaryAlt;
                $gainAmt = ($winningAlt['actual_value'] ?? 0) - ($winningAlt['baseline_value'] ?? 0);
                $candidates[] = $this->makeCompositeFindingCandidate($client, $objective, $windows, $evaluatedAlts, $winningAlt, true, $gainAmt, $currency);
            } elseif ($state === 'shortfall' && ! empty($objective['finding_emission']['emit_negative'])) {
                $candidates[] = $this->makeCompositeFindingCandidate($client, $objective, $windows, $evaluatedAlts, $primaryAlt, false, 0.0, $currency);
            }
        }

        return [
            'client_id'                      => $client->id,
            'config_version'                 => $configVersion,
            'config_hash'                    => $configHash,
            'objective_uid'                  => $this->objectiveUid($client->id, $objective['key']),
            'objective_key'                  => $objective['key'],
            'name'                           => $objective['name'],
            'objective_type'                 => 'composite_commitment',
            'origin_type'                    => $objective['origin']['type'] ?? 'discussion_draft',
            'verification_status'            => $objective['origin']['verification_status'] ?? 'discussion_draft_unconfirmed',
            'satisfaction_mode'              => $satisfactionMode,
            'strategic_goal'                 => $objective['alignment']['strategic_goal'],
            'default_pm_project_key'         => $objective['alignment']['jira_project_key'] ?? null,
            'responsible_role'               => $objective['alignment']['default_owner_role'] ?? 'account_manager',
            'responsible_user_id'            => $objective['alignment']['responsible_user_id'] ?? null,
            'metric_key'                     => (string) ($primaryAlt['metric_key'] ?? ($alts[0]['metric_key'] ?? 'commerce.qualified_net_revenue')),
            'metric_unit'                    => 'currency',
            'currency_code'                  => $currency,
            'timezone'                       => $tz,
            'evaluation_mode'                => $evaluationMode,
            'period_key'                     => $windows['period_key'],
            'is_period_closed'               => $isClosed,
            'window_start'                   => $windows['start_local']->toDateString(),
            'window_end'                     => $windows['end_local']->toDateString(),
            'baseline_start'                 => ($windows['baseline']['start_local'] ?? null)?->toDateString(),
            'baseline_end'                   => ($windows['baseline']['end_local'] ?? null)?->toDateString(),
            'actual_value'                   => $primaryAlt['actual_value'] ?? null,
            'annualized_actual_value'        => $primaryAlt['annualized_actual'] ?? null,
            'baseline_value'                 => $primaryAlt['baseline_value'] ?? null,
            'annualized_baseline_value'      => $primaryAlt['annualized_base'] ?? null,
            'comparable_ytd_baseline_value'  => null,
            'target_value'                   => ($primaryAlt['annualized_base'] ?? $primaryAlt['baseline_value'] ?? null) !== null
                ? round((float) ($primaryAlt['annualized_base'] ?? $primaryAlt['baseline_value']) * (1 + (((float) ($primaryAlt['target_pct'] ?? 0)) / 100.0)), 2)
                : null,
            'expected_paced_value'           => null,
            'delta_amount'                   => ($primaryAlt['actual_value'] ?? null) !== null && ($primaryAlt['baseline_value'] ?? null) !== null
                ? round((float) $primaryAlt['actual_value'] - (float) $primaryAlt['baseline_value'], 2)
                : null,
            'delta_pct'                      => $primaryAlt['delta_pct'] ?? null,
            'comparable_ytd_delta_pct'       => null,
            'target_achievement_pct'         => null,
            'paced_variance_pct'             => null,
            'consecutive_qualifying_periods' => $anyAchieved ? 1 : 0,
            'evaluation_state'               => $state,
            'valence'                        => $valence,
            'confidence_score'               => $anyNotMeasurable ? 0.65 : 0.90,
            'freshness_state'                => $syncReadiness['freshness_state'],
            'latest_source_sync_at'          => $syncReadiness['latest_sync_at'],
            'latest_source_data_date'        => $syncReadiness['latest_data_date'],
            'objective_definition_json'      => $objective,
            'alternatives_json'              => $evaluatedAlts,
            'evidence_summary_json'          => [
                'currency'            => $currency,
                'timezone'            => $tz,
                'window_start'        => $windows['start_local']->toDateString(),
                'window_end'          => $windows['end_local']->toDateString(),
                'satisfaction_mode'   => $satisfactionMode,
                'engagement_metadata' => [
                    'commencement_date'     => $windows['commencement_date'] ?? null,
                    'official_window_start' => $windows['official_window_start'] ?? null,
                    'official_window_end'   => $windows['official_window_end'] ?? null,
                    'in_ramp_period'        => $inRamp,
                ],
                'alternatives'        => $evaluatedAlts,
                'sync_readiness'      => $this->serializeSyncReadiness($syncReadiness),
            ],
            'candidates_to_emit'             => $candidates,
            'close_existing_open_findings'   => false,
        ];
    }

    /**
     * Measure metric value with complete PayPal/core-deposit/whale-order/unique-account provenance,
     * supporting both reconciled live mode and zero-look-ahead point-in-time historical replay.
     *
     * @return array<string, mixed>
     */
    public function measureMetricWithProvenance(
        Client $client,
        string $metricKey,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
        string $evaluationMode,
        CarbonImmutable $asOfUtc
    ): array {
        if (! str_starts_with($metricKey, 'commerce.qualified_')) {
            $val = FindingMetricRegistry::resolveMetric($client, $metricKey, $startUtc->toCarbon(), $endUtc->toCarbon());
            return [
                'metric_key'          => $metricKey,
                'value'               => $val,
                'orders_count'        => 0,
                'unique_accounts'     => 0,
                'max_single_order'    => 0.0,
                'top_order_share_pct' => 0.0,
                'classifications'     => [],
                'point_in_time'       => false,
            ];
        }

        $isPit = $evaluationMode === self::MODE_HISTORICAL_REPLAY_PIT;

        $query = CommerceOrder::where('client_id', $client->id)
            ->whereBetween('order_date', [$startUtc->toDateTimeString(), $endUtc->toDateTimeString()]);

        if (! $isPit) {
            $query->where('is_valid', true);
        } else {
            // Point-in-time: include orders that are currently valid OR were only excluded later by a post-cutoff full refund
            $query->where(function ($q) use ($asOfUtc) {
                $q->where('is_valid', true)
                    ->orWhere(function ($rq) use ($asOfUtc) {
                        $rq->where('exclusion_reason', 'fully_refunded')
                            ->whereNotNull('refund_date')
                            ->where('refund_date', '>', $asOfUtc->toDateTimeString());
                    });
            });
        }

        $rows = $query->get([
            'id',
            'order_date',
            'refund_date',
            'collected_at',
            'net_revenue',
            'qualifying_order_value',
            'gross_revenue',
            'refunded_revenue',
            'canceled_revenue',
            'outstanding_core_deposit',
            'settlement_unverified_revenue',
            'qualification_classification',
            'exclusion_reason',
            'canonical_account_id',
            'customer_identity_hash',
        ]);

        $totalNet = 0.0;
        $ordersCount = 0;
        $maxOrder = 0.0;
        $accounts = [];
        $byClass = [];
        $coreDepositDeducted = 0.0;
        $backfilledAfterCutoffCount = 0;
        $subsequentRefundDelta = 0.0;

        foreach ($rows as $row) {
            $effectiveNet = (float) $row->net_revenue;

            if ($isPit && $row->refund_date && CarbonImmutable::instance($row->refund_date)->utc()->gt($asOfUtc)) {
                // Refund happened AFTER $asOfUtc: reconstruct pre-refund value to prevent look-ahead bias
                $preRefundVal = max(0.0, round((float) $row->gross_revenue - (float) $row->canceled_revenue - (float) $row->outstanding_core_deposit, 2));
                $subsequentRefundDelta += round($effectiveNet - $preRefundVal, 2);
                $effectiveNet = $preRefundVal;
            }

            if ($isPit && $row->collected_at && CarbonImmutable::instance($row->collected_at)->utc()->gt($asOfUtc)) {
                $backfilledAfterCutoffCount++;
            }

            $totalNet += $effectiveNet;
            $ordersCount++;
            if ($effectiveNet > $maxOrder) {
                $maxOrder = $effectiveNet;
            }

            $coreDepositDeducted += (float) ($row->outstanding_core_deposit ?? 0.0);

            $accId = $row->canonical_account_id ?: $row->customer_identity_hash;
            if (! empty($accId)) {
                $accounts[(string) $accId] = true;
            }

            $cls = (string) ($row->qualification_classification ?: 'unknown');
            if (! isset($byClass[$cls])) {
                $byClass[$cls] = ['orders' => 0, 'net_revenue' => 0.0];
            }
            $byClass[$cls]['orders']++;
            $byClass[$cls]['net_revenue'] = round($byClass[$cls]['net_revenue'] + $effectiveNet, 2);
        }

        $totalNet = round($totalNet, 2);
        $topShare = $totalNet > 0 ? round(($maxOrder / $totalNet) * 100, 2) : 0.0;

        $metricValue = match ($metricKey) {
            'commerce.qualified_orders' => (float) $ordersCount,
            'commerce.qualified_aov'    => $ordersCount > 0 ? round($totalNet / $ordersCount, 2) : 0.0,
            default                     => $totalNet,
        };

        $paypalUnverified = $byClass[OrderQualificationResult::CLASS_QUALIFIED_SETTLEMENT_UNVERIFIED]
            ?? ['orders' => 0, 'net_revenue' => 0.0];

        return [
            'metric_key'                     => $metricKey,
            'value'                          => $metricValue,
            'total_qualified_net_revenue'    => $totalNet,
            'orders_count'                   => $ordersCount,
            'unique_accounts'                => count($accounts),
            'max_single_order'               => round($maxOrder, 2),
            'top_order_share_pct'            => $topShare,
            'core_deposit_deducted'          => round($coreDepositDeducted, 2),
            'paypal_settlement_unverified'   => $paypalUnverified,
            'classifications'                => $byClass,
            'point_in_time'                  => $isPit,
            'backfilled_after_cutoff_orders' => $backfilledAfterCutoffCount,
            'subsequent_refund_delta'        => round($subsequentRefundDelta, 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveBaselineStats(
        Client $client,
        string $metricKey,
        array $windows,
        array $baselineCfg,
        string $evaluationMode,
        CarbonImmutable $asOfUtc
    ): array {
        $mode = (string) ($baselineCfg['mode'] ?? 'prior_year_same_period');
        if ($mode === 'fixed_amount') {
            return [
                'mode'           => 'fixed_amount',
                'value'          => round((float) ($baselineCfg['amount'] ?? 0.0), 2),
                'orders_count'   => null,
                'classifications'=> [],
            ];
        }

        $bWin = $windows['baseline'] ?? null;
        if (! $bWin) {
            return ['mode' => $mode, 'value' => null, 'orders_count' => 0];
        }

        $stats = $this->measureMetricWithProvenance(
            $client,
            $metricKey,
            $bWin['start_utc'],
            $bWin['end_utc'],
            $evaluationMode,
            $asOfUtc
        );
        $stats['mode'] = $mode;

        return $stats;
    }

    /**
     * Validate baseline sufficiency independently of current-period materiality thresholds.
     *
     * @return array{passed: bool, reasons: array<int, string>, coverage_days_observed: int}
     */
    protected function checkBaselineSufficiency(
        Client $client,
        array $cfg,
        array $baselineStats,
        ?array $bWin,
        string $baselineMode,
        string $evaluationMode,
        CarbonImmutable $asOfUtc
    ): array {
        $reasons = [];
        $minBaseVal = (float) ($cfg['min_baseline_value'] ?? 1.0);
        $minBaseOrders = (int) ($cfg['min_baseline_orders'] ?? 1);
        $minCoverageDays = (int) ($cfg['min_coverage_days'] ?? 0);

        $bVal = $baselineStats['value'];
        if ($bVal === null || $bVal <= 0.0) {
            $reasons[] = 'Baseline value is zero, negative, or missing; percentage lift cannot be safely computed.';
        } elseif ($bVal < $minBaseVal) {
            $reasons[] = sprintf('Baseline value (%.2f) is below minimum sufficiency threshold (%.2f).', $bVal, $minBaseVal);
        }

        if ($baselineMode !== 'fixed_amount') {
            $bOrders = (int) ($baselineStats['orders_count'] ?? 0);
            if ($bOrders < $minBaseOrders) {
                $reasons[] = "Baseline orders ({$bOrders}) below minimum required ({$minBaseOrders}).";
            }
        }

        $coverageDays = 0;
        if ($minCoverageDays > 0 && $baselineMode !== 'fixed_amount') {
            $minDateRaw = CommerceOrder::where('client_id', $client->id)->where('is_valid', true)->min('order_date');
            $coverageEnd = $asOfUtc;
            if ($minDateRaw) {
                $earliest = CarbonImmutable::parse($minDateRaw)->utc();
                $coverageDays = max(0, (int) $earliest->diffInDays($coverageEnd));
            }
            if ($bWin && $minDateRaw) {
                $earliest = CarbonImmutable::parse($minDateRaw)->utc();
                if ($earliest->gt($bWin['start_utc']->addDays(14))) {
                    $reasons[] = sprintf(
                        'Verified order history begins on %s, covering insufficient history for baseline starting %s.',
                        $earliest->toDateString(),
                        $bWin['start_utc']->toDateString()
                    );
                }
            }
            if ($coverageDays < $minCoverageDays) {
                $reasons[] = "Observed continuous coverage ({$coverageDays}d) is shorter than required {$minCoverageDays}d baseline coverage.";
            }
        }

        return [
            'passed'                 => empty($reasons),
            'reasons'                => $reasons,
            'coverage_days_observed' => $coverageDays,
            'min_baseline_value'     => $minBaseVal,
            'min_coverage_days'      => $minCoverageDays,
        ];
    }

    /**
     * Check current-period materiality & concentration independently of baseline sufficiency.
     *
     * @return array<string, mixed>
     */
    protected function checkCurrentMateriality(array $cfg, array $currentStats, ?float $deltaAmount): array
    {
        $minOrders = (int) ($cfg['min_current_orders'] ?? 1);
        $minPosCur = (float) ($cfg['min_positive_current_value'] ?? 0.0);
        $minAbsDelta = (float) ($cfg['min_absolute_delta_amount'] ?? 0.0);
        $maxTopShare = (float) ($cfg['sustained_confirmation']['max_single_order_concentration_pct'] ?? 100.0);
        $minUniqueAcc = (int) ($cfg['sustained_confirmation']['min_unique_accounts'] ?? 0);

        $orders = (int) ($currentStats['orders_count'] ?? 0);
        $val = (float) ($currentStats['value'] ?? 0.0);
        $topShare = (float) ($currentStats['top_order_share_pct'] ?? 0.0);
        $uniqueAcc = (int) ($currentStats['unique_accounts'] ?? 0);

        $reasons = [];
        if ($orders < $minOrders) {
            $reasons[] = "Current orders ({$orders}) below materiality gate ({$minOrders}).";
        }
        if ($minAbsDelta > 0 && $deltaAmount !== null && abs($deltaAmount) < $minAbsDelta) {
            $reasons[] = sprintf('Absolute delta (%.2f) below materiality threshold (%.2f).', abs($deltaAmount), $minAbsDelta);
        }

        $positiveExtrasPassed = true;
        $positiveReasons = [];
        if ($minPosCur > 0 && $val < $minPosCur) {
            $positiveExtrasPassed = false;
            $positiveReasons[] = sprintf('Current value (%.2f) below positive materiality threshold (%.2f).', $val, $minPosCur);
        }
        $whaleConcentrated = ($topShare > $maxTopShare);
        if ($whaleConcentrated) {
            $positiveExtrasPassed = false;
            $positiveReasons[] = sprintf('Single order represents %.1f%% of period revenue (exceeds %.1f%% concentration cap).', $topShare, $maxTopShare);
        }
        if ($minUniqueAcc > 0 && $uniqueAcc < $minUniqueAcc) {
            $positiveExtrasPassed = false;
            $positiveReasons[] = "Distinct buying accounts ({$uniqueAcc}) below minimum breadth ({$minUniqueAcc}).";
        }

        return [
            'base_passed'           => empty($reasons),
            'positive_passed'       => empty($reasons) && $positiveExtrasPassed,
            'whale_concentrated'    => $whaleConcentrated,
            'top_order_share_pct'   => $topShare,
            'unique_accounts'       => $uniqueAcc,
            'reasons'               => $reasons,
            'positive_reasons'      => $positiveReasons,
        ];
    }

    /**
     * Evaluate full-year target, expected paced progress at date, and explicit tolerance comparison.
     *
     * @return array<string, mixed>
     */
    protected function computeTargetAndPacing(
        array $windows,
        array $targetCfg,
        float $effectiveBase,
        float $effectiveActual,
        float $fullBaselineVal,
        ?float $compYtdBaseVal,
        float $actualVal
    ): array {
        $mode = (string) ($targetCfg['mode'] ?? 'percentage_lift_over_baseline');
        $rawTargetParam = (float) ($targetCfg['value'] ?? 0.0);

        // Full-period target ALWAYS derived from full-year/full-period baseline, NEVER partial YTD
        $targetValue = match ($mode) {
            'absolute_amount', 'period_run_rate' => round($rawTargetParam, 2),
            default                              => round($effectiveBase * (1 + ($rawTargetParam / 100.0)), 2),
        };

        $pacingModel = (string) ($targetCfg['pacing_model'] ?? 'none');
        $elapsedPct = (float) ($windows['elapsed_pct'] ?? 100.0);
        $expectedPaced = $targetValue;

        if ($pacingModel === 'prior_year_seasonal_share' && $compYtdBaseVal !== null && $fullBaselineVal > 0 && empty($windows['is_period_closed'])) {
            $seasonalShare = min(1.0, max(0.0, $compYtdBaseVal / $fullBaselineVal));
            $expectedPaced = round($targetValue * $seasonalShare, 2);
        } elseif ($pacingModel === 'linear_elapsed_days' && empty($windows['is_period_closed'])) {
            $expectedPaced = round($targetValue * ($elapsedPct / 100.0), 2);
        }

        $targetAchievementPct = $targetValue > 0 ? round(($effectiveActual / $targetValue) * 100, 2) : null;

        $toleranceBasis = (string) ($targetCfg['tolerance_basis'] ?? 'paced_target_ratio');
        $pacedVarPct = null;
        if ($toleranceBasis === 'paced_target_ratio' && $expectedPaced > 0) {
            $pacedVarPct = round((($effectiveActual - $expectedPaced) / $expectedPaced) * 100, 2);
        } elseif ($toleranceBasis === 'full_target_ratio' && $targetValue > 0) {
            $pacedVarPct = round((($effectiveActual - $targetValue) / $targetValue) * 100, 2);
        } elseif ($toleranceBasis === 'baseline_growth_pct_points' && $effectiveBase > 0) {
            $growthPct = (($effectiveActual - $effectiveBase) / $effectiveBase) * 100;
            $pacedVarPct = round($growthPct - $rawTargetParam, 2);
        }

        return [
            'mode'                   => $mode,
            'parameter_value'        => $rawTargetParam,
            'target_value'           => $targetValue,
            'pacing_model'           => $pacingModel,
            'tolerance_basis'        => $toleranceBasis,
            'expected_paced_value'   => $expectedPaced,
            'target_achievement_pct' => $targetAchievementPct,
            'paced_variance_pct'     => $pacedVarPct,
            'elapsed_pct'            => $elapsedPct,
            'milestones'             => $this->evaluateMilestones($targetCfg['milestones'] ?? [], $actualVal, $fullBaselineVal, $targetValue),
        ];
    }

    /**
     * Evaluate STRICTLY DISJOINT historical windows to prove genuine sustained trends.
     *
     * @return array<string, mixed>
     */
    protected function evaluateDisjointSustainedPeriods(
        Client $client,
        string $metricKey,
        array $objective,
        array $windows,
        array $targetCfg,
        string $evaluationMode,
        CarbonImmutable $asOfUtc
    ): array {
        $disjoint = $windows['disjoint_windows'] ?? [];
        if (empty($disjoint)) {
            return ['consecutive_count' => 0, 'required_count' => 1, 'windows' => []];
        }

        $required = max(1, (int) ($objective['materiality_gates']['sustained_confirmation']['min_consecutive_periods'] ?? 1));
        $reqGrowthPct = (float) ($targetCfg['value'] ?? 0.0);
        $consecutive = 0;
        $evaluatedSubs = [];
        $qualifyingSubs = [];
        $allPriorQualify = true;

        foreach ($disjoint as $sub) {
            $cStats = $this->measureMetricWithProvenance($client, $metricKey, $sub['start_utc'], $sub['end_utc'], $evaluationMode, $asOfUtc);
            $bStats = ! empty($sub['baseline'])
                ? $this->measureMetricWithProvenance($client, $metricKey, $sub['baseline']['start_utc'], $sub['baseline']['end_utc'], $evaluationMode, $asOfUtc)
                : ['value' => null, 'orders_count' => 0];

            $cv = $cStats['value'];
            $bv = $bStats['value'];
            $deltaAmt = ($cv !== null && $bv !== null) ? round($cv - $bv, 2) : null;
            $pct = ($cv !== null && $bv !== null && $bv > 0) ? round((($cv - $bv) / $bv) * 100, 2) : null;
            $qualifies = $pct !== null && $pct >= $reqGrowthPct && ($cStats['orders_count'] ?? 0) >= (int) ($objective['materiality_gates']['min_current_orders'] ?? 1);

            $subRow = [
                'period_key'          => $sub['period_key'],
                'start'               => $sub['start_local']->toDateString(),
                'end'                 => $sub['end_local']->toDateString(),
                'start_local'         => $sub['start_local'],
                'end_local'           => $sub['end_local'],
                'start_utc'           => $sub['start_utc'],
                'end_utc'             => $sub['end_utc'],
                'baseline_start'      => ! empty($sub['baseline']) ? $sub['baseline']['start_local']->toDateString() : null,
                'baseline_end'        => ! empty($sub['baseline']) ? $sub['baseline']['end_local']->toDateString() : null,
                'baseline_start_local'=> $sub['baseline']['start_local'] ?? null,
                'baseline_end_local'  => $sub['baseline']['end_local'] ?? null,
                'baseline_start_utc'  => $sub['baseline']['start_utc'] ?? null,
                'baseline_end_utc'    => $sub['baseline']['end_utc'] ?? null,
                'actual'              => $cv,
                'baseline'            => $bv,
                'delta_amount'        => $deltaAmt,
                'delta_pct'           => $pct,
                'orders_count'        => (int) ($cStats['orders_count'] ?? 0),
                'baseline_orders'     => (int) ($bStats['orders_count'] ?? 0),
                'unique_accounts'     => (int) ($cStats['unique_accounts'] ?? 0),
                'qualifies'           => $qualifies,
            ];

            if ($allPriorQualify && $qualifies) {
                $consecutive++;
                if ($consecutive <= $required) {
                    $qualifyingSubs[] = $subRow;
                }
            } else {
                $allPriorQualify = false;
            }

            // Strip Carbon objects before persisting JSON in $evaluatedSubs
            $jsonRow = $subRow;
            unset(
                $jsonRow['start_local'],
                $jsonRow['end_local'],
                $jsonRow['start_utc'],
                $jsonRow['end_utc'],
                $jsonRow['baseline_start_local'],
                $jsonRow['baseline_end_local'],
                $jsonRow['baseline_start_utc'],
                $jsonRow['baseline_end_utc']
            );
            $evaluatedSubs[] = $jsonRow;
        }

        $combined = null;
        $sustainedMet = $consecutive >= $required;
        if ($sustainedMet && count($qualifyingSubs) >= $required) {
            $chrono = array_reverse(array_slice($qualifyingSubs, 0, $required));
            $oldest = $chrono[0];
            $newest = $chrono[count($chrono) - 1];

            $combinedCurStats = $this->measureMetricWithProvenance(
                $client,
                $metricKey,
                $oldest['start_utc'],
                $newest['end_utc'],
                $evaluationMode,
                $asOfUtc
            );
            $combinedActual = round((float) array_sum(array_column($chrono, 'actual')), 2);
            $combinedBase = round((float) array_sum(array_column($chrono, 'baseline')), 2);
            $combinedDelta = round($combinedActual - $combinedBase, 2);
            $combinedDeltaPct = $combinedBase > 0 ? round(($combinedDelta / $combinedBase) * 100, 2) : null;

            $periodSummaries = array_map(function (array $p): array {
                unset($p['start_local'], $p['end_local'], $p['start_utc'], $p['end_utc'], $p['baseline_start_local'], $p['baseline_end_local'], $p['baseline_start_utc'], $p['baseline_end_utc']);
                return $p;
            }, $chrono);

            $combined = [
                'period_key'             => count($chrono) > 1 ? "{$oldest['period_key']}..{$newest['period_key']}" : $newest['period_key'],
                'start'                  => $oldest['start'],
                'end'                    => $newest['end'],
                'start_local'            => $oldest['start_local'],
                'end_local'              => $newest['end_local'],
                'baseline_start'         => $oldest['baseline_start'],
                'baseline_end'           => $newest['baseline_end'],
                'baseline_start_local'   => $oldest['baseline_start_local'],
                'baseline_end_local'     => $newest['baseline_end_local'],
                'baseline_start_utc'     => $oldest['baseline_start_utc'],
                'baseline_end_utc'       => $newest['baseline_end_utc'],
                'actual_value'           => $combinedActual,
                'baseline_value'         => $combinedBase,
                'baseline_orders_count'  => (int) array_sum(array_column($chrono, 'baseline_orders')),
                'delta_amount'           => $combinedDelta,
                'delta_pct'              => $combinedDeltaPct,
                'orders_count'           => (int) ($combinedCurStats['orders_count'] ?? array_sum(array_column($chrono, 'orders_count'))),
                'unique_accounts'        => (int) ($combinedCurStats['unique_accounts'] ?? 0),
                'combined_current_stats' => $combinedCurStats,
                'periods'                => $periodSummaries,
            ];
        }

        return [
            'consecutive_count' => $consecutive,
            'required_count'    => $required,
            'sustained_met'     => $sustainedMet,
            'windows'           => $evaluatedSubs,
            'combined'          => $combined,
        ];
    }

    /**
     * Classify scorecard state/valence cleanly and decide which material findings (if any) to emit.
     * Routine evaluations update ONLY the scorecard without emitting noisy findings.
     *
     * @return array<string, mixed>
     */
    protected function classifyAndBuildFindings(
        Client $client,
        array $objective,
        array $windows,
        array $currentStats,
        array $baselineStats,
        ?float $compYtdBase,
        ?float $compYtdDeltaPct,
        ?float $compYtdDeltaAmt,
        float $deltaAmount,
        ?float $deltaPct,
        array $targetCalc,
        array $sustainedEval,
        array $materialityCheck,
        string $currency,
        string $evaluationMode
    ): array {
        $objType = (string) ($objective['objective_type'] ?? 'baseline_growth');
        $targetCfg = $objective['target'] ?? [];
        $emission = $objective['finding_emission'] ?? [];
        $isClosed = (bool) $windows['is_period_closed'];
        $elapsedPct = (float) ($windows['elapsed_pct'] ?? 100.0);
        $minElapsedPct = (float) ($targetCfg['min_elapsed_period_pct'] ?? 0.0);

        $exceedingThresh = (float) ($targetCfg['exceeding_threshold_pct'] ?? 10.0);
        $onTrackTol = (float) ($targetCfg['on_track_tolerance_pct'] ?? -5.0);
        $shortfallThresh = (float) ($targetCfg['shortfall_threshold_pct'] ?? -15.0);

        $candidates = [];
        $closeExisting = false;
        $state = 'on_track';
        $valence = FindingValence::Informational->value;
        $confidence = 0.85;

        if ($evaluationMode === self::MODE_DRAFT_SIMULATION) {
            return [
                'evaluation_state' => 'draft_simulated',
                'valence'          => FindingValence::Informational->value,
                'confidence_score' => 0.70,
                'candidates'       => [],
                'close_existing'   => false,
            ];
        }

        if ($objType === 'sustained_milestone') {
            if (! empty($sustainedEval['sustained_met']) && $materialityCheck['positive_passed']) {
                $state = 'sustained_positive';
                $valence = FindingValence::Positive->value;
                $confidence = 0.92;
                if (! empty($emission['emit_positive'])) {
                    $candidates[] = $this->makeBaselineGrowthFinding(
                        $client,
                        $objective,
                        $windows,
                        'sustained_milestone',
                        true,
                        $currentStats,
                        $baselineStats,
                        $deltaAmount,
                        (float) $deltaPct,
                        $currency,
                        $sustainedEval,
                        $targetCalc['target_value'] ?? null,
                        $targetCalc
                    );
                }
            } elseif (! empty($materialityCheck['whale_concentrated']) && ! empty($sustainedEval['sustained_met'])) {
                $state = 'calibrating';
                $valence = FindingValence::Informational->value;
            } else {
                $state = 'calibrating';
                $valence = FindingValence::Informational->value;
                $closeExisting = true;
            }
        } elseif ($objType === 'baseline_growth') {
            $varianceMetric = $targetCalc['paced_variance_pct'] ?? 0.0;
            $reqVal = (float) ($targetCfg['value'] ?? 0.0);

            if ($deltaPct !== null && $deltaPct >= $reqVal && $materialityCheck['positive_passed']) {
                $state = 'exceeding';
                $valence = FindingValence::Positive->value;
                $confidence = 0.90;
                if ($isClosed && ! empty($emission['emit_positive'])) {
                    $candidates[] = $this->makeBaselineGrowthFinding(
                        $client,
                        $objective,
                        $windows,
                        'period_growth',
                        true,
                        $currentStats,
                        $baselineStats,
                        $deltaAmount,
                        (float) $deltaPct,
                        $currency,
                        $sustainedEval,
                        $targetCalc['target_value'] ?? null,
                        $targetCalc
                    );
                }
            } elseif ($varianceMetric <= $shortfallThresh && $materialityCheck['base_passed'] && $isClosed) {
                $state = 'shortfall';
                $valence = FindingValence::Negative->value;
                $confidence = 0.88;
                if (! empty($emission['emit_negative'])) {
                    $candidates[] = $this->makeBaselineGrowthFinding(
                        $client,
                        $objective,
                        $windows,
                        'period_shortfall',
                        false,
                        $currentStats,
                        $baselineStats,
                        $deltaAmount,
                        (float) $deltaPct,
                        $currency,
                        $sustainedEval,
                        $targetCalc['target_value'] ?? null,
                        $targetCalc
                    );
                }
            } else {
                $state = ($deltaPct !== null && $deltaPct >= 0) ? 'on_track' : 'behind_pace';
                $valence = FindingValence::Informational->value;
                $closeExisting = true;
            }
        } elseif ($objType === 'target_progress') {
            $pacedVar = $targetCalc['paced_variance_pct'];

            if ($elapsedPct < $minElapsedPct && ! $isClosed) {
                $state = 'calibrating';
                $valence = FindingValence::Informational->value;
                $confidence = 0.70;
            } elseif ($pacedVar !== null && $pacedVar >= $exceedingThresh) {
                $state = 'exceeding';
                $valence = FindingValence::Positive->value;
                $confidence = 0.88;
                // Only emit finding for closed period OR unlocked milestone (never on every daily open YTD tick!)
            } elseif ($pacedVar !== null && $pacedVar <= $shortfallThresh && $materialityCheck['base_passed']) {
                $state = 'shortfall';
                $valence = FindingValence::Negative->value;
                $confidence = 0.86;
                if (! empty($emission['emit_negative'])) {
                    $candidates[] = $this->makeTargetShortfallFinding(
                        $client,
                        $objective,
                        $windows,
                        $currentStats,
                        $baselineStats,
                        $compYtdBase,
                        $compYtdDeltaPct,
                        $targetCalc,
                        $currency
                    );
                }
            } elseif ($pacedVar !== null && $pacedVar < $onTrackTol) {
                $state = 'behind_pace';
                $valence = FindingValence::Informational->value;
            } else {
                $state = 'on_track';
                $valence = FindingValence::Informational->value;
                $closeExisting = true;
            }

            // Check explicit milestones (e.g. Surpassed Prior Full-Year Qualified Net Revenue)
            if (! empty($emission['emit_positive']) && $materialityCheck['positive_passed']) {
                foreach ($targetCalc['milestones'] as $ms) {
                    if (! empty($ms['achieved'])) {
                        $candidates[] = $this->makeMilestoneFinding(
                            $client,
                            $objective,
                            $windows,
                            $ms,
                            $currentStats,
                            $baselineStats,
                            $compYtdBase,
                            $compYtdDeltaPct,
                            $targetCalc,
                            $currency
                        );
                        $state = 'exceeding';
                        $valence = FindingValence::Positive->value;
                    }
                }
            }
        }

        return [
            'evaluation_state' => $state,
            'valence'          => $valence,
            'confidence_score' => $confidence,
            'candidates'       => $candidates,
            'close_existing'   => $closeExisting && empty($candidates),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $milestones
     * @return array<int, array<string, mixed>>
     */
    protected function evaluateMilestones(array $milestones, float $actualVal, float $fullBaselineVal, float $targetValue): array
    {
        $out = [];
        foreach ($milestones as $ms) {
            if (! is_array($ms) || empty($ms['key'])) {
                continue;
            }
            $comp = (string) ($ms['comparison'] ?? 'actual_gt_prior_full_year');
            $achieved = match ($comp) {
                'actual_gt_target'          => $targetValue > 0 && $actualVal >= $targetValue,
                'actual_gt_prior_full_year' => $fullBaselineVal > 0 && $actualVal > $fullBaselineVal,
                default                     => false,
            };
            $out[] = [
                'key'         => (string) $ms['key'],
                'label'       => (string) ($ms['label'] ?? $ms['key']),
                'comparison'  => $comp,
                'achieved'    => $achieved,
                'margin_amt'  => round($actualVal - ($comp === 'actual_gt_target' ? $targetValue : $fullBaselineVal), 2),
            ];
        }

        return $out;
    }

    /**
     * @return array{0: float, 1: float}
     */
    protected function computeAnnualizationFactors(array $windows, string $method): array
    {
        if ($method === 'days_365_ratio') {
            $aDays = max(1, $windows['start_local']->diffInDays($windows['end_local']) + 1);
            $bDays = ! empty($windows['baseline'])
                ? max(1, $windows['baseline']['start_local']->diffInDays($windows['baseline']['end_local']) + 1)
                : $aDays;
            return [365.0 / $aDays, 365.0 / $bDays];
        }

        $aMonths = max(1, (int) ($windows['measurement_months_count'] ?? 3));
        $bMonths = max(1, (int) ($windows['baseline_months_count'] ?? $aMonths));

        return [12.0 / $aMonths, 12.0 / $bMonths];
    }

    /**
     * Persist versioned snapshot + emit/refresh material findings + archive resolved conditions atomically.
     *
     * @return array<string, mixed>
     */
    protected function persistEvaluationResult(
        Client $client,
        array $objective,
        array $eval,
        ?ClientFindingConfiguration $pinnedConfig,
        string $evaluationMode,
        CarbonImmutable $asOfUtc
    ): array {
        return DB::transaction(function () use ($client, $objective, $eval, $pinnedConfig, $evaluationMode, $asOfUtc) {
            $project = $this->resolveLinkedProject($client, $objective);

            $attrs = [
                'client_id'                      => $client->id,
                'configuration_id'               => $pinnedConfig?->id,
                'config_version'                 => (int) $eval['config_version'],
                'config_hash'                    => (string) $eval['config_hash'],
                'objective_uid'                  => (string) $eval['objective_uid'],
                'objective_key'                  => (string) $eval['objective_key'],
                'name'                           => (string) $eval['name'],
                'objective_type'                 => (string) $eval['objective_type'],
                'origin_type'                    => (string) $eval['origin_type'],
                'verification_status'            => (string) $eval['verification_status'],
                'satisfaction_mode'              => (string) $eval['satisfaction_mode'],
                'strategic_goal'                 => (string) $eval['strategic_goal'],
                'project_id'                     => $project?->id,
                'default_pm_project_key'         => $eval['default_pm_project_key'],
                'responsible_role'               => $eval['responsible_role'],
                'responsible_user_id'            => $eval['responsible_user_id'] ?? $project?->project_lead_id,
                'metric_key'                     => (string) $eval['metric_key'],
                'metric_unit'                    => (string) $eval['metric_unit'],
                'currency_code'                  => (string) $eval['currency_code'],
                'timezone'                       => (string) $eval['timezone'],
                'evaluation_mode'                => $evaluationMode,
                'period_key'                     => (string) $eval['period_key'],
                'is_period_closed'               => (bool) $eval['is_period_closed'],
                'window_start'                   => $eval['window_start'],
                'window_end'                     => $eval['window_end'],
                'baseline_start'                 => $eval['baseline_start'],
                'baseline_end'                   => $eval['baseline_end'],
                'actual_value'                   => $eval['actual_value'],
                'annualized_actual_value'        => $eval['annualized_actual_value'],
                'baseline_value'                 => $eval['baseline_value'],
                'annualized_baseline_value'      => $eval['annualized_baseline_value'],
                'comparable_ytd_baseline_value'  => $eval['comparable_ytd_baseline_value'],
                'target_value'                   => $eval['target_value'],
                'expected_paced_value'           => $eval['expected_paced_value'],
                'delta_amount'                   => $eval['delta_amount'],
                'delta_pct'                      => $eval['delta_pct'],
                'comparable_ytd_delta_pct'       => $eval['comparable_ytd_delta_pct'],
                'target_achievement_pct'         => $eval['target_achievement_pct'],
                'paced_variance_pct'             => $eval['paced_variance_pct'],
                'consecutive_qualifying_periods' => (int) $eval['consecutive_qualifying_periods'],
                'evaluation_state'               => (string) $eval['evaluation_state'],
                'valence'                        => (string) $eval['valence'],
                'confidence_score'               => $eval['confidence_score'],
                'freshness_state'                => (string) $eval['freshness_state'],
                'latest_source_sync_at'          => $eval['latest_source_sync_at']?->toDateTimeString(),
                'latest_source_data_date'        => $eval['latest_source_data_date'],
                'objective_definition_json'      => $eval['objective_definition_json'],
                'alternatives_json'              => $eval['alternatives_json'],
                'evidence_summary_json'          => $eval['evidence_summary_json'],
                'as_of_at'                       => $asOfUtc->toDateTimeString(),
                'evaluated_at'                   => now()->toDateTimeString(),
            ];

            $evidenceHash = $this->computeEvidenceHash($eval);
            $attrs['evidence_hash'] = $evidenceHash;

            // Verify pinned config was not concurrently replaced mid-evaluation before activating scorecard
            $canActivateScorecard = true;
            if ($evaluationMode === self::MODE_LIVE && $pinnedConfig) {
                $lockedConfig = ClientFindingConfiguration::where('id', $pinnedConfig->id)->lockForUpdate()->first();
                if (! $lockedConfig || $lockedConfig->status !== ClientFindingConfiguration::STATUS_ACTIVE) {
                    $canActivateScorecard = false;
                    Log::warning('BusinessObjectiveEvaluator: concurrent config change detected during evaluation; skipping live activation for superseded config.', [
                        'client_id'      => $client->id,
                        'objective_key'  => $eval['objective_key'],
                        'pinned_version' => $pinnedConfig->version,
                    ]);
                }
            }

            if ($evaluationMode === self::MODE_LIVE && $canActivateScorecard) {
                ClientBusinessObjectiveSnapshot::where('client_id', $client->id)
                    ->where('objective_key', $eval['objective_key'])
                    ->where('evaluation_mode', self::MODE_LIVE)
                    ->where('is_active_scorecard', true)
                    ->update(['is_active_scorecard' => false]);
            }

            $isActiveScorecard = ($evaluationMode === self::MODE_LIVE && $canActivateScorecard);
            $attrs['is_active_scorecard'] = $isActiveScorecard;

            $latestRevision = ClientBusinessObjectiveSnapshot::where('client_id', $client->id)
                ->where('objective_key', $eval['objective_key'])
                ->where('period_key', $eval['period_key'])
                ->where('config_version', (int) $eval['config_version'])
                ->where('config_hash', (string) $eval['config_hash'])
                ->where('evaluation_mode', $evaluationMode)
                ->orderByDesc('revision_number')
                ->lockForUpdate()
                ->first();

            $nowStr = now()->toDateTimeString();

            if ($latestRevision && $latestRevision->evidence_hash === $evidenceHash) {
                // Identical evidence: preserve immutable historical record & evaluated_at, update only verification heartbeat/active flag
                $latestRevision->update([
                    'is_active_scorecard' => $isActiveScorecard,
                    'last_verified_at'    => $nowStr,
                ]);
                $snapshot = $latestRevision;
            } elseif ($latestRevision) {
                // Reconciled / changed underlying data: keep prior revision immutable and record auditable new revision
                $latestRevision->update(['is_active_scorecard' => false]);
                $snapshot = ClientBusinessObjectiveSnapshot::create(array_merge($attrs, [
                    'revision_number'        => (int) $latestRevision->revision_number + 1,
                    'supersedes_snapshot_id' => $latestRevision->id,
                    'revision_reason'        => 'source_data_reconciled',
                    'last_verified_at'       => $nowStr,
                ]));
            } else {
                $snapshot = ClientBusinessObjectiveSnapshot::create(array_merge($attrs, [
                    'revision_number'  => 1,
                    'revision_reason'  => 'initial_evaluation',
                    'last_verified_at' => $nowStr,
                ]));
            }

            $findingsCreated = 0;
            $findingsUpdated = 0;
            $linkedFindingIds = [];

            if ($evaluationMode === self::MODE_LIVE && $canActivateScorecard) {
                foreach (($eval['candidates_to_emit'] ?? []) as $cand) {
                    $dedupeKey = $cand['finding_attributes']['objective_dedupe_key'] ?? null;

                    $existing = Finding::where('client_id', $client->id)
                        ->where(function ($q) use ($dedupeKey, $cand): void {
                            if ($dedupeKey) {
                                $q->where('objective_dedupe_key', $dedupeKey)
                                    ->orWhere('fingerprint', $cand['fingerprint']);
                            } else {
                                $q->where('fingerprint', $cand['fingerprint']);
                            }
                        })
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        if (! in_array($existing->status, [FindingStatus::Dismissed, FindingStatus::Ignored], true)) {
                            $impactChanged = round((float) ($existing->estimated_revenue_impact ?? 0), 2) !== round((float) $cand['estimated_revenue_impact'], 2)
                                || (int) ($existing->objective_snapshot_id ?? 0) !== (int) $snapshot->id;

                            if ($impactChanged) {
                                $existingMeta = is_array($existing->metadata_json) ? $existing->metadata_json : [];
                                $revHist = is_array($existingMeta['revision_history'] ?? null) ? $existingMeta['revision_history'] : [];
                                $revHist[] = [
                                    'previous_snapshot_id' => $existing->objective_snapshot_id,
                                    'previous_impact'      => (float) ($existing->estimated_revenue_impact ?? 0),
                                    'superseded_at'        => $nowStr,
                                ];

                                $existing->update([
                                    'title'                    => $cand['title'],
                                    'description'              => $cand['description'],
                                    'severity'                 => $cand['severity'],
                                    'confidence_score'         => $cand['confidence_score'],
                                    'estimated_revenue_impact' => $cand['estimated_revenue_impact'],
                                    'impact_nature'            => $cand['impact_nature'],
                                    'objective_dedupe_key'     => $dedupeKey,
                                    'objective_snapshot_id'    => $snapshot->id,
                                    'evidence_json'            => array_merge($cand['evidence_json'], ['snapshot_id' => $snapshot->id, 'revision_number' => $snapshot->revision_number]),
                                    'metadata_json'            => array_merge($existingMeta, $cand['metadata_json'], ['revision_history' => $revHist]),
                                ]);
                                $findingsUpdated++;
                            }
                        }
                        $linkedFindingIds[] = (int) $existing->id;
                    } else {
                        try {
                            $created = Finding::create(array_merge($cand['finding_attributes'], [
                                'project_id'            => $project?->id,
                                'responsible_user_id'   => $eval['responsible_user_id'],
                                'objective_snapshot_id' => $snapshot->id,
                                'evidence_json'         => array_merge($cand['evidence_json'], ['snapshot_id' => $snapshot->id, 'revision_number' => $snapshot->revision_number]),
                                'metadata_json'         => $cand['metadata_json'],
                            ]));
                            $findingsCreated++;
                            $linkedFindingIds[] = (int) $created->id;
                        } catch (UniqueConstraintViolationException) {
                            $dup = Finding::where('client_id', $client->id)
                                ->where('objective_dedupe_key', $dedupeKey)
                                ->first();
                            if ($dup) {
                                $linkedFindingIds[] = (int) $dup->id;
                            }
                        }
                    }
                }

                if (! empty($linkedFindingIds)) {
                    $snapshot->update(['linked_finding_id' => $linkedFindingIds[0]]);
                } elseif (! empty($eval['close_existing_open_findings'])) {
                    // Close previously open deviation findings for this objective when condition cleanly ends
                    $openOld = Finding::where('client_id', $client->id)
                        ->where('finding_pillar', FindingPillar::BusinessPerformance->value)
                        ->where('objective_key', $eval['objective_key'])
                        ->where('finding_valence', FindingValence::Negative->value)
                        ->openForDeduplication()
                        ->get();

                    foreach ($openOld as $oldF) {
                        $meta = is_array($oldF->metadata_json) ? $oldF->metadata_json : [];
                        $meta['disposition_type'] = 'closed_objective_condition_ended';
                        $oldF->update(['metadata_json' => $meta]);
                        $oldF->transitionTo(FindingStatus::Resolved, null, 'Objective returned within configured performance tolerance.');
                    }
                }
            }

            return [
                'snapshot_id'         => $snapshot->id,
                'is_active_scorecard' => $isActiveScorecard,
                'findings_created'    => $findingsCreated,
                'findings_updated'    => $findingsUpdated,
                'linked_finding_ids'  => $linkedFindingIds,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function makeBaselineGrowthFinding(
        Client $client,
        array $objective,
        array $windows,
        string $subKey,
        bool $isPositive,
        array $currentStats,
        array $baselineStats,
        float $deltaAmount,
        float $deltaPct,
        string $currency,
        array $sustainedEval,
        ?float $targetValue = null,
        array $targetCalc = []
    ): array {
        $actVal = (float) $currentStats['value'];
        $baseVal = (float) $baselineStats['value'];
        $fmtAct = CommerceCurrency::format($actVal, $currency);
        $fmtBase = CommerceCurrency::format($baseVal, $currency);
        $fmtDelta = CommerceCurrency::format(abs($deltaAmount), $currency);
        $periodLabel = (string) $windows['period_key'];
        $wStart = $windows['start_local']->toDateString();
        $wEnd = $windows['end_local']->toDateString();

        $resolvedTargetVal = $targetValue ?? ($targetCalc['target_value'] ?? null);
        $targetVarianceAmt = $resolvedTargetVal !== null ? round($actVal - (float) $resolvedTargetVal, 2) : null;
        $targetVariancePct = ($resolvedTargetVal !== null && $resolvedTargetVal > 0)
            ? round((($actVal - (float) $resolvedTargetVal) / (float) $resolvedTargetVal) * 100, 2)
            : null;
        $targetAchievePct = $targetCalc['target_achievement_pct']
            ?? (($resolvedTargetVal !== null && $resolvedTargetVal > 0) ? round(($actVal / (float) $resolvedTargetVal) * 100, 2) : null);

        $periodBreakdown = $sustainedEval['combined']['periods'] ?? [];

        if ($isPositive) {
            if ($subKey === 'sustained_milestone' && ! empty($periodBreakdown)) {
                $slicesText = implode('; ', array_map(static function (array $p) use ($currency): string {
                    $pDelta = ($p['delta_amount'] ?? 0) >= 0
                        ? ('+' . CommerceCurrency::format(abs((float) ($p['delta_amount'] ?? 0)), $currency))
                        : ('-' . CommerceCurrency::format(abs((float) ($p['delta_amount'] ?? 0)), $currency));
                    return "{$p['period_key']}: " . CommerceCurrency::format((float) $p['actual'], $currency)
                        . " vs. " . CommerceCurrency::format((float) $p['baseline'], $currency)
                        . " ({$pDelta}, +{$p['delta_pct']}%)";
                }, $periodBreakdown));
                $title = "{$objective['name']} (+{$deltaPct}%, +{$fmtDelta} Across {$sustainedEval['consecutive_count']} Disjoint Periods)";
                $targetClause = $resolvedTargetVal !== null
                    ? (' against the combined threshold target of ' . CommerceCurrency::format((float) $resolvedTargetVal, $currency) . " ({$targetAchievePct}% achievement)")
                    : '';
                $desc = "Observed combined qualified net revenue across {$wStart}..{$wEnd} reached {$fmtAct} vs. {$fmtBase} prior-year baseline — a combined increase of +{$fmtDelta} (+{$deltaPct}%){$targetClause} ({$slicesText}). Causal attribution to specific campaigns or Technopath interventions is not assumed without independent attribution evidence.";
            } else {
                $title = $subKey === 'sustained_milestone'
                    ? "{$objective['name']} (+{$deltaPct}% Verified Across {$sustainedEval['consecutive_count']} Disjoint Periods)"
                    : "{$objective['name']} (+{$deltaPct}% vs. Baseline, {$periodLabel})";
                $targetClause = $resolvedTargetVal !== null
                    ? (' vs. configured target ' . CommerceCurrency::format((float) $resolvedTargetVal, $currency) . " ({$targetAchievePct}% of target)")
                    : '';
                $desc = "Observed storewide qualified net revenue reached {$fmtAct} during {$wStart}..{$wEnd}, representing +{$fmtDelta} (+{$deltaPct}%) above the {$fmtBase} baseline{$targetClause} across {$currentStats['orders_count']} valid orders ({$currentStats['unique_accounts']} distinct accounts). Causal attribution to specific campaigns or Technopath interventions is not assumed without independent attribution evidence.";
            }
            $severity = ($subKey === 'sustained_milestone' || $deltaPct >= 50.0) ? FindingSeverity::High : FindingSeverity::Medium;
            $impactVal = round(max(0.0, $deltaAmount), 2);
            $impactNature = ImpactNature::ObservedGrowthAboveBaseline;
            $valence = FindingValence::Positive;
        } else {
            $shortfallGap = $resolvedTargetVal !== null ? round(max(0.0, (float) $resolvedTargetVal - $actVal), 2) : abs($deltaAmount);
            $fmtGap = CommerceCurrency::format($shortfallGap, $currency);
            $title = "{$objective['name']} Below Target ({$deltaPct}% vs. Baseline, {$periodLabel})";
            $desc = "Observed qualified net revenue during {$wStart}..{$wEnd} was {$fmtAct} ({$deltaPct}% vs. {$fmtBase} baseline), representing a target gap of {$fmtGap}. Target shortfall reflects variance against configured benchmark rather than confirmed lost revenue.";
            $severity = abs($deltaPct) >= 25.0 ? FindingSeverity::High : FindingSeverity::Medium;
            $impactVal = $shortfallGap;
            $impactNature = ImpactNature::TargetShortfall;
            $valence = FindingValence::Negative;
        }

        $fingerprint = hash('sha256', "{$client->id}|business_performance|{$objective['key']}|{$subKey}|{$periodLabel}");

        $ev = [
            'objective_key'                => $objective['key'],
            'objective_name'               => $objective['name'],
            'metric_key'                   => $objective['metric']['key'] ?? 'commerce.qualified_net_revenue',
            'period_key'                   => $periodLabel,
            'window_start'                 => $wStart,
            'window_end'                   => $wEnd,
            'baseline_start'               => ($windows['baseline']['start_local'] ?? null)?->toDateString(),
            'baseline_end'                 => ($windows['baseline']['end_local'] ?? null)?->toDateString(),
            'actual_value'                 => round($actVal, 2),
            'baseline_value'               => round($baseVal, 2),
            'delta_amount'                 => round($deltaAmount, 2),
            'delta_pct'                    => $deltaPct,
            'target_value'                 => $resolvedTargetVal !== null ? round((float) $resolvedTargetVal, 2) : null,
            'target_param_pct'             => $objective['target']['value'] ?? null,
            'target_variance_amount'       => $targetVarianceAmt,
            'target_variance_pct'          => $targetVariancePct,
            'target_achievement_pct'       => $targetAchievePct,
            'period_breakdown'             => $periodBreakdown,
            'orders_count'                 => (int) $currentStats['orders_count'],
            'unique_accounts'              => (int) $currentStats['unique_accounts'],
            'top_order_share_pct'          => (float) $currentStats['top_order_share_pct'],
            'paypal_settlement_unverified' => $currentStats['paypal_settlement_unverified'] ?? null,
            'core_deposit_deducted'        => $currentStats['core_deposit_deducted'] ?? 0.0,
            'sustained_periods'            => [
                'consecutive_count' => $sustainedEval['consecutive_count'] ?? 0,
                'required_count'    => $sustainedEval['required_count'] ?? 1,
                'sustained_met'     => $sustainedEval['sustained_met'] ?? false,
                'windows'           => $sustainedEval['windows'] ?? [],
            ],
            'currency'                     => $currency,
            'origin'                       => $objective['origin'] ?? [],
            'strategic_goal'               => $objective['alignment']['strategic_goal'],
        ];

        return [
            'fingerprint'              => $fingerprint,
            'title'                    => $title,
            'description'              => $desc,
            'severity'                 => $severity,
            'confidence_score'         => $isPositive ? 0.91 : 0.86,
            'estimated_revenue_impact' => $impactVal,
            'impact_nature'            => $impactNature,
            'evidence_json'            => $ev,
            'metadata_json'            => array_merge($ev, [
                'strategic_goal'     => $objective['alignment']['strategic_goal'],
                'verification_status'=> $objective['origin']['verification_status'] ?? 'operational_active',
                'is_provisional'     => false,
            ]),
            'finding_attributes' => [
                'client_id'                => $client->id,
                'finding_type'             => 'business_performance.' . $objective['key'],
                'finding_pillar'           => FindingPillar::BusinessPerformance,
                'finding_valence'          => $valence,
                'source_type'              => 'business_objective',
                'source_id'                => $objective['key'],
                'objective_uid'            => $this->objectiveUid($client->id, $objective['key']),
                'objective_key'            => $objective['key'],
                'objective_dedupe_key'     => "{$objective['key']}|{$subKey}|{$periodLabel}",
                'fingerprint'              => $fingerprint,
                'finding_category'         => FindingCategory::Revenue,
                'target_role'              => $objective['alignment']['default_owner_role'] ?? 'account_manager',
                'title'                    => $title,
                'description'              => $desc,
                'severity'                 => $severity,
                'confidence_score'         => $isPositive ? 0.91 : 0.86,
                'priority_score'           => $isPositive ? 85.0 : 88.0,
                'estimated_revenue_impact' => $impactVal,
                'impact_nature'            => $impactNature,
                'status'                   => FindingStatus::New,
                'detected_at'              => now(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function makeMilestoneFinding(
        Client $client,
        array $objective,
        array $windows,
        array $milestone,
        array $currentStats,
        array $baselineStats,
        ?float $compYtdBase,
        ?float $compYtdDeltaPct,
        array $targetCalc,
        string $currency
    ): array {
        $act = (float) $currentStats['value'];
        $fullBase = (float) $baselineStats['value'];
        $ytdDeltaAmt = $compYtdBase !== null ? round($act - $compYtdBase, 2) : round($act - $fullBase, 2);
        $fmtAct = CommerceCurrency::format($act, $currency);
        $fmtFullBase = CommerceCurrency::format($fullBase, $currency);
        $fmtMargin = CommerceCurrency::format(abs((float) $milestone['margin_amt']), $currency);
        $periodYear = $windows['start_local']->format('Y');

        $title = "{$objective['name']}: {$milestone['label']} ({$fmtAct})";
        $desc = "Observed {$periodYear} YTD qualified net revenue reached {$fmtAct} through {$windows['end_local']->toDateString()}, surpassing the full prior calendar-year qualified revenue of {$fmtFullBase} by {$fmtMargin}"
            . ($compYtdDeltaPct !== null ? " (+{$compYtdDeltaPct}% vs. comparable prior YTD)." : '.')
            . ' This recognizes verified cumulative revenue performance without implying causal attribution.';

        $fingerprint = hash('sha256', "{$client->id}|business_performance|{$objective['key']}|milestone:{$milestone['key']}|{$periodYear}");
        $impactVal = round(max(0.0, $ytdDeltaAmt), 2);

        $ev = [
            'objective_key'                => $objective['key'],
            'milestone_key'                => $milestone['key'],
            'milestone_label'              => $milestone['label'],
            'metric_key'                   => $objective['metric']['key'] ?? 'commerce.qualified_net_revenue',
            'period_key'                   => $windows['period_key'],
            'window_start'                 => $windows['start_local']->toDateString(),
            'window_end'                   => $windows['end_local']->toDateString(),
            'actual_value'                 => round($act, 2),
            'full_prior_year_baseline'     => round($fullBase, 2),
            'comparable_ytd_baseline'      => $compYtdBase !== null ? round($compYtdBase, 2) : null,
            'comparable_ytd_delta_pct'     => $compYtdDeltaPct,
            'delta_amount'                 => $impactVal,
            'target_value'                 => $targetCalc['target_value'],
            'expected_paced_value'         => $targetCalc['expected_paced_value'],
            'orders_count'                 => (int) $currentStats['orders_count'],
            'unique_accounts'              => (int) $currentStats['unique_accounts'],
            'paypal_settlement_unverified' => $currentStats['paypal_settlement_unverified'] ?? null,
            'currency'                     => $currency,
            'strategic_goal'               => $objective['alignment']['strategic_goal'],
        ];

        return [
            'fingerprint'              => $fingerprint,
            'title'                    => $title,
            'description'              => $desc,
            'severity'                 => FindingSeverity::High,
            'confidence_score'         => 0.94,
            'estimated_revenue_impact' => $impactVal,
            'impact_nature'            => ImpactNature::ObservedGrowthAboveBaseline,
            'evidence_json'            => $ev,
            'metadata_json'            => array_merge($ev, [
                'strategic_goal'     => $objective['alignment']['strategic_goal'],
                'verification_status'=> $objective['origin']['verification_status'] ?? 'operational_active',
                'is_provisional'     => false,
            ]),
            'finding_attributes' => [
                'client_id'                => $client->id,
                'finding_type'             => 'business_performance.' . $objective['key'] . '.milestone',
                'finding_pillar'           => FindingPillar::BusinessPerformance,
                'finding_valence'          => FindingValence::Positive,
                'source_type'              => 'business_objective',
                'source_id'                => $objective['key'],
                'objective_uid'            => $this->objectiveUid($client->id, $objective['key']),
                'objective_key'            => $objective['key'],
                'objective_dedupe_key'     => "{$objective['key']}|milestone:{$milestone['key']}|{$periodYear}",
                'fingerprint'              => $fingerprint,
                'finding_category'         => FindingCategory::Revenue,
                'target_role'              => $objective['alignment']['default_owner_role'] ?? 'account_manager',
                'title'                    => $title,
                'description'              => $desc,
                'severity'                 => FindingSeverity::High,
                'confidence_score'         => 0.94,
                'priority_score'           => 90.0,
                'estimated_revenue_impact' => $impactVal,
                'impact_nature'            => ImpactNature::ObservedGrowthAboveBaseline,
                'status'                   => FindingStatus::New,
                'detected_at'              => now(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function makeTargetShortfallFinding(
        Client $client,
        array $objective,
        array $windows,
        array $currentStats,
        array $baselineStats,
        ?float $compYtdBase,
        ?float $compYtdDeltaPct,
        array $targetCalc,
        string $currency
    ): array {
        $act = (float) $currentStats['value'];
        $expected = (float) ($targetCalc['expected_paced_value'] ?? $targetCalc['target_value'] ?? 0.0);
        $shortfall = round(max(0.0, $expected - $act), 2);
        $fmtAct = CommerceCurrency::format($act, $currency);
        $fmtExp = CommerceCurrency::format($expected, $currency);
        $fmtGap = CommerceCurrency::format($shortfall, $currency);
        $pacedVar = (float) ($targetCalc['paced_variance_pct'] ?? 0.0);
        $periodTag = $windows['start_local']->format('Y-m');

        $title = "{$objective['name']} Behind Target Pace ({$pacedVar}%, {$periodTag})";
        $desc = "Observed qualified net revenue reached {$fmtAct} vs. expected paced benchmark {$fmtExp} (gap: {$fmtGap}, {$pacedVar}% on basis {$targetCalc['tolerance_basis']}). This represents target pacing variance rather than confirmed lost revenue.";
        $fingerprint = hash('sha256', "{$client->id}|business_performance|{$objective['key']}|shortfall|{$periodTag}");

        $resolvedTargetVal = $targetCalc['target_value'] ?? null;
        $targetVarianceAmt = $resolvedTargetVal !== null ? round($act - (float) $resolvedTargetVal, 2) : null;
        $targetVariancePct = ($resolvedTargetVal !== null && $resolvedTargetVal > 0)
            ? round((($act - (float) $resolvedTargetVal) / (float) $resolvedTargetVal) * 100, 2)
            : null;
        $targetAchievePct = $targetCalc['target_achievement_pct']
            ?? (($resolvedTargetVal !== null && $resolvedTargetVal > 0) ? round(($act / (float) $resolvedTargetVal) * 100, 2) : null);

        $ev = [
            'objective_key'            => $objective['key'],
            'metric_key'               => $objective['metric']['key'] ?? 'commerce.qualified_net_revenue',
            'period_key'               => $windows['period_key'],
            'window_start'             => $windows['start_local']->toDateString(),
            'window_end'               => $windows['end_local']->toDateString(),
            'actual_value'             => round($act, 2),
            'expected_paced_value'     => round($expected, 2),
            'target_value'             => $resolvedTargetVal,
            'target_param_pct'         => $objective['target']['value'] ?? null,
            'target_variance_amount'   => $targetVarianceAmt,
            'target_variance_pct'      => $targetVariancePct,
            'target_achievement_pct'   => $targetAchievePct,
            'baseline_value'           => round((float) $baselineStats['value'], 2),
            'comparable_ytd_baseline'  => $compYtdBase,
            'comparable_ytd_delta_pct' => $compYtdDeltaPct,
            'paced_variance_pct'       => $pacedVar,
            'shortfall_amount'         => $shortfall,
            'currency'                 => $currency,
            'strategic_goal'           => $objective['alignment']['strategic_goal'],
        ];

        return [
            'fingerprint'              => $fingerprint,
            'title'                    => $title,
            'description'              => $desc,
            'severity'                 => abs($pacedVar) >= 25.0 ? FindingSeverity::High : FindingSeverity::Medium,
            'confidence_score'         => 0.85,
            'estimated_revenue_impact' => $shortfall,
            'impact_nature'            => ImpactNature::TargetShortfall,
            'evidence_json'            => $ev,
            'metadata_json'            => array_merge($ev, [
                'strategic_goal'     => $objective['alignment']['strategic_goal'],
                'verification_status'=> $objective['origin']['verification_status'] ?? 'operational_active',
                'is_provisional'     => false,
            ]),
            'finding_attributes' => [
                'client_id'                => $client->id,
                'finding_type'             => 'business_performance.' . $objective['key'] . '.shortfall',
                'finding_pillar'           => FindingPillar::BusinessPerformance,
                'finding_valence'          => FindingValence::Negative,
                'source_type'              => 'business_objective',
                'source_id'                => $objective['key'],
                'objective_uid'            => $this->objectiveUid($client->id, $objective['key']),
                'objective_key'            => $objective['key'],
                'objective_dedupe_key'     => "{$objective['key']}|shortfall|{$periodTag}",
                'fingerprint'              => $fingerprint,
                'finding_category'         => FindingCategory::Revenue,
                'target_role'              => $objective['alignment']['default_owner_role'] ?? 'account_manager',
                'title'                    => $title,
                'description'              => $desc,
                'severity'                 => abs($pacedVar) >= 25.0 ? FindingSeverity::High : FindingSeverity::Medium,
                'confidence_score'         => 0.85,
                'priority_score'           => 86.0,
                'estimated_revenue_impact' => $shortfall,
                'impact_nature'            => ImpactNature::TargetShortfall,
                'status'                   => FindingStatus::New,
                'detected_at'              => now(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function makeCompositeFindingCandidate(
        Client $client,
        array $objective,
        array $windows,
        array $alts,
        ?array $repAlt,
        bool $isPositive,
        float $gainAmt,
        string $currency
    ): array {
        $periodKey = (string) $windows['period_key'];
        $fingerprint = hash('sha256', "{$client->id}|business_performance|{$objective['key']}|composite|{$periodKey}");
        $pct = (float) ($repAlt['delta_pct'] ?? 0.0);
        $title = $isPositive
            ? "{$objective['name']} Achieved ({$repAlt['label']}: +{$pct}%)"
            : "{$objective['name']} Target Not Met ({$periodKey})";
        $desc = $isPositive
            ? "Contractual commitment alternative [{$repAlt['label']}] achieved +{$pct}% during official measurement window {$windows['start_local']->toDateString()}..{$windows['end_local']->toDateString()}."
            : "None of the measurable commitment alternatives met required thresholds during {$windows['start_local']->toDateString()}..{$windows['end_local']->toDateString()}.";

        $impactVal = $isPositive ? round(max(0.0, $gainAmt), 2) : 0.0;
        $ev = [
            'objective_key'  => $objective['key'],
            'period_key'     => $periodKey,
            'window_start'   => $windows['start_local']->toDateString(),
            'window_end'     => $windows['end_local']->toDateString(),
            'alternatives'   => $alts,
            'currency'       => $currency,
            'strategic_goal' => $objective['alignment']['strategic_goal'],
        ];

        return [
            'fingerprint'              => $fingerprint,
            'title'                    => $title,
            'description'              => $desc,
            'severity'                 => FindingSeverity::High,
            'confidence_score'         => 0.93,
            'estimated_revenue_impact' => $impactVal,
            'impact_nature'            => $isPositive ? ImpactNature::ObservedGrowthAboveBaseline : ImpactNature::TargetShortfall,
            'evidence_json'            => $ev,
            'metadata_json'            => array_merge($ev, [
                'strategic_goal' => $objective['alignment']['strategic_goal'],
                'is_provisional' => false,
            ]),
            'finding_attributes' => [
                'client_id'                => $client->id,
                'finding_type'             => 'business_performance.' . $objective['key'],
                'finding_pillar'           => FindingPillar::BusinessPerformance,
                'finding_valence'          => $isPositive ? FindingValence::Positive : FindingValence::Negative,
                'source_type'              => 'business_objective',
                'source_id'                => $objective['key'],
                'objective_uid'            => $this->objectiveUid($client->id, $objective['key']),
                'objective_key'            => $objective['key'],
                'objective_dedupe_key'     => "{$objective['key']}|composite|{$periodKey}",
                'fingerprint'              => $fingerprint,
                'finding_category'         => FindingCategory::Revenue,
                'target_role'              => $objective['alignment']['default_owner_role'] ?? 'account_manager',
                'title'                    => $title,
                'description'              => $desc,
                'severity'                 => FindingSeverity::High,
                'confidence_score'         => 0.93,
                'priority_score'           => 92.0,
                'estimated_revenue_impact' => $impactVal,
                'impact_nature'            => $isPositive ? ImpactNature::ObservedGrowthAboveBaseline : ImpactNature::TargetShortfall,
                'status'                   => FindingStatus::New,
                'detected_at'              => now(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildUnmeasurableResult(
        Client $client,
        array $objective,
        array $windows,
        array $syncReadiness,
        int $configVersion,
        string $configHash,
        string $metricKey,
        string $metricUnit,
        string $currency,
        string $tz,
        string $reason,
        CarbonImmutable $asOfUtc,
        string $evaluationMode = self::MODE_LIVE
    ): array {
        return [
            'client_id'                      => $client->id,
            'config_version'                 => $configVersion,
            'config_hash'                    => $configHash,
            'objective_uid'                  => $this->objectiveUid($client->id, $objective['key']),
            'objective_key'                  => $objective['key'],
            'name'                           => $objective['name'],
            'objective_type'                 => $objective['objective_type'] ?? 'baseline_growth',
            'origin_type'                    => $objective['origin']['type'] ?? 'operational_benchmark',
            'verification_status'            => $objective['origin']['verification_status'] ?? 'operational_active',
            'satisfaction_mode'              => 'single',
            'strategic_goal'                 => $objective['alignment']['strategic_goal'],
            'default_pm_project_key'         => $objective['alignment']['jira_project_key'] ?? null,
            'responsible_role'               => $objective['alignment']['default_owner_role'] ?? 'account_manager',
            'responsible_user_id'            => $objective['alignment']['responsible_user_id'] ?? null,
            'metric_key'                     => $metricKey,
            'metric_unit'                    => $metricUnit,
            'currency_code'                  => $currency,
            'timezone'                       => $tz,
            'evaluation_mode'                => $evaluationMode,
            'period_key'                     => $windows['period_key'],
            'is_period_closed'               => (bool) $windows['is_period_closed'],
            'window_start'                   => $windows['start_local']->toDateString(),
            'window_end'                     => $windows['end_local']->toDateString(),
            'baseline_start'                 => ($windows['baseline']['start_local'] ?? null)?->toDateString(),
            'baseline_end'                   => ($windows['baseline']['end_local'] ?? null)?->toDateString(),
            'actual_value'                   => null,
            'annualized_actual_value'        => null,
            'baseline_value'                 => null,
            'annualized_baseline_value'      => null,
            'comparable_ytd_baseline_value'  => null,
            'target_value'                   => null,
            'expected_paced_value'           => null,
            'delta_amount'                   => null,
            'delta_pct'                      => null,
            'comparable_ytd_delta_pct'       => null,
            'target_achievement_pct'         => null,
            'paced_variance_pct'             => null,
            'consecutive_qualifying_periods' => 0,
            'evaluation_state'               => 'not_measurable',
            'valence'                        => FindingValence::Informational->value,
            'confidence_score'               => null,
            'freshness_state'                => 'unprovisioned_source',
            'latest_source_sync_at'          => $syncReadiness['latest_sync_at'],
            'latest_source_data_date'        => $syncReadiness['latest_data_date'],
            'objective_definition_json'      => $objective,
            'alternatives_json'              => null,
            'evidence_summary_json'          => [
                'metric_key' => $metricKey,
                'reason'     => $reason,
                'currency'   => $currency,
                'timezone'   => $tz,
            ],
            'candidates_to_emit'             => [],
            'close_existing_open_findings'   => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildStaleSyncResult(
        Client $client,
        array $objective,
        array $windows,
        array $syncReadiness,
        int $configVersion,
        string $configHash,
        string $metricKey,
        string $metricUnit,
        string $currency,
        string $tz,
        CarbonImmutable $asOfUtc,
        string $evaluationMode = self::MODE_LIVE
    ): array {
        $base = $this->buildUnmeasurableResult($client, $objective, $windows, $syncReadiness, $configVersion, $configHash, $metricKey, $metricUnit, $currency, $tz, $syncReadiness['reason'], $asOfUtc, $evaluationMode);
        $base['evaluation_state'] = 'stale_sync';
        $base['freshness_state'] = $syncReadiness['freshness_state'];
        $base['evidence_summary_json']['sync_readiness'] = $this->serializeSyncReadiness($syncReadiness);

        return $base;
    }

    public function objectiveUid(int $clientId, string $objectiveKey): string
    {
        return "obj_{$clientId}_{$objectiveKey}";
    }

    public function computeObjectiveConfigHash(Client $client, array $objective): string
    {
        $payload = [
            'objective'      => $objective,
            'order_settings' => $client->monitoring_config['order_settings'] ?? [],
            'timezone'       => $this->clock->resolveTimezone($client),
        ];

        return hash('sha256', (string) json_encode($payload));
    }

    /**
     * @param  array<string, mixed>  $eval
     */
    protected function computeEvidenceHash(array $eval): string
    {
        $ev = is_array($eval['evidence_summary_json'] ?? null) ? $eval['evidence_summary_json'] : [];
        $cur = is_array($ev['current_stats'] ?? null) ? $ev['current_stats'] : [];

        return hash('sha256', (string) json_encode([
            'actual_value'                   => $eval['actual_value'],
            'annualized_actual_value'        => $eval['annualized_actual_value'],
            'baseline_value'                 => $eval['baseline_value'],
            'annualized_baseline_value'      => $eval['annualized_baseline_value'],
            'comparable_ytd_baseline_value'  => $eval['comparable_ytd_baseline_value'],
            'target_value'                   => $eval['target_value'],
            'expected_paced_value'           => $eval['expected_paced_value'],
            'delta_amount'                   => $eval['delta_amount'],
            'delta_pct'                      => $eval['delta_pct'],
            'evaluation_state'               => $eval['evaluation_state'],
            'is_period_closed'               => $eval['is_period_closed'],
            'window_start'                   => $eval['window_start'],
            'window_end'                     => $eval['window_end'],
            'consecutive_qualifying_periods' => $eval['consecutive_qualifying_periods'],
            'orders_count'                   => $cur['orders_count'] ?? null,
            'core_deposit_deducted'          => $cur['core_deposit_deducted'] ?? null,
            'paypal_settlement_unverified'   => $cur['paypal_settlement_unverified'] ?? null,
            'alternatives'                   => $eval['alternatives_json'],
        ]));
    }

    protected function resolveLinkedProject(Client $client, array $objective): ?Project
    {
        $key = $objective['alignment']['jira_project_key'] ?? null;
        if (! empty($key)) {
            $p = Project::where('client_id', $client->id)
                ->where(function ($q) use ($key) {
                    $q->where('jira_project_key', $key)->orWhere('code', $key);
                })
                ->first();
            if ($p) {
                return $p;
            }
        }

        return Project::where('client_id', $client->id)->first();
    }

    protected function serializeSyncReadiness(array $syncReadiness): array
    {
        return [
            'ready'            => (bool) ($syncReadiness['ready'] ?? false),
            'freshness_state'  => $syncReadiness['freshness_state'] ?? null,
            'reason'           => $syncReadiness['reason'] ?? null,
            'latest_sync_at'   => $syncReadiness['latest_sync_at']?->toIso8601String(),
            'latest_data_date' => $syncReadiness['latest_data_date'] ?? null,
        ];
    }

    protected function parseAsOf(CarbonInterface|string|null $asOf): CarbonImmutable
    {
        if ($asOf instanceof CarbonInterface) {
            return CarbonImmutable::instance($asOf)->utc();
        }
        if (is_string($asOf) && trim($asOf) !== '') {
            return CarbonImmutable::parse($asOf)->utc();
        }

        return CarbonImmutable::now('UTC');
    }
}
