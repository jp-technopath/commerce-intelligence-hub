<?php

namespace App\Services\Intelligence;

use App\Models\BehavioralMetric;
use App\Models\Client;
use App\Models\CommerceMetric;
use App\Models\CommerceOrder;
use App\Models\EmailMarketingMetric;
use Carbon\Carbon;

class FindingMetricRegistry
{
    /**
     * Build date range boundaries inclusive of start and end of day.
     *
     * @return array{0: string, 1: string}
     */
    public static function dateRange(Carbon $from, Carbon $to): array
    {
        return [$from->copy()->startOfDay()->toDateTimeString(), $to->copy()->endOfDay()->toDateTimeString()];
    }

    /**
     * Get all registered metric definitions.
     *
     * @return array<string, array{label: string, source: string, type: string, resolver: callable, availability: callable}>
     */
    public static function getRegisteredMetrics(): array
    {
        return [
            // ─── GA4 Metrics ───────────────────────────────────────────────────
            'ga4.revenue' => [
                'label'        => 'GA4 Total Revenue',
                'source'       => 'ga4',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'ga4', CommerceMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'ga4')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('revenue');
                },
            ],
            'ga4.email_revenue' => [
                'label'        => 'GA4 Email Revenue',
                'source'       => 'ga4',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'ga4', CommerceMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    $metrics = CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'ga4')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->get();

