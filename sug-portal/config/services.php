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
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'quickteller' => [
        'merchant_code' => env('QUICKTELLER_MERCHANT_CODE'),
        'payable_code' => env('QUICKTELLER_PAYABLE_CODE'),
        'client_id' => env('QUICKTELLER_CLIENT_ID'),
        'secret' => env('QUICKTELLER_SECRET'),
        'base_url' => env('QUICKTELLER_BASE_URL'),
        'auth_url' => env('QUICKTELLER_AUTH_URL'),
        'verify_url' => env('QUICKTELLER_VERIFY_URL'),
    ],

];
