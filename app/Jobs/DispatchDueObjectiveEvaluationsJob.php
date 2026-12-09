<?php

namespace App\Jobs;

use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\ClientFindingConfiguration;
use App\Services\Intelligence\BusinessObjectiveEvaluator;
use App\Services\Intelligence\ObjectiveReportingClock;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DispatchDueObjectiveEvaluationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public array $backoff = [60, 300];

    public function __construct(
        public readonly ?int $clientId = null,
        public readonly ?string $asOfIso = null,
    ) {}

    public function handle(
        ObjectiveReportingClock $clock,
        BusinessObjectiveEvaluator $evaluator
    ): void {
        if (! config('intelligence.opportunity_execution.enabled', true)) {
            Log::info('DispatchDueObjectiveEvaluationsJob skipped because intelligence.opportunity_execution.enabled is false.');
            return;
        }

        $asOfUtc = $this->asOfIso
            ? CarbonImmutable::parse($this->asOfIso, 'UTC')->utc()
            : CarbonImmutable::now('UTC');

        $query = Client::query()->where('status', 'active')->external();
        if ($this->clientId !== null) {
            $query->where('id', $this->clientId);
        }

        $clients = $query->orderBy('id')->get();
        $dispatched = 0;
        $skipped = 0;

        foreach ($clients as $client) {
            $activeConfig = ClientFindingConfiguration::forClient($client->id)->active()->first();
            $objectives = $activeConfig?->configuration_json['performance_objectives'] ?? [];

            $enabledObjectives = array_values(array_filter(
                is_array($objectives) ? $objectives : [],
                static fn ($obj): bool => is_array($obj) && ! empty($obj['enabled'])
            ));

            if (empty($enabledObjectives)) {
                $skipped++;
                continue;
            }

            $isDueForClient = false;

            foreach ($enabledObjectives as $objective) {
                $isDraft = ($objective['origin']['type'] ?? '') === 'discussion_draft'
                    || ($objective['origin']['verification_status'] ?? '') === 'discussion_draft_unconfirmed';
                if ($isDraft) {
                    continue;
                }

                $maxStaleness = (int) ($objective['quality_gates']['max_sync_staleness_hours'] ?? 36);
                $windows = $clock->resolveEvaluationWindows($client, $objective, $asOfUtc);
                $readiness = $clock->checkPostCloseSyncReadiness(
                    client: $client,
                    windowEndUtc: $windows['end_utc'],
                    isPeriodClosed: (bool) $windows['is_period_closed'],
                    maxStalenessHours: $maxStaleness,
                    asOf: $asOfUtc,
                    evaluationMode: BusinessObjectiveEvaluator::MODE_LIVE,
                );

                if (! $readiness['ready']) {
                    continue;
                }

                $configHash = $evaluator->computeObjectiveConfigHash($client, $objective);
                $existingSnapshot = ClientBusinessObjectiveSnapshot::where('client_id', $client->id)
                    ->where('objective_key', (string) $objective['key'])
                    ->where('period_key', (string) $windows['period_key'])
                    ->where('config_version', (int) ($activeConfig->version ?? 1))
                    ->where('config_hash', $configHash)
                    ->where('evaluation_mode', BusinessObjectiveEvaluator::MODE_LIVE)
                    ->where('is_active_scorecard', true)
                    ->first();

                if (! $existingSnapshot) {
                    $isDueForClient = true;
                    break;
                }

                // Re-evaluate if a fresher commerce sync landed after the last evaluation
                if ($readiness['latest_sync_at'] && $existingSnapshot->evaluated_at) {
                    $syncAt = CarbonImmutable::parse($readiness['latest_sync_at']);
                    $evalAt = CarbonImmutable::parse($existingSnapshot->evaluated_at);
                    if ($syncAt->greaterThan($evalAt)) {
                        $isDueForClient = true;
                        break;
                    }
                }
            }

            if ($isDueForClient) {
                EvaluateClientObjectivesJob::dispatch(
                    clientId: (int) $client->id,
                    asOfIso: $asOfUtc->toIso8601String(),
                    evaluationMode: BusinessObjectiveEvaluator::MODE_LIVE,
                    dryRun: false,
                );
                $dispatched++;
            } else {
                $skipped++;
            }
        }

        Log::info('DispatchDueObjectiveEvaluationsJob checked timezone-local objective windows', [
            'as_of'      => $asOfUtc->toIso8601String(),
            'clients'    => $clients->count(),
            'dispatched' => $dispatched,
            'skipped'    => $skipped,
        ]);
    }
}
