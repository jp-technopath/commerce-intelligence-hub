<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\FindingStatus;
use App\Models\AnalyticsMetric;
use App\Models\Client;
use App\Models\CommerceMetric;
use App\Models\EmailMetric;
use App\Models\Finding;
use App\Services\Metrics\MetricsDiagnosticService;
use App\Services\Metrics\RevenueReconciler;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Non-destructive, idempotent backfill command for operational finding diagnostics.
 * Reconstructs historical diagnostics strictly when explicit historical window bounds and
 * matching telemetry exist; never substitutes present-day calculations onto historical findings.
 */
class BackfillOperationalDiagnosticsCommand extends Command
{
    protected $signature = 'forge:backfill-operational-diagnostics
        {--dry-run : Report candidate updates without persisting changes}
        {--client_id= : Limit inspection to a specific client ID}';

    protected $description = 'Audits and backfills persisted diagnostic payloads for operational findings without inventing present-day data.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $clientFilter = $this->option('client_id');

        $query = Finding::with('client')
            ->whereNull('account_identity_hash')
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhereNotIn('status', [FindingStatus::Dismissed->value, FindingStatus::Ignored->value]);
            })
            ->orderBy('id');

        if ($clientFilter !== null && $clientFilter !== '') {
            $query->where('client_id', (int) $clientFilter);
        }

        $findings = $query->get();
        $inspected = 0;
        $alreadyComplete = 0;
        $mappedFromFlat = 0;
        $reconstructedFromWindow = 0;
        $markedRevalidation = 0;
        $touchedClientIds = [];

        foreach ($findings as $finding) {
            $ev = is_array($finding->evidence_json) ? $finding->evidence_json : (json_decode($finding->evidence_json ?? '[]', true) ?: []);
            $meta = is_array($finding->metadata_json) ? $finding->metadata_json : (json_decode($finding->metadata_json ?? '[]', true) ?: []);
            $sigEv = is_array($meta['primary_signal']['evidence'] ?? null) ? $meta['primary_signal']['evidence'] : [];

            $typeKind = $this->classifyOperationalDiagnosticType($finding, $meta);
            if ($typeKind === null) {
                continue;
            }

            $inspected++;

            if ($this->hasPersistedDiagnostic($typeKind, $ev, $meta)) {
                $alreadyComplete++;
                continue;
            }

            $client = $finding->client;
            $winStartStr = $ev['source_window_start'] ?? ($sigEv['source_window_start'] ?? ($meta['source_window_start'] ?? null));
            $winEndStr = $ev['source_window_end'] ?? ($sigEv['source_window_end'] ?? ($meta['source_window_end'] ?? null));

            $updatedEv = $ev;
            $action = null;

            if ($typeKind === 'reconciliation' && (isset($ev['adobe_valid_count']) || isset($sigEv['adobe_valid_count']))) {
                $src = isset($ev['adobe_valid_count']) ? $ev : $sigEv;
                $updatedEv['reconciliation_summary'] = [
                    'adobe_valid_count'            => (int) ($src['adobe_valid_count'] ?? 0),
                    'adobe_excluded_count'         => (int) ($src['adobe_excluded_count'] ?? 0),
                    'adobe_excluded_gross_revenue' => (float) ($src['adobe_excluded_gross_revenue'] ?? $src['adobe_excluded_gross'] ?? 0.0),
                    'matched_valid_count'          => (int) ($src['matched_valid_count'] ?? 0),
                    'matched_excluded_count'       => (int) ($src['matched_excluded_count'] ?? 0),
                    'matched_excluded_revenue'     => (float) ($src['matched_excluded_revenue'] ?? 0.0),
                    'unmatched_in_adobe_count'     => (int) ($src['unmatched_in_adobe_count'] ?? 0),
                    'missing_in_ga4_count'         => (int) ($src['missing_in_ga4_count'] ?? 0),
                    'duplicate_ga4_count'          => (int) ($src['duplicate_ga4_count'] ?? 0),
                    'ga4_tracked_revenue'          => (float) ($src['ga4_tracked_revenue'] ?? $src['ga4_revenue'] ?? 0.0),
                    'adobe_net_revenue'            => (float) ($src['adobe_net_revenue'] ?? $src['commerce_net_revenue'] ?? 0.0),
                ];
                $action = 'mapped_from_flat';
                $mappedFromFlat++;
            } elseif ($client && ! empty($winStartStr) && ! empty($winEndStr)) {
                $start = Carbon::parse($winStartStr)->startOfDay();
                $end = Carbon::parse($winEndStr)->endOfDay();

                if ($this->hasVerifiedHistoricalWindowData($client, $typeKind, $start, $end)) {
                    $rebuilt = $this->reconstructFromHistoricalWindow($client, $finding, $meta, $typeKind, $start, $end);
                    if (! empty($rebuilt)) {
                        $diagKey = match ($typeKind) {
                            'reconciliation' => 'reconciliation_summary',
                            'conversion'     => 'conversion_diagnostics',
                            'klaviyo'        => 'klaviyo_diagnostics',
                        };
                        $updatedEv[$diagKey] = $rebuilt;
                        $updatedEv['diagnostic_backfill_window'] = "{$start->toDateString()}..{$end->toDateString()}";
                        $updatedEv['diagnostic_backfilled_at'] = now()->toIso8601String();
                        $action = 'reconstructed_from_window';
                        $reconstructedFromWindow++;
                    }
                }
            }

            if ($action === null) {
                if (! empty($updatedEv['requires_revalidation'])) {
                    $alreadyComplete++;
                    continue;
                }
                $updatedEv['requires_revalidation'] = true;
                $updatedEv['revalidation_reason'] ??= 'Historical operational diagnostics unavailable for verified original window; requires detector revalidation.';
                $updatedEv['diagnostic_backfill_checked_at'] = now()->toIso8601String();
                $action = 'marked_revalidation';
                $markedRevalidation++;
            }

            $this->line(sprintf(
                '[%s] Finding #%d (Client #%d, %s): %s',
                $dryRun ? 'DRY-RUN' : 'APPLIED',
                $finding->id,
                $finding->client_id,
                $typeKind,
                $action
            ));

            if (! $dryRun) {
                $finding->update(['evidence_json' => $updatedEv]);
                if ($finding->client_id) {
                    $touchedClientIds[(int) $finding->client_id] = (int) $finding->client_id;
                }
            }
        }

        if (! $dryRun && ! empty($touchedClientIds)) {
            app(\App\Services\Intelligence\FindingDashboardCacheService::class)->invalidateForClients($touchedClientIds);
        }

        $mutated = $mappedFromFlat + $reconstructedFromWindow + $markedRevalidation;
        $this->info(sprintf(
            'Operational diagnostics backfill summary (%s): inspected=%d, already_complete=%d, mapped_from_flat=%d, reconstructed=%d, marked_revalidation=%d, total_updates=%d',
            $dryRun ? 'dry-run' : 'live',
            $inspected,
            $alreadyComplete,
            $mappedFromFlat,
            $reconstructedFromWindow,
            $markedRevalidation,
            $mutated
        ));

        return self::SUCCESS;
    }

    protected function classifyOperationalDiagnosticType(Finding $finding, array $meta): ?string
    {
        $haystack = strtolower(implode(' ', array_filter([
            (string) ($finding->finding_type ?? ''),
            (string) ($finding->source_id ?? ''),
            (string) ($finding->detector_key ?? ''),
            (string) ($meta['rule_key'] ?? ''),
            (string) ($meta['detector_key'] ?? ''),
            (string) ($meta['scope_target'] ?? ''),
            (string) ($meta['primary_signal']['family'] ?? ''),
        ])));

        if (str_contains($haystack, 'platform_variance') || str_contains($haystack, 'ga4_vs_commerce')) {
            return 'reconciliation';
        }
        if (str_contains($haystack, 'conversion_rate')) {
            return 'conversion';
        }
        if (str_contains($haystack, 'klaviyo') && str_contains($haystack, 'attribution_variance')) {
            return 'klaviyo';
        }

        return null;
    }

    protected function hasPersistedDiagnostic(string $typeKind, array $ev, array $meta): bool
    {
        $sigEv = is_array($meta['primary_signal']['evidence'] ?? null) ? $meta['primary_signal']['evidence'] : [];

        return match ($typeKind) {
            'reconciliation' => ! empty($ev['reconciliation_summary']) || ! empty($meta['reconciliation_summary']) || ! empty($sigEv['reconciliation_summary']),
            'conversion'     => ! empty($ev['conversion_diagnostics']) || ! empty($meta['conversion_diagnostics']) || ! empty($sigEv['conversion_diagnostics']),
            'klaviyo'        => ! empty($ev['klaviyo_diagnostics']) || ! empty($meta['klaviyo_diagnostics']) || ! empty($sigEv['klaviyo_diagnostics']),
            default          => true,
        };
    }

    protected function hasVerifiedHistoricalWindowData(Client $client, string $typeKind, Carbon $start, Carbon $end): bool
    {
        return match ($typeKind) {
            'reconciliation' => CommerceMetric::where('client_id', $client->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->exists()
                && AnalyticsMetric::where('client_id', $client->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->exists(),
            'conversion' => AnalyticsMetric::where('client_id', $client->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->exists(),
            'klaviyo' => EmailMetric::where('client_id', $client->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->exists(),
            default => false,
        };
    }

    protected function reconstructFromHistoricalWindow(
        Client $client,
        Finding $finding,
        array $meta,
        string $typeKind,
        Carbon $start,
        Carbon $end
    ): array {
        $periodDays = (int) ($meta['period_days'] ?? ($start->diffInDays($end) + 1));

        return match ($typeKind) {
            'reconciliation' => (new RevenueReconciler())->summarizeReadOnly($client, $start, $end),
            'conversion' => (new MetricsDiagnosticService())->buildConversionWindowDiagnostics(
                $client,
                $start,
                $end,
                $start->copy()->subDays($periodDays)->startOfDay(),
                $start->copy()->subDay()->endOfDay()
            ),
            'klaviyo' => (new MetricsDiagnosticService())->buildKlaviyoAttributionDiagnostics($client, $start, $end),
            default => [],
        };
    }
}
