<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Intelligence\FindingDashboardCacheService;
use Illuminate\Console\Command;

/**
 * Targeted cache invalidation for Findings dashboard Tier-1 caches without disturbing
 * unrelated application cache entries (Adobe tokens, rate limiters, locks, PM sync metadata).
 */
class InvalidateFindingsCacheCommand extends Command
{
    protected $signature = 'forge:invalidate-findings-cache
        {--client_id=* : Optional specific client ID(s) to invalidate}';

    protected $description = 'Invalidate Findings dashboard Tier-1 summary and tab caches without clearing unrelated application caches.';

    public function handle(FindingDashboardCacheService $cacheService): int
    {
        $clientIds = array_values(array_filter(array_map('intval', (array) $this->option('client_id')), fn (int $id) => $id > 0));

        if (! empty($clientIds)) {
            $cacheService->invalidateForClients($clientIds);
            $this->info('Targeted Findings cache invalidated for client ID(s): ' . implode(', ', $clientIds));

            return self::SUCCESS;
        }

        $cacheService->invalidateAll();
        $this->info('Targeted global Findings dashboard cache version bumped (unrelated application caches preserved).');

        return self::SUCCESS;
    }
}
