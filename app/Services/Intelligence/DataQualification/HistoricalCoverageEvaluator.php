<?php

namespace App\Services\Intelligence\DataQualification;

use App\Models\Client;
use App\Models\CommerceOrder;
use App\Models\Integration;
use App\Models\SyncLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Evaluates verified historical commerce source coverage for a client.
 *
 * Replaces naive MIN(order_date)..MAX(order_date) spans so a small number of
 * sparse legacy orders fetched by updated_at syncs cannot falsely satisfy
 * 180-day or 365-day historical baseline requirements.
 */
class HistoricalCoverageEvaluator
{
    public const DEFAULT_MAX_UNVERIFIED_GAP_DAYS = 120;
    public const DEFAULT_DENSE_GAP_DAYS = 45;
    public const DEFAULT_SYNC_BRIDGE_TOLERANCE_DAYS = 7;

    /**
     * Evaluate verified historical commerce coverage for the client.
     *
     * @return array{
     *   is_verified: bool,
     *   status: string,
     *   coverage_method: string,
     *   verified_coverage_days: int,
     *   raw_order_span_days: int,
     *   verified_coverage_start_at: ?string,
     *   verified_coverage_end_at: ?string,
     *   oldest_recorded_order_at: ?string,
     *   latest_recorded_order_at: ?string,
     *   latest_successful_sync_at: ?string,
     *   has_ingestion_gaps: bool,
     *   sparse_pre_coverage_orders: int,
     *   detected_gaps: array<int, array<string, mixed>>,
     *   rationale: string
     * }
     */
    public function evaluate(Client $client, ?Carbon $asOf = null): array
    {
        if (empty($client->id)) {
            return $this->failClosedUnverified();
        }

        try {
            return $this->evaluateInternal($client, $asOf);
        } catch (\Throwable $e) {
            return $this->failClosedUnverified();
        }
    }

