<?php

namespace App\Services\Intelligence;

use App\Models\Client;
use App\Models\CommerceCustomerIdentityMapping;
use App\Models\CommerceCustomerPurchaseFact;
use App\Models\CommerceOrder;
use App\Models\Finding;
use App\Models\User;
use App\Services\Security\ClientScopeContext;
use App\Services\VisibilityService;
use App\Support\CommerceCurrency;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Canonical Customer Identity Display & Traceability Resolver.
 *
 * Resolves tenant-scoped, source-backed customer display attributes and
 * historical contact provenance from canonical account mappings, purchase
 * facts, and valid commerce orders without copying customer PII across
 * finding rows or guessing across tenants.
 */
class CanonicalCustomerIdentityDisplayService
{
    /**
     * Request/job-scoped cache keyed by "clientId:hash".
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $hashCache = [];

    /**
     * Request/job-scoped cache keyed by finding ID & currency/hash context.
     * Always re-checked after authorization.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $findingCache = [];

    public function flushCache(): void
    {
        $this->hashCache = [];
        $this->findingCache = [];
    }

    public static function clearCache(): void
    {
        if (app()->bound(self::class)) {
            app(self::class)->flushCache();
        }
    }

    protected function buildFindingCacheKey(Finding $finding): ?string
    {
        if (! $finding->id) {
            return null;
        }

        $ev = is_array($finding->evidence_json) ? $finding->evidence_json : [];
        $meta = is_array($finding->metadata_json) ? $finding->metadata_json : [];
        $canId = (string) ($ev['canonical_account_id'] ?? ($meta['canonical_account_id'] ?? ''));
        $hash = (string) ($finding->account_identity_hash ?? '');
        $ts = $finding->updated_at?->getTimestamp() ?? 0;

        return "{$finding->client_id}:{$finding->id}:{$hash}:{$canId}:{$ts}";
    }

    /**
     * Batch-preload identity display payloads across multiple clients for a mixed collection of findings.
     *
     * @param  Collection<int, Finding>  $findings
     */
    public function preloadForFindings(Collection $findings, ?User $actor = null, bool $enforceAuth = true): void
    {
        $accountFindings = $findings->filter(function ($finding) {
            if (! $finding instanceof Finding || ! $finding->client_id) {
                return false;
            }
            $ev = is_array($finding->evidence_json) ? $finding->evidence_json : [];
            $meta = is_array($finding->metadata_json) ? $finding->metadata_json : [];
            return ! empty($finding->account_identity_hash)
                || ! empty($ev['canonical_account_id'])
                || ! empty($meta['canonical_account_id']);
        });

        if ($accountFindings->isEmpty()) {
            return;
        }

        foreach ($accountFindings->groupBy('client_id') as $clientId => $group) {
            $this->resolveBatchForFindings((int) $clientId, $group, $actor, $enforceAuth);
        }
    }

    /**
     * Detect anonymous detector/placeholder labels such as "Registered Account #075a311f",
     * "Wholesale Account #d2c5dbd8", or "Account #57f01c1e" (minimum 6 hex characters),
     * while preserving explicit synthetic test labels like "Wholesale Buyer #abc" or "Account #001".
     */
    public static function isAnonymousPlaceholderLabel(?string $label): bool
    {
        $trimmed = trim((string) $label);
        if ($trimmed === '') {
            return false;
        }

        return (bool) preg_match('/^(?:(?:Registered|Wholesale|Guest)\s+)?Account\s+#[0-9a-f]{6,64}(?:\s*\(.*\))?$/i', $trimmed);
    }

    /**
     * Replace anonymous hash placeholders inside a finding title with resolved source identity.
     */
    public function formatFindingTitle(Finding $finding, ?array $display = null, ?User $actor = null, bool $enforceAuth = true): string
    {
        $title = (string) ($finding->title ?? '');
        if ($title === '' || empty($finding->account_identity_hash)) {
            return $title;
        }

        $display ??= $this->resolveForFinding($finding, $actor, $enforceAuth);
        $primaryName = trim((string) ($display['primary_name'] ?? ''));

        if ($primaryName === '' || self::isAnonymousPlaceholderLabel($primaryName)) {
            return $title;
        }

        $updated = preg_replace(
            '/\b(?:(?:Registered|Wholesale|Guest)\s+)?Account\s+#[0-9a-f]{6,64}\b/i',
            $primaryName,
            $title
        );

        return is_string($updated) && $updated !== '' ? $updated : $title;
    }

