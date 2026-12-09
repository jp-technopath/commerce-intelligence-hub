<?php

namespace App\Services\Intelligence;

use App\Models\Client;
use App\Models\ClientFindingConfiguration;
use App\Models\DetectorExecutionLog;
use App\Models\Finding;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks detector execution status, configured evaluation frequencies,
 * skip reasons, next due windows, and outcome counts per client.
 */
class DetectorExecutionTracker
{
    private static ?bool $tableExists = null;

    public static function resetSchemaCache(): void
    {
        self::$tableExists = null;
    }

    public function hasLogsTable(): bool
    {
        if (self::$tableExists !== null) {
            return self::$tableExists;
        }

        try {
            return self::$tableExists = Schema::hasTable('detector_execution_logs');
        } catch (\Throwable $e) {
            return self::$tableExists = false;
        }
    }

    /**
     * Determine whether an automated live detector run is due for a client.
     *
     * @return array{
     *   is_due: bool,
     *   last_live_success_at: ?Carbon,
     *   next_due_at: Carbon,
     *   reason: ?string
     * }
     */
    public function isDue(Client $client, string $detectorKey, string $frequency, ?Carbon $now = null): array
    {
        $evalNow = $now ? $now->copy()->utc() : Carbon::now('UTC');
        $normalizedFreq = in_array($frequency, ['daily', 'weekly', 'monthly'], true) ? $frequency : 'daily';

        if (! $this->hasLogsTable()) {
            return [
                'is_due'               => true,
                'last_live_success_at' => null,
                'next_due_at'          => $this->computeNextDueAt($normalizedFreq, $evalNow, $evalNow),
                'reason'               => null,
            ];
        }

        $lastSuccess = DetectorExecutionLog::where('client_id', $client->id)
            ->where('detector_key', $detectorKey)
            ->where('execution_mode', 'live')
            ->where('status', 'success')
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->first();

        $lastAt = $lastSuccess?->completed_at ? Carbon::parse($lastSuccess->completed_at)->utc() : null;

        if (! $lastAt) {
            return [
                'is_due'               => true,
                'last_live_success_at' => null,
                'next_due_at'          => $this->computeNextDueAt($normalizedFreq, $evalNow, $evalNow),
                'reason'               => null,
            ];
        }

        $isDue = match ($normalizedFreq) {
            'daily'   => $lastAt->lt($evalNow->copy()->startOfDay()),
            'weekly'  => $lastAt->lte($evalNow->copy()->subDays(7)),
            'monthly' => $lastAt->lte($evalNow->copy()->subDays(30)),
        };

        $nextDueAt = $isDue
            ? $this->computeNextDueAt($normalizedFreq, $evalNow, $evalNow)
            : $this->computeNextDueAt($normalizedFreq, $lastAt, $evalNow);

        return [
            'is_due'               => $isDue,
            'last_live_success_at' => $lastAt,
            'next_due_at'          => $nextDueAt,
            'reason'               => $isDue
                ? null
                : sprintf('frequency_%s_not_due (last success %s, next due %s)', $normalizedFreq, $lastAt->toIso8601String(), $nextDueAt->toIso8601String()),
        ];
    }

    public function computeNextDueAt(string $frequency, Carbon $anchor, ?Carbon $referenceNow = null): Carbon
    {
        $runTime = (string) config('intelligence.opportunity_execution.run_time', '02:15');
        [$hour, $minute] = array_map('intval', explode(':', str_contains($runTime, ':') ? $runTime : '02:15'));
        $base = $anchor->copy()->utc();
        $ref = ($referenceNow ?? Carbon::now('UTC'))->copy()->utc();

        $next = match ($frequency) {
            'weekly'  => $base->copy()->addDays(7)->setTime($hour, $minute, 0),
            'monthly' => $base->copy()->addDays(30)->setTime($hour, $minute, 0),
            default   => $base->copy()->addDay()->setTime($hour, $minute, 0),
        };

        if ($next->lessThanOrEqualTo($ref) && $anchor->equalTo($ref)) {
            $next = $ref->copy()->addDay()->setTime($hour, $minute, 0);
        }

        return $next;
    }

