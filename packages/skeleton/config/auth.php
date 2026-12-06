<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'providers' => [
        'users' => [
            'driver' => 'database',
            'table'  => 'users',
        ],
    ],
    'password_timeout' => 10800,
    'password_confirm' => true,
    'rate_limit' => [
        'register' => [
            'ip'             => 10,
            'credential'     => 3,
            'ip_ttl'         => 3600,
            'credential_ttl' => 86400,
        ],
        'login' => [
            'ip'             => 20,
            'credential'     => 5,
            'ip_ttl'         => 3600,
            'credential_ttl' => 1800,
        ],
    ],
    'oauth' => [
        'google' => [
            'client_id'     => env_string('OAUTH_GOOGLE_CLIENT_ID', ''),
            'client_secret' => env_string('OAUTH_GOOGLE_CLIENT_SECRET', ''),
            'redirect_uri'  => env_string('OAUTH_GOOGLE_REDIRECT_URI', ''),
        ],
        'telegram' => [
            'bot_username'  => env_string('OAUTH_TELEGRAM_BOT_USERNAME', ''),
            'bot_token'     => env_string('OAUTH_TELEGRAM_BOT_TOKEN', ''),
            'callback_url'  => '/auth/telegram/callback',
            'auth_max_age'  => 300, // seconds signed login data stays valid (1..86400)
        ],
    ],
];
