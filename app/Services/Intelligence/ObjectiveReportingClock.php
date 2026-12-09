<?php

declare(strict_types=1);

namespace App\Services\Intelligence;

use App\Models\Client;
use App\Models\CommerceMetric;
use App\Models\CommerceOrder;
use App\Models\Integration;
use App\Models\SyncLog;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Resolves customer-local reporting periods, DST-exact UTC boundaries,
 * disjoint sustained-observation windows, and post-close sync readiness.
 */
class ObjectiveReportingClock
{
    public function resolveTimezone(Client $client): string
    {
        $tz = trim((string) ($client->timezone ?? ''));
        if ($tz === '') {
            return 'America/New_York';
        }

        try {
            new \DateTimeZone($tz);
            return $tz;
        } catch (\Throwable) {
            return 'America/New_York';
        }
    }

    public function asOfUtc(?CarbonInterface $asOf = null): CarbonImmutable
    {
        return $asOf ? CarbonImmutable::instance($asOf)->utc() : CarbonImmutable::now('UTC');
    }

    public function asOfLocal(Client $client, ?CarbonInterface $asOf = null): CarbonImmutable
    {
        return $this->asOfUtc($asOf)->setTimezone($this->resolveTimezone($client));
    }

    /**
     * Latest full customer-local calendar day guaranteed closed relative to $asOfUtc.
     * Example: at 2026-12-10 02:05 UTC, America/New_York is 2026-12-09 21:05 EST, so
     * the latest closed NY calendar day is 2026-12-08 (NOT 2026-12-09).
     */
    public function latestClosedLocalDayEnd(Client $client, ?CarbonInterface $asOf = null): CarbonImmutable
    {
        return $this->asOfLocal($client, $asOf)->subDay()->endOfDay();
    }

    /**
     * Resolve primary evaluation window, comparable baseline window(s), and disjoint
     * prior windows for sustained-trend verification.
     *
     * @return array<string, mixed>
     */
    public function resolveEvaluationWindows(Client $client, array $objective, ?CarbonInterface $asOf = null): array
    {
        $tz = $this->resolveTimezone($client);
        $asOfUtc = $this->asOfUtc($asOf);
        $asOfLocal = $asOfUtc->setTimezone($tz);
        $closedDayEnd = $asOfLocal->subDay()->endOfDay();

        $mp = $objective['measurement_period'] ?? [];
        $mpType = (string) ($mp['type'] ?? 'calendar_month');
        $closedOnly = (bool) ($mp['closed_periods_only'] ?? true);
        $baselineCfg = $objective['baseline'] ?? [];
        $baselineMode = (string) ($baselineCfg['mode'] ?? 'prior_year_same_period');
        $sustainedCount = max(1, (int) ($objective['materiality_gates']['sustained_confirmation']['min_consecutive_periods'] ?? 1));

        return match ($mpType) {
            'calendar_month'    => $this->buildCalendarMonthWindows($tz, $asOfLocal, $closedDayEnd, $closedOnly, $baselineMode, $sustainedCount),
            'calendar_quarter'  => $this->buildCalendarQuarterWindows($tz, $asOfLocal, $closedDayEnd, $closedOnly, $baselineMode),
            'calendar_year_ytd' => $this->buildCalendarYearYtdWindows($tz, $asOfLocal, $closedDayEnd, $closedOnly, $baselineCfg),
            'rolling_days'      => $this->buildRollingDaysWindows($tz, $asOfLocal, $closedDayEnd, max(7, (int) ($mp['rolling_days'] ?? 30)), $baselineMode, $sustainedCount),
            'engagement_window' => $this->buildEngagementWindows($tz, $asOfLocal, $closedDayEnd, $objective, $baselineCfg),
            default             => $this->buildCalendarMonthWindows($tz, $asOfLocal, $closedDayEnd, $closedOnly, $baselineMode, $sustainedCount),
        };
    }

