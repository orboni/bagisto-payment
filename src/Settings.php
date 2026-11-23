<?php

namespace Orboni\Bagisto;

use Orboni\OrboniClient;

/**
 * The method's settings as the store saved them, and the Orboni client made
 * from them.
 */
class Settings
{
    public const VERSION = '1.0.0';

    public const SECRET_KEY = '/^sk_(live|test)_[A-Za-z0-9]+$/';

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    public const SESSION_ID = '/^cs_(live|test)_[A-Za-z0-9]+$/';

    public static function get(string $field): mixed
    {
        return core()->getConfigData('sales.payment_methods.orboni.'.$field);
    }

    /** The saved secret key, or '' while there is none (or it is not one). */
    public static function secretKey(): string
    {
        $key = trim((string) self::get('secret_key'));

        return preg_match(self::SECRET_KEY, $key) === 1 ? $key : '';
    }

    public static function webhookSecret(): string
    {
        $secret = trim((string) self::get('webhook_secret'));

        return preg_match(self::WEBHOOK_SECRET, $secret) === 1 ? $secret : '';
    }

    /** Hours an order stays Pending Payment after its payment page ran out unpaid; 0 keeps it. */
    public static function unpaidHours(): int
    {
        $hours = self::get('unpaid_hours');

        return is_numeric($hours) ? max(0, min(720, (int) $hours)) : 24;
    }

    /**
     * This store among others on the same Orboni project: in every session's
     * metadata, so a webhook for another store's session is left alone. Made
     * from the app's key, never shown.
     */
    public static function siteKey(): string
    {
        return substr(hash_hmac('sha256', 'orboni-bagisto-site', (string) config('app.key')), 0, 24);
    }

    public static function client(?string $secret = null): OrboniClient
    {
        // Another Orboni only for trying the package out (ORBONI_API_URL in the environment or .env).
        $base = $_SERVER['ORBONI_API_URL'] ?? $_ENV['ORBONI_API_URL'] ?? getenv('ORBONI_API_URL');
        $config = is_string($base) && $base !== '' ? ['base_url' => rtrim($base, '/').(str_ends_with(rtrim($base, '/'), '/v1') ? '' : '/v1')] : [];

        return new OrboniClient($secret ?? self::secretKey(), $config);
    }
}
