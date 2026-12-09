<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class CommerceCurrency
{
    /** @var array<int, string> */
    protected array $clientCurrencyCache = [];

    public function flushCache(): void
    {
        $this->clientCurrencyCache = [];
    }

    public static function clearCache(): void
    {
        if (app()->bound(self::class)) {
            app(self::class)->flushCache();
        }
    }

    /**
     * Batch-preload latest non-empty currencies for multiple clients in a single query.
     *
     * @param  array<int, int|string>  $clientIds
     */
    public static function preloadForClients(array $clientIds): void
    {
        app(self::class)->preload($clientIds);
    }

    /**
     * @param  array<int, int|string>  $clientIds
     */
    public function preload(array $clientIds): void
    {
        $missing = [];
        foreach ($clientIds as $cid) {
            $id = (int) $cid;
            if ($id > 0 && ! isset($this->clientCurrencyCache[$id])) {
                $missing[$id] = true;
            }
        }

        if (empty($missing)) {
            return;
        }

        $targetIds = array_keys($missing);

        try {
            $latestIds = DB::table('commerce_orders')
                ->whereIn('client_id', $targetIds)
                ->whereNotNull('currency')
                ->where('currency', '!=', '')
                ->groupBy('client_id')
                ->selectRaw('MAX(id) as max_id')
                ->pluck('max_id')
                ->filter()
                ->all();

            $rows = empty($latestIds)
                ? collect()
                : DB::table('commerce_orders')
                    ->whereIn('id', $latestIds)
                    ->get(['client_id', 'currency']);

            foreach ($rows as $row) {
                $cid = (int) $row->client_id;
                $curr = trim((string) ($row->currency ?? ''));
                $this->clientCurrencyCache[$cid] = $curr !== '' ? strtoupper($curr) : 'USD';
            }
        } catch (\Throwable) {
            // Fall through to default USD for unresolved clients
        }

        foreach ($targetIds as $id) {
            if (! isset($this->clientCurrencyCache[$id])) {
                $this->clientCurrencyCache[$id] = 'USD';
            }
        }
    }

    public static function resolveForClient(?int $clientId, ?array $evidence = null): string
    {
        return app(self::class)->resolve($clientId, $evidence);
    }

    public function resolve(?int $clientId, ?array $evidence = null): string
    {
        if (! empty($evidence['currency']) && is_string($evidence['currency'])) {
            return strtoupper(trim($evidence['currency']));
        }

        if (! $clientId) {
            return 'USD';
        }

        if (isset($this->clientCurrencyCache[$clientId])) {
            return $this->clientCurrencyCache[$clientId];
        }

        $currency = null;
        try {
            $currency = DB::table('commerce_orders')
                ->where('client_id', $clientId)
                ->whereNotNull('currency')
                ->where('currency', '!=', '')
                ->orderByDesc('id')
                ->value('currency');
        } catch (\Throwable) {
            $currency = null;
        }

        $resolved = is_string($currency) && trim($currency) !== ''
            ? strtoupper(trim($currency))
            : 'USD';

        return $this->clientCurrencyCache[$clientId] = $resolved;
    }

    public static function symbol(string $currency = 'USD'): string
    {
        return match (strtoupper(trim($currency))) {
            'EUR' => '€',
            'GBP' => '£',
            'CAD' => 'CA$',
            default => '$',
        };
    }

    public static function format(float $amount, string $currency = 'USD', int $decimals = 2): string
    {
        $sym = self::symbol($currency);
        $prefix = $amount < 0 ? '-' : '';

        return $prefix . $sym . number_format(abs($amount), $decimals);
    }

    public static function formatExecutive(float $amount, string $currency = 'USD'): string
    {
        return abs($amount) >= 1000
            ? self::format(round($amount), $currency, 0)
            : self::format($amount, $currency, 2);
    }

    public static function formatCompact(float $amount, string $currency = 'USD'): string
    {
        $sym = self::symbol($currency);
        if (abs($amount) >= 10000) {
            $prefix = $amount < 0 ? '-' : '';

            return $prefix . $sym . number_format(round(abs($amount) / 1000), 0) . 'K';
        }

        return self::formatExecutive($amount, $currency);
    }
}
