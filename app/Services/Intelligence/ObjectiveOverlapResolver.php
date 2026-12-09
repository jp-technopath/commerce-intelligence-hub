<?php

declare(strict_types=1);

namespace App\Services\Intelligence;

use App\Enums\FindingPillar;
use App\Enums\FindingValence;
use App\Enums\ImpactNature;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\Finding;
use Illuminate\Support\Collection;

/**
 * Detects overlapping measurement windows across coexisting Business Performance
 * objectives & findings so underlying revenue increases or shortfalls are never summed twice.
 */
class ObjectiveOverlapResolver
{
    /**
     * Group overlapping open Business Performance findings + active live snapshots for a client,
     * persisting canonical overlap_group_key and non-additive annotations.
     */
    public function annotateClientOverlap(int $clientId, string $evaluationMode = 'live'): void
    {
        $snapshots = ClientBusinessObjectiveSnapshot::where('client_id', $clientId)
            ->where('evaluation_mode', $evaluationMode)
            ->where('is_active_scorecard', true)
            ->get();

        $findings = Finding::where('client_id', $clientId)
            ->where('finding_pillar', FindingPillar::BusinessPerformance->value)
            ->openForDeduplication()
            ->get();

        $items = [];
        foreach ($snapshots as $s) {
            if (! $s->window_start || ! $s->window_end) {
                continue;
            }
            $valStr = $s->valence instanceof FindingValence ? $s->valence->value : (string) $s->valence;
            if (! in_array($valStr, ['positive', 'negative'], true)) {
                continue;
            }
            $items[] = [
                'kind'          => 'snapshot',
                'model'         => $s,
                'key'           => $s->objective_key,
                'name'          => $s->name,
                'metric_family' => $this->metricFamily((string) $s->metric_key),
                'valence'       => $valStr,
                'start'         => $s->window_start->toDateString(),
                'end'           => $s->window_end->toDateString(),
                'delta'         => abs((float) ($s->delta_amount ?? 0.0)),
            ];
        }

        foreach ($findings as $f) {
            $ev = is_array($f->evidence_json) ? $f->evidence_json : [];
            $wStart = $ev['window_start'] ?? ($f->metadata_json['window_start'] ?? null);
            $wEnd = $ev['window_end'] ?? ($f->metadata_json['window_end'] ?? null);
            $valStr = $f->finding_valence instanceof FindingValence ? $f->finding_valence->value : (string) ($f->finding_valence ?? '');
            if (! $wStart || ! $wEnd || ! in_array($valStr, ['positive', 'negative'], true)) {
                continue;
            }
            $items[] = [
                'kind'          => 'finding',
                'model'         => $f,
                'key'           => (string) ($f->objective_key ?? $f->finding_type),
                'name'          => (string) $f->title,
                'metric_family' => $this->metricFamily((string) ($ev['metric_key'] ?? 'commerce.qualified_net_revenue')),
                'valence'       => $valStr,
                'start'         => (string) $wStart,
                'end'           => (string) $wEnd,
                'delta'         => abs((float) ($f->estimated_revenue_impact ?? 0.0)),
            ];
        }

        $clusters = $this->buildOverlapClusters($items);

        foreach ($clusters as $cluster) {
            // Evaluate distinct objective keys within this date-overlapping cluster for exact non-additive envelope
            $byKey = [];
            foreach ($cluster['items'] as $item) {
                $k = (string) $item['key'];
                $span = max(1, (int) round((strtotime($item['end']) - strtotime($item['start'])) / 86400) + 1);
                if (! isset($byKey[$k]) || $span > $byKey[$k]['span'] || ($span === $byKey[$k]['span'] && $item['delta'] > $byKey[$k]['delta'])) {
                    $byKey[$k] = [
                        'id'    => $k,
                        'key'   => $k,
                        'start' => $item['start'],
                        'end'   => $item['end'],
                        'delta' => (float) $item['delta'],
                        'span'  => $span,
                    ];
                }
            }

            $keyItems = array_values($byKey);
            $groupKeys = array_values(array_column($keyItems, 'key'));
            $dp = $this->solveMaxDisjointEnvelope($keyItems);
            $repKeyMap = array_flip(array_map('strval', $dp['chosen_ids']));
            $isOverlapping = count($keyItems) > count($dp['chosen']);
            $groupKey = $isOverlapping
                ? 'ovl_' . substr(hash('sha256', "{$clientId}|{$cluster['metric_family']}|{$cluster['valence']}|" . implode(',', $groupKeys)), 0, 16)
                : null;

            foreach ($cluster['items'] as $item) {
                $otherKeys = array_values(array_diff($groupKeys, [$item['key']]));
                $isRep = ! $isOverlapping || isset($repKeyMap[(string) $item['key']]);
                if ($item['kind'] === 'snapshot') {
                    /** @var ClientBusinessObjectiveSnapshot $s */
                    $s = $item['model'];
                    $ev = is_array($s->evidence_summary_json) ? $s->evidence_summary_json : [];
                    $ev['overlap'] = [
                        'has_overlap'                    => $isOverlapping,
                        'overlap_group_key'              => $groupKey,
                        'overlapping_objective_keys'     => $otherKeys,
                        'is_non_additive_representative' => $isRep,
                        'note'                           => $isOverlapping
                            ? 'Shares overlapping measurement dates with [' . implode(', ', $otherKeys) . ']; portfolio totals use non-additive weighted interval deduplication.'
                            : null,
                    ];
                    $s->update([
                        'overlap_group_key'     => $groupKey,
                        'evidence_summary_json' => $ev,
                    ]);
                } else {
                    /** @var Finding $f */
                    $f = $item['model'];
                    $ev = is_array($f->evidence_json) ? $f->evidence_json : [];
                    $meta = is_array($f->metadata_json) ? $f->metadata_json : [];
                    $overlapMeta = [
                        'has_overlap'                    => $isOverlapping,
                        'overlap_group_key'              => $groupKey,
                        'overlapping_objective_keys'     => $otherKeys,
                        'is_non_additive_representative' => $isRep,
                        'note'                           => $isOverlapping
                            ? 'Shares underlying revenue period with coexisting objective(s) (' . implode(', ', $otherKeys) . '). Portfolio totals use non-additive weighted interval deduplication.'
                            : null,
                    ];
                    $ev['overlap'] = $overlapMeta;
                    $meta['overlap'] = $overlapMeta;
                    $f->update([
                        'evidence_json' => $ev,
                        'metadata_json' => $meta,
                    ]);
                }
            }
        }
    }