    /**
     * Replace anonymous hash placeholders inside a finding description with resolved source identity.
     */
    public function formatFindingDescription(Finding $finding, ?array $display = null, ?User $actor = null, bool $enforceAuth = true): string
    {
        $description = (string) ($finding->description ?? '');
        if ($description === '' || empty($finding->account_identity_hash)) {
            return $description;
        }

        $display ??= $this->resolveForFinding($finding, $actor, $enforceAuth);
        $primaryName = trim((string) ($display['primary_name'] ?? ''));

        if ($primaryName === '' || self::isAnonymousPlaceholderLabel($primaryName)) {
            return $description;
        }

        $updated = preg_replace(
            '/\bAccount\s+(?:(?:Registered|Wholesale|Guest)\s+)?Account\s+#[0-9a-f]{6,64}\b/i',
            $primaryName,
            $description
        );
        $updated = preg_replace(
            '/\b(?:(?:Registered|Wholesale|Guest)\s+)?Account\s+#[0-9a-f]{6,64}\b/i',
            $primaryName,
            (string) $updated
        );

        return is_string($updated) && $updated !== '' ? $updated : $description;
    }

    /**
     * Resolve customer display and source traceability for a single Finding.
     *
     * @return array<string, mixed>
     */
    public function resolveForFinding(Finding $finding, ?User $actor = null, bool $enforceAuth = true): array
    {
        $clientId = (int) $finding->client_id;
        if ($enforceAuth) {
            $this->assertAuthorized($clientId, $finding, $actor);
        }

        $cacheKey = $this->buildFindingCacheKey($finding);
        if ($cacheKey !== null && isset($this->findingCache[$cacheKey])) {
            return $this->findingCache[$cacheKey];
        }

        $resolved = $this->resolveBatchForFindings($clientId, collect([$finding]), $actor, $enforceAuth);

        if ($finding->id && isset($resolved[$finding->id])) {
            return $resolved[$finding->id];
        }

        return ! empty($resolved) ? reset($resolved) : CustomerPurchaseAnalysisService::formatCustomerDisplay(null);
    }

    /**
     * Resolve customer display attributes for a client + identity hash (used by tables/modals/legacy callers).
     *
     * @return array<string, mixed>
     */
    public function resolveForHash(
        Client|int $client,
        ?string $customerIdentityHash,
        ?Finding $finding = null,
        ?User $actor = null,
        bool $enforceAuth = true
    ): array {
        $clientId = $client instanceof Client ? (int) $client->id : (int) $client;

        if ($finding !== null && (int) $finding->client_id !== $clientId) {
            throw new AuthorizationException("Finding #{$finding->id} does not belong to client #{$clientId}.");
        }

        if ($enforceAuth) {
            $this->assertAuthorized($clientId, $finding, $actor);
        }

        if ($finding !== null) {
            return $this->resolveForFinding($finding, $actor, $enforceAuth);
        }

        if (empty($customerIdentityHash)) {
            return CustomerPurchaseAnalysisService::formatCustomerDisplay(null);
        }

        $cacheKey = "{$clientId}:{$customerIdentityHash}";
        if (isset($this->hashCache[$cacheKey])) {
            return $this->hashCache[$cacheKey];
        }

        $synthetic = new Finding();
        $synthetic->forceFill([
            'id'                    => null,
            'client_id'             => $clientId,
            'account_identity_hash' => $customerIdentityHash,
            'evidence_json'         => [],
            'metadata_json'         => [],
        ]);

        $batch = $this->resolveBatchForFindings($clientId, collect([$synthetic]), $actor, false);
        $result = ! empty($batch) ? reset($batch) : CustomerPurchaseAnalysisService::formatCustomerDisplay($customerIdentityHash);

        return $this->hashCache[$cacheKey] = $result;
    }