    protected function evaluateInternal(Client $client, ?Carbon $asOf = null): array
    {
        $cutoff = $asOf ? $asOf->copy()->utc() : Carbon::now('UTC');
        $cutoffStr = $cutoff->toDateTimeString();

        $coverageConfig = is_array($client->monitoring_config['historical_coverage'] ?? null)
            ? $client->monitoring_config['historical_coverage']
            : [];

        $maxUnverifiedGapDays = max(30, (int) ($coverageConfig['max_unverified_gap_days'] ?? self::DEFAULT_MAX_UNVERIFIED_GAP_DAYS));

        $commerceIntegrations = Integration::where('client_id', $client->id)
            ->whereIn('integration_type', ['adobe_commerce', 'shopify'])
            ->where('status', 'active')
            ->get();

        // Collect verified ingestion coverage intervals from config + integration sync_state + successful SyncLogs
        $verifiedIntervals = [];
        $latestSyncAt = null;
        $latestSyncWindowEnd = null;

        if (! empty($coverageConfig['verified_backfill_from'])) {
            $bfFrom = Carbon::parse($coverageConfig['verified_backfill_from'])->startOfDay();
            $bfTo = ! empty($coverageConfig['verified_backfill_to'])
                ? Carbon::parse($coverageConfig['verified_backfill_to'])->endOfDay()
                : $cutoff->copy();
            if ($bfTo->greaterThan($cutoff)) {
                $bfTo = $cutoff->copy();
            }
            if ($bfFrom->lessThanOrEqualTo($bfTo)) {
                $verifiedIntervals[] = ['start' => $bfFrom, 'end' => $bfTo, 'source' => 'client_historical_coverage_config'];
            }
        }

        foreach ($commerceIntegrations as $integration) {
            $syncState = is_array($integration->monitoring_config['sync_state'] ?? null)
                ? $integration->monitoring_config['sync_state']
                : [];

            if (! empty($syncState['last_successful_sync_at'])) {
                $ts = Carbon::parse($syncState['last_successful_sync_at'])->utc();
                if ($ts->lessThanOrEqualTo($cutoff) && (! $latestSyncAt || $ts->greaterThan($latestSyncAt))) {
                    $latestSyncAt = $ts;
                }
            }

            if (! empty($syncState['last_successful_window_end'])) {
                $winEnd = Carbon::parse($syncState['last_successful_window_end'])->utc();
                if ($winEnd->greaterThan($cutoff)) {
                    $winEnd = $cutoff->copy();
                }
                if (! $latestSyncWindowEnd || $winEnd->greaterThan($latestSyncWindowEnd)) {
                    $latestSyncWindowEnd = $winEnd;
                }
            }

            if (! empty($syncState['verified_backfill_from'])) {
                $sFrom = Carbon::parse($syncState['verified_backfill_from'])->utc()->startOfDay();
                $sTo = ! empty($syncState['verified_backfill_to'])
                    ? Carbon::parse($syncState['verified_backfill_to'])->utc()->endOfDay()
                    : ($latestSyncWindowEnd ?? $cutoff->copy());
                if ($sTo->greaterThan($cutoff)) {
                    $sTo = $cutoff->copy();
                }
                if ($sFrom->lessThanOrEqualTo($sTo)) {
                    $verifiedIntervals[] = ['start' => $sFrom, 'end' => $sTo, 'source' => 'integration_sync_state'];
                }
            }

            $validAfterId = isset($syncState['sync_logs_valid_after_id']) && is_numeric($syncState['sync_logs_valid_after_id'])
                ? (int) $syncState['sync_logs_valid_after_id']
                : null;
            $ignoreBefore = ! empty($syncState['ignore_sync_logs_before'])
                ? Carbon::parse($syncState['ignore_sync_logs_before'])->utc()
                : null;

            $successLogs = SyncLog::where('integration_id', $integration->id)
                ->where('status', 'success')
                ->when($validAfterId !== null && $validAfterId > 0, fn ($q) => $q->where('id', '>', $validAfterId))
                ->when($ignoreBefore !== null, fn ($q) => $q->where(function ($sub) use ($ignoreBefore) {
                    $sub->where('completed_at', '>=', $ignoreBefore->toDateTimeString())
                        ->orWhere(function ($s2) use ($ignoreBefore) {
                            $s2->whereNull('completed_at')
                                ->where('started_at', '>=', $ignoreBefore->toDateTimeString());
                        });
                }))
                ->where(function ($q) use ($cutoffStr) {
                    $q->where('completed_at', '<=', $cutoffStr)
                        ->orWhereNull('completed_at');
                })
                ->orderBy('id')
                ->get(['id', 'started_at', 'completed_at', 'metadata_json']);

            foreach ($successLogs as $log) {
                $completedAt = $log->completed_at ? Carbon::parse($log->completed_at)->utc() : null;
                if ($completedAt && $completedAt->lessThanOrEqualTo($cutoff) && (! $latestSyncAt || $completedAt->greaterThan($latestSyncAt))) {
                    $latestSyncAt = $completedAt;
                }
                if ($completedAt && $completedAt->lessThanOrEqualTo($cutoff) && (! $latestSyncWindowEnd || $completedAt->greaterThan($latestSyncWindowEnd))) {
                    $latestSyncWindowEnd = $completedAt;
                }

                $meta = is_array($log->metadata_json) ? $log->metadata_json : [];
                $dr = is_array($meta['date_range'] ?? null) ? $meta['date_range'] : [];
                $rawFrom = $dr['created_from'] ?? ($dr['from'] ?? null);
                if (! empty($rawFrom)) {
                    $lFrom = Carbon::parse($rawFrom)->utc()->startOfDay();
                    $lToRaw = (string) ($dr['to'] ?? '');
                    $lTo = ! empty($lToRaw)
                        ? (preg_match('/^\d{4}-\d{2}-\d{2}$/', $lToRaw)
                            ? Carbon::parse($lToRaw, 'UTC')->endOfDay()
                            : Carbon::parse($lToRaw)->utc())
                        : ($completedAt ?? $cutoff->copy());
                    if ($lTo->greaterThan($cutoff)) {
                        $lTo = $cutoff->copy();
                    }
                    if ($lFrom->lessThanOrEqualTo($lTo)) {
                        $verifiedIntervals[] = ['start' => $lFrom, 'end' => $lTo, 'source' => 'sync_log_date_range'];
                    }
                } elseif ($completedAt) {
                    $lFrom = $log->started_at
                        ? Carbon::parse($log->started_at)->utc()->subDay()->startOfDay()
                        : $completedAt->copy()->subDay()->startOfDay();
                    if ($lFrom->lessThanOrEqualTo($completedAt)) {
                        $verifiedIntervals[] = ['start' => $lFrom, 'end' => $completedAt, 'source' => 'sync_log_execution'];
                    }
                }
            }
        }

        $mergedVerifiedIntervals = $this->mergeIntervals($verifiedIntervals, self::DEFAULT_SYNC_BRIDGE_TOLERANCE_DAYS);

        // Query order statistics up to $cutoff
        $orderStats = CommerceOrder::where('client_id', $client->id)
            ->where('order_date', '<=', $cutoffStr)
            ->selectRaw('MIN(order_date) as oldest_order, MAX(order_date) as latest_order, COUNT(*) as total_orders')
            ->first();

        $totalOrders = (int) ($orderStats?->total_orders ?? 0);
        $oldestOrderAt = $orderStats?->oldest_order ? Carbon::parse($orderStats->oldest_order)->utc() : null;
        $latestOrderAt = $orderStats?->latest_order ? Carbon::parse($orderStats->latest_order)->utc() : null;
        $rawSpanDays = ($oldestOrderAt && $latestOrderAt) ? (int) $oldestOrderAt->diffInDays($latestOrderAt) : 0;

        // Fail closed whenever no verified source-ingestion / backfill intervals exist (even if raw orders exist)
        if (empty($mergedVerifiedIntervals)) {
            return [
                'is_verified'                => false,
                'status'                     => $totalOrders > 0 ? 'unverified_missing_source_ingestion' : 'unverified_no_coverage',
                'coverage_method'            => 'fail_closed_insufficient_evidence',
                'verified_coverage_days'     => 0,
                'raw_order_span_days'        => $rawSpanDays,
                'verified_coverage_start_at' => null,
                'verified_coverage_end_at'   => null,
                'oldest_recorded_order_at'   => $oldestOrderAt?->toIso8601String(),
                'latest_recorded_order_at'   => $latestOrderAt?->toIso8601String(),
                'latest_successful_sync_at'  => $latestSyncAt?->toIso8601String(),
                'has_ingestion_gaps'         => $totalOrders > 0,
                'sparse_pre_coverage_orders' => $totalOrders,
                'detected_gaps'              => [],
                'rationale'                  => $totalOrders > 0
                    ? sprintf('Recorded %d commerce order(s) across %d raw days, but no verified source-ingestion or backfill coverage exists; failing closed with 0 verified coverage days.', $totalOrders, $rawSpanDays)
                    : 'No commerce orders or verified backfill/sync history found; failing closed with 0 verified coverage days.',
            ];
        }

        // If client has explicit verified coverage (e.g. B2B store with legitimate 0-order period) and 0 orders
        if ($totalOrders === 0 && ! empty($mergedVerifiedIntervals)) {
            $latestInterval = end($mergedVerifiedIntervals);
            $vStart = $latestInterval['start'];
            $vEnd = $latestInterval['end'];

            return [
                'is_verified'                => true,
                'status'                     => 'verified_zero_order_coverage',
                'coverage_method'            => 'verified_sync_or_backfill_interval',
                'verified_coverage_days'     => (int) $vStart->diffInDays($vEnd),
                'raw_order_span_days'        => 0,
                'verified_coverage_start_at' => $vStart->toIso8601String(),
                'verified_coverage_end_at'   => $vEnd->toIso8601String(),
                'oldest_recorded_order_at'   => null,
                'latest_recorded_order_at'   => null,
                'latest_successful_sync_at'  => $latestSyncAt?->toIso8601String(),
                'has_ingestion_gaps'         => false,
                'sparse_pre_coverage_orders' => 0,
                'detected_gaps'              => [],
                'rationale'                  => 'Verified backfill/sync window covers period with zero recorded orders.',
            ];
        }

        // Fetch per-day order counts sorted chronologically to distinguish contiguous coverage from sparse legacy orders
        $dailyBuckets = DB::table('commerce_orders')
            ->where('client_id', $client->id)
            ->where('order_date', '<=', $cutoffStr)
            ->selectRaw('DATE(order_date) as order_day, COUNT(*) as order_cnt, MIN(order_date) as min_ts, MAX(order_date) as max_ts')
            ->groupByRaw('DATE(order_date)')
            ->orderBy('order_day', 'asc')
            ->get();

        $coverageEndAt = $latestOrderAt->copy();
        if ($latestSyncWindowEnd && $latestSyncWindowEnd->greaterThan($coverageEndAt)) {
            $coverageEndAt = $latestSyncWindowEnd->copy();
        }

        $bucketCount = $dailyBuckets->count();
        $cumulativeOrdersAfter = [];
        $running = 0;
        for ($i = $bucketCount - 1; $i >= 0; $i--) {
            $running += (int) $dailyBuckets[$i]->order_cnt;
            $cumulativeOrdersAfter[$i] = $running;
        }
        $cumulativeOrdersBefore = [];
        $runningBefore = 0;
        for ($i = 0; $i < $bucketCount; $i++) {
            $runningBefore += (int) $dailyBuckets[$i]->order_cnt;
            $cumulativeOrdersBefore[$i] = $runningBefore;
        }

        $detectedGaps = [];
        $contiguousStartIdx = 0;

        // Walk backward from most recent order day toward oldest order day
        for ($i = $bucketCount - 1; $i >= 1; $i--) {
            $currDay = Carbon::parse($dailyBuckets[$i]->min_ts)->utc();
            $prevDay = Carbon::parse($dailyBuckets[$i - 1]->max_ts)->utc();
            $gapDays = (int) $prevDay->diffInDays($currDay);

            if ($gapDays <= self::DEFAULT_DENSE_GAP_DAYS) {
                continue;
            }

            // Check if verified sync logs or backfill config explicitly cover this zero-order interval
            if ($this->isRangeCovered($prevDay, $currDay, $mergedVerifiedIntervals)) {
                continue;
            }

            $ordersAfter = $cumulativeOrdersAfter[$i];
            $ordersBefore = $cumulativeOrdersBefore[$i - 1];
            $trailingDays = max(1, (int) $currDay->diffInDays($coverageEndAt));
            $trailingDensity = $ordersAfter / $trailingDays;

            $isLargeUnverifiedVoid = $gapDays > $maxUnverifiedGapDays && ($gapDays > 240 || $ordersAfter >= 25 || $ordersBefore <= 10);
            $isDenseTrailingDropoff = $gapDays > self::DEFAULT_DENSE_GAP_DAYS && $ordersAfter >= 100 && $trailingDensity >= 0.8 && $ordersBefore <= 20;

            if ($isLargeUnverifiedVoid || $isDenseTrailingDropoff) {
                $detectedGaps[] = [
                    'gap_start'     => $prevDay->toDateString(),
                    'gap_end'       => $currDay->toDateString(),
                    'gap_days'      => $gapDays,
                    'orders_before' => $ordersBefore,
                    'orders_after'  => $ordersAfter,
                    'reason'        => $isDenseTrailingDropoff
                        ? 'dense_contiguous_ingestion_preceded_by_unverified_gap'
                        : 'unverified_historical_ingestion_gap',
                ];
                $contiguousStartIdx = $i;
                break;
            }
        }

        $activeIngestionInterval = end($mergedVerifiedIntervals);
        $verifiedStartAt = Carbon::parse($dailyBuckets[$contiguousStartIdx]->min_ts)->utc();

        // Anchor coverage start strictly inside the active verified source-ingestion interval
        // (never allow unverified pre-ingestion order density to extend verified history).
        if ($verifiedStartAt->lessThan($activeIngestionInterval['start'])) {
            $verifiedStartAt = $activeIngestionInterval['start']->copy();
        } elseif ($activeIngestionInterval['end']->greaterThanOrEqualTo($verifiedStartAt->copy()->subDays(self::DEFAULT_SYNC_BRIDGE_TOLERANCE_DAYS))
            && $activeIngestionInterval['start']->lessThan($verifiedStartAt)) {
            $verifiedStartAt = $activeIngestionInterval['start']->copy();
        }

        // Clamp coverage end to the verified ingestion window (bounded by $cutoff)
        $coverageEndAt = $activeIngestionInterval['end']->copy();
        if ($latestSyncWindowEnd && $latestSyncWindowEnd->lessThanOrEqualTo($cutoff) && $latestSyncWindowEnd->greaterThan($coverageEndAt)) {
            $coverageEndAt = $latestSyncWindowEnd->copy();
        }
        if ($verifiedStartAt->greaterThan($coverageEndAt)) {
            $verifiedStartAt = $coverageEndAt->copy();
        }

        $sparsePreCoverageOrders = (int) CommerceOrder::where('client_id', $client->id)
            ->where('order_date', '<', $verifiedStartAt->toDateTimeString())
            ->count();

        $hasGaps = $sparsePreCoverageOrders > 0 || ! empty($detectedGaps);
        $verifiedDays = max(0, (int) $verifiedStartAt->diffInDays($coverageEndAt));
        $status = $hasGaps ? 'verified_with_pre_coverage_gap' : 'verified_contiguous';
        $method = $hasGaps
            ? 'verified_source_ingestion_bounded_by_gap'
            : 'verified_source_ingestion_and_orders';

        $rationale = $hasGaps
            ? sprintf(
                'Verified contiguous source coverage spans %d days (%s to %s); excluded %d sparse legacy order(s) across an unverified %d-day historical ingestion gap (raw order span: %d days).',
                $verifiedDays,
                $verifiedStartAt->toDateString(),
                $coverageEndAt->toDateString(),
                $sparsePreCoverageOrders,
                $detectedGaps[0]['gap_days'] ?? 0,
                $rawSpanDays
            )
            : sprintf(
                'Verified contiguous coverage spans %d days (%s to %s) across %d orders with no unverified ingestion gaps.',
                $verifiedDays,
                $verifiedStartAt->toDateString(),
                $coverageEndAt->toDateString(),
                $totalOrders
            );

        return [
            'is_verified'                => true,
            'status'                     => $status,
            'coverage_method'            => $method,
            'verified_coverage_days'     => $verifiedDays,
            'raw_order_span_days'        => $rawSpanDays,
            'verified_coverage_start_at' => $verifiedStartAt->toIso8601String(),
            'verified_coverage_end_at'   => $coverageEndAt->toIso8601String(),
            'oldest_recorded_order_at'   => $oldestOrderAt?->toIso8601String(),
            'latest_recorded_order_at'   => $latestOrderAt?->toIso8601String(),
            'latest_successful_sync_at'  => $latestSyncAt?->toIso8601String(),
            'has_ingestion_gaps'         => $hasGaps,
            'sparse_pre_coverage_orders' => $sparsePreCoverageOrders,
            'detected_gaps'              => $detectedGaps,
            'rationale'                  => $rationale,
        ];
    }

