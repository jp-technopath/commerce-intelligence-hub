@php
    /** @var \App\Models\McpContentProposal $proposal */
    $proposal = $getRecord();
    $sanitizer = new \App\Services\Mcp\Rules\HtmlContentSanitizer();
    $changedFields = is_array($proposal->changed_fields_json) ? $proposal->changed_fields_json : [];
    $beforeValues = is_array($proposal->before_values_json) ? $proposal->before_values_json : [];
    $proposedValues = is_array($proposal->proposed_values_json) ? $proposal->proposed_values_json : [];
    $afterValues = is_array($proposal->after_values_json) ? $proposal->after_values_json : [];
    $validation = is_array($proposal->validation_result_json) ? $proposal->validation_result_json : [];
    $events = is_array($proposal->history_events_json) ? array_reverse($proposal->history_events_json) : [];
    $storeCustomKeys = array_map('strval', (array) ($beforeValues['_store_custom_attribute_keys'] ?? []));
    $globalBefore = is_array($beforeValues['_global_values'] ?? null) ? $beforeValues['_global_values'] : [];
    $blockingErrors = (array) ($validation['blocking_errors'] ?? []);
    $warnings = (array) ($validation['warnings'] ?? []);
    $techCheck = is_array($validation['technical_fact_check'] ?? null) ? $validation['technical_fact_check'] : [];
    $pbDetected = (array) ($validation['pagebuilder_detected_fields'] ?? []);
    $dynamicDetected = (array) ($validation['dynamic_content_detected_fields'] ?? []);
    $updateMode = (string) ($validation['update_mode'] ?? ($proposal->proposal_type === \App\Models\McpContentProposal::TYPE_ROLLBACK ? 'rollback' : 'proposed_fields'));
    $textDiffSummary = (array) ($validation['text_diff_summary'] ?? []);
    $transformationsDisclosed = (array) ($validation['transformations_disclosed'] ?? []);
    $valCategories = is_array($validation['validation_categories'] ?? null) ? $validation['validation_categories'] : [];
    $existingLegacyIssues = (array) ($valCategories['existing_legacy_content_issues'] ?? []);
    $scopeSnapshot = is_array($proposal->attribute_scope_snapshot_json) ? $proposal->attribute_scope_snapshot_json : [];
    $clientWritesActive = $proposal->client?->isMcpWritesEnabled() ?? false;

    $fieldLabels = [
        'name' => 'Product Name',
        'short_description' => 'Short Description',
        'description' => 'Long Description',
        'meta_title' => 'SEO Meta Title',
        'meta_description' => 'SEO Meta Description',
    ];
@endphp