    /**
     * Batch-resolve authoritative identity display, contact provenance, missing-attribute
     * explanations, and source order traceability for all provided findings within a single tenant.
     *
     * @param  Collection<int, Finding>  $findings
     * @return array<int|string, array<string, mixed>>
     */
    public function resolveBatchForFindings(
        int $clientId,
        Collection $findings,
        ?User $actor = null,
        bool $enforceAuth = true
    ): array {
        if ($findings->isEmpty()) {
            return [];
        }

        if ($enforceAuth) {
            $this->assertAuthorized($clientId, null, $actor);
        }

        $user = $actor ?? Auth::user();
        $results = [];
        $uncached = [];

        foreach ($findings as $idx => $finding) {
            if ((int) $finding->client_id !== $clientId) {
                throw new AuthorizationException("Cross-tenant finding access rejected for client #{$clientId}.");
            }
            if ($enforceAuth && $user && ! VisibilityService::canViewRecord($user, $finding)) {
                throw new AuthorizationException("User is not authorized to view finding #{$finding->id}.");
            }

            $key = $finding->id ?? "idx_{$idx}";
            $cacheKey = $this->buildFindingCacheKey($finding);
            if ($cacheKey !== null && isset($this->findingCache[$cacheKey])) {
                $results[$key] = $this->findingCache[$cacheKey];
                continue;
            }

            $uncached[] = ['idx' => $idx, 'key' => $key, 'finding' => $finding, 'cacheKey' => $cacheKey];
        }

        if (empty($uncached)) {
            return $results;
        }

        $prepared = [];
        $initialHashes = [];
        $initialCanonicals = [];

        foreach ($uncached as $entry) {
            $finding = $entry['finding'];
            $key = $entry['key'];

            $ev = is_array($finding->evidence_json) ? $finding->evidence_json : (json_decode($finding->evidence_json ?? '[]', true) ?: []);
            $meta = is_array($finding->metadata_json) ? $finding->metadata_json : (json_decode($finding->metadata_json ?? '[]', true) ?: []);

            $primaryHash = $finding->account_identity_hash ?: ($ev['account_hash'] ?? ($meta['account_hash'] ?? null));
            $evHash = $ev['account_identity_hash'] ?? ($ev['account_hash'] ?? ($meta['account_hash'] ?? null));
            $canId = $ev['canonical_account_id'] ?? ($meta['canonical_account_id'] ?? null);

            $rawLabel = $ev['account_label'] ?? ($meta['account_label'] ?? null);
            $parsedName = null;
            $parsedId = null;
            if (! empty($rawLabel) && ! self::isAnonymousPlaceholderLabel($rawLabel) && ! str_starts_with((string) $rawLabel, 'Account #')) {
                if (preg_match('/^(.*?)\s*\(ID:\s*(\d+)\)$/', (string) $rawLabel, $m)) {
                    $parsedName = trim($m[1]);
                    $parsedId = $m[2];
                } else {
                    $parsedName = trim((string) $rawLabel);
                }
            }

            foreach ([$primaryHash, $evHash] as $h) {
                if (! empty($h)) {
                    $initialHashes[] = (string) $h;
                }
            }
            if (! empty($canId)) {
                $initialCanonicals[] = (string) $canId;
            }

            $prepared[$key] = [
                'finding'     => $finding,
                'cacheKey'    => $entry['cacheKey'],
                'evidence'    => $ev,
                'metadata'    => $meta,
                'primaryHash' => $primaryHash ? (string) $primaryHash : null,
                'evHash'      => $evHash ? (string) $evHash : null,
                'canId'       => $canId ? (string) $canId : null,
                'rawLabel'    => $rawLabel,
                'parsedName'  => $parsedName,
                'parsedId'    => $parsedId,
            ];
        }

        $initialHashes = array_values(array_unique($initialHashes));
        $initialCanonicals = array_values(array_unique($initialCanonicals));

        // 1. Batch-resolve legacy & active hash -> canonical mappings strictly within client_id
        $hashToCanonical = [];
        if (! empty($initialHashes)) {
            $mappedRows = CommerceCustomerIdentityMapping::where('client_id', $clientId)
                ->where('identity_type', 'source_identity_hash')
                ->where('is_active', true)
                ->whereIn('identity_value', $initialHashes)
                ->get(['identity_value', 'canonical_account_id']);

            foreach ($mappedRows as $mr) {
                if (! empty($mr->identity_value) && ! empty($mr->canonical_account_id)) {
                    $hashToCanonical[(string) $mr->identity_value] = (string) $mr->canonical_account_id;
                }
            }
        }

        foreach ($prepared as $key => $item) {
            if (empty($item['canId'])) {
                $resolvedCan = $item['primaryHash']
                    ? ($hashToCanonical[$item['primaryHash']] ?? ($item['evHash'] ? ($hashToCanonical[$item['evHash']] ?? null) : null))
                    : null;
                if (! empty($resolvedCan)) {
                    $prepared[$key]['canId'] = $resolvedCan;
                    $initialCanonicals[] = $resolvedCan;
                }
            }
        }
        $initialCanonicals = array_values(array_unique($initialCanonicals));

        // Expand all known source_identity_hashes linked to resolved canonical accounts
        $canonicalToHashes = [];
        if (! empty($initialCanonicals)) {
            $allMappedHashes = CommerceCustomerIdentityMapping::where('client_id', $clientId)
                ->where('identity_type', 'source_identity_hash')
                ->where('is_active', true)
                ->whereIn('canonical_account_id', $initialCanonicals)
                ->get(['identity_value', 'canonical_account_id']);

            foreach ($allMappedHashes as $amh) {
                $h = (string) $amh->identity_value;
                $c = (string) $amh->canonical_account_id;
                if ($h !== '' && $c !== '') {
                    $canonicalToHashes[$c][] = $h;
                    $initialHashes[] = $h;
                }
            }
        }
        $allHashes = array_values(array_unique($initialHashes));

        // 2. Batch-load Purchase Facts via separate indexed queries (avoiding OR predicates) strictly within client_id
        $factsByCanonical = collect();
        $factsByHash = collect();
        $factsById = [];
        if (! empty($initialCanonicals)) {
            $factsCanon = CommerceCustomerPurchaseFact::where('client_id', $clientId)
                ->whereIn('canonical_account_id', $initialCanonicals)
                ->get();
            foreach ($factsCanon as $fact) {
                $factsById[$fact->id] = $fact;
            }
        }
        if (! empty($allHashes)) {
            $factsHash = CommerceCustomerPurchaseFact::where('client_id', $clientId)
                ->whereIn('customer_identity_hash', $allHashes)
                ->get();
            foreach ($factsHash as $fact) {
                $factsById[$fact->id] = $fact;
            }
        }
        foreach ($factsById as $fact) {
            if (! empty($fact->canonical_account_id)) {
                $factsByCanonical->put((string) $fact->canonical_account_id, $fact);
            }
            if (! empty($fact->customer_identity_hash)) {
                $factsByHash->put((string) $fact->customer_identity_hash, $fact);
                $allHashes[] = (string) $fact->customer_identity_hash;
            }
        }
        $allHashes = array_values(array_unique($allHashes));

        // 3. Batch-load valid CommerceOrders via separate indexed IN queries (eliminating OR full-table scan)
        $ordersByCanonical = [];
        $ordersByHash = [];
        $orderSelectColumns = [
            'id',
            'source_order_id',
            'source_increment_id',
            'registered_customer_id',
            'customer_email',
            'customer_name',
            'company_name',
            'order_status',
            'order_date',
            'net_revenue',
            'currency',
            'canonical_account_id',
            'customer_identity_hash',
        ];
        $dedupedOrders = [];
        if (! empty($initialCanonicals)) {
            $ordersCanon = CommerceOrder::where('client_id', $clientId)
                ->where('is_valid', true)
                ->whereIn('canonical_account_id', $initialCanonicals)
                ->orderBy('order_date', 'desc')
                ->orderBy('id', 'desc')
                ->get($orderSelectColumns);
            foreach ($ordersCanon as $ord) {
                $dedupedOrders[$ord->id] = $ord;
            }
        }
        if (! empty($allHashes)) {
            $ordersHash = CommerceOrder::where('client_id', $clientId)
                ->where('is_valid', true)
                ->whereIn('customer_identity_hash', $allHashes)
                ->orderBy('order_date', 'desc')
                ->orderBy('id', 'desc')
                ->get($orderSelectColumns);
            foreach ($ordersHash as $ord) {
                $dedupedOrders[$ord->id] = $ord;
            }
        }
        foreach ($dedupedOrders as $ord) {
            if (! empty($ord->canonical_account_id)) {
                $ordersByCanonical[(string) $ord->canonical_account_id][$ord->id] = $ord;
            }
            if (! empty($ord->customer_identity_hash)) {
                $ordersByHash[(string) $ord->customer_identity_hash][$ord->id] = $ord;
            }
        }

        // 4. Assemble per-finding display & traceability arrays
        $firstPreparedEv = ! empty($prepared) ? (reset($prepared)['evidence'] ?? null) : null;
        $currency = CommerceCurrency::resolveForClient($clientId, is_array($firstPreparedEv) ? $firstPreparedEv : null);
        $currencySymbol = CommerceCurrency::symbol($currency);

        foreach ($prepared as $key => $item) {
            /** @var Finding $finding */
            $finding = $item['finding'];
            $ev = $item['evidence'];
            $primaryHash = $item['primaryHash'];
            $evHash = $item['evHash'];
            $canId = $item['canId'];

            /** @var CommerceCustomerPurchaseFact|null $fact */
            $fact = ($canId ? $factsByCanonical->get($canId) : null)
                ?? ($primaryHash ? $factsByHash->get($primaryHash) : null)
                ?? ($evHash ? $factsByHash->get($evHash) : null);

            if (! $canId && $fact && ! empty($fact->canonical_account_id)) {
                $canId = (string) $fact->canonical_account_id;
            }

            // Collect deduplicated valid orders ordered newest-first
            $accountOrdersById = [];
            if ($canId && isset($ordersByCanonical[$canId])) {
                foreach ($ordersByCanonical[$canId] as $oid => $ord) {
                    $accountOrdersById[$oid] = $ord;
                }
            }
            $hashesToCheck = array_filter(array_unique(array_merge(
                [$primaryHash, $evHash, $fact?->customer_identity_hash],
                $canId ? ($canonicalToHashes[$canId] ?? []) : []
            )));
            foreach ($hashesToCheck as $h) {
                if (isset($ordersByHash[$h])) {
                    foreach ($ordersByHash[$h] as $oid => $ord) {
                        $accountOrdersById[$oid] = $ord;
                    }
                }
            }

            $accountOrders = collect(array_values($accountOrdersById))
                ->sortByDesc(fn (CommerceOrder $o) => ($o->order_date?->format('Y-m-d H:i:s') ?? '') . ':' . str_pad((string) $o->id, 10, '0', STR_PAD_LEFT))
                ->values();

            // Prefer latest registered order, then latest overall valid order
            $preferredOrders = $accountOrders->sort(function (CommerceOrder $a, CommerceOrder $b) {
                $aReg = ! empty($a->registered_customer_id) ? 1 : 0;
                $bReg = ! empty($b->registered_customer_id) ? 1 : 0;
                if ($aReg !== $bReg) {
                    return $bReg <=> $aReg;
                }
                $cmp = strcmp((string) $b->order_date, (string) $a->order_date);
                return $cmp !== 0 ? $cmp : ($b->id <=> $a->id);
            })->values();

            $sourceCid = null;
            $sourceEmail = null;
            $sourceName = null;
            $sourceCompany = null;

            foreach ($preferredOrders as $ord) {
                if ($sourceCid === null && ! empty($ord->registered_customer_id)) {
                    $sourceCid = trim((string) $ord->registered_customer_id);
                }
                if ($sourceEmail === null && ! empty($ord->customer_email)) {
                    $sourceEmail = trim((string) $ord->customer_email);
                }
                if ($sourceName === null && ! empty($ord->customer_name)) {
                    $sourceName = $this->normalizeWhitespace((string) $ord->customer_name);
                }
                if ($sourceCompany === null && ! empty($ord->company_name)) {
                    $sourceCompany = $this->normalizeWhitespace((string) $ord->company_name);
                }
            }

            // Fallback to purchase fact if orders omitted any attribute
            $cidFromCanonical = ($canId && preg_match('/^client_\d+:cid_(\d+)$/', $canId, $cm)) ? $cm[1] : null;
            $factCid = $fact && ! empty($fact->customer_id) ? trim((string) $fact->customer_id) : null;
            $factEmail = $fact && ! empty($fact->customer_email) ? trim((string) $fact->customer_email) : null;
            $factName = $fact && ! empty($fact->customer_name) ? $this->normalizeWhitespace((string) $fact->customer_name) : null;
            $factCompany = $fact && ! empty($fact->company_name) ? $this->normalizeWhitespace((string) $fact->company_name) : null;

            $evName = (! empty($ev['customer_name']) && ! self::isAnonymousPlaceholderLabel((string) $ev['customer_name']))
                ? $this->normalizeWhitespace((string) $ev['customer_name'])
                : null;
            $evCompany = ! empty($ev['company_name']) ? $this->normalizeWhitespace((string) $ev['company_name']) : null;
            $evEmail = ! empty($ev['customer_email']) ? trim((string) $ev['customer_email']) : null;

            $customerId = $sourceCid ?: ($factCid ?: ($cidFromCanonical ?: ($ev['customer_id'] ?? $item['parsedId'])));
            $customerEmail = $sourceEmail ?: ($factEmail ?: $evEmail);
            $customerName = $sourceName ?: ($factName ?: ($evName ?: $item['parsedName']));
            $companyName = $sourceCompany ?: ($factCompany ?: $evCompany);

            $hasSourceRecord = ($fact !== null) || $accountOrders->isNotEmpty();
            $isRegisteredCustomer = ! empty($customerId)
                || (bool) ($fact?->is_registered_customer ?? false)
                || ($canId && str_contains($canId, ':cid_'));
            $isGuestAccount = ! $isRegisteredCustomer && ($hasSourceRecord || ($canId && str_contains($canId, ':guest_')) || ! empty($ev));
            $guestPurchasingEmail = $isGuestAccount ? $customerEmail : null;

            $display = CustomerPurchaseAnalysisService::formatCustomerDisplay(
                customerIdentityHash: $primaryHash ?: $fact?->customer_identity_hash,
                customerId: $customerId ? (string) $customerId : null,
                customerEmail: $customerEmail,
                customerName: $customerName,
                companyName: $companyName,
                isGuest: $isGuestAccount
            );

            // Build historical contact provenance across valid orders
            $contactAnalysis = $this->analyzeHistoricalContacts($accountOrders, $customerName, $customerEmail, $companyName);

            // Build missing-attribute transparency notes
            $latestOrder = $accountOrders->first();
            $latestIncrement = $latestOrder?->source_increment_id ?: ($latestOrder?->source_order_id ? (string) $latestOrder->source_order_id : null);
            $latestOrderDate = $latestOrder?->order_date?->toDateString();

            $missingFields = [];
            if (empty($companyName)) {
                $missingFields[] = 'company_name';
            }
            if (empty($customerName)) {
                $missingFields[] = 'customer_name';
            }
            if (empty($customerEmail)) {
                $missingFields[] = 'customer_email';
            }
            if (empty($customerId) && $isRegisteredCustomer) {
                $missingFields[] = 'customer_id';
            }

            $missingNote = $this->buildMissingAttributesNote(
                hasSourceRecord: $hasSourceRecord,
                hasCustomSyntheticLabel: ! empty($item['parsedName']) || ! empty($item['parsedId']),
                isGuestAccount: $isGuestAccount,
                companyName: $companyName,
                customerName: $customerName,
                customerEmail: $customerEmail,
                latestIncrement: $latestIncrement
            );

            $recentOrders = $accountOrders->take(5)->map(fn (CommerceOrder $o) => [
                'order_id'            => $o->id,
                'source_order_id'     => $o->source_order_id,
                'source_increment_id' => $o->source_increment_id ?: (string) $o->source_order_id,
                'order_date'          => $o->order_date?->toDateString(),
                'order_status'        => $o->order_status,
                'net_revenue'         => round((float) $o->net_revenue, 2),
                'currency'            => $o->currency ?: $currency,
                'currency_symbol'     => $o->currency ? CommerceCurrency::symbol($o->currency) : $currencySymbol,
                'customer_name'       => $o->customer_name ? $this->normalizeWhitespace($o->customer_name) : null,
                'customer_email'      => $o->customer_email ? trim($o->customer_email) : null,
                'company_name'        => $o->company_name ? $this->normalizeWhitespace($o->company_name) : null,
                'registered_cid'      => $o->registered_customer_id ?: null,
            ])->values()->all();

            $findingDetailUrl = $finding->id ? "/admin/findings/{$finding->id}" : null;

            $sourceReference = [
                'fact_id'                   => $fact?->id,
                'canonical_account_id'      => $canId,
                'account_identity_hash'     => $primaryHash,
                'current_fact_hash'         => $fact?->customer_identity_hash,
                'customer_id'               => $customerId ? (string) $customerId : null,
                'account_type_label'        => $customerId
                    ? "Registered Customer (Magento CID #{$customerId})"
                    : ($isGuestAccount ? 'Guest Checkout Account' : 'Unclassified Account'),
                'latest_order_increment_id' => $latestIncrement,
                'latest_order_source_id'    => $latestOrder?->source_order_id,
                'latest_order_date'         => $latestOrderDate,
                'valid_order_count'         => $accountOrders->count(),
                'finding_detail_url'        => $findingDetailUrl,
                'recent_orders'             => $recentOrders,
            ];

            $winbackOrderSummary = null;
            if ($accountOrders->isNotEmpty()) {
                // Sort ascending by order_date + id to preserve identical tie-breaking for peak_ordering_months
                $ascOrders = $accountOrders->sortBy(
                    fn (CommerceOrder $o) => ($o->order_date?->format('Y-m-d H:i:s') ?? '') . ':' . str_pad((string) $o->id, 10, '0', STR_PAD_LEFT)
                )->values();
                $latestOrdForSummary = $ascOrders->last();
                $latestAt = \Carbon\Carbon::parse($latestOrdForSummary->order_date);
                $windowStart = $latestAt->copy()->subDays(365);

                $preDormancyOrders = $ascOrders->filter(
                    fn (CommerceOrder $o) => \Carbon\Carbon::parse($o->order_date)->greaterThanOrEqualTo($windowStart)
                );

                $monthCounts = [];
                if ($ascOrders->count() >= 4) {
                    foreach ($ascOrders as $o) {
                        $monthLabel = \Carbon\Carbon::parse($o->order_date)->format('M');
                        $monthCounts[$monthLabel] = ($monthCounts[$monthLabel] ?? 0) + 1;
                    }
                    arsort($monthCounts);
                    $monthCounts = array_slice($monthCounts, 0, 2, true);
                }

                $winbackOrderSummary = [
                    'last_order_at'           => $latestAt->toIso8601String(),
                    'last_order_net_revenue'  => round((float) $latestOrdForSummary->net_revenue, 2),
                    'last_order_increment_id' => $latestOrdForSummary->source_increment_id,
                    'pre_dormancy_12m_spend'  => round((float) $preDormancyOrders->sum('net_revenue'), 2),
                    'pre_dormancy_12m_orders' => $preDormancyOrders->count(),
                    'peak_ordering_months'    => array_keys($monthCounts),
                    'has_line_item_sku_data'  => false,
                ];
            }

            $resolvedPayload = array_merge($display, [
                'fact'                      => $fact,
                'canonical_account_id'      => $canId,
                'is_registered_customer'    => $isRegisteredCustomer,
                'is_guest_account'          => $isGuestAccount,
                'guest_purchasing_email'    => $guestPurchasingEmail,
                'has_source_record'         => $hasSourceRecord,
                'missing_fields'            => $missingFields,
                'missing_attributes_note'   => $missingNote,
                'historical_contacts'       => $contactAnalysis['historical_contacts'],
                'has_conflicting_contacts'  => $contactAnalysis['has_conflicting_contacts'],
                'contact_conflict_summary'  => $contactAnalysis['conflict_summary'],
                'latest_order_increment_id' => $latestIncrement,
                'latest_order_source_id'    => $latestOrder?->source_order_id,
                'latest_order_date'         => $latestOrderDate,
                'finding_detail_url'        => $findingDetailUrl,
                'source_reference'          => $sourceReference,
                'winback_order_summary'     => $winbackOrderSummary,
            ]);

            if (! empty($item['cacheKey'])) {
                $this->findingCache[$item['cacheKey']] = $resolvedPayload;
            }
            $results[$key] = $resolvedPayload;
        }

        return $results;
    }

