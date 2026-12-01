<?php

namespace Orboni\Bagisto\Payment;

use Illuminate\Support\Facades\Storage;
use Orboni\Bagisto\Currencies;
use Orboni\Bagisto\Http\Controllers\OrboniController;
use Orboni\Bagisto\Settings;
use Webkul\Payment\Payment\Payment;

/**
 * Crypto through Orboni at Bagisto's checkout: offered on Bagisto 2.5.1 and
 * later, once a secret key is saved and while the cart is in a currency
 * Orboni prices in. Placing the order
 * goes to {@see OrboniController::redirect()},
 * which makes the order and sends the buyer to Orboni's payment page.
 */
class Orboni extends Payment
{
    /** @var string */
    protected $code = 'orboni';

    public function getRedirectUrl()
    {
        return route('orboni.redirect');
    }

    public function isAvailable()
    {
        if (! parent::isAvailable() || ! Settings::supported() || Settings::secretKey() === '') {
            return false;
        }

        $cart = $this->getCart();

        return ! $cart || Currencies::supports((string) $cart->cart_currency_code);
    }

    public function getTitle()
    {
        return $this->ownOrTranslated('title');
    }

    public function getDescription()
    {
        return $this->ownOrTranslated('description');
    }

    /**
     * The store's own wording when it wrote one; otherwise the package's, in
     * the buyer's language. The English default of Config/payment-methods.php
     * (which a settings page saved untouched also stores) counts as none.
     */
    private function ownOrTranslated(string $field): string
    {
        $saved = trim((string) $this->getConfigData($field));

        return $saved === '' || $saved === config("payment_methods.{$this->code}.{$field}")
            ? trans("orboni::app.{$field}")
            : $saved;
    }

    public function getImage()
    {
        $image = $this->getConfigData('image');

        return $image ? Storage::url($image) : route('orboni.icon');
    }
}
