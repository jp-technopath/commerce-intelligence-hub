<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class CommerceCurrency
{
    /** @var array<int, string> */
    private static array $clientCurrencyCache = [];

    public static function clearCache(): void
    {
        self::$clientCurrencyCache = [];
    }

    public static function resolveForClient(?int $clientId, ?array $evidence = null): string
    {
        if (! empty($evidence['currency']) && is_string($evidence['currency'])) {
            return strtoupper(trim($evidence['currency']));
        }

        if (! $clientId) {
            return 'USD';
        }

        if (isset(self::$clientCurrencyCache[$clientId])) {
            return self::$clientCurrencyCache[$clientId];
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

        self::$clientCurrencyCache[$clientId] = $resolved;

        return $resolved;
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