    /**
     * Group and assess all historical buyer contacts recorded across valid orders for an account.
     *
     * @param  Collection<int, CommerceOrder>  $orders
     * @return array{
     *   historical_contacts: array<int, array<string, mixed>>,
     *   has_conflicting_contacts: bool,
     *   conflict_summary: ?string
     * }
     */
    protected function analyzeHistoricalContacts(
        Collection $orders,
        ?string $primaryName,
        ?string $primaryEmail,
        ?string $primaryCompany
    ): array {
        if ($orders->isEmpty()) {
            return [
                'historical_contacts'      => [],
                'has_conflicting_contacts' => false,
                'conflict_summary'         => null,
            ];
        }

        $groups = [];
        $distinctEmails = [];
        $distinctNamesByEmail = [];
        $allDistinctNames = [];

        foreach ($orders as $ord) {
            $email = trim((string) ($ord->customer_email ?? ''));
            $emailKey = strtolower($email);
            $name = $this->normalizeWhitespace((string) ($ord->customer_name ?? ''));
            $nameKey = strtolower($name);
            $company = $this->normalizeWhitespace((string) ($ord->company_name ?? ''));

            if ($emailKey === '' && $nameKey === '') {
                continue;
            }

            if ($emailKey !== '') {
                $distinctEmails[$emailKey] = $email;
            }
            if ($nameKey !== '') {
                $allDistinctNames[$nameKey] = $name;
                $distinctNamesByEmail[$emailKey ?: '_no_email'][$nameKey] = $name;
            }

            $groupKey = "{$emailKey}|{$nameKey}";
            $orderDate = $ord->order_date?->toDateString();
            $incId = $ord->source_increment_id ?: ($ord->source_order_id ? (string) $ord->source_order_id : null);

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'customer_name'              => $name !== '' ? $name : null,
                    'customer_email'             => $email !== '' ? $email : null,
                    'company_name'               => $company !== '' ? $company : ($primaryCompany ?: null),
                    'order_count'                => 0,
                    'first_order_at'             => $orderDate,
                    'latest_order_at'            => $orderDate,
                    'latest_order_increment_id'  => $incId,
                    'is_most_recent'             => empty($groups),
                ];
            }