                    $total = 0.0;
                    foreach ($metrics as $metric) {
                        $breakdown = $metric->source_breakdown_json ?? [];
                        $email = $breakdown['email'] ?? $breakdown['Email'] ?? null;
                        if ($email !== null) {
                            if (is_array($email)) {
                                $total += (float) ($email['revenue'] ?? 0.0);
                            } elseif (is_numeric($email)) {
                                $total += (float) $email;
                            }
                        }
                    }
                    return round($total, 2);
                },
            ],
            'ga4.sessions' => [
                'label'        => 'GA4 Sessions',
                'source'       => 'ga4',
                'type'         => 'number',
                'availability' => fn (Client $c) => self::hasSource($c, 'ga4', CommerceMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'ga4')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('sessions');
                },
            ],
            'ga4.users' => [
                'label'        => 'GA4 Active Users',
                'source'       => 'ga4',
                'type'         => 'number',
                'availability' => fn (Client $c) => self::hasSource($c, 'ga4', CommerceMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'ga4')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('active_users');
                },
            ],
            'ga4.conversion_rate' => [
                'label'        => 'GA4 Conversion Rate',
                'source'       => 'ga4',
                'type'         => 'percentage',
                'availability' => fn (Client $c) => self::hasSource($c, 'ga4', CommerceMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    $row = CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'ga4')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->selectRaw('COALESCE(SUM(sessions), 0) as s, COALESCE(SUM(orders), 0) as o')
                        ->first();

                    $sessions = (int) ($row->s ?? 0);
                    $orders   = (int) ($row->o ?? 0);

                    return $sessions > 0 ? round(($orders / $sessions) * 100, 2) : 0.0;
                },
            ],
            'ga4.aov' => [
                'label'        => 'GA4 Average Order Value',
                'source'       => 'ga4',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'ga4', CommerceMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    $row = CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'ga4')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->selectRaw('COALESCE(SUM(revenue), 0) as r, COALESCE(SUM(orders), 0) as o')
                        ->first();

                    $revenue = (float) ($row->r ?? 0);
                    $orders  = (int) ($row->o ?? 0);

                    return $orders > 0 ? round($revenue / $orders, 2) : 0.0;
                },
            ],

            // ─── Klaviyo Metrics ───────────────────────────────────────────────
            'klaviyo.attributed_revenue' => [
                'label'        => 'Klaviyo Attributed Revenue',
                'source'       => 'klaviyo',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'klaviyo', EmailMarketingMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) EmailMarketingMetric::where('client_id', $c->id)
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('revenue');
                },
            ],
            'klaviyo.campaign_revenue' => [
                'label'        => 'Klaviyo Campaign Revenue',
                'source'       => 'klaviyo',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'klaviyo', EmailMarketingMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) EmailMarketingMetric::where('client_id', $c->id)
                        ->where('type', 'campaign')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('revenue');
                },
            ],
            'klaviyo.flow_revenue' => [
                'label'        => 'Klaviyo Flow Revenue',
                'source'       => 'klaviyo',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'klaviyo', EmailMarketingMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) EmailMarketingMetric::where('client_id', $c->id)
                        ->where('type', 'flow')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('revenue');
                },
            ],

            // ─── Shopify Metrics ───────────────────────────────────────────────
            'shopify.revenue' => [
                'label'        => 'Shopify Total Revenue',
                'source'       => 'shopify',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'shopify', CommerceMetric::class) || strcasecmp($c->platform_type ?? '', 'shopify') === 0,
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'shopify')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('revenue');
                },
            ],
            'shopify.orders' => [
                'label'        => 'Shopify Total Orders',
                'source'       => 'shopify',
                'type'         => 'number',
                'availability' => fn (Client $c) => self::hasSource($c, 'shopify', CommerceMetric::class) || strcasecmp($c->platform_type ?? '', 'shopify') === 0,
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'shopify')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('orders');
                },
            ],
            'shopify.aov' => [
                'label'        => 'Shopify Average Order Value',
                'source'       => 'shopify',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'shopify', CommerceMetric::class) || strcasecmp($c->platform_type ?? '', 'shopify') === 0,
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    $row = CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'shopify')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->selectRaw('COALESCE(SUM(revenue), 0) as r, COALESCE(SUM(orders), 0) as o')
                        ->first();

                    $revenue = (float) ($row->r ?? 0);
                    $orders  = (int) ($row->o ?? 0);

                    return $orders > 0 ? round($revenue / $orders, 2) : 0.0;
                },
            ],

            // ─── Adobe Commerce Metrics ────────────────────────────────────────
            'adobe_commerce.revenue' => [
                'label'        => 'Adobe Commerce Total Revenue',
                'source'       => 'adobe_commerce',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'adobe_commerce', CommerceMetric::class) || strcasecmp($c->platform_type ?? '', 'adobe commerce') === 0,
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'adobe_commerce')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('revenue');
                },
            ],
            'adobe_commerce.orders' => [
                'label'        => 'Adobe Commerce Total Orders',
                'source'       => 'adobe_commerce',
                'type'         => 'number',
                'availability' => fn (Client $c) => self::hasSource($c, 'adobe_commerce', CommerceMetric::class) || strcasecmp($c->platform_type ?? '', 'adobe commerce') === 0,
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'adobe_commerce')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('orders');
                },
            ],
            'adobe_commerce.aov' => [
                'label'        => 'Adobe Commerce Average Order Value',
                'source'       => 'adobe_commerce',
                'type'         => 'currency',
                'availability' => fn (Client $c) => self::hasSource($c, 'adobe_commerce', CommerceMetric::class) || strcasecmp($c->platform_type ?? '', 'adobe commerce') === 0,
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    $row = CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'adobe_commerce')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->selectRaw('COALESCE(SUM(revenue), 0) as r, COALESCE(SUM(orders), 0) as o')
                        ->first();

                    $revenue = (float) ($row->r ?? 0);
                    $orders  = (int) ($row->o ?? 0);

                    return $orders > 0 ? round($revenue / $orders, 2) : 0.0;
                },
            ],

            // ─── Clarity Behavioral Metrics ─────────────────────────────────────
            'clarity.script_errors' => [
                'label'        => 'Clarity Script Errors',
                'source'       => 'clarity',
                'type'         => 'number',
                'unit'         => 'count',
                'aggregation'  => 'additive_sum',
                'supports_cumulative_pacing' => false,
                'supports_annualization'     => false,
                'availability' => fn (Client $c) => self::hasSource($c, 'clarity', BehavioralMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) BehavioralMetric::where('client_id', $c->id)
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('script_errors');
                },
            ],
            'clarity.traffic' => [
                'label'        => 'Clarity Sessions',
                'source'       => 'clarity',
                'type'         => 'number',
                'unit'         => 'count',
                'aggregation'  => 'additive_sum',
                'supports_cumulative_pacing' => false,
                'supports_annualization'     => false,
                'availability' => fn (Client $c) => self::hasSource($c, 'clarity', BehavioralMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) BehavioralMetric::where('client_id', $c->id)
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('traffic');
                },
            ],
            'clarity.friction_score' => [
                'label'        => 'Clarity Friction Score',
                'source'       => 'clarity',
                'type'         => 'number',
                'unit'         => 'percentage',
                'aggregation'  => 'non_additive_mean',
                'supports_cumulative_pacing' => false,
                'supports_annualization'     => false,
                'availability' => fn (Client $c) => self::hasSource($c, 'clarity', BehavioralMetric::class),
                'resolver'     => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) (BehavioralMetric::where('client_id', $c->id)
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->avg('friction_score') ?? 0.0);
                },
            ],

            // ─── Authoritative Qualified Commerce Order Ledger Metrics ──────────
            'commerce.qualified_net_revenue' => [
                'label'                      => 'Qualified Net Commerce Revenue',
                'source'                     => 'commerce_orders',
                'type'                       => 'currency',
                'unit'                       => 'currency',
                'aggregation'                => 'additive_sum',
                'supports_cumulative_pacing' => true,
                'supports_annualization'     => true,
                'availability'               => fn (Client $c) => self::hasQualifiedCommerceOrders($c),
                'resolver'                   => function (Client $c, Carbon $from, Carbon $to): float {
                    return round((float) CommerceOrder::where('client_id', $c->id)
                        ->where('is_valid', true)
                        ->whereBetween('order_date', [$from->copy()->utc(), $to->copy()->utc()])
                        ->sum('net_revenue'), 2);
                },
            ],
            'commerce.qualified_orders' => [
                'label'                      => 'Qualified Commercial Orders',
                'source'                     => 'commerce_orders',
                'type'                       => 'number',
                'unit'                       => 'count',
                'aggregation'                => 'additive_sum',
                'supports_cumulative_pacing' => true,
                'supports_annualization'     => true,
                'availability'               => fn (Client $c) => self::hasQualifiedCommerceOrders($c),
                'resolver'                   => function (Client $c, Carbon $from, Carbon $to): float {
                    return (float) CommerceOrder::where('client_id', $c->id)
                        ->where('is_valid', true)
                        ->whereBetween('order_date', [$from->copy()->utc(), $to->copy()->utc()])
                        ->count();
                },
            ],
            'commerce.qualified_aov' => [
                'label'                      => 'Qualified Average Order Value',
                'source'                     => 'commerce_orders',
                'type'                       => 'currency',
                'unit'                       => 'average_currency',
                'aggregation'                => 'ratio_from_components',
                'supports_cumulative_pacing' => false,
                'supports_annualization'     => false,
                'availability'               => fn (Client $c) => self::hasQualifiedCommerceOrders($c),
                'resolver'                   => function (Client $c, Carbon $from, Carbon $to): float {
                    $row = CommerceOrder::where('client_id', $c->id)
                        ->where('is_valid', true)
                        ->whereBetween('order_date', [$from->copy()->utc(), $to->copy()->utc()])
                        ->selectRaw('COALESCE(SUM(net_revenue), 0) as rev, COUNT(*) as cnt')
                        ->first();

                    $orders = (int) ($row->cnt ?? 0);
                    return $orders > 0 ? round(((float) ($row->rev ?? 0)) / $orders, 2) : 0.0;
                },
            ],

            // ─── Contractual ERP-Derived Attribution Metric (Strict Fail-Closed) ─
            'erp.internet_derived_net_revenue' => [
                'label'                      => 'ERP Internet-Derived Net Revenue',
                'source'                     => 'erp_attribution',
                'type'                       => 'currency',
                'unit'                       => 'currency',
                'aggregation'                => 'additive_sum',
                'supports_cumulative_pacing' => true,
                'supports_annualization'     => true,
                'availability'               => fn (Client $c) => $c->hasVerifiedErpAttributionIntegration(),
                'resolver'                   => function (Client $c, Carbon $from, Carbon $to): ?float {
                    if (! $c->hasVerifiedErpAttributionIntegration()) {
                        // Never substitute Magento commerce_orders or GA4 revenue for contractual ERP attribution
                        return null;
                    }

                    $sum = CommerceMetric::where('client_id', $c->id)
                        ->where('source', 'erp_attribution')
                        ->whereBetween('date', self::dateRange($from, $to))
                        ->sum('revenue');

                    return $sum !== null ? round((float) $sum, 2) : null;
                },
            ],
        ];
    }

    /**
     * Get available metrics for a specific client based on connected integrations and stored metric data.
     *
     * @return array<int, array{key: string, label: string, source: string, type: string}>
     */
    public static function getAvailableMetricsForClient(Client $client): array
    {
        $all = self::getRegisteredMetrics();
        $available = [];

        foreach ($all as $key => $meta) {
            $isAvail = ($meta['availability'])($client);
            if ($isAvail) {
                $sem = self::getMetricSemantics($key);
                $available[] = [
                    'key'                        => $key,
                    'label'                      => $meta['label'],
                    'source'                     => $meta['source'],
                    'type'                       => $meta['type'],
                    'unit'                       => $sem['unit'],
                    'aggregation'                => $sem['aggregation'],
                    'supports_cumulative_pacing' => $sem['supports_cumulative_pacing'],
                    'supports_annualization'     => $sem['supports_annualization'],
                ];
            }
        }

        return $available;
    }

    /**
     * Resolve explicit unit, aggregation semantics, and pacing/annualization eligibility for a metric.
     *
     * @return array{
     *   unit: string,
     *   aggregation: string,
     *   supports_cumulative_pacing: bool,
     *   supports_annualization: bool,
     *   source: string,
     *   label: string
     * }
     */
    public static function getMetricSemantics(string $key): array
    {
        $all = self::getRegisteredMetrics();
        $meta = $all[$key] ?? null;

        if (! $meta) {
            return [
                'unit'                       => 'unknown',
                'aggregation'                => 'unknown',
                'supports_cumulative_pacing' => false,
                'supports_annualization'     => false,
                'source'                     => 'unknown',
                'label'                      => $key,
            ];
        }

        $unit = $meta['unit'] ?? match (true) {
            str_ends_with($key, '.conversion_rate') => 'percentage',
            str_ends_with($key, '.aov')             => 'average_currency',
            ($meta['type'] ?? '') === 'currency'    => 'currency',
            default                                 => 'count',
        };

        $aggregation = $meta['aggregation'] ?? match ($unit) {
            'percentage', 'average_currency' => 'ratio_from_components',
            'currency', 'count'              => 'additive_sum',
            default                          => 'unknown',
        };

        $supportsPacing = $meta['supports_cumulative_pacing']
            ?? ($unit === 'currency' || $unit === 'count') && $aggregation === 'additive_sum';
        $supportsAnnualization = $meta['supports_annualization']
            ?? ($unit === 'currency' || $unit === 'count') && $aggregation === 'additive_sum';

        return [
            'unit'                       => $unit,
            'aggregation'                => $aggregation,
            'supports_cumulative_pacing' => (bool) $supportsPacing,
            'supports_annualization'     => (bool) $supportsAnnualization,
            'source'                     => (string) ($meta['source'] ?? 'unknown'),
            'label'                      => (string) ($meta['label'] ?? $key),
        ];
    }

    /**
     * Check if a metric key is registered.
     */
    public static function hasMetric(string $key): bool
    {
        return isset(self::getRegisteredMetrics()[$key]);
    }

    /**
     * Check if a metric is available and evaluable for a specific client.
     */
    public static function isMetricAvailableForClient(Client $client, string $key): bool
    {
        $all = self::getRegisteredMetrics();
        if (! isset($all[$key])) {
            return false;
        }

        return (bool) ($all[$key]['availability'])($client);
    }

    /**
     * Resolve a numeric metric value for a client over a given period.
     */
    public static function resolveMetric(Client $client, string $key, Carbon $from, Carbon $to): ?float
    {
        $all = self::getRegisteredMetrics();
        if (! isset($all[$key])) {
            return null;
        }

        $val = ($all[$key]['resolver'])($client, $from, $to);

        return $val === null ? null : (float) $val;
    }

    private static function hasQualifiedCommerceOrders(Client $client): bool
    {
        $activeIntegrations = array_map('strtolower', $client->getActiveIntegrationTypes());
        if (in_array('adobe_commerce', $activeIntegrations, true) || in_array('shopify', $activeIntegrations, true)) {
            return true;
        }

        return CommerceOrder::where('client_id', $client->id)->where('is_valid', true)->exists()
            || CommerceMetric::where('client_id', $client->id)->whereIn('source', ['adobe_commerce', 'shopify'])->exists();
    }

    /**
     * Helper to verify if client has an active integration or data records for a source.
     */
    private static function hasSource(Client $client, string $source, string $modelClass): bool
    {
        $activeIntegrations = $client->getActiveIntegrationTypes();
        if (in_array(strtolower($source), array_map('strtolower', $activeIntegrations), true)) {
            return true;
        }

        // Also check if records exist in database
        if ($modelClass === CommerceMetric::class) {
            return CommerceMetric::where('client_id', $client->id)->where('source', $source)->exists();
        }

        if ($modelClass === EmailMarketingMetric::class) {
            return EmailMarketingMetric::where('client_id', $client->id)->exists();
        }

        if ($modelClass === BehavioralMetric::class) {
            return BehavioralMetric::where('client_id', $client->id)->exists();
        }

        return false;
    }
}
