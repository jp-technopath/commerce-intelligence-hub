<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Intelligence\BusinessObjectiveEvaluator;
use Illuminate\Console\Command;

class EvaluateBusinessObjectivesCommand extends Command
{
    protected $signature = 'forge:objectives-evaluate
        {--client= : Optional Client ID to evaluate}
        {--as-of= : Optional ISO timestamp anchor (UTC or with timezone offset)}
        {--mode=live : Evaluation mode: live|historical_replay_pit|historical_replay_reconciled|draft_simulation}
        {--dry-run : Evaluate without persisting snapshots or findings}';

    protected $description = 'Evaluate customer JSON-driven business performance objectives and scorecards.';

    public function handle(BusinessObjectiveEvaluator $evaluator): int
    {
        $mode = (string) $this->option('mode');
        $allowedModes = [
            BusinessObjectiveEvaluator::MODE_LIVE,
            BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_PIT,
            BusinessObjectiveEvaluator::MODE_HISTORICAL_REPLAY_RECON,
            BusinessObjectiveEvaluator::MODE_DRAFT_SIMULATION,
        ];

        if (! in_array($mode, $allowedModes, true)) {
            $this->error("Invalid mode [{$mode}]. Allowed: " . implode(', ', $allowedModes));
            return self::FAILURE;
        }

        $clientOpt = $this->option('client');
        $query = Client::query()->where('status', 'active')->external();
        if ($clientOpt !== null && $clientOpt !== '') {
            $query->where('id', (int) $clientOpt);
        }

        $clients = $query->orderBy('id')->get();
        if ($clients->isEmpty()) {
            $this->warn('No matching external active clients found.');
            return self::SUCCESS;
        }

        $summaryRows = [];
        foreach ($clients as $client) {
            $result = $evaluator->evaluateClient($client, [
                'as_of'           => $this->option('as-of'),
                'evaluation_mode' => $mode,
                'dry_run'         => (bool) $this->option('dry-run'),
            ]);

            $summaryRows[] = [
                'client_id'   => $client->id,
                'client_name' => $client->name,
                'status'      => $result['status'] ?? 'unknown',
                'snapshots'   => $result['snapshots_count'] ?? 0,
                'created'     => $result['findings_created'] ?? 0,
                'updated'     => $result['findings_updated'] ?? 0,
            ];

            $this->line(json_encode([
                'client_id'   => $client->id,
                'client_name' => $client->name,
                'mode'        => $mode,
                'result'      => $result,
            ], JSON_UNESCAPED_SLASHES));
        }

        $this->table(
            ['Client ID', 'Client', 'Status', 'Snapshots', 'Findings Created', 'Findings Updated'],
            $summaryRows
        );

        return self::SUCCESS;
    }
}
