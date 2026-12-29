<?php

return [
    // The only browser origin allowed to call the admin API.
    'origin' => env('ADMIN_ORIGIN', env('APP_ENV') === 'production' ? 'https://admin.postar.blog' : 'http://localhost:4300'),

    'session_cookie' => 'postar_admin_session',
    'secure_cookie' => env('APP_ENV') === 'production',

    'idle_minutes' => (int) env('ADMIN_IDLE_MINUTES', 30),
    'absolute_minutes' => (int) env('ADMIN_ABSOLUTE_MINUTES', 480),

    // Time allowed between the password step and the second factor.
    'mfa_pending_minutes' => 5,

    'mfa_issuer' => 'Postar Control Center',
    'recovery_codes' => 10,
];
