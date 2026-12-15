<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Midtrans Snap (docs/payments-midtrans.md). enabled=false keeps the old bypass (dev/CI/rollback).
    // Server Key only authorizes API calls; the Signature Secret Key (separate since 2026-10-28) only verifies webhooks.
    // https://docs.midtrans.com/docs/access-keys
    'midtrans' => [
        'enabled' => (bool) env('MIDTRANS_ENABLED', false),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
        'allow_production' => (bool) env('MIDTRANS_ALLOW_PRODUCTION', false), // non-commercial guard: production refuses to boot without it
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        // current + previous secret, so a regenerated key does not drop notifications while Midtrans switches over
        'signature_keys' => array_values(array_filter([env('MIDTRANS_SIGNATURE_KEY'), env('MIDTRANS_SIGNATURE_KEY_PREVIOUS')])),
        'expiry_minutes' => 30,
        'urls' => [ // https://docs.midtrans.com/reference/get-transaction-status, /docs/snap-snap-integration-guide
            'sandbox' => ['snap' => 'https://app.sandbox.midtrans.com/snap/v1/transactions', 'api' => 'https://api.sandbox.midtrans.com', 'js' => 'https://app.sandbox.midtrans.com/snap/snap.js'],
            'production' => ['snap' => 'https://app.midtrans.com/snap/v1/transactions', 'api' => 'https://api.midtrans.com', 'js' => 'https://app.midtrans.com/snap/snap.js'],
        ],
    ],

];
