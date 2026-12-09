<?php

namespace App\Jobs;

use App\Models\Client;
use App\Services\Intelligence\BusinessOpportunityEngine;
use App\Services\Intelligence\FindingDashboardCacheService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class EvaluateClientOpportunitiesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 180, 600];

    public int $timeout = 300;

    public function __construct(
        public readonly int $clientId,
        public readonly bool $respectFrequency = true,
        public readonly bool $enforceSyncFreshness = true,
        public readonly ?bool $publishNewCandidates = null,
    ) {}

    public function handle(BusinessOpportunityEngine $engine): void
    {
        $client = Client::where('id', $this->clientId)
            ->where('status', 'active')
            ->external()
            ->first();

        if (! $client) {
            return;
        }

        $publishNew = $this->publishNewCandidates
            ?? (bool) config('intelligence.opportunity_execution.publish_new_candidates', false);

        $result = $engine->evaluateClient($client, false, [
            'respect_frequency'      => $this->respectFrequency,
            'enforce_sync_freshness' => $this->enforceSyncFreshness,
            'publish_new_candidates' => $publishNew,
            'record_execution_log'   => true,
            'execution_mode'         => 'live',
        ]);

        app(FindingDashboardCacheService::class)->invalidateForClient((int) $client->id);

        Log::info('EvaluateClientOpportunitiesJob completed for client', [
            'client_id'              => $client->id,
            'status'                 => $result['status'] ?? null,
            'publish_new_candidates' => $publishNew,
            'persisted'              => $result['created_count'] ?? 0,
            'updated_existing'       => $result['existing_qualifying_count'] ?? 0,
            'held_new'               => $result['held_new_count'] ?? 0,
            'dequalified_closed'     => $result['no_longer_qualifying_count'] ?? 0,
            'suppressed'             => $result['suppressed_count'] ?? 0,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('EvaluateClientOpportunitiesJob failed', [
            'client_id' => $this->clientId,
            'message'   => $exception->getMessage(),
        ]);
    }
}
