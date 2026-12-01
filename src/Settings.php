<?php

namespace Orboni\Bagisto;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Orboni\OrboniClient;
use Webkul\Checkout\Cart;

/**
 * The method's settings as the store saved them, and the Orboni client made
 * from them.
 */
class Settings
{
    public const VERSION = '1.0.2';

    /** The first Bagisto with what {@see self::supported()} asks for. */
    public const BAGISTO_MIN = '2.5.1';

    public const SECRET_KEY = '/^sk_(live|test)_[A-Za-z0-9]+$/';

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    public const SESSION_ID = '/^cs_(live|test)_[A-Za-z0-9]+$/';

    public static function get(string $field): mixed
    {
        return core()->getConfigData('sales.payment_methods.orboni.'.$field);
    }

    /** Whether this Bagisto has the cart's sign-in rule and the Buy Now carts the checkout needs (2.5.0 has neither). */
    public static function supported(): bool
    {
        return method_exists(Cart::class, 'requiresSignInToCheckout') && method_exists(Cart::class, 'buyNowToken');
    }

    /** The saved secret key, or '' while there is none (or it is not one). */
    public static function secretKey(): string
    {
        return self::secret('secret_key', self::SECRET_KEY);
    }

    public static function webhookSecret(): string
    {
        return self::secret('webhook_secret', self::WEBHOOK_SECRET);
    }

    /**
     * Kept encrypted with the app's key; version 1.0.0 saved it as it was,
     * and such a value still works. One encrypted with a key the app no
     * longer has reads as none, so the settings ask for it again.
     */
    protected static function secret(string $field, string $pattern): string
    {
        $value = trim((string) self::get($field));
        if ($value !== '' && preg_match($pattern, $value) !== 1) {
            try {
                $value = Crypt::decryptString($value);
            } catch (DecryptException) {
                return '';
            }
        }

        return preg_match($pattern, $value) === 1 ? $value : '';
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

    public static function client(): OrboniClient
    {
        return app(OrboniClient::class);
    }

    /** What the container makes for {@see self::client()}. */
    public static function makeClient(): OrboniClient
    {
        // Another Orboni only for trying the package out (ORBONI_API_URL in the environment or .env).
        $base = $_SERVER['ORBONI_API_URL'] ?? $_ENV['ORBONI_API_URL'] ?? getenv('ORBONI_API_URL');
        $config = is_string($base) && $base !== '' ? ['base_url' => rtrim($base, '/').(str_ends_with(rtrim($base, '/'), '/v1') ? '' : '/v1')] : [];

        return new OrboniClient(self::secretKey(), $config);
    }
}
