<?php

declare(strict_types=1);

namespace App\Jobs\Diagnostics;

use App\Filament\Resources\FindingResource\Pages\ListFindings;
use App\Filament\Resources\FindingResource\Pages\ViewFinding;
use App\Filament\Widgets\BusinessInitiativesOverviewWidget;
use App\Models\Client;
use App\Models\Finding;
use App\Models\User;
use App\Services\Intelligence\AccountFindingIdentityAcceptanceValidator;
use App\Services\Intelligence\CanonicalCustomerIdentityDisplayService;
use App\Services\Intelligence\DataQualification\FindingFreshnessService;
use App\Services\Intelligence\FindingDashboardCacheService;
use App\Services\Intelligence\InitiativeAggregationService;
use App\Services\Metrics\OrderQualificationPolicy;
use App\Services\Metrics\OrderQualificationResult;
use App\Services\Security\ClientScopeContext;
use App\Support\CommerceCurrency;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/**
 * 100% read-only, PHPUnit-free production deployment performance & acceptance verification job.
 * Measures real Cloud VPC server-side Cold & Warm latency across all 9 dashboard/workflow surfaces
 * and records strictly non-PII diagnostics under Cache::put(self::CACHE_KEY).
 */
class VerifyFindingsProductionPerformanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 240;

    public const CACHE_KEY = 'forge:findings_perf_deploy_audit';

    public function __construct(
        public readonly string $auditId
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $admin = User::query()->where('is_admin', true)->orderBy('id')->first()
            ?? User::query()->orderBy('id')->first();

        if (! $admin instanceof User) {
            throw new \RuntimeException('No administrative user available to run VerifyFindingsProductionPerformanceJob.');
        }

        Auth::setUser($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();

        // Measure 5x SELECT 1 intra-environment DB round-trip latency
        $rtts = [];
        for ($i = 0; $i < 5; $i++) {
            $t0 = hrtime(true);
            DB::select('SELECT 1');
            $rtts[] = (hrtime(true) - $t0) / 1e6;
        }
        sort($rtts);
        $dbRttMedianMs = round($rtts[2], 3);
        $dbRttP95Ms = round($rtts[4], 3);

        // Verify schema indexes and migration record
        $migrationRecorded = DB::table('migrations')
            ->where('migration', '2026_12_09_000001_add_findings_dashboard_performance_indexes')
            ->exists();

        $expectedIndexes = [
            'commerce_orders'                     => ['idx_comm_orders_canon_valid_date', 'idx_comm_orders_hash_valid_date', 'idx_comm_orders_client_id_curr'],
            'commerce_customer_identity_mappings' => ['idx_cust_id_map_active_canon_val'],
            'sync_logs'                           => ['idx_sync_logs_integration_id_pk'],
            'findings'                            => ['idx_findings_client_status_pillar_prio'],
        ];

        $indexStatus = [];
        $driver = DB::connection()->getDriverName();
        foreach ($expectedIndexes as $table => $names) {
            if ($driver === 'mysql') {
                $existing = collect(DB::select("SHOW INDEX FROM `{$table}`"))
                    ->pluck('Key_name')
                    ->unique()
                    ->values()
                    ->all();
            } else {
                $existing = collect(DB::select("PRAGMA index_list('{$table}')"))
                    ->pluck('name')
                    ->values()
                    ->all();
            }
            foreach ($names as $idxName) {
                $indexStatus["{$table}.{$idxName}"] = in_array($idxName, $existing, true);
            }
        }

        $flushRequestState = static function (): void {
            CommerceCurrency::clearCache();
            CanonicalCustomerIdentityDisplayService::clearCache();
            app(FindingFreshnessService::class)->flushCache();
            app(InitiativeAggregationService::class)->flushRequestCache();
            app(FindingDashboardCacheService::class)->flushRequestMemo();
            DB::flushQueryLog();
        };

        $mountPage = static function (string $componentClass, array $params = [], array $query = []): array {
            $request = Request::create('/admin/findings', 'GET', $query);
            $request->setUserResolver(fn () => Auth::user());
            app()->instance('request', $request);
            Livewire::withQueryParams($query);

            $html = (string) Livewire::mount($componentClass, $params);
            preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
            $snapshot = isset($matches[1])
                ? json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true)
                : null;

            return [$html, is_array($snapshot) ? $snapshot : []];
        };

        $renderFullDashboard = static function (?int $clientId = null, ?string $pillar = null) use ($mountPage): array {
            $query = array_filter([
                'selectedClientId' => $clientId,
                'selectedPillar'   => $pillar,
            ], static fn ($v) => $v !== null);

            [$widgetHtml, $widgetSnap] = $mountPage(BusinessInitiativesOverviewWidget::class, $query, $query);
            [$listHtml, $listSnap] = $mountPage(ListFindings::class, $query, $query);

            Livewire::withQueryParams([]);

            return [
                'bytes'       => strlen($widgetHtml) + strlen($listHtml),
                'widget_snap' => $widgetSnap,
                'list_snap'   => $listSnap,
                'html'        => $widgetHtml . "\n" . $listHtml,
            ];
        };

        $measure = static function (string $label, int $iterations, callable $fn, ?callable $setupFn = null) use ($flushRequestState): array {
            $runs = [];
            $extraMeta = [];

            for ($i = 0; $i < $iterations; $i++) {
                $flushRequestState();
                $ctx = $setupFn ? $setupFn() : null;
                $flushRequestState();

                DB::flushQueryLog();
                DB::enableQueryLog();
                $t0 = hrtime(true);
                $res = $fn($ctx);
                $wallMs = (hrtime(true) - $t0) / 1e6;
                $queries = DB::getQueryLog();
                DB::disableQueryLog();

                $dbMs = array_sum(array_map(static fn ($q) => (float) ($q['time'] ?? 0.0), $queries));
                $bytes = is_array($res) ? (int) ($res['bytes'] ?? 0) : (int) $res;
                if (is_array($res) && ! empty($res['meta'])) {
                    $extraMeta = $res['meta'];
                }

                $analyticsPurchaseQueries = 0;
                foreach ($queries as $q) {
                    if (stripos((string) ($q['query'] ?? ''), 'analytics_purchase_events') !== false) {
                        $analyticsPurchaseQueries++;
                    }
                }

                $runs[] = [
                    'wall_ms'                    => round($wallMs, 2),
                    'db_ms'                      => round($dbMs, 2),
                    'php_cpu_ms'                 => round(max(0.0, $wallMs - $dbMs), 2),
                    'queries'                    => count($queries),
                    'payload_bytes'              => $bytes,
                    'peak_mem_mb'                => round(memory_get_peak_usage(true) / 1048576, 2),
                    'analytics_purchase_queries' => $analyticsPurchaseQueries,
                ];
            }

            $stats = static function (array $vals): array {
                sort($vals);
                $n = count($vals);
                $mid = $n % 2 === 1 ? $vals[intdiv($n, 2)] : ($vals[$n / 2 - 1] + $vals[$n / 2]) / 2;
                $p95Idx = (int) max(0, ceil(0.95 * $n) - 1);

                return [
                    'median' => round($mid, 2),
                    'p95'    => round($vals[$p95Idx], 2),
                ];
            };

            return [
                'scenario'                   => $label,
                'iterations'                 => $iterations,
                'queries'                    => $runs[0]['queries'],
                'payload_bytes'              => $runs[0]['payload_bytes'],
                'wall_ms'                    => $stats(array_column($runs, 'wall_ms')),
                'db_ms'                      => $stats(array_column($runs, 'db_ms')),
                'php_cpu_ms'                 => $stats(array_column($runs, 'php_cpu_ms')),
                'peak_mem_mb'                => max(array_column($runs, 'peak_mem_mb')),
                'analytics_purchase_queries' => max(array_column($runs, 'analytics_purchase_queries')),
                'meta'                       => $extraMeta,
            ];
        };

        $runScenarioSuite = static function (int $iterations) use ($measure, $renderFullDashboard, $mountPage): array {
            $out = [];

            $out['all_customers'] = $measure('All Customers Dashboard', $iterations, fn () => $renderFullDashboard(null, null)['bytes']);
            $out['goldkamp_5'] = $measure('GoldKamp (#5) Dashboard', $iterations, fn () => $renderFullDashboard(5, null)['bytes']);
            $out['cambro_1'] = $measure('Cambro (#1) Dashboard', $iterations, fn () => $renderFullDashboard(1, null)['bytes']);
            $out['transpart_2'] = $measure('Transpart (#2) Dashboard', $iterations, fn () => $renderFullDashboard(2, null)['bytes']);

            $out['customer_switch_gk'] = $measure(
                'Customer Switch -> GoldKamp (#5)',
                $iterations,
                function (array $ctx): int {
                    [$wSnap, $wEffects] = app('livewire')->update($ctx['widget_snap'], ['selectedClientId' => 5], []);
                    [$lSnap, $lEffects] = app('livewire')->update($ctx['list_snap'], [], [['method' => 'handleClientFilterChanged', 'params' => [5], 'path' => '']]);

                    return strlen((string) ($wEffects['html'] ?? '')) + strlen((string) ($lEffects['html'] ?? ''));
                },
                fn () => $renderFullDashboard(null, null)
            );

            $out['customer_switch_cambro'] = $measure(
                'Customer Switch -> Cambro (#1)',
                $iterations,
                function (array $ctx): int {
                    [$wSnap, $wEffects] = app('livewire')->update($ctx['widget_snap'], ['selectedClientId' => 1], []);
                    [$lSnap, $lEffects] = app('livewire')->update($ctx['list_snap'], [], [['method' => 'handleClientFilterChanged', 'params' => [1], 'path' => '']]);

                    return strlen((string) ($wEffects['html'] ?? '')) + strlen((string) ($lEffects['html'] ?? ''));
                },
                fn () => $renderFullDashboard(null, null)
            );

            $out['customer_switch_transpart'] = $measure(
                'Customer Switch -> Transpart (#2)',
                $iterations,
                function (array $ctx): int {
                    [$wSnap, $wEffects] = app('livewire')->update($ctx['widget_snap'], ['selectedClientId' => 2], []);
                    [$lSnap, $lEffects] = app('livewire')->update($ctx['list_snap'], [], [['method' => 'handleClientFilterChanged', 'params' => [2], 'path' => '']]);

                    return strlen((string) ($wEffects['html'] ?? '')) + strlen((string) ($lEffects['html'] ?? ''));
                },
                fn () => $renderFullDashboard(null, null)
            );

            $out['pillar_switch_growth'] = $measure(
                'Pillar Switch -> Growth Opportunity',
                $iterations,
                function (array $ctx): int {
                    [$wSnap, $wEffects] = app('livewire')->update($ctx['widget_snap'], ['selectedPillar' => 'growth_opportunity'], []);
                    [$lSnap, $lEffects] = app('livewire')->update($ctx['list_snap'], [], [['method' => 'handlePillarFilterChanged', 'params' => ['growth_opportunity'], 'path' => '']]);

                    return strlen((string) ($wEffects['html'] ?? '')) + strlen((string) ($lEffects['html'] ?? ''));
                },
                fn () => $renderFullDashboard(null, null)
            );

            $out['pillar_switch_risk'] = $measure(
                'Pillar Switch -> Business Risk',
                $iterations,
                function (array $ctx): int {
                    [$wSnap, $wEffects] = app('livewire')->update($ctx['widget_snap'], ['selectedPillar' => 'business_risk'], []);
                    [$lSnap, $lEffects] = app('livewire')->update($ctx['list_snap'], [], [['method' => 'handlePillarFilterChanged', 'params' => ['business_risk'], 'path' => '']]);

                    return strlen((string) ($wEffects['html'] ?? '')) + strlen((string) ($lEffects['html'] ?? ''));
                },
                fn () => $renderFullDashboard(null, null)
            );

            $out['pillar_switch_tech'] = $measure(
                'Pillar Switch -> Technical Health',
                $iterations,
                function (array $ctx): int {
                    [$wSnap, $wEffects] = app('livewire')->update($ctx['widget_snap'], ['selectedPillar' => 'technical_health'], []);
                    [$lSnap, $lEffects] = app('livewire')->update($ctx['list_snap'], [], [['method' => 'handlePillarFilterChanged', 'params' => ['technical_health'], 'path' => '']]);

                    return strlen((string) ($wEffects['html'] ?? '')) + strlen((string) ($lEffects['html'] ?? ''));
                },
                fn () => $renderFullDashboard(null, null)
            );

            $out['drilldown_gk_winback_p1'] = $measure(
                'Drill-Down GoldKamp Winback (P1)',
                $iterations,
                function (array $snap): int {
                    [$next, $effects] = app('livewire')->update($snap, [], [['method' => 'openDrillDown', 'params' => ['init_5_enterprise-winback-campaign'], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                fn () => $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 5], ['selectedClientId' => 5])[1]
            );

            $out['drilldown_gk_winback_p2'] = $measure(
                'Drill-Down GoldKamp Winback (P2)',
                $iterations,
                function (array $snap): int {
                    [$next, $effects] = app('livewire')->update($snap, [], [['method' => 'gotoDrillDownPage', 'params' => [2], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                function () use ($mountPage): array {
                    [, $snap] = $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 5], ['selectedClientId' => 5]);
                    [$openedSnap] = app('livewire')->update($snap, [], [['method' => 'openDrillDown', 'params' => ['init_5_enterprise-winback-campaign'], 'path' => '']]);

                    return $openedSnap;
                }
            );

            $out['drilldown_cambro_winback'] = $measure(
                'Drill-Down Cambro Winback',
                $iterations,
                function (array $snap): int {
                    [$next, $effects] = app('livewire')->update($snap, [], [['method' => 'openDrillDown', 'params' => ['init_1_enterprise-winback-campaign'], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                fn () => $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 1], ['selectedClientId' => 1])[1]
            );

            $out['drilldown_transpart_reorder'] = $measure(
                'Drill-Down Transpart Reorder',
                $iterations,
                function (array $snap): int {
                    [$next, $effects] = app('livewire')->update($snap, [], [['method' => 'openDrillDown', 'params' => ['init_2_consumable-reorder-capture'], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                fn () => $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 2], ['selectedClientId' => 2])[1]
            );

            $out['drilldown_gk_attribution'] = $measure(
                'Drill-Down GoldKamp Attribution',
                $iterations,
                function (array $snap): int {
                    [$next, $effects] = app('livewire')->update($snap, [], [['method' => 'openDrillDown', 'params' => ['init_5_revenue-channel-attribution'], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                fn () => $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 5], ['selectedClientId' => 5])[1]
            );

            $out['expand_finding_214'] = $measure(
                'Expand Finding #214 (Sonoco)',
                $iterations,
                function (array $snap): int {
                    [$next, $effects] = app('livewire')->update($snap, [], [['method' => 'toggleExpandFinding', 'params' => [214], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                function () use ($mountPage): array {
                    [, $snap] = $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 5], ['selectedClientId' => 5]);
                    [$openedSnap] = app('livewire')->update($snap, [], [['method' => 'openDrillDown', 'params' => ['init_5_enterprise-winback-campaign'], 'path' => '']]);

                    return $openedSnap;
                }
            );

            $out['table_search_sonoco'] = $measure(
                'Table Search (Sonoco)',
                $iterations,
                function (array $snap): int {
                    [$next, $effects] = app('livewire')->update($snap, ['tableSearch' => 'Sonoco'], []);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                fn () => $mountPage(ListFindings::class)[1]
            );

            $out['view_finding_214'] = $measure('ViewFinding #214 (Sonoco)', $iterations, fn () => strlen($mountPage(ViewFinding::class, ['record' => 214])[0]));
            $out['view_finding_320'] = $measure('ViewFinding #320 (Blendco Multi-Contact)', $iterations, fn () => strlen($mountPage(ViewFinding::class, ['record' => 320])[0]));
            $out['view_finding_183'] = $measure('ViewFinding #183 (Technical)', $iterations, fn () => strlen($mountPage(ViewFinding::class, ['record' => 183])[0]));

            // Read-only workflow modal opening benchmarks (open Audit, Assign, Resolve, Batch Approve without mutating DB)
            $gkWinbackSnapFn = function () use ($mountPage): array {
                [, $snap] = $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 5], ['selectedClientId' => 5]);
                [$openedSnap] = app('livewire')->update($snap, [], [['method' => 'openDrillDown', 'params' => ['init_5_enterprise-winback-campaign'], 'path' => '']]);

                return $openedSnap;
            };

            $out['modal_audit_214'] = $measure(
                'Modal: openAuditModal(#214)',
                $iterations,
                function (array $snap): int {
                    [, $effects] = app('livewire')->update($snap, [], [['method' => 'openAuditModal', 'params' => [214], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                $gkWinbackSnapFn
            );

            $out['modal_assign_214'] = $measure(
                'Modal: openAssignModal(#214)',
                $iterations,
                function (array $snap): int {
                    [, $effects] = app('livewire')->update($snap, [], [['method' => 'openAssignModal', 'params' => [214], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                $gkWinbackSnapFn
            );

            $out['modal_resolve_214'] = $measure(
                'Modal: openResolveModal(#214)',
                $iterations,
                function (array $snap): int {
                    [, $effects] = app('livewire')->update($snap, [], [['method' => 'openResolveModal', 'params' => [214], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                $gkWinbackSnapFn
            );

            $out['modal_batch_approve_gk'] = $measure(
                'Modal: openBatchApproveModal(GK Winback)',
                $iterations,
                function (array $snap): int {
                    [, $effects] = app('livewire')->update($snap, [], [['method' => 'openBatchApproveModal', 'params' => ['init_5_enterprise-winback-campaign'], 'path' => '']]);

                    return strlen((string) ($effects['html'] ?? ''));
                },
                fn () => $mountPage(BusinessInitiativesOverviewWidget::class, ['selectedClientId' => 5], ['selectedClientId' => 5])[1]
            );

            return $out;
        };

        // 1. Targeted Findings-only Cold Cache pass (never Cache::flush())
        app(FindingDashboardCacheService::class)->invalidateAll();
        $coldResults = $runScenarioSuite(1);

        // 2. Warm Cache pass (N=3 median & p95 across pre-warmed caches)
        $warmResults = $runScenarioSuite(3);

        // 3. Single-tenant invalidation isolation test (bump client 5 only, confirm client 1 stays warm!)
        $flushRequestState();
        $renderFullDashboard(1, null);
        $renderFullDashboard(5, null);
        app(FindingDashboardCacheService::class)->invalidateForClient(5);
        $cambroAfterGkBump = $measure('Cambro (#1) After GK (#5) Invalidation', 1, fn () => $renderFullDashboard(1, null)['bytes']);
        $gkColdAfterBump = $measure('GoldKamp (#5) Cold Immediately After Bump', 1, fn () => $renderFullDashboard(5, null)['bytes']);
        $gkWarmAfterRewarm = $measure('GoldKamp (#5) Warm After Re-Warm', 1, fn () => $renderFullDashboard(5, null)['bytes']);

        // 4. Non-PII Functional Acceptance Checks (no emails, customer names, or source order strings saved)
        $flushRequestState();
        $identityAcceptance = app(AccountFindingIdentityAcceptanceValidator::class)->validateOpenPortfolio();

        $currencyMap = [
            'client_1' => CommerceCurrency::resolveForClient(1),
            'client_2' => CommerceCurrency::resolveForClient(2),
            'client_5' => CommerceCurrency::resolveForClient(5),
        ];

        $sonocoFinding = Finding::with(['client', 'outcomes'])->find(214);
        $sonocoDisplay = $sonocoFinding ? app(CanonicalCustomerIdentityDisplayService::class)->resolveForFinding($sonocoFinding, $admin, false) : [];
        $sonocoWinbackMeta = $sonocoDisplay['winback_order_summary'] ?? [];

        $multiContactCounts = [];
        foreach ([317, 320, 322] as $mcId) {
            $mcFinding = Finding::find($mcId);
            if ($mcFinding) {
                $d = app(CanonicalCustomerIdentityDisplayService::class)->resolveForFinding($mcFinding, $admin, false);
                $multiContactCounts["finding_{$mcId}"] = count($d['historical_contacts'] ?? []);
            }
        }

        $unmeasuredNullPreserved = $sonocoFinding
            ? ($sonocoFinding->outcomes->isEmpty() ? $sonocoFinding->getMeasuredObservedPostActionRevenue() === null : true)
            : false;

        $gkWinbackSummary = app(InitiativeAggregationService::class)
            ->getInitiativeSummaries(Client::find(5), null, $admin)
            ->firstWhere('id', 'init_5_enterprise-winback-campaign');

        $payPalPolicyClient = new Client([
            'name'              => 'PayPal Policy Verification',
            'monitoring_config' => [
                'order_settings' => [
                    'eligible_statuses'               => ['complete', 'processing', 'confirmed'],
                    'settlement_unverified_workflows' => [
                        'enabled'          => true,
                        'payment_methods'  => ['paypal_express'],
                        'allowed_statuses' => ['complete', 'processing', 'confirmed', 'paid_in_full'],
                        'allowed_states'   => ['processing', 'complete'],
                    ],
                ],
            ],
        ]);
        $payPalPolicyResult = app(OrderQualificationPolicy::class)->evaluate([
            'created_at'          => '2026-12-01 12:00:00',
            'state'               => 'processing',
            'status'              => 'paid_in_full',
            'base_grand_total'    => 925.00,
            'base_total_invoiced' => 0.0,
            'base_total_paid'     => 0.0,
            'payment'             => [
                'method'                 => 'paypal_express',
                'base_amount_authorized' => 925.00,
            ],
            'items'               => [
                ['sku' => 'SKU-VERIFY', 'qty_ordered' => 1, 'qty_shipped' => 1],
            ],
        ], $payPalPolicyClient);

        $crossTenantBlocked = false;
        if ($sonocoFinding) {
            $unassignedUser = new User(['name' => 'NoAccessAuditUser', 'email' => 'noaccess@example.invalid', 'is_admin' => false]);
            $unassignedUser->id = -999999;
            try {
                ClientScopeContext::assertAuthorizedForClient((int) $sonocoFinding->client_id, $unassignedUser);
            } catch (AuthorizationException) {
                $crossTenantBlocked = true;
            }
        }

        $adobeTokensIntact = [
            'token_3' => Cache::has('adobe_token:3'),
            'token_7' => Cache::has('adobe_token:7'),
            'token_9' => Cache::has('adobe_token:9'),
        ];

        $payload = [
            'audit_id'          => $this->auditId,
            'verified_at'       => now()->toIso8601String(),
            'app_env'           => (string) config('app.env'),
            'app_url_host'      => parse_url((string) config('app.url'), PHP_URL_HOST),
            'cache_default'     => (string) config('cache.default'),
            'cache_prefix'      => (string) config('cache.prefix'),
            'migration_recorded'=> $migrationRecorded,
            'index_status'      => $indexStatus,
            'intra_vpc_db_rtt'  => [
                'median_ms' => $dbRttMedianMs,
                'p95_ms'    => $dbRttP95Ms,
            ],
            'cold_results'      => $coldResults,
            'warm_results'      => $warmResults,
            'tenant_isolation_cache' => [
                'cambro_after_gk_bump' => $cambroAfterGkBump,
                'gk_cold_after_bump'   => $gkColdAfterBump,
                'gk_warm_after_rewarm' => $gkWarmAfterRewarm,
            ],
            'acceptance'        => [
                'identity_acceptance_passed'       => (bool) ($identityAcceptance['passed'] ?? false),
                'identity_total_checked'           => (int) ($identityAcceptance['checked_count'] ?? 0),
                'identity_identified_count'        => (int) ($identityAcceptance['identified_count'] ?? 0),
                'identity_with_email_count'        => (int) ($identityAcceptance['with_email_count'] ?? 0),
                'identity_with_source_ref_count'   => (int) ($identityAcceptance['with_source_ref_count'] ?? 0),
                'identity_violations_count'        => count($identityAcceptance['violations'] ?? []),
                'currencies'                       => $currencyMap,
                'sonoco_method_d_version'          => $sonocoFinding?->evidence_json['detector_version'] ?? ($sonocoFinding?->metadata_json['detector_version'] ?? null),
                'sonoco_active_12m_spend'          => $sonocoWinbackMeta['pre_dormancy_12m_spend'] ?? null,
                'sonoco_active_12m_orders'         => $sonocoWinbackMeta['pre_dormancy_12m_orders'] ?? null,
                'gk_winback_benchmark'             => $gkWinbackSummary['primary_financial_value'] ?? null,
                'gk_relationship_prior_spend'      => $gkWinbackSummary['historical_relationship_value'] ?? null,
                'multi_contact_counts'             => $multiContactCounts,
                'unmeasured_outcome_null_preserved'=> $unmeasuredNullPreserved,
                'paypal_unverified_qualified'      => (bool) $payPalPolicyResult->isValid,
                'paypal_classification'            => $payPalPolicyResult->classification,
                'cross_tenant_blocked'             => $crossTenantBlocked,
                'zero_analytics_purchase_queries'  => ((int) ($coldResults['all_customers']['analytics_purchase_queries'] ?? 0) === 0)
                    && ((int) ($coldResults['drilldown_gk_attribution']['analytics_purchase_queries'] ?? 0) === 0),
                'adobe_tokens_intact'              => $adobeTokensIntact,
            ],
        ];

        Cache::put(self::CACHE_KEY, $payload, now()->addMinutes(30));

        Log::info('VerifyFindingsProductionPerformanceJob: production deployment verification complete', [
            'audit_id'                    => $this->auditId,
            'all_customers_warm_wall_ms'  => $warmResults['all_customers']['wall_ms']['median'] ?? null,
            'all_customers_warm_queries'  => $warmResults['all_customers']['queries'] ?? null,
            'identity_acceptance_passed'  => $payload['acceptance']['identity_acceptance_passed'],
        ]);
    }
}