    protected function failClosedUnverified(): array
    {
        return [
            'is_verified'                => false,
            'status'                     => 'unverified_no_coverage',
            'coverage_method'            => 'fail_closed_insufficient_evidence',
            'verified_coverage_days'     => 0,
            'raw_order_span_days'        => 0,
            'verified_coverage_start_at' => null,
            'verified_coverage_end_at'   => null,
            'oldest_recorded_order_at'   => null,
            'latest_recorded_order_at'   => null,
            'latest_successful_sync_at'  => null,
            'has_ingestion_gaps'         => false,
            'sparse_pre_coverage_orders' => 0,
            'detected_gaps'              => [],
            'rationale'                  => 'No commerce orders or verified backfill/sync history found; failing closed with 0 verified coverage days.',
        ];
    }

    /**
     * @param  array<int, array{start: Carbon, end: Carbon, source: string}>  $intervals
     * @return array<int, array{start: Carbon, end: Carbon}>
     */
    private function mergeIntervals(array $intervals, int $bridgeDays): array
    {
        if (empty($intervals)) {
            return [];
        }

        usort($intervals, fn ($a, $b) => $a['start']->timestamp <=> $b['start']->timestamp);

        $merged = [];
        foreach ($intervals as $iv) {
            if (empty($merged)) {
                $merged[] = ['start' => $iv['start']->copy(), 'end' => $iv['end']->copy()];
                continue;
            }
            $lastIdx = count($merged) - 1;
            if ($iv['start']->lessThanOrEqualTo($merged[$lastIdx]['end']->copy()->addDays($bridgeDays))) {
                if ($iv['end']->greaterThan($merged[$lastIdx]['end'])) {
                    $merged[$lastIdx]['end'] = $iv['end']->copy();
                }
            } else {
                $merged[] = ['start' => $iv['start']->copy(), 'end' => $iv['end']->copy()];
            }
        }

        return $merged;
    }

    /**
     * @param  array<int, array{start: Carbon, end: Carbon}>  $mergedIntervals
     */
    private function isRangeCovered(Carbon $from, Carbon $to, array $mergedIntervals): bool
    {
        foreach ($mergedIntervals as $iv) {
            if ($iv['start']->lessThanOrEqualTo($from->copy()->addDays(2))
                && $iv['end']->greaterThanOrEqualTo($to->copy()->subDays(2))) {
                return true;
            }
        }

        return false;
    }
}
