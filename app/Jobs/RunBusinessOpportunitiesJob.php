<?php

namespace App\Jobs;

use App\Models\Client;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RunBusinessOpportunitiesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public array $backoff = [60, 300];

    public function __construct(
        public readonly ?int $clientId = null,
    ) {}

    public function handle(): void
    {
        if (! config('intelligence.opportunity_execution.enabled', true)) {
            Log::info('RunBusinessOpportunitiesJob skipped because opportunity_execution.enabled is false.');
            return;
        }

        $query = Client::query()->where('status', 'active')->external();
        if ($this->clientId !== null) {
            $query->where('id', $this->clientId);
        }

        $clients = $query->orderBy('id')->get();
        $publishNew = (bool) config('intelligence.opportunity_execution.publish_new_candidates', false);

        foreach ($clients as $client) {
            EvaluateClientOpportunitiesJob::dispatch(
                clientId: $client->id,
                respectFrequency: true,
                enforceSyncFreshness: true,
                publishNewCandidates: $publishNew,
            );
        }

        Log::info('RunBusinessOpportunitiesJob queued per-tenant evaluations', [
            'client_count'           => $clients->count(),
            'publish_new_candidates' => $publishNew,
        ]);
    }
}
