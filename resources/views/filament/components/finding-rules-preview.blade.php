@props([
    'preview'          => [],
    'config'           => null,
    'detectorStatuses' => [],
])

<div class="space-y-6 text-sm text-gray-800 dark:text-gray-200">
    @if(! empty($detectorStatuses))
        <div class="space-y-2">
            <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                Detector Execution &amp; Scheduling Status
            </div>
            <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
                <table class="min-w-full divide-y divide-gray-200 text-xs dark:divide-gray-800">
                    <thead class="bg-gray-50 text-left font-semibold text-gray-600 dark:bg-gray-950/60 dark:text-gray-300">
                        <tr>
                            <th class="px-3 py-2">Detector</th>
                            <th class="px-3 py-2">Enabled</th>
                            <th class="px-3 py-2">Freq</th>
                            <th class="px-3 py-2">Last Run</th>
                            <th class="px-3 py-2">Status / Skip or Error</th>
                            <th class="px-3 py-2">Next Due</th>
                            <th class="px-3 py-2 text-right">Qual / Supp / New / Active</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach($detectorStatuses as $row)
                            @php
                                $statusVal = $row['last_status'] ?? 'not_yet_recorded';
                                $statusBadge = match($statusVal) {
                                    'success' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400',
                                    'skipped' => 'bg-amber-50 text-amber-700 dark:bg-amber-950/60 dark:text-amber-400',
                                    'failed'  => 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-400',
                                    default   => 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400',
                                };
                            @endphp
                            <tr>
                                <td class="px-3 py-2">
                                    <div class="font-medium text-gray-900 dark:text-white">{{ $row['name'] ?? $row['detector_key'] }}</div>
                                    <div class="font-mono text-[11px] text-gray-500 dark:text-gray-400">{{ $row['detector_key'] }}</div>
                                </td>
                                <td class="px-3 py-2">
                                    @if(! empty($row['enabled']))
                                        <span class="inline-flex rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">Yes</span>
                                    @else
                                        <span class="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-gray-600 dark:bg-gray-800 dark:text-gray-400">No</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 capitalize">{{ $row['evaluation_frequency'] ?? 'daily' }}</td>
                                <td class="px-3 py-2 font-mono text-[11px]">
                                    {{ ! empty($row['last_run_at']) ? \Illuminate\Support\Carbon::parse($row['last_run_at'])->utc()->format('Y-m-d H:i') . ' UTC' : 'Never' }}
                                    @if(! empty($row['last_execution_mode']))
                                        <span class="text-gray-400">({{ $row['last_execution_mode'] }})</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $statusBadge }}">
                                        {{ $statusVal }}
                                    </span>
                                    @if(! empty($row['skip_or_error_reason']))
                                        <div class="mt-0.5 max-w-xs truncate text-[11px] text-gray-500 dark:text-gray-400" title="{{ $row['skip_or_error_reason'] }}">
                                            {{ $row['skip_or_error_reason'] }}
                                        </div>
                                    @endif
                                </td>
                                <td class="px-3 py-2 font-mono text-[11px]">
                                    {{ ! empty($row['next_due_at']) ? \Illuminate\Support\Carbon::parse($row['next_due_at'])->utc()->format('Y-m-d H:i') . ' UTC' : '—' }}
                                </td>
                                <td class="px-3 py-2 text-right font-mono text-[11px]">
                                    {{ (int) ($row['qualifying_count'] ?? 0) }} /
                                    {{ (int) ($row['suppressed_count'] ?? 0) }} /
                                    {{ (int) ($row['persisted_count'] ?? 0) }} /
                                    <span class="font-semibold">{{ (int) ($row['active_findings_count'] ?? 0) }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="space-y-2">
        <div class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Client Custom JSON Finding Rules
        </div>
        @if(empty($preview))
            <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 text-center text-gray-500 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-400">
                No custom JSON finding rules currently active. Built-in Stage 2 &amp; Opportunity detectors govern automated monitoring.
            </div>
        @else
            <div class="space-y-3">
                @foreach($preview as $item)
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs dark:border-gray-800 dark:bg-gray-900">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-2 dark:border-gray-800">
                            <div class="font-bold text-gray-900 dark:text-white">
                                {{ $item['name'] }}
                            </div>
                            <div class="flex items-center gap-2">
                                @if($item['enabled'])
                                    <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                                        Enabled
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600 dark:bg-gray-800 dark:text-gray-400">
                                        Disabled
                                    </span>
                                @endif

                                @php
                                    $sev = strtolower($item['severity']);
                                    $sevColor = match($sev) {
                                        'critical' => 'bg-rose-50 text-rose-700 dark:bg-rose-950/60 dark:text-rose-400',
                                        'high'     => 'bg-amber-50 text-amber-700 dark:bg-amber-950/60 dark:text-amber-400',
                                        'medium'   => 'bg-blue-50 text-blue-700 dark:bg-blue-950/60 dark:text-blue-400',
                                        default    => 'bg-gray-50 text-gray-700 dark:bg-gray-800 dark:text-gray-400',
                                    };
                                @endphp
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold {{ $sevColor }}">
                                    {{ $item['severity'] }}
                                </span>
                            </div>
                        </div>

                        <div class="mt-3 space-y-1 text-xs text-gray-600 dark:text-gray-300">
                            {!! nl2br(e($item['plain_english'])) !!}
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
