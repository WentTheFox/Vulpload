<?php

// Passkeys are bound to the host of APP_URL, so APP_URL has to be the host the dashboard is served on.
return [
    'relying_party_id' => parse_url((string) config('app.url'), PHP_URL_HOST),

    'allowed_origins' => [
        config('app.url'),
    ],

    'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', config('app.key')),

    'timeout' => 60000,

    'guard' => 'web',

    'middleware' => ['web'],

    // Adding or removing a passkey needs a recent password confirmation (POST /confirm-password)
    'management_middleware' => ['password.confirm'],

    'throttle' => 'throttle:6,1',

    'redirect' => '/uploads',
];
