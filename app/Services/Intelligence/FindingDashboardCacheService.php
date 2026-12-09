<?php

declare(strict_types=1);

namespace App\Services\Intelligence;

use App\Enums\FindingPillar;
use App\Enums\FindingStatus;
use App\Models\Client;
use App\Models\Finding;
use App\Models\User;
use App\Services\Security\ClientScopeContext;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tier-1 non-PII Dashboard Summary & Tab Count Cache.
 *
 * Security & Consistency Guarantees:
 * - Caches ONLY non-PII Tier-1 initiative summaries and tab badge aggregates.
 * - Never caches drill-down account cards, customer names, emails, or source orders.
 * - Revalidates live User permissions against DB on every call (immediate revocation).
 * - Uses a 1-round-trip live SQL watermark across findings, clients, configs, sync_logs,
 *   purchase facts, and outcomes so raw DB::table() updates, bulk updates, jobs, and
 *   imports invalidate immediately without relying solely on Eloquent observers.
 * - Includes dynamic clock-hour bucketing so time-based freshness transitions reflect
 *   elapsed wall-clock time cleanly with zero DB writes.
 */
class FindingDashboardCacheService
{
    private const TTL_SECONDS = 900; // 15 minutes max; live SQL watermark invalidates sooner on any DB change.

    /**
     * Keys that must NEVER be persisted in shared dashboard cache entries.
     */
    private const FORBIDDEN_PII_KEYS = [
        'accounts',
        'customer_email',
        'guest_purchasing_email',
        'customer_name',
        'company_name',
        'historical_contacts',
        'source_reference',
        'recent_orders',
        'customer_display',
    ];

    /**
     * Request-level memoization keyed by live scope + watermark so a single HTTP render
     * never even repeats the watermark SQL query.
     *
     * @var array<string, mixed>
     */
    protected array $requestMemo = [];

    protected int $baselineTransactionLevel;

    public function __construct(
        protected InitiativeAggregationService $aggregationService
    ) {
        $this->baselineTransactionLevel = DB::transactionLevel();
    }

    public function flushRequestMemo(): void
    {
        $this->requestMemo = [];
    }

