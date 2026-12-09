<?php

namespace App\Jobs;

use App\Models\Client;
use App\Services\Intelligence\BusinessObjectiveEvaluator;
use App\Services\Intelligence\DetectorExecutionTracker;
use App\Services\Intelligence\FindingDashboardCacheService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class EvaluateClientObjectivesJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 180, 600];

    public int $timeout = 300;

    public int $uniqueFor = 120;

    public function __construct(
        public readonly int $clientId,
        public readonly ?string $asOfIso = null,
        public readonly string $evaluationMode = BusinessObjectiveEvaluator::MODE_LIVE,
        public readonly bool $dryRun = false,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->clientId}:{$this->evaluationMode}:" . ($this->asOfIso ?? 'latest');
    }

    public function handle(
        BusinessObjectiveEvaluator $evaluator,
        DetectorExecutionTracker $tracker,
        FindingDashboardCacheService $cacheService
    ): void {
        $startedAt = Carbon::now('UTC');

        $client = Client::where('id', $this->clientId)
            ->where('status', 'active')
            ->external()
            ->first();

        if (! $client) {
            return;
        }

        $result = $evaluator->evaluateClient($client, [
            'as_of'           => $this->asOfIso,
            'evaluation_mode' => $this->evaluationMode,
            'dry_run'         => $this->dryRun,
        ]);

        $completedAt = Carbon::now('UTC');

        if (! $this->dryRun && $this->evaluationMode === BusinessObjectiveEvaluator::MODE_LIVE) {
            $tracker->record([
                'client_id'              => $client->id,
                'detector_key'           => 'business_objectives',
                'detector_group'         => 'business_objective',
                'execution_mode'         => $this->evaluationMode,
                'evaluation_frequency'   => 'hourly_local_close',
                'status'                 => str_starts_with((string) ($result['status'] ?? ''), 'skipped') ? 'skipped' : 'success',
                'skip_reason'            => str_starts_with((string) ($result['status'] ?? ''), 'skipped') ? ($result['status'] ?? null) : null,
                'qualifying_count'       => (int) ($result['snapshots_count'] ?? 0),
                'persisted_count'        => (int) ($result['findings_created'] ?? 0),
                'updated_existing_count' => (int) ($result['findings_updated'] ?? 0),
                'started_at'             => $startedAt,
                'completed_at'           => $completedAt,
                'next_due_at'            => $completedAt->copy()->addHour(),
                'metadata_json'          => [
                    'snapshots_count' => $result['snapshots_count'] ?? 0,
                    'as_of_utc'       => $result['as_of_utc'] ?? null,
                ],
            ]);

            $cacheService->invalidateForClient((int) $client->id);
        }

        Log::info('EvaluateClientObjectivesJob completed for client', [
            'client_id'        => $client->id,
            'evaluation_mode'  => $this->evaluationMode,
            'status'           => $result['status'] ?? null,
            'snapshots_count'  => $result['snapshots_count'] ?? 0,
            'findings_created' => $result['findings_created'] ?? 0,
            'findings_updated' => $result['findings_updated'] ?? 0,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('EvaluateClientObjectivesJob failed', [
            'client_id' => $this->clientId,
            'message'   => $exception->getMessage(),
        ]);
    }
}
