<?php

/*
 * Settings → Sales → Payment Methods → Orboni. The secrets are written by
 * views of their own, which never print a saved value; an empty one keeps it
 * (Http\Middleware\KeepSavedSecrets). They and the order rules are the
 * store's, whatever the channel.
 */
return [
    [
        'key' => 'sales.payment_methods.orboni',
        'name' => 'orboni::app.admin.name',
        'info' => 'orboni::app.admin.info',
        'sort' => 5,
        'fields' => [
            [
                'name' => 'active',
                'title' => 'admin::app.configuration.index.sales.payment-methods.status',
                'type' => 'boolean',
                'channel_based' => true,
                'locale_based' => false,
            ], [
                'name' => 'title',
                'title' => 'admin::app.configuration.index.sales.payment-methods.title',
                'type' => 'text',
                'depends' => 'active:1',
                'validation' => 'required_if:active,1',
                'channel_based' => true,
                'locale_based' => true,
            ], [
                'name' => 'description',
                'title' => 'admin::app.configuration.index.sales.payment-methods.description',
                'type' => 'textarea',
                'depends' => 'active:1',
                'channel_based' => true,
                'locale_based' => true,
            ], [
                'name' => 'secret_key',
                'title' => 'orboni::app.admin.secret-key',
                'type' => 'blade',
                'path' => 'orboni::admin.secret',
                'channel_based' => false,
                'locale_based' => false,
            ], [
                'name' => 'webhook_secret',
                'title' => 'orboni::app.admin.webhook-secret',
                'type' => 'blade',
                'path' => 'orboni::admin.secret',
                'channel_based' => false,
                'locale_based' => false,
            ], [
                'name' => 'addresses',
                'title' => 'orboni::app.admin.webhook-address',
                'type' => 'blade',
                'path' => 'orboni::admin.addresses',
                'channel_based' => false,
                'locale_based' => false,
            ], [
                'name' => 'unpaid_hours',
                'title' => 'orboni::app.admin.unpaid-hours',
                'info' => 'orboni::app.admin.unpaid-hours-info',
                'type' => 'number',
                'validation' => 'integer|min:0|max:720',
                'channel_based' => false,
                'locale_based' => false,
            ], [
                'name' => 'sort',
                'title' => 'admin::app.configuration.index.sales.payment-methods.sort-order',
                'type' => 'number',
                'depends' => 'active:1',
                'validation' => 'required_if:active,1|integer|min:1',
                'channel_based' => true,
                'locale_based' => false,
            ],
        ],
    ],
];