<div class="space-y-6 text-sm">
    {{-- Explanation of Proposed Improvements --}}
    <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
        <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Why This Update Was Proposed
        </div>
        <div class="mt-1 text-gray-800 dark:text-gray-200">
            {{ $proposal->rationale ?: 'No rationale supplied by proposer.' }}
        </div>
        <div class="mt-2 flex flex-wrap gap-4 text-xs text-gray-500 dark:text-gray-400">
            <span>
                <strong>Update Mode:</strong>
                @if ($updateMode === 'text_replacements')
                    Targeted HTML-Preserving Patch (surrounding HTML/CSS/PageBuilder preserved byte-for-byte)
                @elseif ($updateMode === 'rollback')
                    Exact Original Content Rollback
                @else
                    Full-Field Replacement
                @endif
            </span>
            <span><strong>Config Version:</strong> {{ $proposal->configuration_version ? 'v' . $proposal->configuration_version : 'Default Neutral Policy' }}</span>
            <span><strong>Storefront View:</strong> {{ $proposal->store_code }}</span>
            @if ($proposal->customer_intelligence_fingerprint)
                <span><strong>Context Fingerprint:</strong> {{ substr($proposal->customer_intelligence_fingerprint, 0, 12) }}</span>
            @endif
            @if ($proposal->expires_at)
                <span><strong>Expires:</strong> {{ $proposal->expires_at->toDayDateTimeString() }}</span>
            @endif
        </div>
    </div>

    {{-- Rule Validation, Technical Fact Guard & PageBuilder Checks --}}
    <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900 space-y-3">
        <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Customer Rules &amp; Safety Checks
        </div>

        @if ($blockingErrors === [] && $warnings === [])
            <div class="rounded-md bg-green-50 p-3 text-green-800 dark:bg-green-950/40 dark:text-green-200">
                All mandatory customer formatting, SEO, HTML safety, PageBuilder, and technical-token rules passed.
            </div>
        @endif

        @if ($blockingErrors !== [])
            <div class="rounded-md bg-red-50 p-3 text-red-800 dark:bg-red-950/40 dark:text-red-200 space-y-1">
                <div class="font-semibold">Blocking Rule Violations</div>
                <ul class="list-disc pl-5 space-y-0.5">
                    @foreach ($blockingErrors as $err)
                        <li>{{ is_array($err) ? ($err['message'] ?? '') : (string) $err }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($warnings !== [])
            <div class="rounded-md bg-amber-50 p-3 text-amber-800 dark:bg-amber-950/40 dark:text-amber-200 space-y-1">
                <div class="font-semibold">Reviewer Warnings &amp; Guidelines</div>
                <ul class="list-disc pl-5 space-y-0.5">
                    @foreach ($warnings as $warn)
                        <li>{{ is_array($warn) ? ($warn['message'] ?? '') : (string) $warn }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($pbDetected !== [])
            <div class="rounded-md {{ $updateMode === 'text_replacements' || $updateMode === 'rollback' ? 'bg-blue-50 text-blue-800 dark:bg-blue-950/40 dark:text-blue-200' : 'bg-red-50 text-red-800 dark:bg-red-950/40 dark:text-red-200' }} p-3">
                <strong>PageBuilder Markup Detected:</strong>
                Magento PageBuilder or CMS containers were detected on [{{ implode(', ', $pbDetected) }}].
                @if ($updateMode === 'text_replacements')
                    Safe targeted visible-text replacement leaves PageBuilder layouts and attributes untouched.
                @elseif ($updateMode === 'rollback')
                    Rollback restores the captured original PageBuilder source bytes verified free of executable hazards.
                @else
                    Plain full-field replacement is blocked to protect PageBuilder layout structure.
                @endif
            </div>
        @endif

        @if ($dynamicDetected !== [])
            <div class="rounded-md bg-blue-50 p-3 text-blue-800 dark:bg-blue-950/40 dark:text-blue-200">
                <strong>Customer Dynamic Variation HTML/CSS Preserved:</strong>
                Dynamic variation blocks were detected on [{{ implode(', ', $dynamicDetected) }}] and preserved intact outside targeted visible-text edits.
            </div>
        @endif

        @if ($existingLegacyIssues !== [])
            <div class="rounded-md bg-gray-50 p-3 text-gray-700 dark:bg-gray-800/70 dark:text-gray-200 space-y-1">
                <div class="font-semibold">Existing Legacy Content Notes (Non-Blocking for Targeted Patches)</div>
                <ul class="list-disc pl-5 space-y-0.5 text-xs">
                    @foreach ($existingLegacyIssues as $leg)
                        <li>{{ is_array($leg) ? ($leg['message'] ?? '') : (string) $leg }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($transformationsDisclosed !== [])
            <div class="rounded-md bg-amber-50 p-3 text-amber-900 dark:bg-amber-950/40 dark:text-amber-200 space-y-1">
                <div class="font-semibold">HTML Normalization / Content Transformations Disclosed</div>
                <ul class="list-disc pl-5 space-y-0.5 text-xs">
                    @foreach ($transformationsDisclosed as $tx)
                        <li>{{ is_array($tx) ? ($tx['detail'] ?? ($tx['type'] ?? '')) : (string) $tx }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($textDiffSummary !== [])
            <div class="rounded-md border border-primary-200 bg-primary-50/40 p-3 dark:border-primary-900 dark:bg-primary-950/20 space-y-2">
                <div class="font-semibold text-primary-900 dark:text-primary-200">Targeted Text Patch Hunks</div>
                @foreach ($textDiffSummary as $td)
                    <div class="text-xs space-y-1">
                        <div>
                            <span class="font-semibold">{{ $td['field'] ?? '' }}</span>
                            ({{ $td['matched_count'] ?? 1 }} occurrence(s), mode: <code>{{ $td['occurrence_mode'] ?? 'single' }}</code>, outside bytes exact: <strong>{{ ! empty($td['outside_bytes_preserved_exact']) ? 'Yes' : 'No' }}</strong>):
                            <code>{{ $td['find'] ?? '' }}</code> &rarr; <code>{{ $td['replace'] ?? '' }}</code>
                        </div>
                        @foreach ((array) ($td['hunks'] ?? []) as $hk)
                            <div class="rounded bg-white/80 dark:bg-gray-900/70 p-2 border border-gray-200 dark:border-gray-700">
                                <div class="text-[11px] text-gray-500">Container: <code>{{ $hk['container'] ?? 'root' }}</code> (byte {{ $hk['byte_offset'] ?? 0 }})</div>
                                <div class="text-red-700 dark:text-red-300">- {{ $hk['before_snippet'] ?? '' }}</div>
                                <div class="text-green-700 dark:text-green-300">+ {{ $hk['after_snippet'] ?? '' }}</div>
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        @endif

        @if ($proposal->status === \App\Models\McpContentProposal::STATUS_APPROVED && ! $clientWritesActive)
            <div class="rounded-md bg-blue-50 p-3 text-blue-800 dark:bg-blue-950/40 dark:text-blue-200">
                <strong>Proposal Approved — Magento Publication Disabled:</strong> This proposal is approved and locked, and will remain safely queued in Forge until Magento write publication is explicitly enabled.
            </div>
        @endif

        @if (! empty($scopeSnapshot['attribute_scopes']))
            <div class="text-xs text-gray-600 dark:text-gray-300 border-t border-gray-100 dark:border-gray-800 pt-2 space-y-2">
                <div>
                    <strong>Storefront Isolation Snapshot:</strong>
                    Target store <code>{{ $scopeSnapshot['store_code'] ?? $proposal->store_code }}</code>
                    &middot;
                    Attribute scope(s):
                    @foreach ((array) ($scopeSnapshot['attribute_scopes'] ?? []) as $attrCode => $attrScope)
                        <span class="inline-block rounded bg-gray-100 px-1.5 py-0.5 dark:bg-gray-800">{{ $attrCode }}={{ $attrScope }}</span>
                    @endforeach
                    @if (! empty($scopeSnapshot['sibling_store_views']))
                        &middot; Sibling storefronts: {{ implode(', ', (array) $scopeSnapshot['sibling_store_views']) }}
                    @endif
                </div>
                @if (array_key_exists('safe_for_store_view_write', $scopeSnapshot) && ! $scopeSnapshot['safe_for_store_view_write'])
                    <div class="rounded-md bg-amber-50 p-2.5 text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                        <strong>Storefront Scope Guard Active:</strong> Live publication is currently blocked by Forge because one or more target attributes do not have Store View EAV scope on this multi-storefront Magento instance.
                    </div>
                @endif
            </div>
        @endif

        @if (! empty($techCheck['proposed_tokens']) || ! empty($techCheck['dropped_existing_tokens']))
            <div class="text-xs text-gray-600 dark:text-gray-300 border-t border-gray-100 dark:border-gray-800 pt-2">
                <div><strong>Technical / Fitment Safeguard:</strong> Checked {{ count((array) ($techCheck['proposed_tokens'] ?? [])) }} technical token(s) against existing Magento attributes. {{ $techCheck['disclaimer'] ?? '' }}</div>
            </div>
        @endif
    </div>

    {{-- Side-by-Side Before & After Comparison --}}
    <div class="space-y-4">
        <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Original vs. Proposed Content ({{ count($changedFields) }} Field(s))
        </div>

        @foreach ($changedFields as $field)
            @php
                $isHtml = in_array($field, ['short_description', 'description'], true);
                $orig = $beforeValues[$field] ?? null;
                $prop = $proposedValues[$field] ?? null;
                $verifiedAfter = $afterValues[$field] ?? null;
                $wasOverridden = $field === 'name' || in_array($field, $storeCustomKeys, true);
                $inheritedGlobal = $globalBefore[$field] ?? null;
                $origText = is_scalar($orig) ? (string) $orig : '';
                $propText = is_scalar($prop) ? (string) $prop : '';
            @endphp

            <div class="rounded-lg border border-gray-200 bg-white overflow-hidden dark:border-gray-700 dark:bg-gray-900">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-2.5 dark:border-gray-700 dark:bg-gray-800">
                    <div class="font-semibold text-gray-900 dark:text-gray-100">
                        {{ $fieldLabels[$field] ?? $field }}
                        <span class="ml-1 text-xs font-normal text-gray-500">({{ $field }})</span>
                    </div>
                    <div class="flex items-center gap-3 text-xs text-gray-500 dark:text-gray-400">
                        @if ($field !== 'name')
                            <span class="rounded bg-gray-200 px-2 py-0.5 text-gray-700 dark:bg-gray-700 dark:text-gray-200">
                                {{ $wasOverridden ? 'Storefront Override' : 'Inherits Global Default' }}
                            </span>
                        @endif
                        <span>Before: {{ mb_strlen($origText) }} chars &rarr; Proposed: {{ mb_strlen($propText) }} chars</span>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 divide-y md:divide-y-0 md:divide-x divide-gray-200 dark:divide-gray-700">
                    {{-- Current Storefront Content --}}
                    <div class="p-4 space-y-2">
                        <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            Current Storefront Value
                        </div>
                        @if ($origText === '')
                            <div class="italic text-gray-400">
                                {{ (! $wasOverridden && is_string($inheritedGlobal) && $inheritedGlobal !== '') ? 'Unset on storefront (inherits global value)' : 'Empty / Not Set' }}
                            </div>
                        @elseif ($isHtml)
                            <div class="prose prose-sm max-w-none rounded border border-gray-100 bg-gray-50 p-3 dark:border-gray-800 dark:bg-gray-950 dark:prose-invert">
                                {!! $sanitizer->renderSafePreviewHtml($origText) !!}
                            </div>
                            <details class="text-xs text-gray-500">
                                <summary class="cursor-pointer hover:text-gray-700">View Raw HTML Source</summary>
                                <pre class="mt-1 overflow-x-auto whitespace-pre-wrap rounded bg-gray-100 p-2 text-xs dark:bg-gray-800">{{ $origText }}</pre>
                            </details>
                        @else
                            <div class="rounded border border-gray-100 bg-gray-50 p-3 text-gray-800 dark:border-gray-800 dark:bg-gray-950 dark:text-gray-200">
                                {{ $origText }}
                            </div>
                        @endif
                    </div>

                    {{-- Proposed Content --}}
                    <div class="p-4 space-y-2">
                        <div class="text-xs font-semibold uppercase tracking-wide text-primary-600 dark:text-primary-400">
                            {{ $proposal->proposal_type === \App\Models\McpContentProposal::TYPE_ROLLBACK ? 'Rollback Target Value' : 'Proposed Content' }}
                        </div>
                        @if ($prop === null)
                            <div class="italic text-gray-500">Null (restore storefront inheritance from global default)</div>
                        @elseif ($propText === '')
                            <div class="italic text-gray-400">Empty string</div>
                        @elseif ($isHtml)
                            <div class="prose prose-sm max-w-none rounded border border-primary-100 bg-primary-50/30 p-3 dark:border-primary-900 dark:bg-primary-950/20 dark:prose-invert">
                                {!! $sanitizer->renderSafePreviewHtml($propText) !!}
                            </div>
                            <details class="text-xs text-gray-500">
                                <summary class="cursor-pointer hover:text-gray-700">View Raw HTML Source</summary>
                                <pre class="mt-1 overflow-x-auto whitespace-pre-wrap rounded bg-gray-100 p-2 text-xs dark:bg-gray-800">{{ $propText }}</pre>
                            </details>
                        @else
                            <div class="rounded border border-primary-100 bg-primary-50/30 p-3 text-gray-900 dark:border-primary-900 dark:bg-primary-950/20 dark:text-gray-100">
                                {{ $propText }}
                            </div>
                        @endif

                        @if ($verifiedAfter !== null)
                            <div class="mt-2 rounded bg-green-50 px-2.5 py-1.5 text-xs text-green-800 dark:bg-green-950/40 dark:text-green-200">
                                <strong>Verified Live in Magento:</strong> {{ $isHtml ? mb_strlen((string) $verifiedAfter) . ' chars saved' : (string) $verifiedAfter }}
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    {{-- Chronological Change & Audit History --}}
    <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900 space-y-2">
        <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Change History &amp; Audit Trail
        </div>
        @if ($events === [])
            <div class="text-gray-500">No history events recorded yet.</div>
        @else
            <div class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($events as $event)
                    <div class="py-2 flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ $event['summary'] ?? ($event['event'] ?? '') }}</span>
                            @if (! empty($event['actor_name']))
                                <span class="text-xs text-gray-500">by {{ $event['actor_name'] }}</span>
                            @endif
                        </div>
                        <span class="text-xs text-gray-400">{{ $event['at'] ?? '' }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
