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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'allowed_domain' => env('GOOGLE_ALLOWED_DOMAIN'),
    ],

    'three_rings' => [
        'base_url' => env('THREE_RINGS_BASE_URL', 'https://www.3r.org.uk'),
        'key' => env('THREE_RINGS_API_KEY'),
        'contact_email' => env('THREE_RINGS_CONTACT_EMAIL'),

        /*
         * The full volunteer directory can exceed 600 KB and routinely takes
         * longer than five seconds to generate. Keep the read timeout above
         * that observed latency with headroom for slower responses.
         */
        'timeout_seconds' => (int) env('THREE_RINGS_TIMEOUT_SECONDS', 30),
        'connect_timeout_seconds' => (int) env('THREE_RINGS_CONNECT_TIMEOUT_SECONDS', 5),

        /*
         * Where the shift type shown against a logged-on rider (Milk, Sepsis,
         * Swansea Bay) comes from on the rider's Three Rings shift: `rota`
         * (the rota name) or `title` (the shift title). Anything else falls
         * back to `rota`.
         */
        'shift_type_source' => env('THREE_RINGS_SHIFT_TYPE_SOURCE', 'rota'),

        /*
         * Three Rings allows at most 30 requests in any sliding 60-second
         * window. The limiter uses a fixed window, and two fixed windows can
         * straddle a sliding one (up to 2N requests), so 15 per fixed window
         * guarantees the published limit is never exceeded.
         */
        'rate_limit' => [
            'max_attempts' => 15,
            'decay_seconds' => 60,
        ],

        /*
         * Per-endpoint cache lifetimes in seconds. The "fresh" copy is served
         * without hitting Three Rings; the "stale" copy is only served when
         * Three Rings is unavailable or the rate limit has been reached.
         */
        'cache' => [
            'volunteers' => ['fresh' => 3600, 'stale' => 86400],
            'shifts' => ['fresh' => 300, 'stale' => 3600],
        ],
    ],

    'what3words' => [
        'key' => env('WHAT3WORDS_API_KEY'),
        'base_url' => env('WHAT3WORDS_BASE_URL', 'https://api.what3words.com/v3'),
        'timeout_seconds' => 8,
        'requests_per_minute' => 120,
    ],
];
