<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'providers' => [
        'users' => [
            'driver' => 'db',
            'table'  => 'users',
        ],
    ],
    'password_timeout' => 10800,
    'password_confirm' => true,
    'oauth' => [
        'google' => [
            'client_id'     => env('OAUTH_GOOGLE_CLIENT_ID', ''),
            'client_secret' => env('OAUTH_GOOGLE_CLIENT_SECRET', ''),
            'redirect_uri'  => env('OAUTH_GOOGLE_REDIRECT_URI', ''),
        ],
        'telegram' => [
            'bot_username'  => env('OAUTH_TELEGRAM_BOT_USERNAME', ''),
            'bot_token'     => env('OAUTH_TELEGRAM_BOT_TOKEN', ''),
            'callback_url'  => '/auth/telegram/fixture-callback',
            'auth_max_age'  => 120, // OAUTH_TELEGRAM_AUTH_MAX_AGE from .env; seconds signed login data stays valid (1..86400)
        ],
    ],
];
