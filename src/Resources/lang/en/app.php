<?php

return [
    'title' => 'Crypto (USDT, USDC, BTC, ETH and more)',
    'description' => 'You will pay on the next page: choose a coin and a network, then send the amount shown from any wallet or exchange.',
    'order-at' => 'Order :number at :store',

    'admin' => [
        'name' => 'Orboni (crypto)',
        'info' => 'Crypto payments through Orboni: buyers pay with USDT, USDC, BTC, ETH and other coins on Orboni’s payment page, and the money goes straight to your own wallets — Orboni never holds it. Crypto shows at checkout once a secret key is saved.',
        'secret-key' => 'Secret key',
        'secret-key-info' => 'From the Orboni dashboard, Developers → API keys: sk_test_… to try it, sk_live_… for real payments.',
        'webhook-secret' => 'Webhook signing secret',
        'webhook-secret-info' => 'The whsec_… of the endpoint you add in the Orboni dashboard with the address below.',
        'webhook-address' => 'Webhook address',
        'webhook-address-info' => 'Add it as an endpoint in the Orboni dashboard, under Developers → Webhooks, with the checkout.session.* events. Payments are also read back every ten minutes by Laravel’s scheduler (php artisan schedule:run in your cron), in case a webhook is lost.',
        'unpaid-hours' => 'Cancel unpaid orders after (hours)',
        'unpaid-hours-info' => 'An order whose payment page ran out with nothing paid is cancelled this many hours later, and its stock comes back. 0 keeps it Pending Payment for you to cancel.',
        'saved' => 'Saved — leave empty to keep it',
        'bad-secret-key' => 'This is not an Orboni secret key: it starts with sk_test_ or sk_live_.',
        'bad-webhook-secret' => 'This is not a webhook signing secret: it starts with whsec_.',
    ],

    'errors' => [
        'unavailable' => 'Crypto payment is not available right now. Please try again in a minute, or choose another way to pay.',
        'busy' => 'Your order is being placed. Please wait a moment and try again.',
        'currency' => 'Crypto payment does not take :currency. Please choose another way to pay.',
        'minimum' => 'The order total is below the least a crypto payment can be (worth $1). Please choose another way to pay.',
        'cancelled' => 'The crypto payment was cancelled and the order with it. Your cart is as it was: pay with crypto again, or choose another way to pay.',
    ],

    'notes' => [
        'sent' => 'Buyer sent to the Orboni payment page (session :session).',
        'no-page' => 'Orboni gave no payment page for this order; it is cancelled and the buyer’s cart is back.',
        'processing' => 'Orboni: a crypto payment is on the chain and waiting for confirmations. The order moves on by itself once it is final.',
        'held' => 'Orboni: the money is in your wallet but held for your review in the Orboni dashboard (reason: :reason). Accept it there and this order is paid.',
        'partly' => 'Orboni: partly paid so far, :received of :due. The payment page asks the buyer for the rest.',
        'partly-closed' => 'Orboni: the payment page closed partly paid, :received of :due arrived in your wallet. Settle it with the buyer (send it back or ask for the difference); Orboni will not complete this order.',
        'expired' => 'Orboni: the payment page ran out with nothing paid. The order is cancelled in :hours hours unless a payment arrives.',
        'expired-kept' => 'Orboni: the payment page ran out with nothing paid. The order stays Pending Payment until you cancel it.',
        'dropped' => 'Orboni: the payment seen on the chain did not arrive; the payment page waits for it again.',
        'paid-with' => 'Paid with :amount :coin on :network (:received) through Orboni, session :session.',
        'paid' => 'Paid :received through Orboni, session :session.',
        'test' => '(test payment)',
        'late' => 'It arrived after the payment page ran out.',
        'paid-after-cancel' => 'Orboni: this order was cancelled, and then it was paid. :payment Place a new order for the buyer, or send the money back from your wallet.',
        'total-changed' => 'Orboni completed a payment of :asked, but this order totals :total. Check the order before sending it; it is not marked paid.',
        'reversed' => 'Orboni: money that paid this order left the chain (:received still counted). Do not ship until the Orboni dashboard shows it paid again.',
        'extra' => 'Orboni: more money arrived after this order was paid (:received in all). Send the difference back from your wallet if the buyer asks.',
        'paid-twice' => 'Orboni: this order was paid again, by session :session (:received). Send the second payment back from your wallet.',
        'cancelled-by-buyer' => 'The buyer left the Orboni payment page without paying; the order is cancelled and their cart is back.',
        'cancelled-unpaid' => 'Orboni: nothing was paid :hours hours after the payment page ran out; the order is cancelled.',
    ],
];
