<?php

return [
    'providers' => [
        'oidc' => [
            'label' => env('OIDC_LABEL', 'Single sign-on'),
            'issuer' => env('OIDC_ISSUER'),
            'client_id' => env('OIDC_CLIENT_ID'),
            'client_secret' => env('OIDC_CLIENT_SECRET'),
        ],
        'google' => [
            'label' => 'Google',
            'issuer' => 'https://accounts.google.com',
            'client_id' => env('MOBILE_GOOGLE_CLIENT_ID'),
            'client_secret' => env('MOBILE_GOOGLE_CLIENT_SECRET'),
        ],
        'apple' => [
            'label' => 'Apple',
            'issuer' => 'https://appleid.apple.com',
            'client_id' => env('APPLE_SERVICE_ID'),
            'team_id' => env('APPLE_TEAM_ID'),
            'key_id' => env('APPLE_KEY_ID'),
            'private_key' => env('APPLE_PRIVATE_KEY'),
        ],
    ],
];