    /**
     * Get cached non-PII initiative summaries for the authorized actor & client/pillar scope.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getInitiativeSummaries(?Client $client = null, ?string $pillarFilter = null, ?User $user = null): Collection
    {
        $actor = $user ?? Auth::user();
        if (! $actor instanceof User) {
            return $this->aggregationService->getInitiativeSummaries($client, $pillarFilter, $actor);
        }

        // 1. Live server-side authorization revalidation (forces fresh DB role lookup)
        $scopeClientIds = $this->resolveAuthorizedExternalClientIds($client, $actor);
        if (empty($scopeClientIds)) {
            return collect();
        }

        // Bypass shared persistent writes if an uncommitted app transaction is open
        $inOpenAppTx = DB::transactionLevel() > (app()->runningUnitTests() ? $this->baselineTransactionLevel : 0);

        $preWatermark = $this->fetchScopeWatermark($scopeClientIds);
        $hourBucket = Carbon::now()->format('Y-m-d-H');
        $preVerToken = $this->getScopeVersionToken($scopeClientIds);
        $pillarKey = $pillarFilter ?: 'all';
        $scopeHash = sha1(implode(',', $scopeClientIds));

        $cacheKey = "forge:init_summaries:v3:{$scopeHash}:{$pillarKey}:{$hourBucket}:{$preVerToken}:{$preWatermark}";

        if (isset($this->requestMemo[$cacheKey])) {
            return collect($this->requestMemo[$cacheKey]);
        }

        if (! $inOpenAppTx) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $this->requestMemo[$cacheKey] = $cached;
                return collect($cached);
            }
        }

        $summaries = $this->aggregationService->getInitiativeSummaries($client, $pillarFilter, $actor);
        $payload = $summaries->map(function (array $item): array {
            unset($item['accounts'], $item['finding_summaries']);
            return $item;
        })->values()->all();

        $this->assertNoPiiInPayload($payload);

        if (! $inOpenAppTx) {
            // Post-compute compare-and-verify race guard: never write stale pre-commit data if a mutation occurred mid-compute
            $postVerToken = $this->getScopeVersionToken($scopeClientIds);
            $postWatermark = $this->fetchScopeWatermark($scopeClientIds);
            if ($postVerToken === $preVerToken && $postWatermark === $preWatermark) {
                $this->requestMemo[$cacheKey] = $payload;
                Cache::put($cacheKey, $payload, now()->addSeconds(self::TTL_SECONDS));
            }
        } else {
            $this->requestMemo[$cacheKey] = $payload;
        }

        return collect($payload);
    }

    /**
     * Get cached ListFindings tab badge counts + ID filter masks for non-tech/tech tabs.
     *
     * @return array{
     *   initiatives_open: int,
     *   all_commercial_open: int,
     *   tech_open: int,
     *   unclassified_open: int,
     *   archived_count: int,
     *   excluded_from_initiatives: array<int, int>,
     *   tech_null_ids: array<int, int>
     * }
     */
    public function getListTabsSummary(?int $selectedClientId, User $actor, callable $computeFn): array
    {
        $client = $selectedClientId ? Client::find($selectedClientId) : null;
        if ($selectedClientId && ! $client) {
            throw new AuthorizationException("Client #{$selectedClientId} not found.");
        }

        $scopeClientIds = $this->resolveAuthorizedExternalClientIds($client, $actor);
        if (empty($scopeClientIds)) {
            return [
                'initiatives_open'          => 0,
                'all_commercial_open'       => 0,
                'tech_open'                 => 0,
                'unclassified_open'         => 0,
                'archived_count'            => 0,
                'excluded_from_initiatives' => [],
                'tech_null_ids'             => [],
            ];
        }

        $inOpenAppTx = DB::transactionLevel() > (app()->runningUnitTests() ? $this->baselineTransactionLevel : 0);
        $preWatermark = $this->fetchScopeWatermark($scopeClientIds);
        $preVerToken = $this->getScopeVersionToken($scopeClientIds);
        $scopeHash = sha1(implode(',', $scopeClientIds));
        $cacheKey = "forge:list_tabs:v3:{$scopeHash}:{$preVerToken}:{$preWatermark}";

        if (isset($this->requestMemo[$cacheKey])) {
            return $this->requestMemo[$cacheKey];
        }

        if (! $inOpenAppTx) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $this->requestMemo[$cacheKey] = $cached;
            }
        }

        $computed = $computeFn();
        $this->assertNoPiiInPayload($computed);

        if (! $inOpenAppTx) {
            // Post-compute compare-and-verify race guard: never write stale pre-commit data if a mutation occurred mid-compute
            $postVerToken = $this->getScopeVersionToken($scopeClientIds);
            $postWatermark = $this->fetchScopeWatermark($scopeClientIds);
            if ($postVerToken === $preVerToken && $postWatermark === $preWatermark) {
                $this->requestMemo[$cacheKey] = $computed;
                Cache::put($cacheKey, $computed, now()->addSeconds(self::TTL_SECONDS));
            }
        } else {
            $this->requestMemo[$cacheKey] = $computed;
        }

        return $computed;
    }

    public function invalidateForClient(?int $clientId = null): void
    {
        $this->flushRequestMemo();
        if ($clientId !== null && $clientId > 0) {
            $this->bumpVersionKey("forge:findings_cache_ver:c{$clientId}");

            return;
        }

        $this->bumpVersionKey('forge:findings_cache_ver:global');
    }

    /**
     * Bump targeted per-client cache version keys without invalidating unaffected clients.
     *
     * @param  iterable<int|string|null>  $clientIds
     */
    public function invalidateForClients(iterable $clientIds): void
    {
        $uniqueIds = [];
        foreach ($clientIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $uniqueIds[$intId] = $intId;
            }
        }

        if (empty($uniqueIds)) {
            return;
        }

        $this->flushRequestMemo();
        foreach ($uniqueIds as $clientId) {
            $this->bumpVersionKey("forge:findings_cache_ver:c{$clientId}");
        }
    }

    public function invalidateAll(): void
    {
        $this->invalidateForClient(null);
    }

    protected function bumpVersionKey(string $key): void
    {
        $writeNext = static function () use ($key): void {
            $current = (string) Cache::get($key, '0_0');
            $seq = (int) explode('_', $current, 2)[0];
            $next = max(1, $seq + 1);
            Cache::forever($key, $next . '_' . hrtime(true));
        };

        try {
            Cache::lock("lock:{$key}", 3)->block(2, $writeNext);
        } catch (\Throwable) {
            $writeNext();
        }
    }

    /**
     * Revalidate the actor's live database permissions and resolve authorized external client IDs.
     *
     * @return array<int, int>
     */
    protected function resolveAuthorizedExternalClientIds(?Client $client, User $actor): array
    {
        // Reload fresh User row from database so is_admin, role, or assignment revocations apply immediately
        $liveActor = $actor->getKey() ? User::query()->find($actor->getKey()) : null;
        if (! $liveActor instanceof User) {
            if ($client !== null) {
                throw new AuthorizationException("Unauthorized access to client #{$client->id}.");
            }

            return [];
        }

        $liveActor->unsetRelation('roles');
        $liveActor->unsetRelation('activeRoleAssignments');
        $liveActor->unsetRelation('roleAssignments');

        if ($client !== null) {
            ClientScopeContext::assertAuthorizedForClient($client, $liveActor);
            if ($client->isInternal()) {
                return [];
            }

            return [(int) $client->id];
        }

        $externalIds = Client::where('status', 'active')
            ->external()
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($liveActor->isSuperAdmin()) {
            return $externalIds;
        }

        $assigned = array_map('intval', $liveActor->getAssignedClientIds());
        $allowed = array_values(array_intersect($externalIds, $assigned));
        sort($allowed);

        return $allowed;
    }

    /**
     * Compute a single-round-trip live SQL watermark across all dashboard dependencies.
     *
     * @param  array<int, int>  $clientIds
     */
    protected function fetchScopeWatermark(array $clientIds): string
    {
        $clientIds = array_values(array_unique(array_map('intval', $clientIds)));
        sort($clientIds);
        $placeholders = implode(',', array_fill(0, count($clientIds), '?'));
        $bindings = array_merge(
            $clientIds, // findings
            $clientIds, // clients
            $clientIds, // client_finding_configurations
            $clientIds, // sync_logs via integrations
            $clientIds, // purchase_facts
            $clientIds  // recommendation_outcomes via findings
        );

        $sql = "
            SELECT
                (
                    SELECT CONCAT(
                        COALESCE(COUNT(*), 0), ':',
                        COALESCE(MAX(id), 0), ':',
                        COALESCE(MAX(updated_at), ''), ':',
                        COALESCE(SUM(CASE WHEN status = 'new' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN status = 'under_review' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN status = 'assigned' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN status IN ('dismissed','ignored') THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN execution_status = 'action_completed' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN execution_status = 'work_in_progress' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN execution_status = 'assigned' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN outcome_status IS NOT NULL THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN severity = 'critical' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN severity = 'high' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN severity = 'medium' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN severity = 'low' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_pillar = 'growth_opportunity' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_pillar = 'business_risk' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_pillar = 'technical_health' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_pillar IS NULL THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(COALESCE(responsible_user_id, 0)), 0), ':',
                        COALESCE(SUM(COALESCE(pm_work_item_id, 0)), 0), ':',
                        COALESCE(ROUND(SUM(COALESCE(estimated_revenue_impact, 0)), 2), 0), ':',
                        COALESCE(ROUND(SUM(COALESCE(priority_score, 0)), 2), 0), ':',
                        COALESCE(ROUND(SUM(COALESCE(confidence_score, 0)), 2), 0)
                    )
                    FROM findings WHERE client_id IN ({$placeholders})
                ) AS f_sig,
                (SELECT COALESCE(MAX(updated_at), '') FROM clients WHERE id IN ({$placeholders})) AS c_sig,
                (SELECT COALESCE(MAX(updated_at), '') FROM client_finding_configurations WHERE client_id IN ({$placeholders})) AS cfg_sig,
                (SELECT CONCAT(COALESCE(COUNT(*), 0), ':', COALESCE(MAX(id), 0), ':', COALESCE(MAX(completed_at), ''), ':', COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0), ':', COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0)) FROM sync_logs WHERE integration_id IN (SELECT id FROM integrations WHERE client_id IN ({$placeholders}))) AS sl_sig,
                (SELECT COALESCE(MAX(refreshed_at), '') FROM commerce_customer_purchase_facts WHERE client_id IN ({$placeholders})) AS pf_sig,
                (SELECT CONCAT(COALESCE(COUNT(*), 0), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(ROUND(SUM(COALESCE(observed_revenue, 0)), 2), 0), ':', COALESCE(ROUND(SUM(COALESCE(actual_incremental_impact, 0)), 2), 0)) FROM recommendation_outcomes WHERE finding_id IN (SELECT id FROM findings WHERE client_id IN ({$placeholders}))) AS ro_sig
        ";

        // SQLite lacks multi-arg CONCAT; use || concatenation cleanly when running on sqlite
        if (DB::connection()->getDriverName() === 'sqlite') {
            $sql = "
                SELECT
                    (
                        SELECT
                            COALESCE(COUNT(*), 0) || ':' ||
                            COALESCE(MAX(id), 0) || ':' ||
                            COALESCE(MAX(updated_at), '') || ':' ||
                            COALESCE(SUM(CASE WHEN status = 'new' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN status = 'under_review' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN status = 'assigned' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN status IN ('dismissed','ignored') THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN execution_status = 'action_completed' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN execution_status = 'work_in_progress' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN execution_status = 'assigned' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN outcome_status IS NOT NULL THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN severity = 'critical' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN severity = 'high' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN severity = 'medium' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN severity = 'low' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_pillar = 'growth_opportunity' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_pillar = 'business_risk' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_pillar = 'technical_health' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_pillar IS NULL THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(COALESCE(responsible_user_id, 0)), 0) || ':' ||
                            COALESCE(SUM(COALESCE(pm_work_item_id, 0)), 0) || ':' ||
                            COALESCE(ROUND(SUM(COALESCE(estimated_revenue_impact, 0)), 2), 0) || ':' ||
                            COALESCE(ROUND(SUM(COALESCE(priority_score, 0)), 2), 0) || ':' ||
                            COALESCE(ROUND(SUM(COALESCE(confidence_score, 0)), 2), 0)
                        FROM findings WHERE client_id IN ({$placeholders})
                    ) AS f_sig,
                    (SELECT COALESCE(MAX(updated_at), '') FROM clients WHERE id IN ({$placeholders})) AS c_sig,
                    (SELECT COALESCE(MAX(updated_at), '') FROM client_finding_configurations WHERE client_id IN ({$placeholders})) AS cfg_sig,
                    (SELECT COALESCE(COUNT(*), 0) || ':' || COALESCE(MAX(id), 0) || ':' || COALESCE(MAX(completed_at), '') || ':' || COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) || ':' || COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) FROM sync_logs WHERE integration_id IN (SELECT id FROM integrations WHERE client_id IN ({$placeholders}))) AS sl_sig,
                    (SELECT COALESCE(MAX(refreshed_at), '') FROM commerce_customer_purchase_facts WHERE client_id IN ({$placeholders})) AS pf_sig,
                    (SELECT COALESCE(COUNT(*), 0) || ':' || COALESCE(MAX(updated_at), '') || ':' || COALESCE(ROUND(SUM(COALESCE(observed_revenue, 0)), 2), 0) || ':' || COALESCE(ROUND(SUM(COALESCE(actual_incremental_impact, 0)), 2), 0) FROM recommendation_outcomes WHERE finding_id IN (SELECT id FROM findings WHERE client_id IN ({$placeholders}))) AS ro_sig
            ";
        }

        $row = DB::selectOne($sql, $bindings);
        $raw = implode('|', [
            (string) ($row->f_sig ?? ''),
            (string) ($row->c_sig ?? ''),
            (string) ($row->cfg_sig ?? ''),
            (string) ($row->sl_sig ?? ''),
            (string) ($row->pf_sig ?? ''),
            (string) ($row->ro_sig ?? ''),
        ]);

        return substr(sha1($raw), 0, 20);
    }

    /**
     * Read global and per-client version tokens across the authorized scope in a single Cache::many call.
     *
     * @param  array<int, int>  $scopeClientIds
     */
    protected function getScopeVersionToken(array $scopeClientIds): string
    {
        $clientIds = array_values(array_unique(array_map('intval', $scopeClientIds)));
        sort($clientIds);

        $keys = ['forge:findings_cache_ver:global'];
        foreach ($clientIds as $id) {
            if ($id > 0) {
                $keys[] = "forge:findings_cache_ver:c{$id}";
            }
        }

        $values = Cache::many($keys);
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = (string) ($values[$key] ?? '1');
        }

        return substr(sha1(implode(':', $parts)), 0, 12);
    }

    /**
     * Assert that zero customer PII structures ever enter shared cache storage.
     */
    protected function assertNoPiiInPayload(mixed $payload): void
    {
        if (! is_array($payload)) {
            return;
        }

        array_walk_recursive($payload, function ($value, $key): void {
            if (is_string($key) && in_array($key, self::FORBIDDEN_PII_KEYS, true) && ! empty($value)) {
                throw new \RuntimeException("Security guard rejected caching forbidden PII key '{$key}'.");
            }
        });
    }
}