            $groups[$groupKey]['order_count']++;
            if ($orderDate) {
                if (! $groups[$groupKey]['first_order_at'] || $orderDate < $groups[$groupKey]['first_order_at']) {
                    $groups[$groupKey]['first_order_at'] = $orderDate;
                }
                if (! $groups[$groupKey]['latest_order_at'] || $orderDate > $groups[$groupKey]['latest_order_at']) {
                    $groups[$groupKey]['latest_order_at'] = $orderDate;
                    $groups[$groupKey]['latest_order_increment_id'] = $incId;
                }
            }
        }

        // Detect conflicting emails or non-nickname distinct buyer names
        $hasConflictingContacts = count($distinctEmails) > 1;
        if (! $hasConflictingContacts && count($allDistinctNames) > 1) {
            $nameList = array_values($allDistinctNames);
            $base = $nameList[0];
            for ($i = 1; $i < count($nameList); $i++) {
                if (! $this->areNicknameVariants($base, $nameList[$i])) {
                    $hasConflictingContacts = true;
                    break;
                }
            }
        }

        $contacts = [];
        foreach ($groups as $g) {
            $assessment = OpportunityExplanationService::assessContactConsistency(
                $g['customer_name'],
                $g['customer_email'],
                $g['company_name'] ?? $primaryCompany
            );

            $isPriorOnly = $hasConflictingContacts && empty($g['is_most_recent']);
            $contacts[] = array_merge($g, [
                'status_key'           => $assessment['status_key'],
                'badge_text'           => $isPriorOnly ? 'Prior Order Contact' : $assessment['badge_text'],
                'badge_color'          => ($hasConflictingContacts && empty($assessment['is_verified'])) ? 'amber' : $assessment['badge_color'],
                'requires_verification'=> empty($assessment['is_verified']),
                'verification_note'    => $isPriorOnly
                    ? 'Historical order contact — verify current procurement role before outreach.'
                    : $assessment['reason'],
            ]);
        }

        $conflictSummary = null;
        if ($hasConflictingContacts && count($contacts) > 1) {
            $labels = array_map(function (array $c): string {
                $nm = $c['customer_name'] ?? 'Unnamed buyer';
                $em = $c['customer_email'] ?? 'no email';
                $dt = $c['latest_order_at'] ? "latest {$c['latest_order_at']}" : "{$c['order_count']} orders";
                return "{$nm} <{$em}> ({$c['order_count']}x, {$dt})";
            }, array_slice($contacts, 0, 4));
            $conflictSummary = 'Multiple historical contacts recorded on this account: ' . implode('; ', $labels) . '. Confirm the current procurement decision-maker before outreach.';
        }

        return [
            'historical_contacts'      => $contacts,
            'has_conflicting_contacts' => $hasConflictingContacts,
            'conflict_summary'         => $conflictSummary,
        ];
    }

    /**
     * Treat minor same-surname prefix nicknames (e.g., "Chris Blau" vs "Christopher Blau")
     * on the same email address as a single individual rather than conflicting buyers.
     */
    protected function areNicknameVariants(string $nameA, string $nameB): bool
    {
        $aTokens = array_values(array_filter(preg_split('/\s+/', strtolower(trim($nameA)))));
        $bTokens = array_values(array_filter(preg_split('/\s+/', strtolower(trim($nameB)))));

        if (count($aTokens) < 2 || count($bTokens) < 2) {
            return false;
        }

        $lastA = $aTokens[count($aTokens) - 1];
        $lastB = $bTokens[count($bTokens) - 1];
        if ($lastA !== $lastB || strlen($lastA) < 3) {
            return false;
        }

        $firstA = $aTokens[0];
        $firstB = $bTokens[0];
        $minLen = min(strlen($firstA), strlen($firstB));

        return $minLen >= 3 && (str_starts_with($firstA, $firstB) || str_starts_with($firstB, $firstA));
    }

    protected function buildMissingAttributesNote(
        bool $hasSourceRecord,
        bool $hasCustomSyntheticLabel,
        bool $isGuestAccount,
        ?string $companyName,
        ?string $customerName,
        ?string $customerEmail,
        ?string $latestIncrement
    ): ?string {
        if (! $hasSourceRecord) {
            if ($hasCustomSyntheticLabel) {
                return null;
            }
            return 'Customer identity attributes are unavailable because no linked source order or purchase fact was found; verify via internal account hash.';
        }

        $orderRefText = $latestIncrement ? " and Order #{$latestIncrement}" : '';

        if ($isGuestAccount && empty($companyName) && empty($customerName) && ! empty($customerEmail)) {
            return "Company and buyer name were not recorded at guest checkout; identified via guest purchasing email{$orderRefText}.";
        }
        if (empty($customerEmail)) {
            return 'Email address is not recorded in synced Magento customer/order records' . ($latestIncrement ? " (reference Order #{$latestIncrement})" : '') . '.';
        }
        if (empty($customerName) && ! empty($companyName)) {
            return "Individual contact name was not recorded on synced Magento orders; company and purchasing email shown{$orderRefText}.";
        }
        if (empty($companyName) && ! empty($customerName)) {
            return 'No company name recorded in Magento; individual buyer contact is shown from synced order records.';
        }

        return null;
    }

    protected function normalizeWhitespace(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /**
     * Fail-closed tenant isolation check for explicit users, background client contexts, and HTTP requests.
     *
     * @throws AuthorizationException
     */
    protected function assertAuthorized(int $clientId, ?Finding $finding = null, ?User $actor = null): void
    {
        if ($finding !== null && (int) $finding->client_id !== $clientId) {
            throw new AuthorizationException("Finding #{$finding->id} does not belong to customer #{$clientId}.");
        }

        $user = $actor ?? Auth::user();
        if ($user) {
            if (! $user->canAccessClient($clientId)) {
                throw new AuthorizationException("User [{$user->name}] is not authorized for customer ID [{$clientId}].");
            }
            if ($finding !== null && ! VisibilityService::canViewRecord($user, $finding)) {
                throw new AuthorizationException("User [{$user->name}] cannot view restricted finding #{$finding->id}.");
            }
            return;
        }

        if (ClientScopeContext::isSystemMaintenance()) {
            return;
        }

        $scopedClientId = ClientScopeContext::getCurrentClientId();
        if ($scopedClientId !== null) {
            if ($scopedClientId !== $clientId) {
                throw new AuthorizationException("Background scope for customer #{$scopedClientId} cannot access customer #{$clientId}.");
            }
            return;
        }

        if (! app()->runningInConsole()) {
            ClientScopeContext::assertAuthorizedForClient($clientId, $actor);
        }
    }
}
