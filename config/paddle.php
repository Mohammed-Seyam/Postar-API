<?php

return [
    'prices' => [
        'creator_monthly' => env('PADDLE_PRICE_CREATOR_MONTHLY'),
        'creator_yearly' => env('PADDLE_PRICE_CREATOR_YEARLY'),
        'pro_monthly' => env('PADDLE_PRICE_PRO_MONTHLY'),
        'pro_yearly' => env('PADDLE_PRICE_PRO_YEARLY'),
    ],
    'api_key' => env('PADDLE_API_KEY'),
    'sandbox' => (bool) env('PADDLE_SANDBOX', true),
    'client_token' => env('PADDLE_CLIENT_TOKEN'),
    'webhook_secret' => env('PADDLE_WEBHOOK_SECRET'),

    // Webhook source-IP allowlist. Paddle's current IPs are fetched from Paddle's
    // /ips endpoint (never hard-coded) and cached. Modes:
    //   enforce - reject requests from any other IP (default; production only)
    //   log     - allow everything but log requests from non-Paddle IPs
    //   off     - disabled
    'ip_allowlist' => env('PADDLE_IP_ALLOWLIST', 'enforce'),
    'ip_cache_ttl' => (int) env('PADDLE_IP_CACHE_TTL', 21600),
];
