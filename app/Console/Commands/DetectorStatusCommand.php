<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Intelligence\DetectorExecutionTracker;
use Illuminate\Console\Command;

class DetectorStatusCommand extends Command
{
    protected $signature = 'forge:detector-status
                            {--client= : Filter to a single client ID}
                            {--format=table : Output format: table or json}';

    protected $description = 'Inspect configured frequency, enabled status, last execution outcome, skip reasons, next due window, and candidate counts per detector and client';

    public function handle(DetectorExecutionTracker $tracker): int
    {
        $clientId = $this->option('client');
        $format = strtolower((string) $this->option('format'));

        $query = Client::query()->where('status', 'active')->external()->orderBy('id');
        if ($clientId) {
            $query->where('id', $clientId);
        }

        $clients = $query->get();
        if ($clients->isEmpty()) {
            $this->error('No matching active external clients found.');
            return self::FAILURE;
        }

        $payload = [];
        foreach ($clients as $client) {
            $rows = $tracker->getClientDetectorStatusSummary($client);
            $payload[] = [
                'client_id'   => $client->id,
                'client_name' => $client->name,
                'detectors'   => $rows,
            ];

            if ($format !== 'json') {
                $this->line("<fg=cyan>Client #{$client->id}: {$client->name}</>");
                $tableRows = [];
                foreach ($rows as $row) {
                    $tableRows[] = [
                        'Detector'   => $row['detector_key'],
                        'Group'      => $row['detector_group'],
                        'Enabled'    => $row['enabled'] ? 'yes' : 'no',
                        'Freq'       => $row['evaluation_frequency'],
                        'LastRun'    => $row['last_run_at'] ? substr($row['last_run_at'], 0, 19) : '-',
                        'Status'     => $row['last_status'],
                        'Mode'       => $row['last_execution_mode'] ?? '-',
                        'Skip/Err'   => $row['skip_or_error_reason'] ?? '-',
                        'NextDue'    => $row['next_due_at'] ? substr($row['next_due_at'], 0, 16) : '-',
                        'Qual/Supp'  => ($row['qualifying_count'] ?? 0) . '/' . ($row['suppressed_count'] ?? 0),
                        'Active'     => $row['active_findings_count'] ?? 0,
                    ];
                }
                $this->table(
                    ['Detector', 'Group', 'Enabled', 'Freq', 'LastRun', 'Status', 'Mode', 'Skip/Err', 'NextDue', 'Qual/Supp', 'Active'],
                    $tableRows
                );
            }
        }

        if ($format === 'json') {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }
}
