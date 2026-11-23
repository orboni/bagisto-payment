<?php

use Orboni\Bagisto\Payment\Orboni;

/*
 * The method's defaults, read until the store saves its own settings. It is
 * on from the start, and offered at checkout once a secret key is saved.
 */
return [
    'orboni' => [
        'class' => Orboni::class,
        'code' => 'orboni',
        'title' => 'Crypto (USDT, USDC, BTC, ETH and more)',
        'description' => 'You will pay on the next page: choose a coin and a network, then send the amount shown from any wallet or exchange.',
        'active' => true,
        'unpaid_hours' => 24,
        'sort' => 5,
    ],
];
