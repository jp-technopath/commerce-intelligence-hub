<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Intelligence\BusinessOpportunityEngine;
use Illuminate\Console\Command;

class RunBusinessOpportunitiesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'forge:opportunities-run
                            {--client= : The ID of the specific client to evaluate}
                            {--dry-run : Simulate discovery without saving findings to the database}
                            {--respect-frequency : Skip detectors whose configured daily/weekly/monthly schedule is not due}
                            {--enforce-sync-freshness : Require latest commerce sync to be complete and fresh before running}
                            {--revalidate-existing-only : Refresh/close existing findings without creating newly qualifying backlog findings}
                            {--publish-new : Allow creating newly qualifying findings (overrides default hold when live)}
                            {--record-shadow-log : Record execution log telemetry in shadow mode when running with --dry-run}
                            {--format=table : Output format: table or json}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Discover and revalidate customer growth opportunities and business risks using purchase pattern intelligence';

    /**
     * Execute the console command.
     */
    public function handle(BusinessOpportunityEngine $engine): int
    {
        $clientId = $this->option('client');
        $dryRun = (bool) $this->option('dry-run');
        $format = strtolower((string) $this->option('format'));
        $respectFrequency = (bool) $this->option('respect-frequency');
        $enforceSyncFreshness = (bool) $this->option('enforce-sync-freshness');
        $revalidateOnly = (bool) $this->option('revalidate-existing-only');
        $publishNewFlag = (bool) $this->option('publish-new');
        $recordShadowLog = (bool) $this->option('record-shadow-log');

        $publishNewCandidates = $revalidateOnly
            ? false
            : ($publishNewFlag
                ? true
                : ($dryRun ? true : (bool) config('intelligence.opportunity_execution.publish_new_candidates', false)));

        $query = Client::query()->where('status', 'active')->external()->orderBy('id');
        if ($clientId) {
            $query->where('id', $clientId);
        }

        $clients = $query->get();

        if ($clients->isEmpty()) {
            if ($format === 'json') {
                $this->line(json_encode(['status' => 'error', 'message' => 'No matching active client(s) found.'], JSON_PRETTY_PRINT));
            } else {
                $this->error('No matching active client(s) found.');
            }
            return self::FAILURE;
        }

        if ($dryRun && $format !== 'json') {
            $this->warn('Running in DRY-RUN (shadow) mode. No findings will be modified in the database.');
        } elseif (! $publishNewCandidates && $format !== 'json') {
            $this->warn('Backlog hold active: existing open findings will be revalidated; newly qualifying candidates will be held.');
        }

        $allResults = [];
        $grandTotals = [
            'raw'                  => 0,
            'coordinated'          => 0,
            'existing_qualifying'  => 0,
            'newly_qualifying'     => 0,
            'created'              => 0,
            'held_new'             => 0,
            'no_longer_qualifying' => 0,
            'suppressed'           => 0,
        ];

        $options = [
            'respect_frequency'      => $respectFrequency,
            'enforce_sync_freshness' => $enforceSyncFreshness,
            'publish_new_candidates' => $publishNewCandidates,
            'record_execution_log'   => $dryRun ? $recordShadowLog : true,
            'execution_mode'         => $dryRun ? 'shadow' : 'live',
        ];

        foreach ($clients as $client) {
            if ($format !== 'json') {
                $this->line("<fg=cyan>Evaluating Client #{$client->id}: {$client->name} ({$client->industry})</>");
            }

            $result = $engine->evaluateClient($client, $dryRun, $options);
            $allResults[] = $result;

            if (str_starts_with((string) ($result['status'] ?? ''), 'skipped')) {
                if ($format !== 'json') {
                    $this->warn("  -> Skipped ({$result['status']}): " . ($result['message'] ?? 'N/A'));
                }
                continue;
            }

            $grandTotals['raw'] += $result['raw_count'] ?? 0;
            $grandTotals['coordinated'] += $result['coordinated_count'] ?? 0;
            $grandTotals['existing_qualifying'] += $result['existing_qualifying_count'] ?? 0;
            $grandTotals['newly_qualifying'] += $result['newly_qualifying_count'] ?? 0;
            $grandTotals['created'] += $result['created_count'] ?? 0;
            $grandTotals['held_new'] += $result['held_new_count'] ?? 0;
            $grandTotals['no_longer_qualifying'] += $result['no_longer_qualifying_count'] ?? 0;
            $grandTotals['suppressed'] += $result['suppressed_count'] ?? 0;

            if ($format === 'json') {
                continue;
            }

            $cov = $result['historical_coverage'] ?? [];
            $covLabel = ! empty($cov)
                ? sprintf('%dd verified (%s)', $cov['verified_coverage_days'] ?? 0, $cov['status'] ?? 'unknown')
                : 'N/A';

            $this->info(sprintf(
                '  -> Coverage: %s | Raw: %d | Existing Valid: %d | New Qualified: %d (%s: %d, Held: %d) | Closed/Dequalified: %d | Suppressed: %d',
                $covLabel,
                $result['raw_count'] ?? 0,
                $result['existing_qualifying_count'] ?? 0,
                $result['newly_qualifying_count'] ?? 0,
                $dryRun ? 'Modeled' : 'Created',
                $result['created_count'] ?? 0,
                $result['held_new_count'] ?? 0,
                $result['no_longer_qualifying_count'] ?? 0,
                $result['suppressed_count'] ?? 0
            ));

            if (! empty($result['detector_summaries'])) {
                $detRows = [];
                foreach ($result['detector_summaries'] as $d) {
                    $detRows[] = [
                        'Detector'   => $d['detector_key'],
                        'Freq'       => $d['evaluation_frequency'],
                        'Status'     => $d['status'],
                        'SkipReason' => $d['skip_reason'] ?? '-',
                        'ExistValid' => $d['existing_qualifying'] ?? 0,
                        'NewQual'    => $d['newly_qualifying'] ?? 0,
                        'Persisted'  => $d['persisted_count'] ?? 0,
                        'Held'       => $d['held_new_count'] ?? 0,
                        'Dequal'     => $d['no_longer_qualifying'] ?? 0,
                        'Supp'       => $d['suppressed_count'] ?? 0,
                    ];
                }
                $this->table(['Detector', 'Freq', 'Status', 'SkipReason', 'ExistValid', 'NewQual', 'Persisted', 'Held', 'Dequal', 'Supp'], $detRows);
            }

            if (! empty($result['findings'])) {
                $tableRows = [];
                foreach ($result['findings'] as $f) {
                    $valStr = ($f['estimated_revenue_impact'] ?? null) !== null
                        ? '$' . number_format((float) $f['estimated_revenue_impact'], 2) . ' (' . ($f['impact_nature'] ?? '') . ')'
                        : 'N/A';

                    $tableRows[] = [
                        'Pillar'     => $f['finding_pillar'],
                        'Detector'   => $f['detector_key'],
                        'Account'    => $f['account_label'],
                        'Impact'     => $valStr,
                        'Confidence' => round((float) ($f['confidence_score'] ?? 0) * 100) . '% (' . ($f['identity_confidence'] ?? '') . ')',
                        'Priority'   => $f['priority_score'] ?? 0,
                        'Role'       => $f['target_role'] ?? '',
                    ];
                }
                $this->table(['Pillar', 'Detector', 'Account', 'Impact', 'Confidence', 'Priority', 'Role'], $tableRows);
            }
        }

        if ($format === 'json') {
            $this->line(json_encode([
                'dry_run'              => $dryRun,
                'publish_new'          => $publishNewCandidates,
                'respect_frequency'    => $respectFrequency,
                'enforce_sync'         => $enforceSyncFreshness,
                'totals'               => $grandTotals,
                'clients'              => $allResults,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }

        $this->newLine();
        $this->info(sprintf(
            'Evaluation complete across %d client(s): Raw=%d | ExistingValid=%d | NewQual=%d | %s=%d | HeldNew=%d | Dequalified=%d | Suppressed=%d.',
            $clients->count(),
            $grandTotals['raw'],
            $grandTotals['existing_qualifying'],
            $grandTotals['newly_qualifying'],
            $dryRun ? 'Modeled' : 'Persisted',
            $grandTotals['created'],
            $grandTotals['held_new'],
            $grandTotals['no_longer_qualifying'],
            $grandTotals['suppressed']
        ));

        return self::SUCCESS;
    }
}
