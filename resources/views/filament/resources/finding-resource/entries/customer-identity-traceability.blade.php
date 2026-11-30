@php
    /** @var \App\Models\Finding $record */
    $record = $getRecord();
    $resolver = app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class);
    $explainer = app(\App\Services\Intelligence\OpportunityExplanationService::class);

    $display = $resolver->resolveForFinding($record);
    $explanation = $explainer->explainFinding($record, null, $display['fact'] ?? null, $display);
    $sourceRef = $display['source_reference'] ?? [];
    $recentOrders = $sourceRef['recent_orders'] ?? [];
    $historicalContacts = $display['historical_contacts'] ?? [];
    $contactStatus = $explanation['contact_status'] ?? 'not_recorded';
    $contactBadge = $explanation['contact_badge'] ?? 'No Contact Recorded';
    $contactBadgeColor = $explanation['contact_badge_color'] ?? 'slate';
    $contactReason = $explanation['expandable_details']['contact_verification'] ?? ($explanation['contact_status_label'] ?? '');
    $contactAction = $explanation['recommended_action'] ?? '';
    $isVerified = ! empty($explanation['contact_is_verified']);
@endphp

<div class="space-y-4 text-sm">
    {{-- 1. Customer Identification Summary --}}
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="p-3 rounded-lg bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700">
            <div class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">Company / Account</div>
            <div class="font-semibold text-gray-900 dark:text-gray-100 mt-1">
                {{ $display['company_name'] ?? 'Not recorded in Magento' }}
            </div>
        </div>

        <div class="p-3 rounded-lg bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700">
            <div class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">Recorded Contact Name</div>
            <div class="font-semibold text-gray-900 dark:text-gray-100 mt-1">
                {{ $display['customer_name'] ?? 'Not recorded in Magento' }}
            </div>
        </div>

        <div class="p-3 rounded-lg bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700">
            <div class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                {{ ! empty($display['is_guest_account']) ? 'Guest Purchasing Email' : 'Recorded Email Address' }}
            </div>
            <div class="font-semibold text-gray-900 dark:text-gray-100 mt-1 break-all">
                @if (! empty($display['customer_email']))
                    <span>{{ $display['customer_email'] }}</span>
                    @if (! $isVerified)
                        <span class="block text-[11px] font-normal text-amber-700 dark:text-amber-300 mt-0.5">Unverified contact — confirm buyer role before outreach</span>
                    @endif
                @else
                    <span class="text-gray-500 dark:text-gray-400 font-normal">Email unavailable in synced records</span>
                @endif
            </div>
        </div>

        <div class="p-3 rounded-lg bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700">
            <div class="text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">Magento Account &amp; Fact Ref</div>
            <div class="font-semibold text-gray-900 dark:text-gray-100 mt-1">
                @if (! empty($display['customer_id']))
                    <span>Magento CID: #{{ $display['customer_id'] }}</span>
                @elseif (! empty($display['is_guest_account']))
                    <span>Guest Checkout Account</span>
                @else
                    <span>Unclassified Account</span>
                @endif
            </div>
            <div class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">
                @if (! empty($sourceRef['fact_id']))
                    Purchase Fact #{{ $sourceRef['fact_id'] }} ·
                @endif
                {{ $sourceRef['valid_order_count'] ?? 0 }} valid order(s)
            </div>
        </div>
    </div>

    @if (! empty($display['missing_attributes_note']))
        <div class="p-3 rounded-lg bg-amber-50/70 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-xs text-amber-800 dark:text-amber-200">
            <strong>Source Attribute Availability:</strong> {{ $display['missing_attributes_note'] }}
        </div>
    @endif

    {{-- 2. Contact Verification Classification & Multi-Contact Provenance --}}
    <div class="p-4 rounded-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 space-y-2.5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="font-semibold text-gray-900 dark:text-gray-100">Contact Verification Classification</div>
            <span class="px-2 py-0.5 text-xs font-semibold rounded-md bg-{{ $contactBadgeColor }}-100 text-{{ $contactBadgeColor }}-800 dark:bg-{{ $contactBadgeColor }}-950 dark:text-{{ $contactBadgeColor }}-300 border border-{{ $contactBadgeColor }}-200 dark:border-{{ $contactBadgeColor }}-800">
                {{ $contactBadge }}
            </span>
        </div>

        @if ($contactReason)
            <p class="text-xs text-gray-700 dark:text-gray-300 leading-relaxed">{{ $contactReason }}</p>
        @endif

        @if (! $isVerified)
            <p class="text-[11px] text-amber-700 dark:text-amber-300">
                Safeguard: Store contact consistency or historical order placement does not confirm the contact's current employment or procurement decision-maker authority.
            </p>
        @endif

        @if ($contactAction)
            <p class="text-xs text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">Recommended Next Step:</strong> {{ $contactAction }}
            </p>
        @endif

        @if (count($historicalContacts) > 1)
            <div class="pt-2 border-t border-gray-200 dark:border-gray-800">
                <div class="text-xs font-semibold text-gray-800 dark:text-gray-200 mb-2">
                    Historical Contacts Recorded Across Orders ({{ count($historicalContacts) }})
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs border-collapse">
                        <thead>
                            <tr class="border-b border-gray-200 dark:border-gray-700 text-[11px] uppercase text-gray-500 dark:text-gray-400">
                                <th class="py-1.5 pr-3">Contact Name</th>
                                <th class="py-1.5 pr-3">Email</th>
                                <th class="py-1.5 pr-3">Orders</th>
                                <th class="py-1.5 pr-3">Latest Order</th>
                                <th class="py-1.5">Verification Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($historicalContacts as $hc)
                                <tr>
                                    <td class="py-1.5 pr-3 font-medium text-gray-900 dark:text-gray-100">
                                        {{ $hc['customer_name'] ?? 'Unnamed buyer' }}
                                        @if (! empty($hc['is_most_recent']))
                                            <span class="ml-1 text-[10px] px-1.5 py-0.5 rounded bg-blue-50 text-blue-700 dark:bg-blue-950 dark:text-blue-300">Most Recent</span>
                                        @endif
                                    </td>
                                    <td class="py-1.5 pr-3 font-mono text-[11px] text-gray-700 dark:text-gray-300">{{ $hc['customer_email'] ?? 'Not recorded' }}</td>
                                    <td class="py-1.5 pr-3 text-gray-600 dark:text-gray-400">{{ $hc['order_count'] ?? 1 }} ({{ $hc['first_order_at'] ?? '?' }} – {{ $hc['latest_order_at'] ?? '?' }})</td>
                                    <td class="py-1.5 pr-3 font-mono text-[11px] text-gray-600 dark:text-gray-400">{{ ! empty($hc['latest_order_increment_id']) ? ('#' . $hc['latest_order_increment_id']) : '—' }}</td>
                                    <td class="py-1.5">
                                        <span class="px-1.5 py-0.5 text-[10px] font-semibold rounded bg-{{ $hc['badge_color'] ?? 'amber' }}-100 text-{{ $hc['badge_color'] ?? 'amber' }}-800 dark:bg-{{ $hc['badge_color'] ?? 'amber' }}-950 dark:text-{{ $hc['badge_color'] ?? 'amber' }}-300">
                                            {{ $hc['badge_text'] ?? 'Requires Verification' }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>

    {{-- 3. Authoritative Source Orders Traceability --}}
    @if (! empty($recentOrders))
        <div class="p-4 rounded-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 space-y-2">
            <div class="flex items-center justify-between">
                <div class="font-semibold text-gray-900 dark:text-gray-100">Qualifying Source Orders ({{ $sourceRef['valid_order_count'] ?? count($recentOrders) }} total)</div>
                <div class="text-xs text-gray-500 dark:text-gray-400">Latest {{ count($recentOrders) }} shown</div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-700 text-[11px] uppercase text-gray-500 dark:text-gray-400">
                            <th class="py-1.5 pr-3">Magento Order #</th>
                            <th class="py-1.5 pr-3">Source Entity ID</th>
                            <th class="py-1.5 pr-3">Order Date</th>
                            <th class="py-1.5 pr-3">Status</th>
                            <th class="py-1.5 pr-3">Net Value</th>
                            <th class="py-1.5">Recorded Order Contact</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($recentOrders as $ord)
                            <tr>
                                <td class="py-1.5 pr-3 font-mono font-semibold text-gray-900 dark:text-gray-100">#{{ $ord['source_increment_id'] }}</td>
                                <td class="py-1.5 pr-3 font-mono text-[11px] text-gray-600 dark:text-gray-400">{{ $ord['source_order_id'] ?? '—' }}</td>
                                <td class="py-1.5 pr-3 text-gray-700 dark:text-gray-300">{{ $ord['order_date'] ?? '—' }}</td>
                                <td class="py-1.5 pr-3 text-gray-600 dark:text-gray-400">{{ $ord['order_status'] ?? '—' }}</td>
                                <td class="py-1.5 pr-3 font-medium text-gray-900 dark:text-gray-100">{{ $ord['currency_symbol'] ?? '$' }}{{ number_format((float) ($ord['net_revenue'] ?? 0), 2) }}</td>
                                <td class="py-1.5 text-gray-700 dark:text-gray-300">
                                    {{ $ord['customer_name'] ?? 'Unnamed buyer' }}
                                    @if (! empty($ord['customer_email']))
                                        <span class="font-mono text-[11px] text-gray-500 dark:text-gray-400">({{ $ord['customer_email'] }})</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- 4. Internal Resolution Identifiers (Non-Primary) --}}
    <div class="text-[11px] text-gray-500 dark:text-gray-400 flex flex-wrap items-center gap-x-4 gap-y-1">
        <span>Internal Canonical ID: <code class="font-mono">{{ $sourceRef['canonical_account_id'] ?? 'Not mapped' }}</code></span>
        <span>Finding Identity Hash: <code class="font-mono">{{ $sourceRef['account_identity_hash'] ?? ($record->account_identity_hash ?? 'N/A') }}</code></span>
        @if (! empty($sourceRef['current_fact_hash']) && $sourceRef['current_fact_hash'] !== ($sourceRef['account_identity_hash'] ?? null))
            <span>Current HMAC Hash: <code class="font-mono">{{ $sourceRef['current_fact_hash'] }}</code></span>
        @endif
    </div>
</div>