    /**
     * Compute non-additive portfolio headline figures for a group of Business Performance findings.
     *
     * @return array{
     *   classification: string,
     *   envelope_amount: float,
     *   naive_sum_amount: float,
     *   deduplicated_amount_avoided: float,
     *   has_overlap: bool,
     *   representative_finding_ids: array<int, int>,
     *   overlapping_objective_keys: array<int, string>,
     *   positive_envelope: float,
     *   shortfall_envelope: float
     * }
     */
    public function computeNonAdditiveSummary(Collection $findings): array
    {
        $posItems = [];
        $negItems = [];

        foreach ($findings as $f) {
            $nature = $f->impact_nature instanceof ImpactNature ? $f->impact_nature->value : (string) ($f->impact_nature ?? '');
            $valence = $f->finding_valence instanceof FindingValence ? $f->finding_valence->value : (string) ($f->finding_valence ?? '');
            $amt = abs((float) ($f->estimated_revenue_impact ?? 0.0));
            $ev = is_array($f->evidence_json) ? $f->evidence_json : [];
            $wStart = (string) ($ev['window_start'] ?? $f->detected_at?->toDateString() ?? '1970-01-01');
            $wEnd = (string) ($ev['window_end'] ?? $f->detected_at?->toDateString() ?? '1970-01-01');
            $mKey = (string) ($ev['metric_key'] ?? 'commerce.qualified_net_revenue');

            if ($amt <= 0.0) {
                continue;
            }

            $entry = [
                'id'            => (int) $f->id,
                'key'           => (string) ($f->objective_key ?? $f->finding_type),
                'metric_family' => $this->metricFamily($mKey),
                'valence'       => $valence ?: ($nature === ImpactNature::TargetShortfall->value ? 'negative' : 'positive'),
                'start'         => $wStart,
                'end'           => $wEnd,
                'delta'         => $amt,
            ];

            if ($nature === ImpactNature::ObservedGrowthAboveBaseline->value || $valence === 'positive') {
                $posItems[] = $entry;
            } elseif ($nature === ImpactNature::TargetShortfall->value || $valence === 'negative') {
                $negItems[] = $entry;
            }
        }

        $posCalc = $this->envelopeSum($posItems);
        $negCalc = $this->envelopeSum($negItems);

        if ($posCalc['envelope'] >= $negCalc['envelope'] && $posCalc['envelope'] > 0) {
            return [
                'classification'              => ImpactNature::ObservedGrowthAboveBaseline->value,
                'envelope_amount'             => $posCalc['envelope'],
                'naive_sum_amount'            => $posCalc['naive'],
                'deduplicated_amount_avoided' => round(max(0.0, $posCalc['naive'] - $posCalc['envelope']), 2),
                'has_overlap'                 => $posCalc['has_overlap'],
                'representative_finding_ids'  => $posCalc['rep_ids'],
                'overlapping_objective_keys'  => $posCalc['keys'],
                'positive_envelope'           => $posCalc['envelope'],
                'shortfall_envelope'          => $negCalc['envelope'],
            ];
        }

        if ($negCalc['envelope'] > 0) {
            return [
                'classification'              => ImpactNature::TargetShortfall->value,
                'envelope_amount'             => $negCalc['envelope'],
                'naive_sum_amount'            => $negCalc['naive'],
                'deduplicated_amount_avoided' => round(max(0.0, $negCalc['naive'] - $negCalc['envelope']), 2),
                'has_overlap'                 => $negCalc['has_overlap'],
                'representative_finding_ids'  => $negCalc['rep_ids'],
                'overlapping_objective_keys'  => $negCalc['keys'],
                'positive_envelope'           => $posCalc['envelope'],
                'shortfall_envelope'          => $negCalc['envelope'],
            ];
        }

        return [
            'classification'              => 'informational',
            'envelope_amount'             => 0.0,
            'naive_sum_amount'            => 0.0,
            'deduplicated_amount_avoided' => 0.0,
            'has_overlap'                 => false,
            'representative_finding_ids'  => [],
            'overlapping_objective_keys'  => [],
            'positive_envelope'           => 0.0,
            'shortfall_envelope'          => 0.0,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{envelope: float, naive: float, has_overlap: bool, rep_ids: array<int, int>, keys: array<int, string>}
     */
    protected function envelopeSum(array $items): array
    {
        if (empty($items)) {
            return ['envelope' => 0.0, 'naive' => 0.0, 'has_overlap' => false, 'rep_ids' => [], 'keys' => []];
        }

        $naive = array_sum(array_column($items, 'delta'));
        $clusters = $this->buildOverlapClusters($items);
        $envelope = 0.0;
        $hasOverlap = false;
        $repIds = [];
        $keys = [];

        foreach ($clusters as $cluster) {
            $cItems = $cluster['items'];
            $dp = $this->solveMaxDisjointEnvelope($cItems);

            if (count($cItems) > count($dp['chosen'])) {
                $hasOverlap = true;
            }

            $envelope += $dp['total_delta'];
            foreach ($dp['chosen_ids'] as $cid) {
                $repIds[] = (int) $cid;
            }
            foreach ($cItems as $ci) {
                $keys[] = $ci['key'];
            }
        }

        return [
            'envelope'    => round($envelope, 2),
            'naive'       => round($naive, 2),
            'has_overlap' => $hasOverlap,
            'rep_ids'     => array_values(array_unique($repIds)),
            'keys'        => array_values(array_unique($keys)),
        ];
    }

    /**
     * Exact weighted interval scheduling DP: selects the disjoint subset maximizing
     * total dollar delta, tie-breaking by total covered days and fewest intervals
     * (so a consolidated multi-month milestone beats redundant split windows on tie).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{total_delta: float, total_days: int, chosen: array<int, array<string, mixed>>, chosen_ids: array<int, mixed>}
     */
    protected function solveMaxDisjointEnvelope(array $items): array
    {
        if (empty($items)) {
            return ['total_delta' => 0.0, 'total_days' => 0, 'chosen' => [], 'chosen_ids' => []];
        }

        $indexed = [];
        foreach ($items as $item) {
            $start = (string) $item['start'];
            $end = (string) $item['end'];
            $days = max(1, (int) round((strtotime($end) - strtotime($start)) / 86400) + 1);
            $indexed[] = [
                'raw'   => $item,
                'id'    => $item['id'] ?? ($item['key'] ?? ''),
                'start' => $start,
                'end'   => $end,
                'days'  => $days,
                'delta' => (float) ($item['delta'] ?? 0.0),
            ];
        }

        usort($indexed, static function (array $a, array $b): int {
            $endCmp = strcmp($a['end'], $b['end']);
            if ($endCmp !== 0) {
                return $endCmp;
            }
            $startCmp = strcmp($a['start'], $b['start']);
            if ($startCmp !== 0) {
                return $startCmp;
            }
            return $b['days'] <=> $a['days'];
        });

        $n = count($indexed);
        $pred = array_fill(0, $n, -1);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i - 1; $j >= 0; $j--) {
                if ($indexed[$j]['end'] < $indexed[$i]['start']) {
                    $pred[$i] = $j;
                    break;
                }
            }
        }

        $dpDelta = array_fill(0, $n + 1, 0.0);
        $dpDays  = array_fill(0, $n + 1, 0);
        $dpCount = array_fill(0, $n + 1, 0);
        $take    = array_fill(0, $n, false);

        for ($i = 0; $i < $n; $i++) {
            $p = $pred[$i];
            $incDelta = $dpDelta[$p + 1] + $indexed[$i]['delta'];
            $incDays  = $dpDays[$p + 1] + $indexed[$i]['days'];
            $incCount = $dpCount[$p + 1] + 1;

            $excDelta = $dpDelta[$i];
            $excDays  = $dpDays[$i];
            $excCount = $dpCount[$i];

            $preferInc = false;
            if (abs($incDelta - $excDelta) > 0.01) {
                $preferInc = $incDelta > $excDelta;
            } elseif ($incDays !== $excDays) {
                $preferInc = $incDays > $excDays;
            } else {
                $preferInc = $incCount < $excCount;
            }

            if ($preferInc) {
                $dpDelta[$i + 1] = $incDelta;
                $dpDays[$i + 1]  = $incDays;
                $dpCount[$i + 1] = $incCount;
                $take[$i]        = true;
            } else {
                $dpDelta[$i + 1] = $excDelta;
                $dpDays[$i + 1]  = $excDays;
                $dpCount[$i + 1] = $excCount;
            }
        }

        $chosen = [];
        $idx = $n - 1;
        while ($idx >= 0) {
            if ($take[$idx]) {
                $chosen[] = $indexed[$idx]['raw'];
                $idx = $pred[$idx];
            } else {
                $idx--;
            }
        }
        $chosen = array_reverse($chosen);

        return [
            'total_delta' => round((float) $dpDelta[$n], 2),
            'total_days'  => (int) $dpDays[$n],
            'chosen'      => $chosen,
            'chosen_ids'  => array_values(array_filter(array_map(static fn ($c) => $c['id'] ?? null, $chosen), static fn ($v) => $v !== null)),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{metric_family: string, valence: string, items: array<int, array<string, mixed>>}>
     */
    protected function buildOverlapClusters(array $items): array
    {
        $byBucket = [];
        foreach ($items as $item) {
            $bucket = ($item['metric_family'] ?? 'commerce') . '|' . ($item['valence'] ?? 'positive');
            $byBucket[$bucket][] = $item;
        }

        $clusters = [];
        foreach ($byBucket as $bucketItems) {
            usort($bucketItems, fn ($a, $b) => strcmp($a['start'], $b['start']));
            $current = [];
            $curMaxEnd = null;
            foreach ($bucketItems as $item) {
                if (empty($current)) {
                    $current[] = $item;
                    $curMaxEnd = $item['end'];
                    continue;
                }
                if ($item['start'] <= $curMaxEnd) {
                    $current[] = $item;
                    if ($item['end'] > $curMaxEnd) {
                        $curMaxEnd = $item['end'];
                    }
                } else {
                    $clusters[] = [
                        'metric_family' => $current[0]['metric_family'],
                        'valence'       => $current[0]['valence'],
                        'items'         => $current,
                    ];
                    $current = [$item];
                    $curMaxEnd = $item['end'];
                }
            }
            if (! empty($current)) {
                $clusters[] = [
                    'metric_family' => $current[0]['metric_family'],
                    'valence'       => $current[0]['valence'],
                    'items'         => $current,
                ];
            }
        }

        return $clusters;
    }

    protected function metricFamily(string $metricKey): string
    {
        return match (true) {
            str_contains($metricKey, 'revenue') => 'revenue',
            str_contains($metricKey, 'orders')  => 'orders',
            str_contains($metricKey, 'aov')     => 'aov',
            default                             => $metricKey,
        };
    }
}
