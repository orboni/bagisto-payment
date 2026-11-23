<?php

namespace Orboni\Bagisto;

/**
 * The currencies Orboni prices in, with the decimals its amounts carry.
 */
class Currencies
{
    public const DECIMALS = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** The least Orboni takes: $1. */
    public const MIN_USD_CENTS = 100;

    public static function supports(string $currency): bool
    {
        return isset(self::DECIMALS[strtoupper($currency)]);
    }

    public static function decimals(string $currency): int
    {
        return self::DECIMALS[strtoupper($currency)] ?? 2;
    }

    /** 25.98 USD → 2598; 1500 JPY → 1500. */
    public static function minor(float|string $amount, string $currency): int
    {
        return (int) round((float) $amount * (10 ** self::decimals($currency)));
    }

    public static function format(int $amount, string $currency): string
    {
        $decimals = self::decimals($currency);

        return number_format($amount / (10 ** $decimals), $decimals, '.', '').' '.strtoupper($currency);
    }

    /**
     * A session's amount field ("25.98", Orboni writes it with the currency's
     * decimals) with its currency.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money(array $session, string $field): string
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), self::decimals($currency), '.', '').' '.$currency;
    }
}