    /**
     * Persist an execution log entry when the database connection allows writes.
     */
    public function record(array $attributes): ?DetectorExecutionLog
    {
        if (! $this->hasLogsTable()) {
            return null;
        }

        // Never fail on read-only shadow DB connections
        if (DB::getDefaultConnection() === 'mysql_readonly') {
            return null;
        }

        try {
            return DetectorExecutionLog::create($attributes);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Return unified administrative detector execution status for a client across
     * Stage 2 built-in detectors, Business Opportunity detectors, and Custom JSON rules.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getClientDetectorStatusSummary(Client $client): array
    {
        $configService = app(FindingConfigurationService::class);
        $effOpp = $configService->getEffectiveOpportunityConfiguration($client);
        $builtinEnabled = $client->builtinDetectorsEnabled();

        $catalog = [
            [
                'detector_key'   => 'attribution.platform_variance',
                'name'           => 'GA4 vs Commerce Revenue Variance (Stage 2 Built-in)',
                'detector_group' => 'stage2_builtin',
                'enabled'        => $builtinEnabled,
                'frequency'      => 'daily',
                'default_skip'   => $builtinEnabled ? null : 'disable_builtin_detectors_enabled',
            ],
            [
                'detector_key'   => 'technical.script_error',
                'name'           => 'Storewide Script Error Rate (Stage 2 Built-in)',
                'detector_group' => 'stage2_builtin',
                'enabled'        => $builtinEnabled,
                'frequency'      => 'daily',
                'default_skip'   => $builtinEnabled ? null : 'disable_builtin_detectors_enabled',
            ],
            [
                'detector_key'   => 'traffic.volume_surge',
                'name'           => 'Direct Traffic Volume Surge (Stage 2 Built-in)',
                'detector_group' => 'stage2_builtin',
                'enabled'        => $builtinEnabled,
                'frequency'      => 'daily',
                'default_skip'   => $builtinEnabled ? null : 'disable_builtin_detectors_enabled',
            ],
        ];

        foreach ($effOpp as $key => $cfg) {
            $catalog[] = [
                'detector_key'   => $key,
                'name'           => $cfg['name'] ?? $key,
                'detector_group' => 'business_opportunity',
                'enabled'        => (bool) ($cfg['enabled'] ?? true),
                'frequency'      => (string) ($cfg['evaluation_frequency'] ?? 'daily'),
                'default_skip'   => null,
            ];
        }

        $activeConfig = ClientFindingConfiguration::forClient($client->id)->active()->first();
        $ruleCount = $activeConfig ? count(array_filter($activeConfig->configuration_json['rules'] ?? [], fn ($r) => ! empty($r['enabled']))) : 0;
        $catalog[] = [
            'detector_key'   => 'custom_json_rules',
            'name'           => 'Client Custom JSON Finding Rules',
            'detector_group' => 'custom_json_rule',
            'enabled'        => $ruleCount > 0,
            'frequency'      => 'daily',
            'default_skip'   => $ruleCount > 0 ? null : 'no_active_custom_rules_configured',
        ];

        $objectiveCount = $activeConfig ? count(array_filter($activeConfig->configuration_json['performance_objectives'] ?? [], fn ($o) => ! empty($o['enabled']))) : 0;
        $catalog[] = [
            'detector_key'   => 'business_objectives',
            'name'           => 'Business Performance Objectives',
            'detector_group' => 'business_objective',
            'enabled'        => $objectiveCount > 0,
            'frequency'      => 'hourly_local_close',
            'default_skip'   => $objectiveCount > 0 ? null : 'no_active_performance_objectives_configured',
        ];

        $logsByKey = collect();
        if ($this->hasLogsTable()) {
            $logsByKey = DetectorExecutionLog::where('client_id', $client->id)
                ->orderByDesc('id')
                ->get()
                ->groupBy('detector_key');
        }

        $rows = [];
        foreach ($catalog as $entry) {
            $key = $entry['detector_key'];
            $logs = $logsByKey->get($key, collect());
            $latestAny = $logs->first();
            $latestLive = $logs->firstWhere('execution_mode', 'live');
            $latestShadow = $logs->firstWhere('execution_mode', 'shadow');

            $activeFindings = match ($entry['detector_group']) {
                'stage2_builtin'       => Finding::where('client_id', $client->id)->where('finding_type', $key)->whereNotIn('status', ['dismissed', 'ignored'])->count(),
                'business_opportunity' => Finding::where('client_id', $client->id)->where('source_id', $key)->whereNotIn('status', ['dismissed', 'ignored'])->count(),
                'custom_json_rule'     => $activeConfig
                    ? Finding::where('client_id', $client->id)->whereIn('finding_type', array_column($activeConfig->configuration_json['rules'] ?? [], 'key'))->whereNotIn('status', ['dismissed', 'ignored'])->count()
                    : 0,
                'business_objective'   => Finding::where('client_id', $client->id)->where('finding_pillar', 'business_performance')->whereNotIn('status', ['dismissed', 'ignored'])->count(),
                default                => 0,
            };

            $lastDbDetected = match ($entry['detector_group']) {
                'stage2_builtin'       => Finding::where('client_id', $client->id)->where('finding_type', $key)->max('detected_at'),
                'business_opportunity' => Finding::where('client_id', $client->id)->where('source_id', $key)->max('detected_at'),
                'business_objective'   => Finding::where('client_id', $client->id)->where('finding_pillar', 'business_performance')->max('detected_at'),
                default                => null,
            };

            $rows[] = [
                'detector_key'         => $key,
                'name'                 => $entry['name'],
                'detector_group'       => $entry['detector_group'],
                'enabled'              => $entry['enabled'],
                'evaluation_frequency' => $entry['frequency'],
                'last_run_at'          => $latestAny?->completed_at?->toIso8601String() ?? ($lastDbDetected ?: null),
                'last_live_run_at'     => $latestLive?->completed_at?->toIso8601String(),
                'last_shadow_run_at'   => $latestShadow?->completed_at?->toIso8601String(),
                'last_status'          => $latestAny?->status ?? ($entry['default_skip'] ? 'skipped' : 'not_yet_recorded'),
                'last_execution_mode'  => $latestAny?->execution_mode,
                'skip_or_error_reason' => $latestAny?->error_message ?: ($latestAny?->skip_reason ?: $entry['default_skip']),
                'next_due_at'          => $latestLive?->next_due_at?->toIso8601String(),
                'qualifying_count'     => $latestAny?->qualifying_count ?? 0,
                'suppressed_count'     => $latestAny?->suppressed_count ?? 0,
                'persisted_count'      => $latestAny?->persisted_count ?? 0,
                'updated_existing_count' => $latestAny?->updated_existing_count ?? 0,
                'dequalified_count'    => $latestAny?->dequalified_count ?? 0,
                'active_findings_count' => $activeFindings,
            ];
        }

        return $rows;
    }
}
