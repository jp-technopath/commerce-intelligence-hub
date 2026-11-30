<?php

namespace App\Services\Intelligence;

use App\Enums\FindingStatus;
use App\Models\Client;
use App\Models\CommerceCustomerIdentityMapping;
use App\Models\CommerceCustomerPurchaseFact;
use App\Models\Finding;
use App\Services\Intelligence\Detectors\AccountContractionDetector;
use App\Services\Intelligence\Detectors\B2bAccountReactivationDetector;
use App\Services\Intelligence\Detectors\LongTermWinbackDetector;
use App\Services\Intelligence\Detectors\ReplenishmentCadenceDetector;
use App\Services\Intelligence\DTOs\OpportunityFindingData;
use App\Support\CommerceCurrency;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class OpportunityCoordinator
{
    public const EPISODE_DORMANCY_DAYS = 14;

    public const SYSTEM_PREMATURE_DISMISS_REASONS = [
        'cadence_not_exceeded',
        'active_purchaser_suppressed',
        'no_longer_qualifies_current_evaluation',
    ];

    /**
     * Coordinate and de-conflict raw findings across detectors for a client.
     * Groups by canonical account identity where resolved to prevent duplicate
     * outreach when guest/registered hashes map to the same canonical customer.
     *
     * @param  Collection<OpportunityFindingData>  $rawFindings
     * @return Collection<OpportunityFindingData>
     */
    public function coordinate(Client $client, Collection $rawFindings): Collection
    {
        if ($rawFindings->isEmpty()) {
            return collect();
        }

        $grouped = $rawFindings->groupBy(function (OpportunityFindingData $f) use ($client) {
            $canonicalId = $this->resolveCanonicalAccountId($client->id, $f->accountIdentityHash, $f->evidence);

            return $canonicalId ?: ($f->accountIdentityHash ?? 'cohort_general');
        });

        $coordinated = collect();

        foreach ($grouped as $accountGroupKey => $findingsForAccount) {
            if ($accountGroupKey === 'cohort_general' || $findingsForAccount->count() === 1) {
                foreach ($findingsForAccount as $item) {
                    $item->fingerprint = $this->generateFingerprint($client->id, $item->detectorKey, $item->accountIdentityHash);
                    $coordinated->push($item);
                }
                continue;
            }

            $resolved = $this->resolveAccountConflicts($client, $accountGroupKey, $findingsForAccount);
            foreach ($resolved as $item) {
                $item->fingerprint = $this->generateFingerprint($client->id, $item->detectorKey, $item->accountIdentityHash);
                $coordinated->push($item);
            }
        }

        return $coordinated;
    }

    /**
     * Resolve cross-detector conflicts for a single account.
     *
     * @param  Collection<OpportunityFindingData>  $findings
     * @return Collection<OpportunityFindingData>
     */
    protected function resolveAccountConflicts(Client $client, string $accountHash, Collection $findings): Collection
    {
        $hasReactivation = $findings->firstWhere('detectorKey', B2bAccountReactivationDetector::KEY);
        $hasWinback = $findings->firstWhere('detectorKey', LongTermWinbackDetector::KEY);
        $hasReplenishment = $findings->firstWhere('detectorKey', ReplenishmentCadenceDetector::KEY);
        $hasContraction = $findings->firstWhere('detectorKey', AccountContractionDetector::KEY);

        $currencySymbol = $hasContraction
            ? CommerceCurrency::symbol(CommerceCurrency::resolveForClient($client->id, $hasContraction->evidence ?? null))
            : CommerceCurrency::symbol(CommerceCurrency::resolveForClient($client->id));

        // Case 0: Long-Term Winback takes precedence over contraction for lapsed accounts
        if ($hasWinback && $hasContraction) {
            $hasWinback->description .= " Note: Account experienced an observed quarterly spending drop of -{$currencySymbol}{$hasContraction->estimatedRevenueImpact} before lapsing.";
            $hasWinback->evidence['prior_contraction_drop'] = $hasContraction->estimatedRevenueImpact;
            return collect([$hasWinback]);
        }

        // Case 1: Account qualifies for both Reactivation and Contraction
        if ($hasReactivation && $hasContraction) {
            $daysSinceLastOrder = $hasReactivation->evidence['days_since_last_order'] ?? 0;
            $medianInterval = $hasReactivation->evidence['median_interval_days'] ?? 30;

            if ($daysSinceLastOrder >= max(60, $medianInterval * 1.5)) {
                $hasReactivation->description .= " Note: Account experienced a verified revenue drop of -{$currencySymbol}{$hasContraction->estimatedRevenueImpact} prior to becoming dormant.";
                $hasReactivation->evidence['prior_contraction_drop'] = $hasContraction->estimatedRevenueImpact;
                $hasReactivation->evidence['prior_contraction_pct'] = $hasContraction->evidence['contraction_pct'] ?? null;
                $hasReactivation->priorityScore = min(100.0, $hasReactivation->priorityScore + 10.0);

                return collect([$hasReactivation]);
            }

            $hasContraction->description .= " Note: Account is also overdue past its regular order interval ({$daysSinceLastOrder}d vs {$medianInterval}d median).";
            $hasContraction->priorityScore = min(100.0, $hasContraction->priorityScore + 8.0);

            return collect([$hasContraction]);
        }

        // Case 2: Account qualifies for both Reactivation and Replenishment
        if ($hasReactivation && $hasReplenishment) {
            return collect([$hasReactivation]);
        }

        // Case 3: Account qualifies for both Replenishment and Contraction
        if ($hasReplenishment && $hasContraction) {
            $hasReplenishment->title = "Recurring Reorder Cadence (Contraction Risk): {$hasReplenishment->accountLabel}";
            $hasReplenishment->description .= " Account has contracted by {$hasContraction->evidence['contraction_pct']}% (-\${$hasContraction->estimatedRevenueImpact}). Use this upcoming reorder window to address reduced basket size.";
            $hasReplenishment->evidence['contraction_context'] = [
                'revenue_drop'    => $hasContraction->estimatedRevenueImpact,
                'contraction_pct' => $hasContraction->evidence['contraction_pct'] ?? null,
            ];
            $hasReplenishment->priorityScore = min(100.0, max($hasReplenishment->priorityScore, $hasContraction->priorityScore) + 5.0);

            return collect([$hasReplenishment]);
        }

        return collect([$findings->sortByDesc('priorityScore')->first()]);
    }

    /**
     * Resolve canonical_account_id for an account hash / evidence pair when available.
     */
    public function resolveCanonicalAccountId(int $clientId, ?string $accountHash, ?array $evidence = null): ?string
    {
        if (! empty($evidence['canonical_account_id'])) {
            return (string) $evidence['canonical_account_id'];
        }

        if (empty($accountHash)) {
            return null;
        }

        $factCanonical = CommerceCustomerPurchaseFact::where('client_id', $clientId)
            ->where('customer_identity_hash', $accountHash)
            ->value('canonical_account_id');

        if (! empty($factCanonical)) {
            return (string) $factCanonical;
        }

        $mapped = CommerceCustomerIdentityMapping::where('client_id', $clientId)
            ->where('identity_type', 'source_identity_hash')
            ->where('identity_value', $accountHash)
            ->where('is_active', true)
            ->value('canonical_account_id');

        return ! empty($mapped) ? (string) $mapped : null;
    }

    /**
     * Load existing opportunity findings for a client indexed by detector, canonical ID, hash, and fingerprint.
     *
     * @return array{
     *   open_by_key: array<string, Finding>,
     *   closed_by_key: array<string, array<int, Finding>>,
     *   canonical_by_finding_id: array<int, ?string>,
     *   all_open_findings: Collection<int, Finding>
     * }
     */
    public function buildLifecycleIndex(int $clientId): array
    {
        $allFindings = Finding::where('client_id', $clientId)
            ->where(function ($q) {
                $q->where('finding_type', 'opportunity')
                    ->orWhereIn('source_id', [
                        B2bAccountReactivationDetector::KEY,
                        ReplenishmentCadenceDetector::KEY,
                        AccountContractionDetector::KEY,
                        LongTermWinbackDetector::KEY,
                    ]);
            })
            ->orderBy('id')
            ->get();

        $hashes = $allFindings->pluck('account_identity_hash')->filter()->unique()->values()->all();
        $hashToCanonical = [];

        if (! empty($hashes)) {
            $factsMap = CommerceCustomerPurchaseFact::where('client_id', $clientId)
                ->whereIn('customer_identity_hash', $hashes)
                ->whereNotNull('canonical_account_id')
                ->pluck('canonical_account_id', 'customer_identity_hash')
                ->all();

            foreach ($factsMap as $h => $can) {
                $hashToCanonical[$h] = (string) $can;
            }

            $mappingsMap = CommerceCustomerIdentityMapping::where('client_id', $clientId)
                ->where('identity_type', 'source_identity_hash')
                ->whereIn('identity_value', $hashes)
                ->where('is_active', true)
                ->pluck('canonical_account_id', 'identity_value')
                ->all();

            foreach ($mappingsMap as $h => $can) {
                $hashToCanonical[$h] ??= (string) $can;
            }
        }

        $openStatuses = array_merge(FindingStatus::deduplicationOpenValues(), ['open', 'in_progress']);
        $openByKey = [];
        $closedByKey = [];
        $canonicalByFindingId = [];
        $allOpenFindings = collect();

        foreach ($allFindings as $finding) {
            $ev = is_array($finding->evidence_json) ? $finding->evidence_json : [];
            $meta = is_array($finding->metadata_json) ? $finding->metadata_json : [];
            $canId = $ev['canonical_account_id']
                ?? $meta['canonical_account_id']
                ?? ($finding->account_identity_hash ? ($hashToCanonical[$finding->account_identity_hash] ?? null) : null);

            $canonicalByFindingId[$finding->id] = $canId ? (string) $canId : null;
            $detKey = (string) ($finding->source_id ?: '');
            $statusVal = $finding->status instanceof FindingStatus ? $finding->status->value : (string) $finding->status;
            $isOpen = in_array($statusVal, $openStatuses, true);

            $lookupKeys = array_filter([
                $finding->fingerprint ? 'fp:' . $finding->fingerprint : null,
                ($detKey && $canId) ? "can:{$detKey}:{$canId}" : null,
                ($detKey && $finding->account_identity_hash) ? "hash:{$detKey}:{$finding->account_identity_hash}" : null,
            ]);

            if ($isOpen) {
                $allOpenFindings->push($finding);
                foreach ($lookupKeys as $lk) {
                    $openByKey[$lk] ??= $finding;
                }
            } else {
                foreach ($lookupKeys as $lk) {
                    $closedByKey[$lk][] = $finding;
                }
            }
        }

        return [
            'open_by_key'             => $openByKey,
            'closed_by_key'           => $closedByKey,
            'canonical_by_finding_id' => $canonicalByFindingId,
            'all_open_findings'       => $allOpenFindings,
        ];
    }

    /**
     * Evaluate lifecycle disposition for a coordinated candidate against existing open/closed findings.
     *
     * @return array{
     *   disposition: string,
     *   existing_finding: ?Finding,
     *   canonical_account_id: ?string,
     *   persistence_fingerprint: string,
     *   suppression_reason: ?string
     * }
     */
    public function classifyCandidateLifecycle(
        int $clientId,
        OpportunityFindingData $candidate,
        array $lifecycleIndex,
        ?Carbon $referenceNow = null
    ): array {
        $now = ($referenceNow ?? Carbon::now())->copy();
        $dormancyCutoff = $now->copy()->subDays(self::EPISODE_DORMANCY_DAYS);

        $detKey = $candidate->detectorKey;
        $canId = $this->resolveCanonicalAccountId($clientId, $candidate->accountIdentityHash, $candidate->evidence);
        $baseFingerprint = $candidate->fingerprint ?: $this->generateFingerprint($clientId, $detKey, $candidate->accountIdentityHash);
        $currentLatestOrder = ! empty($candidate->evidence['latest_order_at'])
            ? substr((string) $candidate->evidence['latest_order_at'], 0, 10)
            : null;

        $lookupKeys = array_values(array_filter([
            'fp:' . $baseFingerprint,
            $canId ? "can:{$detKey}:{$canId}" : null,
            $candidate->accountIdentityHash ? "hash:{$detKey}:{$candidate->accountIdentityHash}" : null,
        ]));

        // 1. Existing open finding (preserve status, approvals, assignments, Jira linkage; refresh evidence)
        foreach ($lookupKeys as $lk) {
            if (! empty($lifecycleIndex['open_by_key'][$lk])) {
                return [
                    'disposition'             => 'existing_qualifying',
                    'existing_finding'        => $lifecycleIndex['open_by_key'][$lk],
                    'canonical_account_id'    => $canId,
                    'persistence_fingerprint' => $lifecycleIndex['open_by_key'][$lk]->fingerprint ?: $baseFingerprint,
                    'suppression_reason'      => null,
                ];
            }
        }

        // 2. Closed / dismissed findings check: suppress cooldown & same-episode dismissals; allow new post-dismissal purchase recurrences
        $matchedClosed = collect();
        foreach ($lookupKeys as $lk) {
            foreach ($lifecycleIndex['closed_by_key'][$lk] ?? [] as $cf) {
                $matchedClosed->put($cf->id, $cf);
            }
        }

        $fingerprintOccupied = false;
        if ($matchedClosed->isNotEmpty()) {
            $sortedClosed = $matchedClosed->sortByDesc(function (Finding $cf) {
                return ($cf->dismissed_at ?? $cf->updated_at ?? $cf->detected_at)?->timestamp ?? 0;
            })->values();

            /** @var Finding $latestClosed */
            $latestClosed = $sortedClosed->first();
            $fingerprintOccupied = $sortedClosed->contains(fn (Finding $cf) => $cf->fingerprint === $baseFingerprint);

            $closedAt = $latestClosed->dismissed_at ?? $latestClosed->updated_at ?? $latestClosed->detected_at;
            if ($closedAt && $closedAt->greaterThanOrEqualTo($dormancyCutoff)) {
                return [
                    'disposition'             => 'suppressed',
                    'existing_finding'        => $latestClosed,
                    'canonical_account_id'    => $canId,
                    'persistence_fingerprint' => $baseFingerprint,
                    'suppression_reason'      => 'recent_episode_cooldown_14d',
                ];
            }

            $isSystemPremature = $latestClosed->dismissed_by_user_id === null
                && in_array((string) $latestClosed->dismissed_reason, self::SYSTEM_PREMATURE_DISMISS_REASONS, true);

            if (! $isSystemPremature) {
                $closedEpisodeAnchor = ! empty($latestClosed->evidence_json['latest_order_at'])
                    ? substr((string) $latestClosed->evidence_json['latest_order_at'], 0, 10)
                    : ($latestClosed->detected_at ? $latestClosed->detected_at->toDateString() : null);

                // Same purchasing episode (no newer valid order placed since the closed finding) -> remain suppressed
                if (! $currentLatestOrder || ! $closedEpisodeAnchor || strcmp($currentLatestOrder, $closedEpisodeAnchor) <= 0) {
                    return [
                        'disposition'             => 'suppressed',
                        'existing_finding'        => $latestClosed,
                        'canonical_account_id'    => $canId,
                        'persistence_fingerprint' => $baseFingerprint,
                        'suppression_reason'      => 'previously_closed_same_episode',
                    ];
                }
            }
        }

        // Legitimate new episode or future recurrence after a newer order
        $persistenceFingerprint = $baseFingerprint;
        if ($fingerprintOccupied || Finding::where('fingerprint', $baseFingerprint)->exists()) {
            $episodeSuffix = $currentLatestOrder ?: $now->toDateString();
            $entityKey = $canId ?: ($candidate->accountIdentityHash ?? 'general');
            $persistenceFingerprint = hash('sha256', "client:{$clientId}:opp:{$detKey}:{$entityKey}:ep:{$episodeSuffix}");
        }

        return [
            'disposition'             => 'newly_qualifying',
            'existing_finding'        => null,
            'canonical_account_id'    => $canId,
            'persistence_fingerprint' => $persistenceFingerprint,
            'suppression_reason'      => null,
        ];
    }

    /**
     * Check whether an active or recent finding already exists for this fingerprint.
     */
    public function isDuplicateOrActive(int $clientId, string $fingerprint): bool
    {
        $dormancyCutoff = Carbon::now()->subDays(self::EPISODE_DORMANCY_DAYS);

        return Finding::where('client_id', $clientId)
            ->where('fingerprint', $fingerprint)
            ->where(function ($query) use ($dormancyCutoff) {
                $query->whereIn('status', array_merge(FindingStatus::deduplicationOpenValues(), ['open', 'in_progress']))
                    ->orWhere('detected_at', '>=', $dormancyCutoff);
            })
            ->exists();
    }

    /**
     * Generate deterministic fingerprint for opportunity deduplication.
     */
    public function generateFingerprint(int $clientId, string $detectorKey, ?string $accountHash): string
    {
        $hashPart = $accountHash ? substr($accountHash, 0, 32) : 'general';
        return hash('sha256', "client:{$clientId}:opp:{$detectorKey}:{$hashPart}");
    }

    /**
     * Validate whether a historical pre-HMAC identity mapping has sufficient multi-factor corroboration.
     *
     * A matching first_valid_order_at timestamp alone MUST NEVER establish canonical customer identity.
     *
     * @param  array<string, mixed>  $archiveProfile
     * @param  array<string, mixed>  $candidateProfile
     * @param  array<string, mixed>  $corroboration
     * @return array{corroborated: bool, method: string, factors: array<int, string>, reason?: string}
     */
    public function corroborateHistoricalIdentityMapping(
        array $archiveProfile,
        array $candidateProfile,
        array $corroboration = []
    ): array {
        $archCid = isset($archiveProfile['customer_id']) ? trim((string) $archiveProfile['customer_id']) : '';
        $candCid = isset($candidateProfile['customer_id']) ? trim((string) $candidateProfile['customer_id']) : '';
        $archCount = (int) ($archiveProfile['lifetime_valid_order_count'] ?? 0);
        $candCount = (int) ($candidateProfile['lifetime_valid_order_count'] ?? 0);
        $archRev = round((float) ($archiveProfile['lifetime_net_revenue'] ?? 0.0), 2);
        $candRev = round((float) ($candidateProfile['lifetime_net_revenue'] ?? 0.0), 2);

        $archFirst = (string) ($archiveProfile['first_valid_order_at'] ?? '');
        $candFirst = (string) ($candidateProfile['first_valid_order_at'] ?? '');
        $archLast = (string) ($archiveProfile['latest_valid_order_at'] ?? '');
        $candLast = (string) ($candidateProfile['latest_valid_order_at'] ?? '');

        $firstOrderMatch = $archFirst !== '' && $archFirst === $candFirst;
        $latestOrderMatch = $archLast !== '' && $archLast === $candLast;
        $orderCountMatch = $archCount > 0 && $archCount === $candCount;
        $revenueMatch = abs($archRev - $candRev) <= 0.01;
        $sourceOrderMatch = (bool) ($corroboration['source_order_ids_match'] ?? false);

        // Path A: Matching registered Magento customer_id corroborated by order history or source order IDs
        if ($archCid !== '' && $candCid !== '' && $archCid === $candCid) {
            $factors = ['registered_customer_id'];
            if ($sourceOrderMatch) {
                $factors[] = 'source_order_id_set';
            }
            if ($orderCountMatch) {
                $factors[] = 'lifetime_valid_order_count';
            }
            if ($firstOrderMatch) {
                $factors[] = 'first_valid_order_at';
            }
            if (count($factors) >= 2) {
                return [
                    'corroborated' => true,
                    'method'       => 'corroborated_source_customer_id_and_orders',
                    'factors'      => $factors,
                ];
            }
        }

        // Path B: Verified normalized email identity corroborated by order history
        $verifiedEmailMatch = (bool) ($corroboration['verified_email_match'] ?? false);
        if (! $verifiedEmailMatch
            && ! empty($archiveProfile['customer_email'])
            && ! empty($candidateProfile['customer_email'])) {
            $verifiedEmailMatch = mb_strtolower(trim((string) $archiveProfile['customer_email']))
                === mb_strtolower(trim((string) $candidateProfile['customer_email']));
        }
        if ($verifiedEmailMatch && ($sourceOrderMatch || $orderCountMatch || $firstOrderMatch)) {
            $factors = ['verified_email_identity'];
            if ($sourceOrderMatch) {
                $factors[] = 'source_order_id_set';
            }
            if ($orderCountMatch) {
                $factors[] = 'lifetime_valid_order_count';
            }
            if ($firstOrderMatch) {
                $factors[] = 'first_valid_order_at';
            }

            return [
                'corroborated' => true,
                'method'       => 'corroborated_verified_email_identity',
                'factors'      => $factors,
            ];
        }

        // Path C: Multi-factor historical purchase-series fingerprint for guest accounts without archived email PII
        $uniqueTenantMatch = ((int) ($corroboration['tenant_matching_count_and_revenue'] ?? 0)) === 1;
        $singleVerifiedEmailAcrossOrders = (bool) ($corroboration['orders_share_single_verified_email'] ?? false);
        $distinctOrderHashes = $corroboration['distinct_hmac_hashes_across_orders'] ?? 1;
        $consistentOrderHash = is_numeric($distinctOrderHashes) && (int) $distinctOrderHashes === 1;

        if ($archCount >= 2
            && $orderCountMatch
            && $revenueMatch
            && $firstOrderMatch
            && $latestOrderMatch
            && $uniqueTenantMatch
            && $singleVerifiedEmailAcrossOrders
            && $consistentOrderHash) {
            $factors = [
                'multi_order_series_count',
                'exact_lifetime_net_revenue',
                'exact_first_valid_order_at',
                'exact_latest_valid_order_at',
                'unique_tenant_count_and_revenue',
                'single_verified_email_across_orders',
            ];
            if (! empty($corroboration['finding_evidence_match'])) {
                $factors[] = 'finding_evidence_match';
            }

            return [
                'corroborated' => true,
                'method'       => 'corroborated_historical_purchase_series',
                'factors'      => $factors,
            ];
        }

        return [
            'corroborated' => false,
            'method'       => 'rejected_insufficient_corroboration',
            'factors'      => $firstOrderMatch ? ['first_valid_order_at_only'] : [],
            'reason'       => 'Historical identity mapping lacks sufficient multi-factor corroboration; matching first_valid_order_at alone cannot establish canonical identity.',
        ];
    }
}
