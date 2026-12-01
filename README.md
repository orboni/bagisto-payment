# Orboni for Bagisto

Crypto payments for [Bagisto](https://bagisto.com) through [Orboni](https://orboni.com): buyers pay with USDT, USDC, BTC, ETH and other coins on Orboni's payment page, and the money goes straight to your own wallets. Orboni never holds it.

- Bagisto 2.5.1 and later 2.5 releases (Laravel 13, PHP 8.4), tested on 2.5.1 and 2.5.2. Bagisto 2.5.0 lacks functions the checkout needs: there the settings say so, and Crypto is not offered. `composer.json` cannot ask for a Bagisto version, because in a store Bagisto is Composer's root package, which has none.
- Prices in USD, EUR, GBP and 34 other currencies; Orboni turns them into coins at the rate of the day.
- The order is marked paid by a signed webhook, when the buyer comes back to your store, or by the scheduled check, whichever comes first.
- In every language Bagisto comes in: Arabic, Bengali, Catalan, Chinese, Dutch, English, French, German, Hebrew, Hindi, Indonesian, Italian, Japanese, Persian, Polish, Portuguese (Brazil), Romanian, Russian, Sinhala, Spanish, Swahili, Turkish and Ukrainian. At checkout the method's name and description are in the buyer's language until you write your own in the settings (they are set per language there).

## Install

```bash
composer require orboni/bagisto-payment
php artisan migrate
php artisan optimize:clear
```

Laravel finds the package by itself. Then, in the admin:

1. Open **Configure → Sales → Payment Methods → Orboni (crypto)**.
2. Paste your **Secret key** from the Orboni dashboard (Developers → API keys): `sk_test_…` to try it, `sk_live_…` for real payments. Save. Crypto now shows at checkout.
3. In the Orboni dashboard, under **Developers → Webhooks**, add an endpoint with the **Webhook address** the settings show and the `checkout.session.*` events, and paste its signing secret (`whsec_…`) into **Webhook signing secret**. Save.
4. Make sure Laravel's scheduler runs (`* * * * * php artisan schedule:run` in your cron, as Bagisto asks anyway): every ten minutes it reads back payments still on their way, in case a webhook was lost, and cancels orders left unpaid.

Then place an order with it, and on its payment page, signed in to the Orboni dashboard, press **Simulate payment**: the order is invoiced and moves to Processing. Swap in your live key and the live endpoint's secret when you are ready.

To update: `composer update orboni/bagisto-payment`, then the same two `php artisan` commands.

## How an order moves

- At the last step of checkout the buyer chooses Crypto and places the order: it is made at once as **Pending Payment** (the stock is held for it, Bagisto sends its order email), and the buyer goes to Orboni's payment page. It passes the checks of Bagisto's own "Place order" first, and is in the currency the buyer shops in. Made first, the order is there for a payment that comes late.
- Paid in full and final on the chain: invoiced, **Processing**, with the payment among the order's transactions and a comment naming the coin and the network.
- On the chain but not final yet, held for your review in the Orboni dashboard, or part paid: a comment; the order stays Pending Payment.
- The buyer leaves the payment page without paying: the page is closed, the order **cancelled**, and their cart comes back to pay another way. After Buy Now, the items are in a new Buy Now checkout.
- The page runs out with nothing paid: a comment, and the order is cancelled after the hours set in the settings (24 by default; 0 keeps it).
- Money that paid an order left the chain (a reorganisation): back to Pending Payment, with a comment saying not to ship and its transaction marked `reversed`. The webhook says so; if it is lost, the scheduled check finds it, reading paid orders back every hour for two days. Paid again, by the same payment or another, the order moves on with the invoice it has.
- Something fails while a paid order is being invoiced (a full disk, another package's listener): the order stays unfinished, the error is in Laravel's log, and the webhook and the scheduled check try again, doing only what is missing.

An order cancelled in the admin closes its payment page, so money that still comes is held for your review in the Orboni dashboard instead of paying it.

**Emails.** The order exists before it is paid, so Bagisto's order email goes out when it is placed. A buyer who then leaves the payment page gets Bagisto's cancellation email right after it, when your store sends one (**Configure → Email → Notifications**, "Send a notification to customer after canceling an order").

The secret key and the signing secret are kept with Bagisto's other settings, encrypted with your store's `APP_KEY`, and never shown again once saved: leave a field empty to keep it. `php artisan migrate` encrypts those saved by version 1.0.0, and has the scheduled check finish any paid order that version could not. After a change of `APP_KEY`, enter both again, or keep the old key in Laravel's `APP_PREVIOUS_KEYS`. Errors go to Laravel's log; keys and secrets never do.

## Tests

The Pest tests need a Bagisto 2.5 store with its development packages installed and a database to test on (Bagisto's own tests use the one in `.env`, and undo what they change). They never reach Orboni. From the store's folder:

```bash
./vendor/bin/pest vendor/orboni/bagisto-payment/tests
```

## Support

support@orboni.com · [orboni.com/docs/bagisto](https://orboni.com/docs/bagisto)

## License

MIT (see `LICENSE`).