    /**
     * Verify whether a customer-local objective evaluation is due for the current closed day.
     *
     * @return array{due: bool, reason: string, latest_closed_day: string, window_end_utc: CarbonImmutable}
     */
    public function checkPostCloseSyncReadiness(
        Client $client,
        CarbonImmutable $windowEndUtc,
        bool $isPeriodClosed,
        int $maxStalenessHours = 36,
        ?CarbonInterface $asOf = null,
        string $evaluationMode = 'live'
    ): array {
        $asOfUtc = $this->asOfUtc($asOf);
        $isHistoricalReplay = str_starts_with($evaluationMode, 'historical_replay')
            && $asOfUtc->lt(CarbonImmutable::now('UTC')->subHours(48));

        if ($isHistoricalReplay) {
            return [
                'ready'               => true,
                'freshness_state'     => 'historical_replay',
                'reason'              => 'Historical replay evaluated against target as-of cutoff.',
                'latest_sync_at'      => $asOfUtc,
                'latest_data_date'    => $this->asOfLocal($client, $asOfUtc)->subDay()->toDateString(),
            ];
        }

        $integrationIds = Integration::where('client_id', $client->id)
            ->where('status', 'active')
            ->whereIn('integration_type', ['adobe_commerce', 'shopify'])
            ->pluck('id');

        $latestSuccessLog = $integrationIds->isNotEmpty()
            ? SyncLog::whereIn('integration_id', $integrationIds)
                ->where('status', 'success')
                ->orderByDesc('completed_at')
                ->orderByDesc('id')
                ->first()
            : null;

        $latestSyncAt = $latestSuccessLog?->completed_at
            ? CarbonImmutable::instance($latestSuccessLog->completed_at)->utc()
            : null;

        $maxOrderDateRaw = CommerceOrder::where('client_id', $client->id)->max('order_date');
        $maxMetricDateRaw = CommerceMetric::where('client_id', $client->id)
            ->whereIn('source', ['adobe_commerce', 'shopify'])
            ->max('date');

        $latestOrderDate = $maxOrderDateRaw ? CarbonImmutable::parse($maxOrderDateRaw)->utc() : null;
        $latestMetricDate = $maxMetricDateRaw ? CarbonImmutable::parse($maxMetricDateRaw)->endOfDay()->utc() : null;

        $effectiveLatestDataDate = $latestOrderDate && $latestMetricDate
            ? ($latestOrderDate->gt($latestMetricDate) ? $latestOrderDate : $latestMetricDate)
            : ($latestOrderDate ?? $latestMetricDate);

        if ($latestSyncAt === null) {
            if ($effectiveLatestDataDate && $effectiveLatestDataDate->gte($asOfUtc->subHours($maxStalenessHours))) {
                return [
                    'ready'            => true,
                    'freshness_state'  => 'verified_order_ledger',
                    'reason'           => 'Verified via recent commerce order ledger timestamps.',
                    'latest_sync_at'   => $effectiveLatestDataDate,
                    'latest_data_date' => $effectiveLatestDataDate->setTimezone($this->resolveTimezone($client))->toDateString(),
                ];
            }

            return [
                'ready'            => false,
                'freshness_state'  => 'stale_sync',
                'reason'           => 'No completed commerce integration sync log found within freshness window.',
                'latest_sync_at'   => null,
                'latest_data_date' => $effectiveLatestDataDate?->toDateString(),
            ];
        }

        if ($latestSyncAt->lt($asOfUtc->subHours($maxStalenessHours))) {
            return [
                'ready'            => false,
                'freshness_state'  => 'stale_sync',
                'reason'           => sprintf(
                    'Latest successful commerce sync (%s UTC) exceeds maximum staleness threshold of %dh.',
                    $latestSyncAt->format('Y-m-d H:i'),
                    $maxStalenessHours
                ),
                'latest_sync_at'   => $latestSyncAt,
                'latest_data_date' => $effectiveLatestDataDate?->toDateString(),
            ];
        }

        if ($isPeriodClosed && $latestSyncAt->lt($windowEndUtc)) {
            return [
                'ready'            => false,
                'freshness_state'  => 'awaiting_period_close_sync',
                'reason'           => sprintf(
                    'Last successful sync (%s UTC) completed before customer-local period closed (%s UTC). Waiting for post-close sync.',
                    $latestSyncAt->format('Y-m-d H:i'),
                    $windowEndUtc->format('Y-m-d H:i')
                ),
                'latest_sync_at'   => $latestSyncAt,
                'latest_data_date' => $effectiveLatestDataDate?->toDateString(),
            ];
        }

        return [
            'ready'            => true,
            'freshness_state'  => 'verified',
            'reason'           => 'Post-close commerce integration synchronization verified.',
            'latest_sync_at'   => $latestSyncAt,
            'latest_data_date' => $effectiveLatestDataDate?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildCalendarMonthWindows(
        string $tz,
        CarbonImmutable $asOfLocal,
        CarbonImmutable $closedDayEnd,
        bool $closedOnly,
        string $baselineMode,
        int $sustainedCount
    ): array {
        if ($closedOnly) {
            $closedIsMonthEnd = $closedDayEnd->toDateString() === $closedDayEnd->endOfMonth()->toDateString();
            $targetMonthStart = $closedIsMonthEnd
                ? $closedDayEnd->startOfMonth()->startOfDay()
                : $closedDayEnd->startOfMonth()->subMonthNoOverflow()->startOfDay();
            $targetMonthEnd = $targetMonthStart->endOfMonth()->endOfDay();
            $isClosed = true;
        } else {
            $targetMonthStart = $closedDayEnd->startOfMonth()->startOfDay();
            $targetMonthEnd = $closedDayEnd;
            $isClosed = $closedDayEnd->toDateString() === $targetMonthStart->endOfMonth()->toDateString();
        }

        $totalDaysInMonth = $targetMonthStart->daysInMonth;
        $elapsedDays = min($totalDaysInMonth, $targetMonthStart->diffInDays($targetMonthEnd) + 1);

        $subWindows = [];
        for ($i = 0; $i < $sustainedCount; $i++) {
            $wStart = $targetMonthStart->subMonthsNoOverflow($i)->startOfMonth()->startOfDay();
            $wEnd = ($i === 0 && ! $closedOnly) ? $targetMonthEnd : $wStart->endOfMonth()->endOfDay();
            [$bStart, $bEnd] = $this->resolveBaselineBoundsForPeriod($wStart, $wEnd, 'calendar_month', $baselineMode);
            $subWindows[] = [
                'index'        => $i,
                'period_key'   => $wStart->format('Y-m'),
                'start_local'  => $wStart,
                'end_local'    => $wEnd,
                'start_utc'    => $wStart->utc(),
                'end_utc'      => $wEnd->utc(),
                'baseline'     => $bStart && $bEnd ? [
                    'start_local' => $bStart,
                    'end_local'   => $bEnd,
                    'start_utc'   => $bStart->utc(),
                    'end_utc'     => $bEnd->utc(),
                ] : null,
            ];
        }

        return [
            'period_type'      => 'calendar_month',
            'timezone'         => $tz,
            'period_key'       => $isClosed ? $targetMonthStart->format('Y-m') : ($targetMonthStart->format('Y-m') . ':' . $targetMonthEnd->toDateString()),
            'is_period_closed' => $isClosed,
            'start_local'      => $targetMonthStart,
            'end_local'        => $targetMonthEnd,
            'start_utc'        => $targetMonthStart->utc(),
            'end_utc'          => $targetMonthEnd->utc(),
            'elapsed_days'     => $elapsedDays,
            'total_days'       => $totalDaysInMonth,
            'elapsed_pct'      => round(($elapsedDays / max(1, $totalDaysInMonth)) * 100, 2),
            'baseline'         => $subWindows[0]['baseline'],
            'disjoint_windows' => $subWindows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildCalendarQuarterWindows(
        string $tz,
        CarbonImmutable $asOfLocal,
        CarbonImmutable $closedDayEnd,
        bool $closedOnly,
        string $baselineMode
    ): array {
        if ($closedOnly) {
            $closedIsQuarterEnd = $closedDayEnd->toDateString() === $closedDayEnd->lastOfQuarter()->toDateString();
            $qStart = $closedIsQuarterEnd
                ? $closedDayEnd->firstOfQuarter()->startOfDay()
                : $closedDayEnd->firstOfQuarter()->subMonthsNoOverflow(3)->startOfDay();
            $qEnd = $qStart->lastOfQuarter()->endOfDay();
            $isClosed = true;
        } else {
            $qStart = $closedDayEnd->firstOfQuarter()->startOfDay();
            $qEnd = $closedDayEnd;
            $isClosed = $closedDayEnd->toDateString() === $qStart->lastOfQuarter()->toDateString();
        }

        $qFullEnd = $qStart->lastOfQuarter()->endOfDay();
        $totalDays = $qStart->diffInDays($qFullEnd) + 1;
        $elapsedDays = min($totalDays, $qStart->diffInDays($qEnd) + 1);
        [$bStart, $bEnd] = $this->resolveBaselineBoundsForPeriod($qStart, $qFullEnd, 'calendar_quarter', $baselineMode);
        [$compBStart, $compBEnd] = $this->resolveBaselineBoundsForPeriod($qStart, $qEnd, 'calendar_quarter', $baselineMode);

        $quarterNum = (int) ceil($qStart->month / 3);
        $pKey = $isClosed ? "{$qStart->year}-Q{$quarterNum}" : "{$qStart->year}-Q{$quarterNum}:{$qEnd->toDateString()}";

        return [
            'period_type'      => 'calendar_quarter',
            'timezone'         => $tz,
            'period_key'       => $pKey,
            'is_period_closed' => $isClosed,
            'start_local'      => $qStart,
            'end_local'        => $qEnd,
            'full_period_end'  => $qFullEnd,
            'start_utc'        => $qStart->utc(),
            'end_utc'          => $qEnd->utc(),
            'elapsed_days'     => $elapsedDays,
            'total_days'       => $totalDays,
            'elapsed_pct'      => round(($elapsedDays / max(1, $totalDays)) * 100, 2),
            'baseline'         => $bStart && $bEnd ? [
                'start_local' => $bStart,
                'end_local'   => $bEnd,
                'start_utc'   => $bStart->utc(),
                'end_utc'     => $bEnd->utc(),
            ] : null,
            'comparable_baseline' => $compBStart && $compBEnd ? [
                'start_local' => $compBStart,
                'end_local'   => $compBEnd,
                'start_utc'   => $compBStart->utc(),
                'end_utc'     => $compBEnd->utc(),
            ] : null,
            'disjoint_windows' => [],
        ];
    }

    /**
     * Annual YTD windows explicitly separate:
     * 1) Comparable YTD baseline (Jan 1..(asOf-1yr))
     * 2) Full prior calendar year baseline (Jan 1..Dec 31 of Y-1) for annual target calculation
     *
     * @return array<string, mixed>
     */
    protected function buildCalendarYearYtdWindows(
        string $tz,
        CarbonImmutable $asOfLocal,
        CarbonImmutable $closedDayEnd,
        bool $closedOnly,
        array $baselineCfg
    ): array {
        $yearStart = $closedDayEnd->startOfYear()->startOfDay();
        $yearFullEnd = $yearStart->endOfYear()->endOfDay();

        if ($closedOnly && $closedDayEnd->toDateString() !== $yearFullEnd->toDateString()) {
            $yearStart = $yearStart->subYear()->startOfYear()->startOfDay();
            $yearFullEnd = $yearStart->endOfYear()->endOfDay();
            $effectiveEnd = $yearFullEnd;
            $isClosed = true;
        } else {
            $effectiveEnd = $closedDayEnd;
            $isClosed = $closedDayEnd->toDateString() === $yearFullEnd->toDateString();
        }

        $totalDays = $yearStart->diffInDays($yearFullEnd) + 1;
        $elapsedDays = min($totalDays, $yearStart->diffInDays($effectiveEnd) + 1);

        $fullPriorStart = $yearStart->subYearNoOverflow()->startOfYear()->startOfDay();
        $fullPriorEnd = $fullPriorStart->endOfYear()->endOfDay();

        $compPriorStart = $fullPriorStart;
        $compPriorEnd = $isClosed ? $fullPriorEnd : $effectiveEnd->subYearNoOverflow()->endOfDay();

        return [
            'period_type'      => 'calendar_year_ytd',
            'timezone'         => $tz,
            'period_key'       => $isClosed ? (string) $yearStart->year : "{$yearStart->year}-YTD:{$effectiveEnd->toDateString()}",
            'is_period_closed' => $isClosed,
            'start_local'      => $yearStart,
            'end_local'        => $effectiveEnd,
            'full_period_end'  => $yearFullEnd,
            'start_utc'        => $yearStart->utc(),
            'end_utc'          => $effectiveEnd->utc(),
            'elapsed_days'     => $elapsedDays,
            'total_days'       => $totalDays,
            'elapsed_pct'      => round(($elapsedDays / max(1, $totalDays)) * 100, 2),
            'baseline'         => [
                'start_local' => $fullPriorStart,
                'end_local'   => $fullPriorEnd,
                'start_utc'   => $fullPriorStart->utc(),
                'end_utc'     => $fullPriorEnd->utc(),
            ],
            'comparable_baseline' => [
                'start_local' => $compPriorStart,
                'end_local'   => $compPriorEnd,
                'start_utc'   => $compPriorStart->utc(),
                'end_utc'     => $compPriorEnd->utc(),
            ],
            'disjoint_windows' => [],
        ];
    }

    /**
     * Builds STRICTLY DISJOINT consecutive rolling windows so daily overlapping runs
     * can never artificially satisfy sustained-trend confirmation.
     *
     * @return array<string, mixed>
     */
    protected function buildRollingDaysWindows(
        string $tz,
        CarbonImmutable $asOfLocal,
        CarbonImmutable $closedDayEnd,
        int $rollingDays,
        string $baselineMode,
        int $sustainedCount
    ): array {
        $subWindows = [];
        $cursorEnd = $closedDayEnd;

        for ($i = 0; $i < $sustainedCount; $i++) {
            $wEnd = $cursorEnd;
            $wStart = $wEnd->subDays($rollingDays - 1)->startOfDay();
            [$bStart, $bEnd] = $this->resolveBaselineBoundsForPeriod($wStart, $wEnd, 'rolling_days', $baselineMode);
            $subWindows[] = [
                'index'        => $i,
                'period_key'   => "rolling_{$rollingDays}d:{$wStart->toDateString()}..{$wEnd->toDateString()}",
                'start_local'  => $wStart,
                'end_local'    => $wEnd,
                'start_utc'    => $wStart->utc(),
                'end_utc'      => $wEnd->utc(),
                'baseline'     => $bStart && $bEnd ? [
                    'start_local' => $bStart,
                    'end_local'   => $bEnd,
                    'start_utc'   => $bStart->utc(),
                    'end_utc'     => $bEnd->utc(),
                ] : null,
            ];

            // Next historical sustained block steps cleanly to the day BEFORE current block started (zero overlap!)
            $cursorEnd = $wStart->subDay()->endOfDay();
        }

        $primary = $subWindows[0];

        return [
            'period_type'      => 'rolling_days',
            'timezone'         => $tz,
            'period_key'       => $primary['period_key'],
            'is_period_closed' => true,
            'start_local'      => $primary['start_local'],
            'end_local'        => $primary['end_local'],
            'start_utc'        => $primary['start_utc'],
            'end_utc'          => $primary['end_utc'],
            'elapsed_days'     => $rollingDays,
            'total_days'       => $rollingDays,
            'elapsed_pct'      => 100.0,
            'baseline'         => $primary['baseline'],
            'disjoint_windows' => $subWindows,
        ];
    }

    /**
     * Generic engagement-window resolver supporting contractual measurement structures such as:
     * - 3 complete calendar months immediately preceding commencement
     * - 12-month engagement
     * - Months 10-12 as the official performance measurement period
     *
     * @return array<string, mixed>
     */
    protected function buildEngagementWindows(
        string $tz,
        CarbonImmutable $asOfLocal,
        CarbonImmutable $closedDayEnd,
        array $objective,
        array $baselineCfg
    ): array {
        $mp = $objective['measurement_period'] ?? [];
        $commStr = (string) ($mp['commencement_date'] ?? ($objective['origin']['commencement_date'] ?? $asOfLocal->toDateString()));
        $commStart = CarbonImmutable::parse($commStr, $tz)->startOfDay();

        $engMonths = max(1, (int) ($mp['engagement_months'] ?? 12));
        $measStartMonth = max(1, (int) ($mp['measurement_start_month'] ?? 10));
        $measEndMonth = max($measStartMonth, (int) ($mp['measurement_end_month'] ?? 12));
        $baselineMonths = max(1, (int) ($baselineCfg['months_count'] ?? 3));

        // 3 complete calendar months strictly preceding engagement commencement
        $baselineEnd = $commStart->startOfMonth()->subDay()->endOfDay();
        $baselineStart = $baselineEnd->startOfMonth()->subMonthsNoOverflow($baselineMonths - 1)->startOfMonth()->startOfDay();

        // Official measurement period relative to commencement month
        $measWindowStart = $commStart->addMonthsNoOverflow($measStartMonth - 1)->startOfDay();
        $measWindowEnd = $commStart->addMonthsNoOverflow($measEndMonth)->subDay()->endOfDay();

        $isPeriodClosed = $closedDayEnd->gte($measWindowEnd);
        $inRampPeriod = $closedDayEnd->lt($measWindowStart);

        if ($isPeriodClosed) {
            $evalStart = $measWindowStart;
            $evalEnd = $measWindowEnd;
            $effectiveMonths = $measEndMonth - $measStartMonth + 1;
            $periodKey = "eng_m{$measStartMonth}_m{$measEndMonth}:{$commStart->toDateString()}";
        } else {
            // Interim monitoring run-rate across last M complete calendar months or since commencement
            $closedMonthEnd = $closedDayEnd->toDateString() === $closedDayEnd->endOfMonth()->toDateString()
                ? $closedDayEnd
                : $closedDayEnd->startOfMonth()->subDay()->endOfDay();
            $interimStart = $closedMonthEnd->startOfMonth()->subMonthsNoOverflow($baselineMonths - 1)->startOfMonth()->startOfDay();
            if ($interimStart->lt($commStart)) {
                $interimStart = $commStart;
            }
            $evalStart = $interimStart;
            $evalEnd = $closedMonthEnd->gte($evalStart) ? $closedMonthEnd : $closedDayEnd;
            $effectiveMonths = max(1, (int) round(($evalStart->diffInDays($evalEnd) + 1) / 30.4375));
            $periodKey = "eng_interim:{$commStart->toDateString()}:{$evalEnd->toDateString()}";
        }

        $totalMeasDays = $measWindowStart->diffInDays($measWindowEnd) + 1;
        $elapsedDays = $inRampPeriod ? 0 : min($totalMeasDays, $measWindowStart->diffInDays($closedDayEnd) + 1);

        return [
            'period_type'              => 'engagement_window',
            'timezone'                 => $tz,
            'period_key'               => $periodKey,
            'is_period_closed'         => $isPeriodClosed,
            'in_ramp_period'           => $inRampPeriod,
            'commencement_date'        => $commStart->toDateString(),
            'official_window_start'    => $measWindowStart->toDateString(),
            'official_window_end'      => $measWindowEnd->toDateString(),
            'engagement_months'        => $engMonths,
            'measurement_months_count' => $effectiveMonths,
            'baseline_months_count'    => $baselineMonths,
            'start_local'              => $evalStart,
            'end_local'                => $evalEnd,
            'start_utc'                => $evalStart->utc(),
            'end_utc'                  => $evalEnd->utc(),
            'elapsed_days'             => $elapsedDays,
            'total_days'               => $totalMeasDays,
            'elapsed_pct'              => round(($elapsedDays / max(1, $totalMeasDays)) * 100, 2),
            'baseline'                 => [
                'start_local' => $baselineStart,
                'end_local'   => $baselineEnd,
                'start_utc'   => $baselineStart->utc(),
                'end_utc'     => $baselineEnd->utc(),
            ],
            'disjoint_windows' => [],
        ];
    }

    /**
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    protected function resolveBaselineBoundsForPeriod(
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $periodType,
        string $baselineMode
    ): array {
        if ($baselineMode === 'fixed_amount') {
            return [null, null];
        }

        if ($baselineMode === 'preceding_equivalent_period') {
            if ($periodType === 'calendar_month') {
                $bStart = $start->subMonthNoOverflow()->startOfMonth()->startOfDay();
                $bEnd = $bStart->endOfMonth()->endOfDay();
                return [$bStart, $bEnd];
            }
            if ($periodType === 'calendar_quarter') {
                $bStart = $start->subMonthsNoOverflow(3)->firstOfQuarter()->startOfDay();
                $bEnd = $bStart->lastOfQuarter()->endOfDay();
                return [$bStart, $bEnd];
            }
            $lenDays = $start->diffInDays($end) + 1;
            $bEnd = $start->subDay()->endOfDay();
            $bStart = $bEnd->subDays($lenDays - 1)->startOfDay();
            return [$bStart, $bEnd];
        }

        // Default: prior_year_same_period
        $bStart = $start->subYearNoOverflow()->startOfDay();
        $bEnd = ($periodType === 'calendar_month' && $end->toDateString() === $end->endOfMonth()->toDateString())
            ? $bStart->endOfMonth()->endOfDay()
            : $end->subYearNoOverflow()->endOfDay();

        return [$bStart, $bEnd];
    }
}
