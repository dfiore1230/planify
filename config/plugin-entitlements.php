<?php

return [
    'enforce' => (bool) env('LICENSING_ENFORCE_PLUGINS', false),

    'plugins' => [
        'api_access' => [
            'name' => 'API access',
            'category' => 'platform',
            'paid' => false,
            'existing_access_preserved' => true,
        ],
        'google_calendar' => [
            'name' => 'Google Calendar',
            'category' => 'calendar',
            'paid' => null,
            'existing_access_preserved' => true,
        ],
        'stripe_connect' => [
            'name' => 'Stripe Connect',
            'category' => 'payments',
            'paid' => null,
            'existing_access_preserved' => true,
        ],
        'invoice_ninja' => [
            'name' => 'Invoice Ninja',
            'category' => 'payments',
            'paid' => null,
            'existing_access_preserved' => true,
        ],
        'payment_url' => [
            'name' => 'Payment URL',
            'category' => 'payments',
            'paid' => null,
            'existing_access_preserved' => true,
        ],
        'apple_wallet' => [
            'name' => 'Apple Wallet',
            'category' => 'tickets',
            'paid' => null,
            'existing_access_preserved' => true,
        ],
        'google_wallet' => [
            'name' => 'Google Wallet',
            'category' => 'tickets',
            'paid' => null,
            'existing_access_preserved' => true,
        ],
        'squarespace' => [
            'name' => 'Squarespace',
            'category' => 'commerce',
            'paid' => null,
            'existing_access_preserved' => true,
            'deferred' => true,
        ],
        'paypal_venmo' => [
            'name' => 'PayPal and Venmo',
            'category' => 'payments',
            'paid' => null,
            'existing_access_preserved' => true,
            'deferred' => true,
        ],
    ],
];
