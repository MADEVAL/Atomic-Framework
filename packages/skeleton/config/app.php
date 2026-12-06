<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

/*
|--------------------------------------------------------------------------
| Application Configuration
|--------------------------------------------------------------------------
|
| Settings live here. Secrets and per-machine values come from .env via env().
|
*/

return [
    'name'         => env_string('APP_NAME', 'Atomic'),
    'key'          => env_string('APP_KEY', ''),
    'uuid'         => env_string('APP_UUID', ''),
    'encryption_key' => env_string('APP_ENCRYPTION_KEY', ''),
    'domain'       => env_string('DOMAIN', ''),
    'timezone'     => 'UTC',
    'theme'        => 'default',
    'encoding'     => 'UTF-8',
    'language'     => 'en',
    'fallback'     => 'en',
    'debug'        => env_bool('DEBUG_MODE', false),
    'debug_level'  => 'error',
    'http' => [
        // Exact hostnames public-only HTTP requests may reach on private addresses,
        // e.g. ['atomic-woo.local']. Only applies while 'debug' is true.
        'allowed_private_hosts' => [],
    ],
    'escape'       => true,
    'telemetry' => [
        'access_mode'          => 'none',
        'access_allowed_roles' => ['admin'],
        // Statistics feeding the telemetry dashboard history tabs.
        'stats' => [
            'enabled'              => true,
            'retention_days'       => 35,
            'event_retention_days' => 30,
        ],
    ],
    'paths' => [
        'ui'                  => 'public/themes/',
        'temp'                => 'storage/framework/cache/data/',
        'logs'                => 'storage/logs/',
        'locales'             => 'engine/Atomic/Lang/locales/',
        'fonts'               => 'storage/framework/fonts/',
        'fonts_temp'          => 'storage/framework/cache/fonts/',
        'migrations'          => 'database/migrations/',
        'migrations_core'     => 'engine/Atomic/Core/Database/Migrations/',
        'seeds'               => 'database/seeds/',
        'user_plugins'        => 'plugins/',
        'framework_routes'    => 'engine/Atomic/Core/Routes/',
    ],
    'cors' => [
        'headers'     => 'Content-Type,Authorization',
        'origin'      => '*',
        'credentials' => false,
        'expose'      => 'Authorization',
        'ttl'         => 86400,
    ],
];
