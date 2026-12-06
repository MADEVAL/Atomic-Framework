<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

/*
|--------------------------------------------------------------------------
| Application Configuration
|--------------------------------------------------------------------------
|
| Secrets and per-machine values come from .env via env().
|
*/

return [
    'name'           => env('APP_NAME', 'Atomic'),
    'key'            => env('APP_KEY', ''),
    'uuid'           => env('APP_UUID', ''),
    'encryption_key' => env('APP_ENCRYPTION_KEY', ''),
    'domain'         => env('DOMAIN', ''),
    'timezone'       => 'Europe/Kyiv',
    'theme'          => 'default',
    'encoding'       => 'UTF-8',
    'language'       => 'en',
    'debug'          => env('DEBUG_MODE', false),
    'debug_level'    => 'error',
    'http'           => ['allowed_private_hosts' => ['Atomic-Woo.local', ' ', 'shop.test', '']],
    'telemetry' => [
        'access_mode'          => 'none',
        'access_allowed_roles' => ['admin'],
        'stats' => [
            'enabled'               => true,
            'retention_days'        => 35,
            'event_retention_days'  => 30,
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
        'seeds'               => 'database/seeds/',
        'migrations_core'     => 'engine/Atomic/Core/Database/Migrations/',
        'user_plugins'        => 'plugins/',
        'framework_routes'    => 'engine/Atomic/Core/Routes/',
    ],
    'websocket' => [
        'host'        => '0.0.0.0',
        'client_host' => '127.0.0.1',
        'port'        => 8080,
    ],
    'cors' => [
        'headers'     => 'Content-Type,Authorization',
        'origin'      => '*',
        'credentials' => true,
        'expose'      => 'Authorization',
        'ttl'         => 86400,
    ],
];
