<?php

namespace App\Services\Intelligence;

use App\Enums\FindingStatus;
use App\Models\Finding;
use Illuminate\Support\Collection;

/**
 * Permanent regression acceptance gate for account-level commercial findings.
 *
 * Ensures every account-level finding resolves source-backed customer
 * identification (or an explicit missing-attribute explanation when source records
 * lack those fields), recorded email/guest identity, and direct source traceability
 * (purchase fact ID and/or order reference) strictly within the finding's tenant.
 */
class AccountFindingIdentityAcceptanceValidator
{
    public function __construct(
        protected ?CanonicalCustomerIdentityDisplayService $resolver = null
    ) {
        $this->resolver = $resolver ?? app(CanonicalCustomerIdentityDisplayService::class);
    }

    /**
     * Validate all open account-level commercial findings across external clients.
     *
     * @param  array<int, int>|null  $clientIds
     * @return array<string, mixed>
     */
    public function validateOpenPortfolio(?array $clientIds = null): array
    {
        $query = Finding::query()
            ->whereHas('client', fn ($q) => $q->external())
            ->whereNotNull('account_identity_hash')
            ->where('account_identity_hash', '!=', '')
            ->whereIn('status', FindingStatus::openValues())
            ->orderBy('id');

        if (! empty($clientIds)) {
            $query->whereIn('client_id', $clientIds);
        }

        return $this->validateFindings($query->get());
    }

    /**
     * Validate a specific collection of Finding models or IDs.
     *
     * @param  Collection<int, Finding>|array<int, int|Finding>  $findingsOrIds
     * @return array<string, mixed>
     */
    public function validateFindings(Collection|array $findingsOrIds): array
    {
        $findings = $this->normalizeFindings($findingsOrIds)
            ->filter(fn (Finding $f) => ! empty($f->account_identity_hash))
            ->values();

        if ($findings->isEmpty()) {
            return [
                'passed'                          => true,
                'checked_count'                   => 0,
                'identified_count'                => 0,
                'with_email_count'                => 0,
                'with_cid_count'                  => 0,
                'guest_email_count'               => 0,
                'with_source_ref_count'           => 0,
                'anonymous_primary_count'         => 0,
                'missing_attribute_explained_count' => 0,
                'violations_count'                => 0,
                'violations'                      => [],
            ];
        }

        $identifiedCount = 0;
        $withEmailCount = 0;
        $withCidCount = 0;
        $guestEmailCount = 0;
        $withSourceRefCount = 0;
        $anonymousPrimaryCount = 0;
        $missingExplainedCount = 0;
        $violations = [];

        foreach ($findings->groupBy('client_id') as $clientId => $group) {
            $resolvedBatch = $this->resolver->resolveBatchForFindings(
                (int) $clientId,
                $group,
                actor: null,
                enforceAuth: false
            );

            foreach ($group as $finding) {
                $display = $resolvedBatch[$finding->id] ?? [];
                $primaryName = trim((string) ($display['primary_name'] ?? ''));
                $isAnon = $primaryName === '' || CanonicalCustomerIdentityDisplayService::isAnonymousPlaceholderLabel($primaryName);

                $email = trim((string) ($display['customer_email'] ?? ''));
                $guestEmail = trim((string) ($display['guest_purchasing_email'] ?? ($display['guest_email'] ?? '')));
                $hasEmail = $email !== '' || $guestEmail !== '';

                $customerId = trim((string) ($display['customer_id'] ?? ''));
                $isGuest = (bool) ($display['is_guest_account'] ?? false) || (! empty($guestEmail) && $customerId === '');

                $sourceRef = is_array($display['source_reference'] ?? null) ? $display['source_reference'] : [];
                $hasOrderOrFactRef = ! empty($sourceRef['fact_id']) || ! empty($sourceRef['latest_order_increment_id']);
                $hasSourceRecord = (bool) ($display['has_source_record'] ?? false);

                $missingFields = is_array($display['missing_fields'] ?? null) ? $display['missing_fields'] : [];
                $missingNote = trim((string) ($display['missing_attributes_note'] ?? ''));
                $missingExplained = ! empty($missingFields) && $missingNote !== '';

                $fact = $display['fact'] ?? null;
                $factClientMismatch = $fact !== null && (int) $fact->client_id !== (int) $finding->client_id;
                $recentOrders = is_array($sourceRef['recent_orders'] ?? null) ? $sourceRef['recent_orders'] : [];

                if (! $isAnon) {
                    $identifiedCount++;
                } else {
                    $anonymousPrimaryCount++;
                }

                if ($hasEmail) {
                    $withEmailCount++;
                }

                if ($customerId !== '') {
                    $withCidCount++;
                }

                if ($isGuest && $hasEmail) {
                    $guestEmailCount++;
                }

                if ($hasOrderOrFactRef) {
                    $withSourceRefCount++;
                }

                if ($missingExplained) {
                    $missingExplainedCount++;
                }

                $reasons = [];

                if ($factClientMismatch) {
                    $reasons[] = 'cross_tenant_fact_mismatch';
                }

                // Require identified display UNLESS a real source record exists whose company, name, and email are all absent in the source system (explicitly explained)
                $noSourceNameOrEmailRecorded = $hasSourceRecord
                    && in_array('company_name', $missingFields, true)
                    && in_array('customer_name', $missingFields, true)
                    && in_array('customer_email', $missingFields, true)
                    && $missingNote !== '';
                if ($isAnon && ! $noSourceNameOrEmailRecorded) {
                    $reasons[] = 'unresolved_anonymous_hash_primary';
                }

                // Require recorded email UNLESS a real source record exists whose email is absent in the source system (explicitly explained)
                $noSourceEmailRecorded = $hasSourceRecord
                    && in_array('customer_email', $missingFields, true)
                    && $missingNote !== '';
                if (! $hasEmail && ! $noSourceEmailRecorded) {
                    $reasons[] = 'missing_recorded_email_without_explanation';
                }

                if (! $hasOrderOrFactRef) {
                    $reasons[] = 'missing_source_fact_and_order_reference';
                }

                if (! empty($reasons)) {
                    $violations[] = [
                        'finding_id'   => (int) $finding->id,
                        'client_id'    => (int) $finding->client_id,
                        'source_id'    => (string) ($finding->source_id ?? ''),
                        'reasons'      => $reasons,
                        'has_orders'   => count($recentOrders),
                    ];
                }
            }
        }

        return [
            'passed'                            => empty($violations),
            'checked_count'                     => $findings->count(),
            'identified_count'                  => $identifiedCount,
            'with_email_count'                  => $withEmailCount,
            'with_cid_count'                    => $withCidCount,
            'guest_email_count'                 => $guestEmailCount,
            'with_source_ref_count'             => $withSourceRefCount,
            'anonymous_primary_count'           => $anonymousPrimaryCount,
            'missing_attribute_explained_count' => $missingExplainedCount,
            'violations_count'                  => count($violations),
            'violations'                        => $violations,
        ];
    }

    /**
     * @param  Collection<int, Finding>|array<int, int|Finding>  $findingsOrIds
     * @return Collection<int, Finding>
     */
    protected function normalizeFindings(Collection|array $findingsOrIds): Collection
    {
        $items = $findingsOrIds instanceof Collection ? $findingsOrIds : collect($findingsOrIds);
        if ($items->isEmpty()) {
            return collect();
        }

        if ($items->first() instanceof Finding) {
            return $items;
        }

        $ids = $items->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values()->all();
        if (empty($ids)) {
            return collect();
        }

        return Finding::whereIn('id', $ids)->orderBy('id')->get();
    }
}
