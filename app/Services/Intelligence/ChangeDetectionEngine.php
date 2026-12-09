<?php

namespace App\Services\Intelligence;

use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Models\BehavioralMetric;
use App\Models\Client;
use App\Models\ClientFindingConfiguration;
use App\Models\CommerceMetric;
use App\Models\Finding;
use App\Models\Integration;
use App\Models\SyncLog;
use App\Services\Intelligence\DataQualification\DataQualificationService;
use App\Services\Intelligence\FindingMetricRegistry;
use App\Services\Intelligence\FindingTypeRegistry;
use App\Services\Intelligence\Synthesis\IncidentFingerprintGenerator;
use App\Services\Intelligence\Synthesis\IncidentSynthesizer;
use App\Services\Metrics\RevenueReconciler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ChangeDetectionEngine
{
    private array $thresholds;
    private FindingMetricRegistry $metricRegistry;
    private DataQualificationService $qualificationService;
    private IncidentSynthesizer $synthesizer;
    private IncidentFingerprintGenerator $fingerprintGenerator;

    public function __construct(
        ?FindingMetricRegistry $metricRegistry = null,
        ?DataQualificationService $qualificationService = null,
        ?IncidentSynthesizer $synthesizer = null,
        ?IncidentFingerprintGenerator $fingerprintGenerator = null
    ) {
        $this->thresholds = config('intelligence.thresholds', []);
        $this->metricRegistry = $metricRegistry ?? new FindingMetricRegistry();
        $this->qualificationService = $qualificationService ?? new DataQualificationService();
        $this->synthesizer = $synthesizer ?? new IncidentSynthesizer();
        $this->fingerprintGenerator = $fingerprintGenerator ?? new IncidentFingerprintGenerator();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Public entry point
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Run change detection for a single client.
     * When Stage 2 is enabled, routes through qualification and synthesis.
     * Otherwise falls back to legacy metric change detectors.
     */
    public function run(Client $client): int
    {
        if ($client->isInternal()) {
            Log::info('ChangeDetectionEngine: skipped internal/synthetic client', [
                'client_id' => $client->id,
            ]);
            return 0;
        }

        if (config('intelligence.stage2.enabled', true)) {
            return $this->runStage2($client);
        }

        return $this->runLegacy($client);
    }

    /**
     * Stage 2 Synthesized Incident Intelligence Pipeline.
     */
    public function runStage2(Client $client): int
    {
        if ($client->isInternal()) {
            return 0;
        }

        $lock = Cache::lock("forge:intelligence_detect:client:{$client->id}", 60);
        if (! $lock->get()) {
            Log::info('ChangeDetectionEngine: skipped concurrent run due to active client lock', [
                'client_id' => $client->id,
            ]);
            return 0;
        }

        $newFindings = 0;
        $tracker = app(DetectorExecutionTracker::class);
        $startedAt = now();
        $nextDailyDue = $tracker->computeNextDueAt('daily', $startedAt, $startedAt);

        $builtinKeys = [
            'attribution.platform_variance',
            'technical.script_error',
            'traffic.volume_surge',
        ];
        $builtinStats = [];
        foreach ($builtinKeys as $key) {
            $builtinStats[$key] = [
                'status'      => 'success',
                'skip_reason' => null,
                'qualifying'  => 0,
                'persisted'   => 0,
                'updated'     => 0,
                'suppressed'  => 0,
            ];
        }

        try {
            $now = now();
            $lookbackClosedEnd = $now->copy()->subDay()->endOfDay();
            $lookback30dStart = $now->copy()->subDays(30)->startOfDay();

            if ($client->builtinDetectorsEnabled()) {
                $candidateSignals = [];

                // 1. Evaluate Commercial Orders & Revenue Variance (Adobe Commerce vs GA4)
                $maxGa4Date = CommerceMetric::where('client_id', $client->id)->where('source', 'ga4')->max('date');
                $maxAdobeDate = CommerceMetric::where('client_id', $client->id)->where('source', 'adobe_commerce')->max('date');
                $sharedEnd = ($maxGa4Date && $maxAdobeDate)
                    ? Carbon::parse(min($maxGa4Date, $maxAdobeDate))->endOfDay()
                    : $lookbackClosedEnd;
                $sharedStart = $sharedEnd->copy()->subDays(29)->startOfDay();

                $adobeOrders = $this->metricRegistry->resolveMetric($client, 'adobe_commerce.orders', $sharedStart, $sharedEnd);
                $adobeRevenue = $this->metricRegistry->resolveMetric($client, 'adobe_commerce.revenue', $sharedStart, $sharedEnd);
                $ga4Revenue = $this->metricRegistry->resolveMetric($client, 'ga4.revenue', $sharedStart, $sharedEnd);

                $variancePct = $adobeRevenue > 0 ? abs($ga4Revenue - $adobeRevenue) / $adobeRevenue * 100 : 0;
                $qual = $this->qualificationService->qualify(
                    $client,
                    'adobe_commerce.revenue_variance',
                    $sharedStart,
                    $sharedEnd,
                    $ga4Revenue,
                    $adobeRevenue,
                    [],
                    ['orders' => (int) $adobeOrders, 'revenue' => $adobeRevenue]
                );

                if (! $qual['is_qualified']) {
                    $builtinStats['attribution.platform_variance']['status'] = 'skipped';
                    $builtinStats['attribution.platform_variance']['skip_reason'] = $qual['reason'] ?? 'qualification_failed';
                }

                if ($variancePct >= 20.0 && $qual['is_qualified']) {
                    $builtinStats['attribution.platform_variance']['qualifying'] = 1;
                    $recon = (new RevenueReconciler())->summarizeReadOnly($client, $sharedStart, $sharedEnd);
                    $authGa4 = $recon['ga4_tracked_revenue'] > 0 ? $recon['ga4_tracked_revenue'] : $ga4Revenue;
                    $authAdobe = $recon['adobe_net_revenue'] > 0 ? $recon['adobe_net_revenue'] : $adobeRevenue;
                    $authVarPct = $authAdobe > 0 ? round(abs($authGa4 - $authAdobe) / $authAdobe * 100, 1) : round($variancePct, 1);

                    $candidateSignals[] = [
                        'family'         => 'attribution.platform_variance',
                        'scope_type'     => 'pair',
                        'scope_target'   => 'ga4_vs_commerce',
                        'metric'         => 'revenue_variance',
                        'title'          => sprintf('GA4 vs Commerce revenue variance (%.1f%% discrepancy)', $authVarPct),
                        'current_value'  => $authGa4,
                        'previous_value' => $authAdobe,
                        'detected_at'    => $now->toDateTimeString(),
                        'evidence'       => [
                            'variance_pct'               => $authVarPct,
                            'variance_amount'            => round(abs($authGa4 - $authAdobe), 2),
                            'ga4_revenue'                => round($authGa4, 2),
                            'commerce_net_revenue'       => round($authAdobe, 2),
                            'direction'                  => $authGa4 > $authAdobe ? 'ga4_exceeds_commerce' : ($authGa4 < $authAdobe ? 'commerce_exceeds_ga4' : 'aligned'),
                            'adobe_valid_count'          => $recon['adobe_valid_count'],
                            'adobe_excluded_count'       => $recon['adobe_excluded_count'],
                            'adobe_excluded_gross'       => $recon['adobe_excluded_gross_revenue'],
                            'matched_valid_count'        => $recon['matched_valid_count'],
                            'matched_excluded_count'     => $recon['matched_excluded_count'],
                            'matched_excluded_revenue'   => $recon['matched_excluded_revenue'],
                            'unmatched_in_adobe_count'   => $recon['unmatched_in_adobe_count'],
                            'missing_in_ga4_count'       => $recon['missing_in_ga4_count'],
                            'duplicate_ga4_count'        => $recon['duplicate_ga4_count'],
                            'source_window_start'        => $sharedStart->toDateString(),
                            'source_window_end'          => $sharedEnd->toDateString(),
                            'evaluated_at'               => $now->toIso8601String(),
                            'reconciliation_summary'     => $recon,
                            'sources'                    => ['ga4', 'adobe_commerce'],
                        ],
                    ];
                }

                // 2. Evaluate Storewide Technical Script Errors (Clarity normalized against monitored sessions)
                $maxBehDate = BehavioralMetric::where('client_id', $client->id)
                    ->where('date', '<=', $now->copy()->subDay()->toDateString())
                    ->max('date');

                $clarityIntegration = Integration::where('client_id', $client->id)
                    ->where('integration_type', 'clarity')
                    ->where('status', 'active')
                    ->first();
                $latestClaritySync = $clarityIntegration
                    ? SyncLog::where('integration_id', $clarityIntegration->id)->orderByDesc('id')->first()
                    : null;
                $latestClaritySyncStatus = $latestClaritySync
                    ? (is_object($latestClaritySync->status) ? $latestClaritySync->status->value : (string) $latestClaritySync->status)
                    : null;
                $latestClaritySyncFailed = $latestClaritySyncStatus === 'failed';

                $behMaxCarbon = $maxBehDate ? Carbon::parse($maxBehDate) : null;
                if (! $behMaxCarbon || $behMaxCarbon->lt($now->copy()->subDays(7)->startOfDay())) {
                    $builtinStats['technical.script_error']['status'] = 'skipped';
                    $builtinStats['technical.script_error']['skip_reason'] = $latestClaritySyncFailed
                        ? 'clarity_sync_failed_no_recent_telemetry'
                        : 'no_clarity_traffic_in_window';
                } else {
                    $behCurrEnd = $behMaxCarbon->copy()->endOfDay();
                    $behCurrStart = $behCurrEnd->copy()->subDays(2)->startOfDay();
                    $behCurrRows = BehavioralMetric::where('client_id', $client->id)
                        ->whereBetween('date', [$behCurrStart->toDateString(), $behCurrEnd->toDateString()])
                        ->get();
                    $scriptErrors = (int) $behCurrRows->sum('script_errors');
                    $clarityTraffic = (int) $behCurrRows->sum('traffic');
                    $errorRate = $clarityTraffic > 0 ? $scriptErrors / $clarityTraffic : 0.0;

                    $behPrevEnd = $behCurrStart->copy()->subDay()->endOfDay();
                    $behPrevStart = $behPrevEnd->copy()->subDays(2)->startOfDay();
                    $behPrevRows = BehavioralMetric::where('client_id', $client->id)
                        ->whereBetween('date', [$behPrevStart->toDateString(), $behPrevEnd->toDateString()])
                        ->get();
                    $priorErrors = (int) $behPrevRows->sum('script_errors');
                    $priorTraffic = (int) $behPrevRows->sum('traffic');
                    $priorRate = $priorTraffic > 0 ? $priorErrors / $priorTraffic : 0.0;

                    $errorRateIncrease = $priorRate > 0 ? round((($errorRate - $priorRate) / $priorRate) * 100, 1) : null;

                    $hasOpenScriptFinding = Finding::where('client_id', $client->id)
                        ->openForDeduplication()
                        ->where('finding_type', 'technical.script_error')
                        ->exists();

                    if ($clarityTraffic <= 0) {
                        $builtinStats['technical.script_error']['status'] = 'skipped';
                        $builtinStats['technical.script_error']['skip_reason'] = 'no_clarity_traffic_in_window';
                    } elseif ($latestClaritySyncFailed && $behMaxCarbon->lt($now->copy()->subDay()->startOfDay()) && ! $hasOpenScriptFinding) {
                        $builtinStats['technical.script_error']['status'] = 'skipped';
                        $builtinStats['technical.script_error']['skip_reason'] = 'clarity_sync_failed_stale_window';
                    } elseif ($scriptErrors > 0 && (($errorRateIncrease !== null && $errorRateIncrease >= 50.0) || $errorRate >= 1.0)) {
                        $builtinStats['technical.script_error']['qualifying'] = 1;
                        $title = ($errorRateIncrease !== null && $errorRateIncrease > 0)
                            ? sprintf('Storewide JavaScript error rate increased (+%.1f%% per monitored session)', $errorRateIncrease)
                            : sprintf('Elevated storewide JavaScript error rate (%.2f errors per monitored session)', $errorRate);

                        $evidence = [
                            'error_count'              => $scriptErrors,
                            'monitored_sessions'       => $clarityTraffic,
                            'clarity_sessions'         => $clarityTraffic,
                            'errors_per_session'       => round($errorRate, 4),
                            'prior_error_count'        => $priorErrors,
                            'prior_sessions'           => $priorTraffic,
                            'prior_errors_per_session' => round($priorRate, 4),
                            'rate_change_pct'          => $errorRateIncrease,
                            'scope_granularity'        => 'sitewide',
                            'source_window_start'      => $behCurrStart->toDateString(),
                            'source_window_end'        => $behCurrEnd->toDateString(),
                            'evaluated_at'             => $now->toIso8601String(),
                            'sources'                  => ['clarity'],
                        ];

                        // Never extrapolate single-day affected session % across multi-day windows
                        if ($behCurrRows->count() === 1) {
                            $row = $behCurrRows->first();
                            $rowMeta = is_array($row->metadata_json) ? $row->metadata_json : [];
                            if (($rowMeta['num_of_days'] ?? 1) === 1 && isset($rowMeta['metrics']['ScriptErrorCount']['pct'])) {
                                $pct = (float) $rowMeta['metrics']['ScriptErrorCount']['pct'];
                                $evidence['affected_session_pct'] = round($pct, 2);
                                $evidence['estimated_affected_sessions'] = (int) round($clarityTraffic * ($pct / 100));
                            }
                        } else {
                            $dailyPcts = $behCurrRows
                                ->map(fn ($r) => ($r->metadata_json['num_of_days'] ?? 1) === 1 ? ($r->metadata_json['metrics']['ScriptErrorCount']['pct'] ?? null) : null)
                                ->filter(fn ($v) => $v !== null)
                                ->values();
                            if ($dailyPcts->isNotEmpty()) {
                                $evidence['daily_affected_session_pct_range'] = [
                                    round((float) $dailyPcts->min(), 2),
                                    round((float) $dailyPcts->max(), 2),
                                ];
                            }
                        }

                        $candidateSignals[] = [
                            'family'         => 'technical.script_error',
                            'scope_type'     => 'sitewide',
                            'scope_target'   => 'clarity_script_errors',
                            'metric'         => 'script_errors_per_session',
                            'title'          => $title,
                            'current_value'  => round($errorRate, 4),
                            'previous_value' => round($priorRate, 4),
                            'detected_at'    => $now->toDateTimeString(),
                            'evidence'       => $evidence,
                        ];
                    }
                }

                // 3. Evaluate Direct Traffic Volume Surge strictly from tenant GA4 source_breakdown_json
                $trafficEnd = $maxGa4Date ? Carbon::parse($maxGa4Date)->endOfDay() : $now->copy()->subDay()->endOfDay();
                $trafficCurrStart = $trafficEnd->copy()->subDays(6)->startOfDay();
                $trafficPrevEnd = $trafficCurrStart->copy()->subDay()->endOfDay();
                $trafficPrevStart = $trafficPrevEnd->copy()->subDays(6)->startOfDay();

                $ga4Curr = CommerceMetric::where('client_id', $client->id)
                    ->where('source', 'ga4')
                    ->whereBetween('date', [$trafficCurrStart->toDateString(), $trafficEnd->toDateString()])
                    ->get();
                $ga4Prev = CommerceMetric::where('client_id', $client->id)
                    ->where('source', 'ga4')
                    ->whereBetween('date', [$trafficPrevStart->toDateString(), $trafficPrevEnd->toDateString()])
                    ->get();

                if ($ga4Curr->isEmpty() || $ga4Prev->isEmpty()) {
                    $builtinStats['traffic.volume_surge']['status'] = 'skipped';
                    $builtinStats['traffic.volume_surge']['skip_reason'] = 'insufficient_ga4_baseline_window';
                } else {
                    $extractChannel = function (Collection $rows, string $channel): array {
                        $sess = 0;
                        $tx = 0;
                        foreach ($rows as $row) {
                            $sb = is_array($row->source_breakdown_json) ? $row->source_breakdown_json : (json_decode($row->source_breakdown_json ?? '[]', true) ?: []);
                            if (! empty($sb[$channel]) && is_array($sb[$channel])) {
                                $sess += (int) ($sb[$channel]['sessions'] ?? 0);
                                $tx += (int) ($sb[$channel]['transactions'] ?? 0);
                            }
                        }
                        return ['sessions' => $sess, 'transactions' => $tx];
                    };

                    $currDirect = $extractChannel($ga4Curr, 'direct');
                    $prevDirect = $extractChannel($ga4Prev, 'direct');
                    $currTotalSessions = (int) $ga4Curr->sum('sessions');
                    $prevTotalSessions = (int) $ga4Prev->sum('sessions');
                    $currTotalOrders = (int) $ga4Curr->sum('orders');
                    $prevTotalOrders = (int) $ga4Prev->sum('orders');

                    if ($prevDirect['sessions'] >= 50 && $currTotalSessions > 0) {
                        $surgePct = (($currDirect['sessions'] - $prevDirect['sessions']) / $prevDirect['sessions']) * 100;
                        $directSharePct = round(($currDirect['sessions'] / $currTotalSessions) * 100, 1);

                        if ($surgePct >= 100.0) {
                            $builtinStats['traffic.volume_surge']['qualifying'] = 1;
                            $currCvr = round(($currTotalOrders / $currTotalSessions) * 100, 3);
                            $prevCvr = $prevTotalSessions > 0 ? round(($prevTotalOrders / $prevTotalSessions) * 100, 3) : 0.0;

                            $candidateSignals[] = [
                                'family'         => 'traffic.volume_surge',
                                'scope_type'     => 'channel',
                                'scope_target'   => 'direct',
                                'metric'         => 'direct_sessions',
                                'title'          => sprintf('Sudden surge in Direct traffic (+%.1f%% Direct sessions; %.1f%% of site traffic)', $surgePct, $directSharePct),
                                'current_value'  => $currDirect['sessions'],
                                'previous_value' => $prevDirect['sessions'],
                                'detected_at'    => $now->toDateTimeString(),
                                'evidence'       => [
                                    'surge_pct'                 => round($surgePct, 1),
                                    'dominant_channel'          => 'direct',
                                    'direct_sessions'           => $currDirect['sessions'],
                                    'prior_direct_sessions'     => $prevDirect['sessions'],
                                    'total_sessions'            => $currTotalSessions,
                                    'direct_share_pct'          => $directSharePct,
                                    'direct_conversions'        => $currDirect['transactions'],
                                    'prior_direct_conversions'  => $prevDirect['transactions'],
                                    'storewide_conversions'     => $currTotalOrders,
                                    'prior_storewide_conversions' => $prevTotalOrders,
                                    'storewide_cvr_pct'         => $currCvr,
                                    'prior_storewide_cvr_pct'   => $prevCvr,
                                    'requires_investigation'    => true,
                                    'nature'                    => 'unassigned_traffic_volume',
                                    'source_window_start'       => $trafficCurrStart->toDateString(),
                                    'source_window_end'         => $trafficEnd->toDateString(),
                                    'evaluated_at'              => $now->toIso8601String(),
                                    'sources'                   => ['ga4'],
                                ],
                            ];
                        }
                    }
                }

                // Gathers active episodes across ALL open lifecycle states (including UnderReview, Approved, Assigned)
                $existingFindings = Finding::where('client_id', $client->id)
                    ->openForDeduplication()
                    ->get();

                $activeEpisodes = [];
                foreach ($existingFindings as $finding) {
                    $meta = $finding->metadata_json ?? [];
                    $sourceType = $finding->source_type ?? 'global';
                    $sourceId = $finding->source_id ?? 'storewide';
                    $epEntry = [
                        'episode_id' => $meta['episode_id'] ?? ('ep_' . ($finding->detected_at ?? $finding->created_at)->format('Ymd')),
                        'first_seen' => $finding->detected_at?->toDateTimeString() ?? $finding->created_at->toDateTimeString(),
                        'last_seen'  => ($meta['source_window_end'] ?? $meta['last_observed_at'] ?? $finding->detected_at?->toDateTimeString() ?? $finding->created_at->toDateTimeString()),
                        'title'      => $finding->title,
                    ];

                    $scopeKey = $meta['base_scope_key']
                        ?? sprintf('%d:%s:%s:%s', $finding->client_id, $finding->finding_type, $sourceType, $sourceId);
                    $activeEpisodes[$scopeKey] = array_merge($epEntry, ['scope_key' => $scopeKey]);

                    // Normalize legacy storewide script error scope so open incident #183 suppresses #282
                    if ($finding->finding_type === 'technical.script_error') {
                        $normalizedScriptScope = sprintf('%d:technical.script_error:sitewide:clarity_script_errors', $finding->client_id);
                        $activeEpisodes[$normalizedScriptScope] = array_merge($epEntry, ['scope_key' => $normalizedScriptScope]);
                    }
                }

                // Synthesize signals into structured incidents
                $synthesis = $this->synthesizer->synthesize($client->id, $candidateSignals, $now, array_values($activeEpisodes));
                $emittedIncidents = $synthesis['incidents'] ?? [];

                foreach ($emittedIncidents as $incident) {
                    $rawFingerprint = $incident['fingerprint'];
                    $fingerprint = strlen($rawFingerprint) > 64 ? hash('sha256', $rawFingerprint) : $rawFingerprint;
                    $baseScopeKey = $incident['base_scope_key'] ?? sprintf('%d:%s:%s:%s', $client->id, $incident['family'], $incident['scope_type'], $incident['scope_target']);

                    DB::transaction(function () use ($client, $incident, $rawFingerprint, $fingerprint, $baseScopeKey, $now, &$newFindings, &$builtinStats) {
                        $existing = Finding::where('client_id', $client->id)
                            ->openForDeduplication()
                            ->where(function ($q) use ($rawFingerprint, $fingerprint, $baseScopeKey, $incident) {
                                $q->where('fingerprint', $fingerprint)
                                    ->orWhere('fingerprint', $rawFingerprint)
                                    ->orWhere('metadata_json->base_scope_key', $baseScopeKey)
                                    ->orWhere(function ($sub) use ($incident) {
                                        $sub->where('finding_type', $incident['family'])
                                            ->where('source_type', $incident['scope_type'])
                                            ->where('source_id', $incident['scope_target']);
                                    });
                                if ($incident['family'] === 'technical.script_error') {
                                    $q->orWhere(function ($sub) {
                                        $sub->where('finding_type', 'technical.script_error')
                                            ->whereIn('source_id', ['clarity_script_errors', 'tapes_packaging_tapes']);
                                    });
                                }
                            })
                            ->lockForUpdate()
                            ->orderBy('id')
                            ->first();

                        $primaryEvidence = $incident['primary_signal']['evidence'] ?? [];
                        $classification = FindingTypeRegistry::classifyByDescriptor(
                            findingType: $incident['family'],
                            sourceId: $incident['scope_target']
                        );

                        if ($existing) {
                            $oldMeta = is_array($existing->metadata_json) ? $existing->metadata_json : [];
                            $oldWindowEnd = $existing->evidence_json['source_window_end']
                                ?? $oldMeta['source_window_end']
                                ?? null;
                            $newWindowEnd = $primaryEvidence['source_window_end'] ?? null;

                            // Only advance last_observed_at, title, evidence, or history when refreshed source evidence covers a strictly newer window
                            $isNewerWindow = $newWindowEnd && (! $oldWindowEnd || strcmp($newWindowEnd, $oldWindowEnd) > 0);
                            if (! $isNewerWindow) {
                                $existing->update([
                                    'finding_pillar' => $existing->finding_pillar?->value ?? $classification['pillar_value'],
                                    'metadata_json'  => array_merge($oldMeta, [
                                        'base_scope_key' => $baseScopeKey,
                                        'evaluated_at'   => $now->toIso8601String(),
                                    ]),
                                ]);
                                if (isset($builtinStats[$incident['family']])) {
                                    $builtinStats[$incident['family']]['updated']++;
                                }
                                return;
                            }

                            $history = is_array($oldMeta['observation_history'] ?? null) ? $oldMeta['observation_history'] : [];
                            if ($oldWindowEnd) {
                                $history[] = [
                                    'observed_at'         => $oldWindowEnd ?? $existing->detected_at?->toIso8601String(),
                                    'source_window_start' => $existing->evidence_json['source_window_start'] ?? ($oldMeta['source_window_start'] ?? null),
                                    'source_window_end'   => $oldWindowEnd,
                                    'evidence'            => $existing->evidence_json,
                                ];
                                $history = array_slice($history, -10);
                            }

                            $effectiveWindowStart = $isNewerWindow
                                ? ($primaryEvidence['source_window_start'] ?? ($oldMeta['source_window_start'] ?? null))
                                : ($oldMeta['source_window_start'] ?? ($primaryEvidence['source_window_start'] ?? null));
                            $effectiveWindowEnd = $isNewerWindow ? $newWindowEnd : ($oldWindowEnd ?? $newWindowEnd);
                            $effectiveLastObserved = $isNewerWindow
                                ? ($newWindowEnd . 'T23:59:59+00:00')
                                : ($oldMeta['last_observed_at'] ?? ($effectiveWindowEnd ? ($effectiveWindowEnd . 'T23:59:59+00:00') : $existing->detected_at?->toIso8601String()));

                            $mergedMeta = array_merge($oldMeta, [
                                'base_scope_key'      => $baseScopeKey,
                                'lifecycle_state'     => $incident['lifecycle_state'],
                                'supporting_signals'  => $incident['supporting_signals'],
                                'primary_signal'      => $incident['primary_signal'],
                                'source_window_start' => $effectiveWindowStart,
                                'source_window_end'   => $effectiveWindowEnd,
                                'evaluated_at'        => $now->toIso8601String(),
                                'last_observed_at'    => $effectiveLastObserved,
                                'observation_history' => $history,
                            ]);

                            $existing->update([
                                'finding_pillar' => $existing->finding_pillar?->value ?? $classification['pillar_value'],
                                'title'          => $incident['title'],
                                'evidence_json'  => array_merge($primaryEvidence, ['observation_refreshed' => true]),
                                'metadata_json'  => $mergedMeta,
                            ]);
                            if (isset($builtinStats[$incident['family']])) {
                                $builtinStats[$incident['family']]['updated']++;
                            }
                            return;
                        }

                        $category = match ($incident['family']) {
                            'technical.script_error'        => FindingCategory::Technical,
                            'attribution.platform_variance' => FindingCategory::Revenue,
                            'attribution.campaign_tagging'  => FindingCategory::Conversion,
                            'traffic.volume_surge'          => FindingCategory::Behavioral,
                            default                         => FindingCategory::Revenue,
                        };

                        $severity = match ($incident['family']) {
                            'technical.script_error'        => FindingSeverity::High,
                            'attribution.platform_variance' => FindingSeverity::Medium,
                            'attribution.campaign_tagging'  => FindingSeverity::High,
                            'traffic.volume_surge'          => FindingSeverity::Medium,
                            default                         => FindingSeverity::Medium,
                        };

                        $description = $this->buildIncidentDescription($incident);
                        $windowEnd = $primaryEvidence['source_window_end'] ?? null;

                        Finding::create([
                            'client_id'                => $client->id,
                            'finding_type'             => $incident['family'],
                            'finding_pillar'           => $classification['pillar_value'],
                            'finding_category'         => $category->value,
                            'title'                    => $incident['title'],
                            'description'              => $description,
                            'severity'                 => $severity->value,
                            'confidence_score'         => 0.90,
                            'estimated_revenue_impact' => null, // Defensible null when causality is unverified
                            'status'                   => FindingStatus::New->value,
                            'fingerprint'              => $fingerprint,
                            'source_type'              => $incident['scope_type'],
                            'source_id'                => $incident['scope_target'],
                            'target_role'              => $classification['target_role'],
                            'metadata_json'            => [
                                'episode_id'          => $incident['episode_id'],
                                'base_scope_key'      => $baseScopeKey,
                                'lifecycle_state'     => $incident['lifecycle_state'],
                                'scope_type'          => $incident['scope_type'],
                                'scope_target'        => $incident['scope_target'],
                                'actionability'       => $incident['actionability'],
                                'primary_signal'      => $incident['primary_signal'],
                                'supporting_signals'  => $incident['supporting_signals'],
                                'sources'             => $primaryEvidence['sources'] ?? [],
                                'source_window_start' => $primaryEvidence['source_window_start'] ?? null,
                                'source_window_end'   => $windowEnd,
                                'evaluated_at'        => $now->toIso8601String(),
                                'last_observed_at'    => $windowEnd ? ($windowEnd . 'T23:59:59+00:00') : $now->toIso8601String(),
                            ],
                            'evidence_json'            => array_merge($primaryEvidence, ['observation_refreshed' => true]),
                            'detected_at'              => $now,
                        ]);

                        $newFindings++;
                        if (isset($builtinStats[$incident['family']])) {
                            $builtinStats[$incident['family']]['persisted']++;
                        }
                    });
                }
            } else {
                foreach ($builtinKeys as $key) {
                    $builtinStats[$key]['status'] = 'skipped';
                    $builtinStats[$key]['skip_reason'] = 'disable_builtin_detectors_enabled';
                }
                Log::info('ChangeDetectionEngine: Built-in detectors disabled for client; running custom finding rules only', [
                    'client_id' => $client->id,
                ]);
            }

            $completedBuiltins = now();
            foreach ($builtinStats as $detectorKey => $stat) {
                $tracker->record([
                    'client_id'              => $client->id,
                    'detector_key'           => $detectorKey,
                    'detector_group'         => 'stage2_builtin',
                    'execution_mode'         => 'live',
                    'status'                 => $stat['status'],
                    'evaluation_frequency'   => 'daily',
                    'skip_reason'            => $stat['skip_reason'],
                    'qualifying_count'       => $stat['qualifying'],
                    'suppressed_count'       => $stat['suppressed'],
                    'persisted_count'        => $stat['persisted'],
                    'updated_existing_count' => $stat['updated'],
                    'dequalified_count'      => 0,
                    'started_at'             => $startedAt,
                    'completed_at'           => $completedBuiltins,
                    'next_due_at'            => $nextDailyDue,
                ]);
            }

            // Also evaluate client-specific custom finding rules
            $customStartedAt = now();
            $activeCustomConfig = ClientFindingConfiguration::forClient($client->id)->active()->first();
            $enabledCustomRulesCount = $activeCustomConfig
                ? count(array_filter($activeCustomConfig->configuration_json['rules'] ?? [], fn ($r) => ! empty($r['enabled'])))
                : 0;
            $customNewFindings = (new FindingRuleEvaluator())->evaluate($client);
            $newFindings += $customNewFindings;
            $customCompletedAt = now();

            $tracker->record([
                'client_id'              => $client->id,
                'detector_key'           => 'custom_json_rules',
                'detector_group'         => 'custom_json_rule',
                'execution_mode'         => 'live',
                'status'                 => $enabledCustomRulesCount > 0 ? 'success' : 'skipped',
                'evaluation_frequency'   => 'daily',
                'skip_reason'            => $enabledCustomRulesCount > 0 ? null : 'no_active_custom_rules_configured',
                'qualifying_count'       => $customNewFindings,
                'suppressed_count'       => 0,
                'persisted_count'        => $customNewFindings,
                'updated_existing_count' => 0,
                'dequalified_count'      => 0,
                'started_at'             => $customStartedAt,
                'completed_at'           => $customCompletedAt,
                'next_due_at'            => $nextDailyDue,
                'metadata_json'          => [
                    'active_config_id'    => $activeCustomConfig?->id,
                    'enabled_rules_count' => $enabledCustomRulesCount,
                ],
            ]);
        } catch (\Exception $e) {
            $failedAt = now();
            foreach ($builtinKeys as $detectorKey) {
                $tracker->record([
                    'client_id'            => $client->id,
                    'detector_key'         => $detectorKey,
                    'detector_group'       => 'stage2_builtin',
                    'execution_mode'       => 'live',
                    'status'               => 'failed',
                    'evaluation_frequency' => 'daily',
                    'error_message'        => mb_substr($e->getMessage(), 0, 500),
                    'started_at'           => $startedAt,
                    'completed_at'         => $failedAt,
                    'next_due_at'          => $nextDailyDue,
                ]);
            }
            Log::error('ChangeDetectionEngine: Stage 2 error for client', [
                'client_id' => $client->id,
                'message'   => $e->getMessage(),
                'trace'     => $e->getTraceAsString(),
            ]);
        } finally {
            $lock->release();
        }

        return $newFindings;
    }

    private function buildIncidentDescription(array $incident): string
    {
        $primary = $incident['primary_signal'] ?? [];
        $action = $incident['actionability'] ?? [];
        $supporting = $incident['supporting_signals'] ?? [];

        $lines = [];
        $lines[] = "### Incident Summary";
        $lines[] = $incident['title'];
        $lines[] = "";
        $lines[] = "### Scope & Lifecycle";
        $lines[] = "- **Issue Family**: `{$incident['family']}`";
        $lines[] = "- **Target Scope**: `{$incident['scope_type']}` (`{$incident['scope_target']}`)";
        $lines[] = "- **Episode Identifier**: `{$incident['episode_id']}` (" . ucfirst(str_replace('_', ' ', $incident['lifecycle_state'] ?? 'new_episode')) . ")";
        $lines[] = "- **Actionability**: " . ($action['description'] ?? 'Requires investigation.') . " (Team: `" . ($action['target_team'] ?? 'operations') . "`)";
        $lines[] = "";

        if (!empty($primary['evidence'])) {
            $lines[] = "### Diagnostic Evidence";
            foreach ($primary['evidence'] as $key => $val) {
                if (is_array($val)) {
                    $lines[] = "- **" . ucfirst(str_replace('_', ' ', $key)) . "**: " . json_encode($val, JSON_UNESCAPED_SLASHES);
                } else {
                    $lines[] = "- **" . ucfirst(str_replace('_', ' ', $key)) . "**: `{$val}`";
                }
            }
            $lines[] = "";
        }

        if (!empty($supporting)) {
            $lines[] = "### Correlated Symptoms (" . count($supporting) . ")";
            foreach ($supporting as $supp) {
                $lines[] = "- " . ($supp['title'] ?? 'Correlated metric signal') . " (" . ($supp['relationship_to_root'] ?? 'related') . ")";
            }
            $lines[] = "";
        }

        $lines[] = "### Recommended Remediation";
        $lines[] = $action['description'] ?? 'Investigate affected metrics and verify tracking/remediation steps.';

        return implode("\n", $lines);
    }

    /**
     * Legacy change detection logic.
     */
    public function runLegacy(Client $client): int
    {
        if ($client->isInternal()) {
            return 0;
        }

        $newFindings = 0;

        try {
            if ($client->builtinDetectorsEnabled()) {
                $enabledCommerce   = $client->getMonitoredMetricsForType('commerce');
                $enabledBehavioral = $client->getMonitoredMetricsForType('behavioral');

                $newFindings += $this->detectCommerceChanges($client, $enabledCommerce);
                $newFindings += $this->detectBehavioralChanges($client, $enabledBehavioral);
                $newFindings += $this->detectUnifiedConversionRate($client);
                $newFindings += $this->detectFunnelChanges($client);
                $newFindings += $this->detectCrossDatasetChanges($client);
            } else {
                Log::info('ChangeDetectionEngine: Built-in detectors disabled for client; running custom finding rules only', [
                    'client_id' => $client->id,
                ]);
            }

            $newFindings += (new FindingRuleEvaluator())->evaluate($client);
        } catch (\Exception $e) {
            Log::error('ChangeDetectionEngine: error for client', [
                'client_id' => $client->id,
                'message'   => $e->getMessage(),
            ]);
        }

        return $newFindings;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Commerce metrics (GA4)
    // ─────────────────────────────────────────────────────────────────────────

    private function detectCommerceChanges(Client $client, array $enabledMetrics): int
    {
        $days     = $client->getComparisonPeriodForType('commerce');
        $current  = $this->getCommercePeriod($client, 0, $days);
        $previous = $this->getCommercePeriod($client, $days, $days);

        if ($current->isEmpty() || $previous->isEmpty()) {
            return 0;
        }

        $curr = $this->aggregateCommerce($current);
        $prev = $this->aggregateCommerce($previous);

        $findings = 0;

        $periodLabel = match($days) {
            30 => 'month-over-month',
            14 => 'bi-weekly',
            default => 'week-over-week',
        };

        // Sessions (traffic)
        if (in_array('sessions', $enabledMetrics)) {
            $findings += $this->checkMetric(
                client:         $client,
                metric:         'sessions',
                current:        $curr['sessions'],
                previous:       $prev['sessions'],
                decreaseKey:    'revenue_decrease',
                increaseKey:    null,
                category:       FindingCategory::Revenue,
                title:          fn($dir, $pct) => "Traffic {$dir} {$pct}% {$periodLabel}",
                description:    fn($dir, $pct, $c, $p) => "Sessions {$dir} from {$p} to {$c} ({$pct}% change) comparing the last {$days} days to the prior {$days}-day period.",
                findingType:    'traffic_change',
            );
        }

        // New customers / users
        if (in_array('new_customers', $enabledMetrics)) {
            $findings += $this->checkMetric(
                client:         $client,
                metric:         'new_customers',
                current:        $curr['new_customers'],
                previous:       $prev['new_customers'],
                decreaseKey:    'returning_customer_decrease',
                increaseKey:    null,
                category:       FindingCategory::Customer,
                title:          fn($dir, $pct) => "New visitor acquisition {$dir} {$pct}%",
                description:    fn($dir, $pct, $c, $p) => "New users {$dir} from {$p} to {$c} ({$pct}% change) over the past {$days} days.",
                findingType:    'new_customer_change',
            );
        }

        // Revenue (when available)
        if (in_array('revenue', $enabledMetrics) && ($curr['revenue'] > 0 || $prev['revenue'] > 0)) {
            $findings += $this->checkMetric(
                client:         $client,
                metric:         'revenue',
                current:        $curr['revenue'],
                previous:       $prev['revenue'],
                decreaseKey:    'revenue_decrease',
                increaseKey:    'revenue_increase',
                category:       FindingCategory::Revenue,
                title:          fn($dir, $pct) => "Revenue {$dir} {$pct}% {$periodLabel}",
                description:    fn($dir, $pct, $c, $p) => "Total revenue {$dir} from \${$p} to \${$c} ({$pct}% change) comparing the last {$days} days to the prior {$days}-day period.",
                findingType:    'revenue_change',
                revenueImpact:  fn($c, $p) => round($c - $p, 2),
            );
        }

        // Conversion rate
        if (in_array('conversion_rate', $enabledMetrics) && ($curr['conversion_rate'] > 0 || $prev['conversion_rate'] > 0)) {
            $findings += $this->checkMetric(
                client:         $client,
                metric:         'conversion_rate',
                current:        $curr['conversion_rate'],
                previous:       $prev['conversion_rate'],
                decreaseKey:    'conversion_decrease',
                increaseKey:    'conversion_increase',
                category:       FindingCategory::Conversion,
                title:          fn($dir, $pct) => "Conversion rate {$dir} {$pct}%",
                description:    fn($dir, $pct, $c, $p) => "Conversion rate {$dir} from {$p}% to {$c}% ({$pct}% change) over the past {$days} days.",
                findingType:    'conversion_change',
            );
        }

        // Average Order Value
        if (in_array('aov', $enabledMetrics) && ($curr['aov'] > 0 || $prev['aov'] > 0)) {
            $findings += $this->checkMetric(
                client:         $client,
                metric:         'aov',
                current:        $curr['aov'],
                previous:       $prev['aov'],
                decreaseKey:    'aov_change',
                increaseKey:    'aov_change',
                category:       FindingCategory::Revenue,
                title:          fn($dir, $pct) => "Average order value {$dir} {$pct}%",
                description:    fn($dir, $pct, $c, $p) => "AOV {$dir} from \${$p} to \${$c} ({$pct}% change) over the past {$days} days.",
                findingType:    'aov_change',
            );
        }

        return $findings;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Behavioral metrics (Clarity)
    // ─────────────────────────────────────────────────────────────────────────

    private function detectBehavioralChanges(Client $client, array $enabledMetrics): int
    {
        $days     = $client->getComparisonPeriodForType('behavioral');
        $current  = $this->getBehavioralPeriod($client, 0, $days);
        $previous = $this->getBehavioralPeriod($client, $days, $days);

        if ($current->isEmpty() || $previous->isEmpty()) {
            return 0;
        }

        $curr = $this->aggregateBehavioral($current);
        $prev = $this->aggregateBehavioral($previous);

        $findings = 0;

        $behavioralChecks = [
            ['rage_clicks',   'rage_clicks_increase',   FindingCategory::Behavioral, 'Rage click rate increased %s%%',    'Rage clicks increased from %s to %s (%s%% change) over the past ' . $days . ' days. This indicates user frustration with unresponsive UI elements.'],
            ['dead_clicks',   'dead_clicks_increase',   FindingCategory::Behavioral, 'Dead click rate increased %s%%',    'Dead clicks increased from %s to %s (%s%% change). Users are clicking on non-interactive elements — potential CTA or layout confusion.'],
            ['quick_backs',   'quickbacks_increase',    FindingCategory::Behavioral, 'Quickback rate increased %s%%',     'Quickbacks increased from %s to %s (%s%% change). Users are navigating away quickly, suggesting content or relevance issues.'],
            ['script_errors', 'script_errors_increase', FindingCategory::Technical,  'JavaScript error rate increased %s%%', 'Script errors increased from %s to %s (%s%% change). This may be causing invisible checkout or page failures.'],
            ['error_clicks',  'error_clicks_increase',  FindingCategory::Technical,  'Error click rate increased %s%%',   'Error clicks increased from %s to %s (%s%% change). Users are clicking on broken elements.'],
            ['friction_score','friction_score_increase',FindingCategory::Behavioral, 'Overall friction score increased %s%%', 'The composite friction score increased from %s to %s (%s%% change), indicating a broad degradation in UX quality.'],
        ];

        foreach ($behavioralChecks as [$metric, $thresholdKey, $category, $titleTemplate, $descTemplate]) {
            // Skip metrics not enabled for this client
            if (! in_array($metric, $enabledMetrics)) continue;

            $currVal = $curr[$metric] ?? 0;
            $prevVal = $prev[$metric] ?? 0;

            if ($prevVal <= 0) continue;

            // Normalize count metrics by traffic so traffic surges do not generate false rate spikes
            $isCountMetric = in_array($metric, ['script_errors', 'rage_clicks', 'dead_clicks', 'quick_backs', 'error_clicks'], true);
            $currTraffic   = max(1, (int) ($curr['traffic'] ?? 1));
            $prevTraffic   = max(1, (int) ($prev['traffic'] ?? 1));

            if ($isCountMetric) {
                $currRate = (float) $currVal / $currTraffic;
                $prevRate = (float) $prevVal / $prevTraffic;
                if ($prevRate <= 0) continue;
                $change = ($currRate - $prevRate) / $prevRate;
            } else {
                $change = ($currVal - $prevVal) / $prevVal;
            }

            $threshold = $client->getThreshold($thresholdKey);

            if ($change >= $threshold) {
                $pct  = round($change * 100, 1);
                $desc = $isCountMetric
                    ? sprintf("Clarity behavioral signals indicate: %s rate increased from %.2f to %.2f per session (%.1f%% change) over the past %d days. Total volume: %.0f across %d sessions vs prior %.0f across %d sessions.",
                        str_replace('_', ' ', $metric), $prevRate, $currRate, $pct, $days, $currVal, $currTraffic, $prevVal, $prevTraffic)
                    : 'Clarity behavioral signals indicate: ' . sprintf($descTemplate, round($prevVal, 1), round($currVal, 1), $pct);

                $findings += $this->createFinding(
                    client:      $client,
                    findingType: $metric . '_increase',
                    category:    $category,
                    title:       sprintf($titleTemplate, $pct),
                    description: $desc,
                    severity:    $this->behavioralSeverity($metric, $change),
                    confidence:  $this->confidence($change, $threshold),
                    metadata:    [
                        'metric'           => $metric,
                        'current'          => $currVal,
                        'previous'         => $prevVal,
                        'current_rate'     => $isCountMetric ? round($currRate, 4) : null,
                        'previous_rate'    => $isCountMetric ? round($prevRate, 4) : null,
                        'current_traffic'  => $currTraffic,
                        'previous_traffic' => $prevTraffic,
                        'change_pct'       => $pct,
                        'period_days'      => $days,
                        'source'           => 'clarity',
                    ],
                );
            }
        }

        return $findings;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Unified Conversion Rate (Adobe Orders ÷ GA4 Active Users)
    // ─────────────────────────────────────────────────────────────────────────

    private function detectUnifiedConversionRate(Client $client): int
    {
        $days = $client->getComparisonPeriodForType('commerce');

        $periodLabel = match($days) {
            30 => 'month-over-month',
            14 => 'bi-weekly',
            default => 'week-over-week',
        };

        // Need both GA4 and Adobe to compute the unified rate
        $activeTypes = $client->getActiveIntegrationTypes();
        if (! in_array('ga4', $activeTypes) || ! in_array('adobe_commerce', $activeTypes)) {
            return 0;
        }

        $end        = Carbon::today();
        $start      = $end->copy()->subDays($days - 1);
        $prevEnd    = $start->copy()->subDay();
        $prevStart  = $prevEnd->copy()->subDays($days - 1);

        // Current period
        $ga4Curr = CommerceMetric::where('client_id', $client->id)
            ->where('source', 'ga4')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get();

        $adobeCurr = CommerceMetric::where('client_id', $client->id)
            ->where('source', 'adobe_commerce')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get();

        // Previous period
        $ga4Prev = CommerceMetric::where('client_id', $client->id)
            ->where('source', 'ga4')
            ->whereBetween('date', [$prevStart->toDateString(), $prevEnd->toDateString()])
            ->get();

        $adobePrev = CommerceMetric::where('client_id', $client->id)
            ->where('source', 'adobe_commerce')
            ->whereBetween('date', [$prevStart->toDateString(), $prevEnd->toDateString()])
            ->get();

        $currUsers  = (float) $ga4Curr->sum('active_users');
        $prevUsers  = (float) $ga4Prev->sum('active_users');
        $currOrders = (float) $adobeCurr->sum('orders');
        $prevOrders = (float) $adobePrev->sum('orders');

        if ($currUsers <= 0 && $prevUsers <= 0) return 0;

        $currRate = $currUsers > 0 ? ($currOrders / $currUsers) * 100 : 0;
        $prevRate = $prevUsers > 0 ? ($prevOrders / $prevUsers) * 100 : 0;

        if ($prevRate <= 0) return 0;

        $change = ($currRate - $prevRate) / $prevRate;
        $absChange = abs($change);
        $threshold = $client->getThreshold('conversion_decrease');

        if ($absChange < $threshold) return 0;

        $dir = $change > 0 ? 'increased' : 'decreased';
        $pct = round($absChange * 100, 1);

        return $this->createFinding(
            client:        $client,
            findingType:   'unified_conversion_rate_' . ($change > 0 ? 'increase' : 'decrease'),
            category:      FindingCategory::Conversion,
            title:         "Conversion rate {$dir} {$pct}% {$periodLabel} (Orders ÷ Active Users)",
            description:   sprintf(
                "Unified conversion rate (Adobe orders ÷ GA4 active users) %s from %.2f%% to %.2f%% (%.1f%% change) "
                . "comparing the last %d days to the prior %d-day period. "
                . "Current: %s orders ÷ %s users. Previous: %s orders ÷ %s users.",
                $dir, $prevRate, $currRate, $change * 100,
                $days, $days,
                number_format($currOrders), number_format($currUsers),
                number_format($prevOrders), number_format($prevUsers)
            ),
            severity:      $this->commerceSeverity($absChange, $threshold),
            confidence:    $this->confidence($absChange, $threshold),
            metadata:      [
                'metric'         => 'unified_conversion_rate',
                'current_rate'   => round($currRate, 2),
                'previous_rate'  => round($prevRate, 2),
                'current_orders' => $currOrders,
                'current_users'  => $currUsers,
                'previous_orders'=> $prevOrders,
                'previous_users' => $prevUsers,
                'change_pct'     => round($change * 100, 1),
                'period_days'    => $days,
                'sources'        => ['ga4', 'adobe_commerce'],
            ],
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Purchase Journey Funnel Changes
    // ─────────────────────────────────────────────────────────────────────────

    private function detectFunnelChanges(Client $client): int
    {
        $days = $client->getComparisonPeriodForType('commerce');

        $periodLabel = match($days) {
            365 => 'year-over-year',
            30  => 'month-over-month',
            14  => 'bi-weekly',
            default => 'week-over-week',
        };

        $activeTypes = $client->getActiveIntegrationTypes();
        if (! in_array('ga4', $activeTypes)) return 0;

        $end        = Carbon::today();
        $start      = $end->copy()->subDays($days - 1);
        $prevEnd    = $start->copy()->subDay();
        $prevStart  = $prevEnd->copy()->subDays($days - 1);

        $currRows = CommerceMetric::where('client_id', $client->id)
            ->where('source', 'ga4')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->whereNotNull('metadata_json')
            ->get();

        $prevRows = CommerceMetric::where('client_id', $client->id)
            ->where('source', 'ga4')
            ->whereBetween('date', [$prevStart->toDateString(), $prevEnd->toDateString()])
            ->whereNotNull('metadata_json')
            ->get();

        $currFunnel = $this->aggregateFunnel($currRows);
        $prevFunnel = $this->aggregateFunnel($prevRows);

        // Need data in both periods
        if ($currFunnel['view_item'] <= 0 || $prevFunnel['view_item'] <= 0) return 0;

        $findings = 0;

        // Check each funnel transition for drop-off rate changes
        $transitions = [
            ['from' => 'view_item',      'to' => 'add_to_cart',    'label' => 'View → Cart',     'type' => 'view_to_cart'],
            ['from' => 'add_to_cart',    'to' => 'begin_checkout', 'label' => 'Cart → Checkout',  'type' => 'cart_to_checkout'],
            ['from' => 'begin_checkout', 'to' => 'purchase',       'label' => 'Checkout → Purchase', 'type' => 'checkout_to_purchase'],
        ];

        foreach ($transitions as $t) {
            $currFrom = $currFunnel[$t['from']];
            $currTo   = $currFunnel[$t['to']];
            $prevFrom = $prevFunnel[$t['from']];
            $prevTo   = $prevFunnel[$t['to']];

            if ($currFrom <= 0 || $prevFrom <= 0) continue;

            $currDropOff = 1 - ($currTo / $currFrom);
            $prevDropOff = 1 - ($prevTo / $prevFrom);

            // Only alert when drop-off rate *increased* (more people abandoning)
            if ($prevDropOff <= 0) continue;

            $change = ($currDropOff - $prevDropOff) / $prevDropOff;

            // Threshold: 15% increase in drop-off rate
            $threshold = 0.15;

            if ($change >= $threshold) {
                $pct = round($change * 100, 1);
                $currDropPct = round($currDropOff * 100, 1);
                $prevDropPct = round($prevDropOff * 100, 1);

                $findings += $this->createFinding(
                    client:      $client,
                    findingType: "funnel_{$t['type']}_dropoff_increase",
                    category:    FindingCategory::Conversion,
                    title:       "{$t['label']} abandonment up {$pct}% {$periodLabel}",
                    description: sprintf(
                        "Purchase funnel drop-off at %s increased from %.1f%% to %.1f%% (%s%% change) "
                        . "comparing the last %d days to the prior %d-day period. "
                        . "Current: %s → %s (%.1f%% drop). Previous: %s → %s (%.1f%% drop).",
                        $t['label'], $prevDropPct, $currDropPct, $pct,
                        $days, $days,
                        number_format($currFrom), number_format($currTo), $currDropPct,
                        number_format($prevFrom), number_format($prevTo), $prevDropPct
                    ),
                    severity:    $change >= 0.50 ? FindingSeverity::Critical
                               : ($change >= 0.30 ? FindingSeverity::High : FindingSeverity::Medium),
                    confidence:  $this->confidence($change, $threshold),
                    metadata:    [
                        'metric'           => "funnel_{$t['type']}_dropoff",
                        'transition'       => $t['label'],
                        'current_dropoff'  => $currDropPct,
                        'previous_dropoff' => $prevDropPct,
                        'change_pct'       => $pct,
                        'current_from'     => $currFrom,
                        'current_to'       => $currTo,
                        'previous_from'    => $prevFrom,
                        'previous_to'      => $prevTo,
                        'period_days'      => $days,
                        'source'           => 'ga4',
                    ],
                );
            }
        }

        // Also check overall View → Purchase conversion change
        $currOverall = ($currFunnel['purchase'] / $currFunnel['view_item']) * 100;
        $prevOverall = ($prevFunnel['purchase'] / $prevFunnel['view_item']) * 100;

        if ($prevOverall > 0) {
            $overallChange = ($currOverall - $prevOverall) / $prevOverall;
            $absChange = abs($overallChange);
            $threshold = $client->getThreshold('conversion_decrease');

            if ($absChange >= $threshold) {
                $dir = $overallChange > 0 ? 'improved' : 'declined';
                $pct = round($absChange * 100, 1);

                $findings += $this->createFinding(
                    client:      $client,
                    findingType: 'funnel_overall_conversion_' . ($overallChange > 0 ? 'increase' : 'decrease'),
                    category:    FindingCategory::Conversion,
                    title:       "Funnel conversion (View → Purchase) {$dir} {$pct}% {$periodLabel}",
                    description: sprintf(
                        "Overall purchase funnel conversion %s from %.2f%% to %.2f%% (%.1f%% change) "
                        . "comparing the last %d days to the prior %d-day period.",
                        $dir, $prevOverall, $currOverall, $overallChange * 100, $days, $days
                    ),
                    severity:    $this->commerceSeverity($absChange, $threshold),
                    confidence:  $this->confidence($absChange, $threshold),
                    metadata:    [
                        'metric'         => 'funnel_overall_conversion',
                        'current_rate'   => round($currOverall, 2),
                        'previous_rate'  => round($prevOverall, 2),
                        'change_pct'     => round($overallChange * 100, 1),
                        'period_days'    => $days,
                        'source'         => 'ga4',
                    ],
                );
            }
        }

        return $findings;
    }

    /**
     * Aggregate funnel event counts from metadata_json across rows.
     */
    private function aggregateFunnel(Collection $rows): array
    {
        $totals = ['view_item' => 0, 'add_to_cart' => 0, 'begin_checkout' => 0, 'purchase' => 0];

        foreach ($rows as $m) {
            $funnel = ($m->metadata_json ?? [])['funnel'] ?? null;
            if (! $funnel) continue;

            foreach ($totals as $key => &$val) {
                $val += (int) ($funnel[$key] ?? 0);
            }
            unset($val);
        }

        return $totals;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Core metric check helper
    // ─────────────────────────────────────────────────────────────────────────

    private function checkMetric(
        Client          $client,
        string          $metric,
        float           $current,
        float           $previous,
        ?string         $decreaseKey,
        ?string         $increaseKey,
        FindingCategory $category,
        \Closure        $title,
        \Closure        $description,
        string          $findingType,
        ?\Closure       $revenueImpact = null,
    ): int {
        if ($previous <= 0) {
            return 0;
        }

        $change = ($current - $previous) / $previous;
        $absChange = abs($change);
        $dir = $change > 0 ? 'increased' : 'decreased';
        $pct = round($absChange * 100, 1);

        // Check decrease
        if ($change < 0 && $decreaseKey) {
            $threshold = $client->getThreshold($decreaseKey);
            if ($absChange >= $threshold) {
                return $this->createFinding(
                    client:        $client,
                    findingType:   $findingType . '_decrease',
                    category:      $category,
                    title:         $title($dir, $pct),
                    description:   $description($dir, $pct, round($current, 2), round($previous, 2)),
                    severity:      $this->commerceSeverity($absChange, $threshold),
                    confidence:    $this->confidence($absChange, $threshold),
                    revenueImpact: $revenueImpact ? $revenueImpact($current, $previous) : null,
                    metadata:      [
                        'metric'      => $metric,
                        'current'     => $current,
                        'previous'    => $previous,
                        'change_pct'  => -$pct,
                        'period_days' => 7,
                        'sources'     => ['ga4', 'adobe_commerce'],
                    ],
                );
            }
        }

        // Check increase
        if ($change > 0 && $increaseKey) {
            $threshold = $client->getThreshold($increaseKey);
            if ($absChange >= $threshold) {
                return $this->createFinding(
                    client:        $client,
                    findingType:   $findingType . '_increase',
                    category:      $category,
                    title:         $title($dir, $pct),
                    description:   $description($dir, $pct, round($current, 2), round($previous, 2)),
                    severity:      FindingSeverity::Low,
                    confidence:    $this->confidence($absChange, $threshold),
                    revenueImpact: $revenueImpact ? $revenueImpact($current, $previous) : null,
                    metadata:      [
                        'metric'      => $metric,
                        'current'     => $current,
                        'previous'    => $previous,
                        'change_pct'  => $pct,
                        'period_days' => 7,
                        'sources'     => ['ga4', 'adobe_commerce'],
                    ],
                );
            }
        }

        return 0;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Finding creation (deduplication: skip if same type already open)
    // ─────────────────────────────────────────────────────────────────────────

    private function createFinding(
        Client          $client,
        string          $findingType,
        FindingCategory $category,
        string          $title,
        string          $description,
        FindingSeverity $severity,
        float           $confidence,
        ?float          $revenueImpact = null,
        array           $metadata = [],
    ): int {
        $lock = Cache::lock("forge:legacy_detect:client:{$client->id}:{$findingType}", 30);

        return $lock->block(5, function () use ($client, $findingType, $category, $title, $description, $severity, $confidence, $revenueImpact, $metadata) {
            return DB::transaction(function () use ($client, $findingType, $category, $title, $description, $severity, $confidence, $revenueImpact, $metadata) {
            // Skip if an open finding of the same type already exists across ALL open lifecycle states
            $exists = Finding::where('client_id', $client->id)
                ->where('finding_type', $findingType)
                ->openForDeduplication()
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                return 0;
            }

            $classification = FindingTypeRegistry::classifyByDescriptor(
                findingType: $findingType,
                metricKey: $metadata['metric'] ?? null,
                differencePct: isset($metadata['change_pct']) ? (float) $metadata['change_pct'] : null
            );

            Finding::create([
                'client_id'                => $client->id,
                'finding_type'             => $findingType,
                'finding_pillar'           => $classification['pillar_value'],
                'finding_category'         => $category->value,
                'target_role'              => $classification['target_role'],
                'title'                    => $title,
                'description'              => $description,
                'severity'                 => $severity->value,
                'confidence_score'         => $confidence,
                'estimated_revenue_impact' => $revenueImpact,
                'status'                   => FindingStatus::New->value,
                'metadata_json'            => $metadata,
                'detected_at'              => now(),
            ]);

            return 1;
            });
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Data fetching
    // ─────────────────────────────────────────────────────────────────────────

    private function getCommercePeriod(Client $client, int $offsetDays, int $periodDays): Collection
    {
        $end   = Carbon::today()->subDays($offsetDays);
        $start = $end->copy()->subDays($periodDays - 1);

        return CommerceMetric::where('client_id', $client->id)
            ->whereBetween('date', [$start->copy()->startOfDay()->toDateTimeString(), $end->copy()->endOfDay()->toDateTimeString()])
            ->get();
    }

    private function getBehavioralPeriod(Client $client, int $offsetDays, int $periodDays): Collection
    {
        $end   = Carbon::today()->subDays($offsetDays);
        $start = $end->copy()->subDays($periodDays - 1);

        return BehavioralMetric::where('client_id', $client->id)
            ->whereBetween('date', [$start->copy()->startOfDay()->toDateTimeString(), $end->copy()->endOfDay()->toDateTimeString()])
            ->get();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Aggregation
    // ─────────────────────────────────────────────────────────────────────────

    private function aggregateCommerce(Collection $rows): array
    {
        $orders = (float) $rows->sum('orders');
        $revenue = (float) $rows->sum('revenue');
        $sessions = (float) $rows->sum('sessions');

        return [
            'sessions'        => $sessions,
            'new_customers'   => (float) $rows->sum('new_customers'),
            'revenue'         => $revenue,
            'orders'          => $orders,
            'conversion_rate' => $sessions > 0 ? round(($orders / $sessions) * 100, 4) : 0.0,
            'aov'             => $orders > 0 ? round($revenue / $orders, 2) : 0,
        ];
    }

    private function aggregateBehavioral(Collection $rows): array
    {
        return [
            'rage_clicks'   => (float) $rows->avg('rage_clicks')   ?? 0,
            'dead_clicks'   => (float) $rows->avg('dead_clicks')   ?? 0,
            'quick_backs'   => (float) $rows->avg('quick_backs')   ?? 0,
            'script_errors' => (float) $rows->avg('script_errors') ?? 0,
            'error_clicks'  => (float) $rows->avg('error_clicks')  ?? 0,
            'friction_score'=> (float) $rows->avg('friction_score')?? 0,
            'traffic'       => (float) $rows->sum('traffic'),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Severity + confidence helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function commerceSeverity(float $change, float $threshold): FindingSeverity
    {
        $ratio = $change / $threshold;
        return match (true) {
            $ratio >= 3.0 => FindingSeverity::Critical,
            $ratio >= 2.0 => FindingSeverity::High,
            $ratio >= 1.5 => FindingSeverity::Medium,
            default       => FindingSeverity::Low,
        };
    }

    private function behavioralSeverity(string $metric, float $change): FindingSeverity
    {
        $highSeverity = ['rage_clicks', 'script_errors', 'friction_score'];
        $base = in_array($metric, $highSeverity) ? FindingSeverity::High : FindingSeverity::Medium;

        if ($change >= 0.50) return FindingSeverity::Critical;
        if ($change >= 0.30) return $base;
        return FindingSeverity::Medium;
    }

    private function confidence(float $change, float $threshold): float
    {
        // Higher divergence from threshold = higher confidence this is real
        $ratio = min($change / $threshold, 3.0);
        return round(min(0.95, 0.50 + ($ratio * 0.15)), 2);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Cross-dataset correlation detection
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Detect correlated anomalies across GA4, Clarity, and Adobe Commerce.
     *
     * Correlations checked:
     *  1. Revenue drop + UX friction spike → checkout/UX issue
     *  2. Revenue drop + script errors up → technical issue killing sales
     *  3. Traffic up + revenue down → conversion/traffic quality problem
     *  4. Traffic down + quickbacks up → content relevance / landing page issue
     *  5. AOV drop + rage clicks up → pricing/product page UX issue
     *  6. Friction score up + conversion rate down → broad UX degradation
     */
    private function detectCrossDatasetChanges(Client $client): int
    {
        // Use the client's configured comparison period
        $days = $client->getComparisonPeriodForType('commerce');

        $commCurr = $this->getCommercePeriod($client, 0, $days);
        $commPrev = $this->getCommercePeriod($client, $days, $days);

        if ($commCurr->isEmpty() || $commPrev->isEmpty()) {
            return 0;
        }

        $comm = [
            'curr' => $this->aggregateCommerce($commCurr),
            'prev' => $this->aggregateCommerce($commPrev),
        ];

        // Try period-over-period behavioral comparison first
        $behCurr = $this->getBehavioralPeriod($client, 0, $days);
        $behPrev = $this->getBehavioralPeriod($client, $days, $days);

        $hasBehavioralHistory = $behCurr->isNotEmpty() && $behPrev->isNotEmpty()
            && $behPrev->sum('traffic') > 0;

        if ($hasBehavioralHistory) {
            $beh = [
                'curr' => $this->aggregateBehavioral($behCurr),
                'prev' => $this->aggregateBehavioral($behPrev),
            ];
            $changes = $this->calculateAllChanges($comm, $beh);
        } else {
            // Fallback: use latest behavioral snapshot with absolute thresholds
            $latestBeh = BehavioralMetric::where('client_id', $client->id)
                ->where('traffic', '>', 0)
                ->latest('date')
                ->first();

            if (! $latestBeh) {
                return 0;
            }

            $beh = [
                'curr' => [
                    'rage_clicks'    => (float) $latestBeh->rage_clicks,
                    'dead_clicks'    => (float) $latestBeh->dead_clicks,
                    'quick_backs'    => (float) $latestBeh->quick_backs,
                    'script_errors'  => (float) $latestBeh->script_errors,
                    'error_clicks'   => (float) ($latestBeh->error_clicks ?? 0),
                    'friction_score' => (float) $latestBeh->friction_score,
                    'traffic'        => (float) $latestBeh->traffic,
                ],
                'prev' => [
                    'rage_clicks' => 0, 'dead_clicks' => 0, 'quick_backs' => 0,
                    'script_errors' => 0, 'error_clicks' => 0, 'friction_score' => 0, 'traffic' => 0,
                ],
            ];

            // Build changes using commerce period-over-period + behavioral absolute signals
            $pctChange = function (float $c, float $p): float {
                return $p > 0 ? ($c - $p) / $p : 0.0;
            };

            $changes = [
                'sessions'        => $pctChange($comm['curr']['sessions'], $comm['prev']['sessions']),
                'revenue'         => $pctChange($comm['curr']['revenue'], $comm['prev']['revenue']),
                'orders'          => $pctChange($comm['curr']['orders'], $comm['prev']['orders']),
                'aov'             => $pctChange($comm['curr']['aov'], $comm['prev']['aov']),
                'new_customers'   => $pctChange($comm['curr']['new_customers'], $comm['prev']['new_customers']),
                'conversion_rate' => $pctChange($comm['curr']['conversion_rate'], $comm['prev']['conversion_rate']),
                // For behavioral: use absolute thresholds instead of % change
                'rage_clicks'     => $latestBeh->rage_clicks > 5 ? 0.30 : 0,
                'dead_clicks'     => $latestBeh->dead_clicks > 10 ? 0.25 : 0,
                'quick_backs'     => ($latestBeh->traffic > 0 && $latestBeh->quick_backs / $latestBeh->traffic > 0.40) ? 0.30 : 0,
                'script_errors'   => $latestBeh->script_errors > 5 ? 0.25 : 0,
                'friction_score'  => $latestBeh->friction_score > 15 ? 0.20 : 0,
                'error_clicks'    => ($latestBeh->error_clicks ?? 0) > 5 ? 0.25 : 0,
            ];
        }

        $findings = 0;

        // ── Correlation 1: Revenue Drop + UX Friction Spike ──────────────
        if ($changes['revenue'] < -0.10 && $changes['friction_score'] > 0.15) {
            $findings += $this->createCrossDatasetFinding(
                client:      $client,
                findingType: 'revenue_friction_correlation',
                category:    FindingCategory::Checkout,
                severity:    $this->crossSeverity($changes['revenue'], $changes['friction_score']),
                title:       sprintf(
                    'Revenue down %.1f%% while UX friction up %.1f%% — likely checkout/UX issue',
                    abs($changes['revenue'] * 100),
                    $changes['friction_score'] * 100
                ),
                description: sprintf(
                    "Cross-dataset correlation detected: Revenue decreased from \$%s to \$%s (%.1f%%) "
                    . "while Clarity's friction score increased from %.1f to %.1f (%.1f%%). "
                    . "This strong inverse correlation suggests UX degradation is directly impacting sales. "
                    . "Investigate recent site changes, checkout flow modifications, or mobile experience issues.",
                    number_format($comm['prev']['revenue'], 2),
                    number_format($comm['curr']['revenue'], 2),
                    $changes['revenue'] * 100,
                    $beh['prev']['friction_score'],
                    $beh['curr']['friction_score'],
                    $changes['friction_score'] * 100
                ),
                changes:     $changes,
                sources:     ['ga4', 'clarity', 'adobe_commerce'],
            );
        }

        // ── Correlation 2: Revenue Drop + Script Errors Spike ────────────
        if ($changes['revenue'] < -0.10 && $changes['script_errors'] > 0.20) {
            $findings += $this->createCrossDatasetFinding(
                client:      $client,
                findingType: 'revenue_script_error_correlation',
                category:    FindingCategory::Technical,
                severity:    FindingSeverity::Critical,
                title:       sprintf(
                    'Revenue down %.1f%% while JavaScript errors up %.1f%% — technical issue killing sales',
                    abs($changes['revenue'] * 100),
                    $changes['script_errors'] * 100
                ),
                description: sprintf(
                    "Critical cross-dataset alert: Revenue dropped %.1f%% (\$%s → \$%s) "
                    . "while Clarity detected a %.1f%% increase in script errors (%.0f → %.0f). "
                    . "JavaScript failures may be blocking checkout, breaking add-to-cart, or hiding critical UI elements. "
                    . "Immediate investigation of browser console errors and recent deployments is recommended.",
                    abs($changes['revenue'] * 100),
                    number_format($comm['prev']['revenue'], 2),
                    number_format($comm['curr']['revenue'], 2),
                    $changes['script_errors'] * 100,
                    $beh['prev']['script_errors'],
                    $beh['curr']['script_errors']
                ),
                changes:     $changes,
                sources:     ['adobe_commerce', 'clarity'],
                revenueImpact: round(max(0.0, $comm['prev']['revenue'] - $comm['curr']['revenue']), 2),
            );
        }

        // ── Correlation 3: Traffic Up + Revenue Down ─────────────────────
        if ($changes['sessions'] > 0.10 && $changes['revenue'] < -0.10) {
            $findings += $this->createCrossDatasetFinding(
                client:      $client,
                findingType: 'traffic_up_revenue_down_correlation',
                category:    FindingCategory::Conversion,
                severity:    FindingSeverity::High,
                title:       sprintf(
                    'Traffic up %.1f%% but revenue down %.1f%% — conversion or traffic quality problem',
                    $changes['sessions'] * 100,
                    abs($changes['revenue'] * 100)
                ),
                description: sprintf(
                    "Divergence detected: GA4 sessions increased %.1f%% (%.0f → %.0f) "
                    . "but Adobe Commerce revenue decreased %.1f%% (\$%s → \$%s). "
                    . "More visitors are arriving but fewer are converting. "
                    . "Possible causes: lower-quality traffic sources, broken conversion funnel, "
                    . "pricing issues, or landing page misalignment with ad campaigns.",
                    $changes['sessions'] * 100,
                    $comm['prev']['sessions'],
                    $comm['curr']['sessions'],
                    abs($changes['revenue'] * 100),
                    number_format($comm['prev']['revenue'], 2),
                    number_format($comm['curr']['revenue'], 2)
                ),
                changes:     $changes,
                sources:     ['ga4', 'adobe_commerce'],
                revenueImpact: round($comm['curr']['revenue'] - $comm['prev']['revenue'], 2),
            );
        }

        // ── Correlation 4: Traffic Down + Quickbacks Up ──────────────────
        if ($changes['sessions'] < -0.10 && $changes['quick_backs'] > 0.15) {
            $findings += $this->createCrossDatasetFinding(
                client:      $client,
                findingType: 'traffic_drop_quickbacks_correlation',
                category:    FindingCategory::Customer,
                severity:    FindingSeverity::High,
                title:       sprintf(
                    'Traffic down %.1f%% with quickbacks up %.1f%% — landing page or content relevance issue',
                    abs($changes['sessions'] * 100),
                    $changes['quick_backs'] * 100
                ),
                description: sprintf(
                    "Cross-dataset pattern: GA4 sessions dropped %.1f%% (%.0f → %.0f) "
                    . "while Clarity quickbacks increased %.1f%% (%.0f → %.0f). "
                    . "Visitors are arriving and immediately bouncing back, suggesting a mismatch "
                    . "between what brought them to the site (ads, search results) and what they find. "
                    . "Review top landing pages, ad copy alignment, and meta descriptions.",
                    abs($changes['sessions'] * 100),
                    $comm['prev']['sessions'],
                    $comm['curr']['sessions'],
                    $changes['quick_backs'] * 100,
                    $beh['prev']['quick_backs'],
                    $beh['curr']['quick_backs']
                ),
                changes:     $changes,
                sources:     ['ga4', 'clarity'],
            );
        }

        // ── Correlation 5: AOV Drop + Rage Clicks Up ────────────────────
        if ($changes['aov'] < -0.15 && $changes['rage_clicks'] > 0.15) {
            $findings += $this->createCrossDatasetFinding(
                client:      $client,
                findingType: 'aov_rage_clicks_correlation',
                category:    FindingCategory::Behavioral,
                severity:    FindingSeverity::High,
                title:       sprintf(
                    'AOV dropped %.1f%% while rage clicks up %.1f%% — product page or pricing UX issue',
                    abs($changes['aov'] * 100),
                    $changes['rage_clicks'] * 100
                ),
                description: sprintf(
                    "Average order value dropped from \$%s to \$%s (%.1f%%) "
                    . "while Clarity rage clicks increased %.1f%%. "
                    . "Customers appear frustrated with product pages — potentially struggling with "
                    . "variant selection, quantity controls, or unresponsive add-to-cart buttons. "
                    . "This is pushing them toward lower-value purchases or abandonment.",
                    number_format($comm['prev']['aov'], 2),
                    number_format($comm['curr']['aov'], 2),
                    $changes['aov'] * 100,
                    $changes['rage_clicks'] * 100
                ),
                changes:     $changes,
                sources:     ['adobe_commerce', 'clarity'],
            );
        }

        // ── Correlation 6: Broad UX Degradation → Conversion Drop ───────
        if ($changes['friction_score'] > 0.15 && $changes['orders'] < -0.10) {
            $findings += $this->createCrossDatasetFinding(
                client:      $client,
                findingType: 'ux_degradation_conversion_drop',
                category:    FindingCategory::Conversion,
                severity:    $this->crossSeverity($changes['orders'], $changes['friction_score']),
                title:       sprintf(
                    'Friction score up %.1f%% while orders down %.1f%% — broad UX degradation impacting conversions',
                    $changes['friction_score'] * 100,
                    abs($changes['orders'] * 100)
                ),
                description: sprintf(
                    "Systemic UX issue detected: Clarity's composite friction score increased %.1f%% "
                    . "(%.1f → %.1f) while Adobe Commerce orders decreased %.1f%% (%.0f → %.0f). "
                    . "Multiple UX signals (dead clicks: %+.1f%%, rage clicks: %+.1f%%, quickbacks: %+.1f%%) "
                    . "are deteriorating simultaneously, pointing to a site-wide experience regression. "
                    . "Check for recent theme updates, plugin changes, or CDN/performance issues.",
                    $changes['friction_score'] * 100,
                    $beh['prev']['friction_score'],
                    $beh['curr']['friction_score'],
                    abs($changes['orders'] * 100),
                    $comm['prev']['orders'],
                    $comm['curr']['orders'],
                    ($changes['dead_clicks'] ?? 0) * 100,
                    ($changes['rage_clicks'] ?? 0) * 100,
                    ($changes['quick_backs'] ?? 0) * 100
                ),
                changes:     $changes,
                sources:     ['ga4', 'clarity', 'adobe_commerce'],
            );
        }

        // ── Correlation 7: Dead Clicks Up + Revenue Down ────────────────
        if ($changes['dead_clicks'] > 0.20 && $changes['revenue'] < -0.05) {
            $findings += $this->createCrossDatasetFinding(
                client:      $client,
                findingType: 'dead_clicks_revenue_correlation',
                category:    FindingCategory::Behavioral,
                severity:    FindingSeverity::Medium,
                title:       sprintf(
                    'Dead clicks up %.1f%% while revenue down %.1f%% — broken interactive elements',
                    $changes['dead_clicks'] * 100,
                    abs($changes['revenue'] * 100)
                ),
                description: sprintf(
                    "Clarity detected a %.1f%% increase in dead clicks (%.0f → %.0f) "
                    . "coinciding with a %.1f%% revenue drop. Users are clicking on elements they "
                    . "expect to be interactive but aren't responding — potentially broken buttons, "
                    . "non-clickable product images, or disabled CTAs that look active.",
                    $changes['dead_clicks'] * 100,
                    $beh['prev']['dead_clicks'],
                    $beh['curr']['dead_clicks'],
                    abs($changes['revenue'] * 100)
                ),
                changes:     $changes,
                sources:     ['clarity', 'adobe_commerce'],
            );
        }

        return $findings;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Cross-dataset helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Calculate percentage changes for all metrics across both datasets.
     */
    private function calculateAllChanges(array $comm, array $beh): array
    {
        $pctChange = function (float $current, float $previous): float {
            return $previous > 0 ? ($current - $previous) / $previous : 0.0;
        };

        return [
            // Commerce
            'sessions'        => $pctChange($comm['curr']['sessions'], $comm['prev']['sessions']),
            'revenue'         => $pctChange($comm['curr']['revenue'], $comm['prev']['revenue']),
            'orders'          => $pctChange($comm['curr']['orders'], $comm['prev']['orders']),
            'aov'             => $pctChange($comm['curr']['aov'], $comm['prev']['aov']),
            'new_customers'   => $pctChange($comm['curr']['new_customers'], $comm['prev']['new_customers']),
            'conversion_rate' => $pctChange($comm['curr']['conversion_rate'], $comm['prev']['conversion_rate']),
            // Behavioral (normalized by traffic for count metrics)
            'rage_clicks'     => $pctChange(($beh['curr']['rage_clicks'] ?? 0) / max(1, $beh['curr']['traffic'] ?? 1), ($beh['prev']['rage_clicks'] ?? 0) / max(1, $beh['prev']['traffic'] ?? 1)),
            'dead_clicks'     => $pctChange(($beh['curr']['dead_clicks'] ?? 0) / max(1, $beh['curr']['traffic'] ?? 1), ($beh['prev']['dead_clicks'] ?? 0) / max(1, $beh['prev']['traffic'] ?? 1)),
            'quick_backs'     => $pctChange(($beh['curr']['quick_backs'] ?? 0) / max(1, $beh['curr']['traffic'] ?? 1), ($beh['prev']['quick_backs'] ?? 0) / max(1, $beh['prev']['traffic'] ?? 1)),
            'script_errors'   => $pctChange(($beh['curr']['script_errors'] ?? 0) / max(1, $beh['curr']['traffic'] ?? 1), ($beh['prev']['script_errors'] ?? 0) / max(1, $beh['prev']['traffic'] ?? 1)),
            'friction_score'  => $pctChange($beh['curr']['friction_score'], $beh['prev']['friction_score']),
            'error_clicks'    => $pctChange(($beh['curr']['error_clicks'] ?? 0) / max(1, $beh['curr']['traffic'] ?? 1), ($beh['prev']['error_clicks'] ?? 0) / max(1, $beh['prev']['traffic'] ?? 1)),
        ];
    }

    /**
     * Create a cross-dataset correlated finding.
     */
    private function createCrossDatasetFinding(
        Client          $client,
        string          $findingType,
        FindingCategory $category,
        FindingSeverity $severity,
        string          $title,
        string          $description,
        array           $changes,
        array           $sources,
        ?float          $revenueImpact = null,
    ): int {
        return $this->createFinding(
            client:        $client,
            findingType:   $findingType,
            category:      $category,
            title:         $title,
            description:   $description,
            severity:      $severity,
            confidence:    $this->crossConfidence($changes, $sources),
            revenueImpact: $revenueImpact,
            metadata:      [
                'correlation_type' => 'cross_dataset',
                'sources'          => $sources,
                'changes'          => array_map(fn ($v) => round($v * 100, 1), $changes),
                'period_days'      => 7,
            ],
        );
    }

    /**
     * Severity for cross-dataset findings — higher when both signals are strong.
     */
    private function crossSeverity(float $commerceChange, float $behavioralChange): FindingSeverity
    {
        $combined = abs($commerceChange) + abs($behavioralChange);
        return match (true) {
            $combined >= 0.80 => FindingSeverity::Critical,
            $combined >= 0.50 => FindingSeverity::High,
            $combined >= 0.30 => FindingSeverity::Medium,
            default           => FindingSeverity::Low,
        };
    }

    /**
     * Confidence is higher when multiple data sources agree.
     */
    private function crossConfidence(array $changes, array $sources): float
    {
        $sourceCount = count($sources);
        // Count how many metrics show meaningful change
        $significantChanges = collect($changes)
            ->filter(fn ($v) => abs($v) >= 0.05)
            ->count();

        $base = 0.60;
        $sourceBonus = min(0.15, ($sourceCount - 1) * 0.075);   // +0.075 per extra source
        $signalBonus = min(0.20, $significantChanges * 0.025);   // +0.025 per agreeing metric

        return round(min(0.98, $base + $sourceBonus + $signalBonus), 2);
    }
}
