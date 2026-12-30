<?php

declare(strict_types=1);

namespace App\Services\Intelligence;

use App\Enums\FindingPillar;
use App\Enums\FindingStatus;
use App\Enums\FindingValence;
use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\ClientFindingConfiguration;
use App\Models\Finding;
use App\Models\User;
use App\Services\Security\ClientScopeContext;
use App\Support\CommerceCurrency;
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

        $cacheKey = "forge:init_summaries:v4:{$scopeHash}:{$pillarKey}:{$hourBucket}:{$preVerToken}:{$preWatermark}";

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
        $client = $selectedClientId
            ? Client::select(['id', 'name', 'is_internal'])->find($selectedClientId)
            : null;
        if ($selectedClientId && ! $client) {
            throw new AuthorizationException("Client #{$selectedClientId} not found.");
        }

        $scopeClientIds = $this->resolveAuthorizedExternalClientIds($client, $actor);
        if (empty($scopeClientIds)) {
            return [
                'initiatives_open'          => 0,
                'business_performance_open' => 0,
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
        $cacheKey = "forge:list_tabs:v4:{$scopeHash}:{$preVerToken}:{$preWatermark}";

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

    /**
     * Fetch cached non-PII Business Objectives Scorecard panels directly from persisted snapshots
     * with ZERO raw commerce_orders or commerce_metrics queries.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getObjectiveScorecards(?Client $client = null, ?User $user = null): array
    {
        $actor = $user ?? Auth::user();
        if (! $actor instanceof User) {
            return [];
        }

        $scopeClientIds = $this->resolveAuthorizedExternalClientIds($client, $actor);
        if (empty($scopeClientIds)) {
            return [];
        }

        $liveActor = $actor->getKey() ? User::query()->find($actor->getKey()) : $actor;
        $isClientPortalOnly = ! ($liveActor instanceof User && $liveActor->isInternalStaff());
        $audienceTag = $isClientPortalOnly ? 'client' : 'internal';

        $inOpenAppTx = DB::transactionLevel() > (app()->runningUnitTests() ? $this->baselineTransactionLevel : 0);
        $preWatermark = $this->fetchScopeWatermark($scopeClientIds);
        $preVerToken = $this->getScopeVersionToken($scopeClientIds);
        $scopeHash = sha1(implode(',', $scopeClientIds));
        $cacheKey = "forge:obj_scorecards:v4:{$audienceTag}:{$scopeHash}:{$preVerToken}:{$preWatermark}";

        if (isset($this->requestMemo[$cacheKey])) {
            return $this->requestMemo[$cacheKey];
        }

        if (! $inOpenAppTx) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $this->requestMemo[$cacheKey] = $cached;
            }
        }

        $activeConfigs = ClientFindingConfiguration::whereIn('client_id', $scopeClientIds)
            ->active()
            ->orderByDesc('version')
            ->get(['id', 'client_id', 'version', 'configuration_json'])
            ->keyBy('client_id');

        $allowedByClient = [];
        foreach ($activeConfigs as $cid => $cfg) {
            $objs = is_array($cfg->configuration_json['performance_objectives'] ?? null)
                ? $cfg->configuration_json['performance_objectives']
                : [];
            $keys = [];
            foreach ($objs as $o) {
                if (! is_array($o) || empty($o['key']) || empty($o['enabled'])) {
                    continue;
                }
                $isDraft = ($o['origin']['type'] ?? '') === 'discussion_draft'
                    || ($o['origin']['verification_status'] ?? '') === 'discussion_draft_unconfirmed';
                if (! $isDraft) {
                    $keys[(string) $o['key']] = true;
                }
            }
            $allowedByClient[(int) $cid] = [
                'version' => (int) $cfg->version,
                'keys'    => $keys,
            ];
        }

        $query = ClientBusinessObjectiveSnapshot::activeScorecards()
            ->whereIn('client_id', $scopeClientIds)
            ->where('origin_type', '!=', 'discussion_draft')
            ->where('verification_status', '!=', 'discussion_draft_unconfirmed')
            ->orderBy('client_id')
            ->orderBy('objective_key');

        if ($isClientPortalOnly) {
            $query->where(function ($q): void {
                $q->where('origin_type', 'contractual_commitment')
                    ->orWhere('verification_status', 'customer_approved');
            });
        }

        if ($client === null) {
            $query->with('client:id,name');
        }

        $snapshots = $query->get([
            'id',
            'client_id',
            'config_version',
            'objective_key',
            'name',
            'objective_type',
            'origin_type',
            'verification_status',
            'strategic_goal',
            'metric_key',
            'metric_unit',
            'currency_code',
            'evaluation_mode',
            'revision_number',
            'period_key',
            'is_period_closed',
            'window_start',
            'window_end',
            'baseline_start',
            'baseline_end',
            'actual_value',
            'baseline_value',
            'comparable_ytd_baseline_value',
            'target_value',
            'expected_paced_value',
            'delta_amount',
            'delta_pct',
            'comparable_ytd_delta_pct',
            'target_achievement_pct',
            'paced_variance_pct',
            'consecutive_qualifying_periods',
            'evaluation_state',
            'valence',
            'freshness_state',
            'latest_source_data_date',
            'linked_finding_id',
            'evidence_summary_json',
        ]);

        // Enforce active configuration version + enabled non-draft objective pinning cleanly
        if (! empty($allowedByClient)) {
            $snapshots = $snapshots->filter(function (ClientBusinessObjectiveSnapshot $s) use ($allowedByClient): bool {
                $cid = (int) $s->client_id;
                if (! isset($allowedByClient[$cid])) {
                    return false;
                }
                return (int) $s->config_version === $allowedByClient[$cid]['version']
                    && isset($allowedByClient[$cid]['keys'][(string) $s->objective_key]);
            });
        } elseif (! empty($scopeClientIds)) {
            // If clients have ever had a config (e.g. initial config rolled back to archived), suppress scorecards;
            // keep scorecards without config_version only if no configuration row exists at all for that tenant.
            $anyCfgForScope = ClientFindingConfiguration::whereIn('client_id', $scopeClientIds)
                ->pluck('client_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();
            $snapshots = $snapshots->filter(fn (ClientBusinessObjectiveSnapshot $s) => ! isset($anyCfgForScope[(int) $s->client_id]));
        }

        $computed = $snapshots->map(function (ClientBusinessObjectiveSnapshot $s) use ($client): array {
            $currency = $s->currency_code ?: 'USD';
            $unit = (string) ($s->metric_unit ?: 'currency');
            $ev = is_array($s->evidence_summary_json) ? $s->evidence_summary_json : [];

            $formatMetric = static function (?float $val) use ($unit, $currency): string {
                if ($val === null) {
                    return 'N/A';
                }
                return match ($unit) {
                    'currency'   => CommerceCurrency::format($val, $currency),
                    'percentage' => number_format($val, 2) . '%',
                    default      => number_format($val, 0),
                };
            };

            $formatSigned = static function (?float $val) use ($formatMetric): string {
                if ($val === null) {
                    return 'N/A';
                }
                return ($val >= 0 ? '+' : '-') . $formatMetric(abs($val));
            };

            $state = (string) $s->evaluation_state;
            $valence = $s->valence instanceof FindingValence ? $s->valence->value : (string) ($s->valence ?? 'informational');

            $stateLabel = match ($state) {
                'achieved'             => 'Achieved',
                'exceeding'            => 'Exceeding',
                'sustained_positive'   => 'Sustained Positive',
                'on_track'             => 'On Track',
                'shortfall'            => 'Below Target',
                'behind_pace'          => 'Behind Pace',
                'insufficient_history' => 'Insufficient Baseline',
                'not_measurable'       => 'Not Measurable',
                'stale_sync'           => 'Stale Sync',
                'in_ramp_period'       => 'In Ramp Period',
                'calibrating'          => 'Calibrating',
                default                => ucwords(str_replace('_', ' ', $state)),
            };

            $stateColor = match ($state) {
                'achieved', 'exceeding', 'sustained_positive' => 'emerald',
                'on_track'                                    => 'blue',
                'shortfall', 'behind_pace'                    => 'amber',
                default                                       => 'gray',
            };

            $isApprovedObjective = $s->origin_type === 'contractual_commitment'
                || $s->verification_status === 'customer_approved';
            $originBadge = match (true) {
                $isApprovedObjective                     => 'Approved Objective',
                $s->origin_type === 'discussion_draft'   => 'Discussion Draft',
                default                                  => 'Proposed Benchmark',
            };

            $actual = $s->actual_value !== null ? (float) $s->actual_value : null;
            $fullBaseline = $s->baseline_value !== null ? (float) $s->baseline_value : null;
            $compYtdBase = $s->comparable_ytd_baseline_value !== null ? (float) $s->comparable_ytd_baseline_value : null;
            $effectiveCompBase = $compYtdBase ?? $fullBaseline;

            $target = $s->target_value !== null ? (float) $s->target_value : null;
            $paced = $s->expected_paced_value !== null ? (float) $s->expected_paced_value : null;
            $deltaAmt = $s->delta_amount !== null
                ? (float) $s->delta_amount
                : (($actual !== null && $effectiveCompBase !== null) ? round($actual - $effectiveCompBase, 2) : null);
            $deltaPct = $s->delta_pct !== null
                ? (float) $s->delta_pct
                : (($actual !== null && $effectiveCompBase !== null && $effectiveCompBase > 0) ? round((($actual - $effectiveCompBase) / $effectiveCompBase) * 100, 2) : null);

            $varianceVsTargetAmt = ($actual !== null && $target !== null) ? round($actual - $target, 2) : null;
            $varianceVsTargetPct = ($varianceVsTargetAmt !== null && $target > 0) ? round(($varianceVsTargetAmt / $target) * 100, 2) : null;
            $targetProgressPct = $s->target_achievement_pct !== null
                ? (float) $s->target_achievement_pct
                : (($actual !== null && $target !== null && $target > 0) ? round(($actual / $target) * 100, 2) : null);

            $varianceVsPacedAmt = ($actual !== null && $paced !== null && ! $s->is_period_closed) ? round($actual - $paced, 2) : null;
            $targetParam = $ev['target_pacing']['parameter_value'] ?? null;
            $targetRuleBadge = ($targetParam !== null && $unit === 'currency')
                ? ('+' . number_format((float) $targetParam, 0) . '% target')
                : null;

            $periodBreakdown = is_array($ev['sustained_periods']['combined']['periods'] ?? null)
                ? $ev['sustained_periods']['combined']['periods']
                : [];

            return [
                'id'                             => (int) $s->id,
                'client_id'                      => (int) $s->client_id,
                'client_name'                    => ($client && (int) $client->id === (int) $s->client_id)
                    ? $client->name
                    : ($s->client?->name ?? "Client #{$s->client_id}"),
                'config_version'                 => (int) $s->config_version,
                'revision_number'                => (int) ($s->revision_number ?? 1),
                'objective_key'                  => $s->objective_key,
                'name'                           => $s->name,
                'objective_type'                 => $s->objective_type,
                'origin_type'                    => $s->origin_type,
                'origin_badge'                   => $originBadge,
                'requires_business_approval'     => ! $isApprovedObjective,
                'verification_status'            => $s->verification_status,
                'strategic_goal'                 => $s->strategic_goal,
                'metric_key'                     => $s->metric_key,
                'metric_unit'                    => $unit,
                'currency_code'                  => $currency,
                'period_key'                     => $s->period_key,
                'is_period_closed'               => (bool) $s->is_period_closed,
                'window_start'                   => $s->window_start?->toDateString(),
                'window_end'                     => $s->window_end?->toDateString(),
                'baseline_start'                 => $s->baseline_start?->toDateString(),
                'baseline_end'                   => $s->baseline_end?->toDateString(),
                // 1. Actual revenue
                'actual_value'                   => $actual,
                'formatted_actual'               => $formatMetric($actual),
                // 2. Comparable prior-period baseline (+ full prior year when YTD/QTD differs)
                'baseline_value'                 => $fullBaseline,
                'comparable_ytd_baseline_value'  => $compYtdBase,
                'formatted_baseline'             => $formatMetric($fullBaseline),
                'formatted_comparable_baseline'  => $formatMetric($effectiveCompBase),
                'has_distinct_full_baseline'     => $compYtdBase !== null && $fullBaseline !== null && abs($compYtdBase - $fullBaseline) > 0.01,
                // 3. Growth vs comparable baseline
                'delta_amount'                   => $deltaAmt,
                'formatted_delta'                => $formatSigned($deltaAmt),
                'formatted_growth_vs_baseline'   => $formatSigned($deltaAmt),
                'delta_pct'                      => $deltaPct,
                'comparable_ytd_delta_pct'       => $s->comparable_ytd_delta_pct !== null ? (float) $s->comparable_ytd_delta_pct : null,
                // 4. Configured target (& expected pace when open YTD/QTD)
                'target_value'                   => $target,
                'formatted_target'               => $formatMetric($target),
                'target_rule_badge'              => $targetRuleBadge,
                'expected_paced_value'           => $paced,
                'formatted_paced'                => $formatMetric($paced),
                // 5. Variance vs configured target (& paced variance when open)
                'variance_vs_target_amount'      => $varianceVsTargetAmt,
                'formatted_variance_vs_target'   => $formatSigned($varianceVsTargetAmt),
                'variance_vs_target_pct'         => $varianceVsTargetPct,
                'variance_vs_paced_amount'       => $varianceVsPacedAmt,
                'formatted_variance_vs_paced'    => $formatSigned($varianceVsPacedAmt),
                'paced_variance_pct'             => $s->paced_variance_pct !== null ? (float) $s->paced_variance_pct : null,
                // 6. Progress toward configured target (%)
                'target_progress_pct'            => $targetProgressPct,
                'consecutive_qualifying_periods' => (int) $s->consecutive_qualifying_periods,
                'period_breakdown'               => $periodBreakdown,
                'evaluation_state'               => $state,
                'state_label'                    => $stateLabel,
                'state_color'                    => $stateColor,
                'valence'                        => $valence,
                'freshness_state'                => $s->freshness_state,
                'latest_source_data_date'        => $s->latest_source_data_date?->toDateString(),
                'overlap_note'                   => $ev['overlap']['note'] ?? null,
                'core_deposit_deducted'          => (float) ($ev['current_stats']['core_deposit_deducted'] ?? 0.0),
                'linked_finding_id'              => $s->linked_finding_id ? (int) $s->linked_finding_id : null,
            ];
        })->values()->all();

        $this->assertNoPiiInPayload($computed);

        if (! $inOpenAppTx) {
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
            $clientIds, // recommendation_outcomes via findings
            $clientIds  // client_business_objective_snapshots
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
                        COALESCE(SUM(CASE WHEN finding_pillar = 'business_performance' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_pillar IS NULL THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_valence = 'positive' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_valence = 'negative' THEN 1 ELSE 0 END), 0), ':',
                        COALESCE(SUM(CASE WHEN finding_valence = 'informational' THEN 1 ELSE 0 END), 0), ':',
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
                (SELECT CONCAT(COALESCE(COUNT(*), 0), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(ROUND(SUM(COALESCE(observed_revenue, 0)), 2), 0), ':', COALESCE(ROUND(SUM(COALESCE(actual_incremental_impact, 0)), 2), 0)) FROM recommendation_outcomes WHERE finding_id IN (SELECT id FROM findings WHERE client_id IN ({$placeholders}))) AS ro_sig,
                (SELECT CONCAT(COALESCE(COUNT(*), 0), ':', COALESCE(MAX(id), 0), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(SUM(CASE WHEN is_active_scorecard = 1 THEN 1 ELSE 0 END), 0)) FROM client_business_objective_snapshots WHERE client_id IN ({$placeholders})) AS obs_sig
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
                            COALESCE(SUM(CASE WHEN finding_pillar = 'business_performance' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_pillar IS NULL THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_valence = 'positive' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_valence = 'negative' THEN 1 ELSE 0 END), 0) || ':' ||
                            COALESCE(SUM(CASE WHEN finding_valence = 'informational' THEN 1 ELSE 0 END), 0) || ':' ||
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
                    (SELECT COALESCE(COUNT(*), 0) || ':' || COALESCE(MAX(updated_at), '') || ':' || COALESCE(ROUND(SUM(COALESCE(observed_revenue, 0)), 2), 0) || ':' || COALESCE(ROUND(SUM(COALESCE(actual_incremental_impact, 0)), 2), 0) FROM recommendation_outcomes WHERE finding_id IN (SELECT id FROM findings WHERE client_id IN ({$placeholders}))) AS ro_sig,
                    (SELECT COALESCE(COUNT(*), 0) || ':' || COALESCE(MAX(id), 0) || ':' || COALESCE(MAX(updated_at), '') || ':' || COALESCE(SUM(CASE WHEN is_active_scorecard = 1 THEN 1 ELSE 0 END), 0) FROM client_business_objective_snapshots WHERE client_id IN ({$placeholders})) AS obs_sig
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
            (string) ($row->obs_sig ?? ''),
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
