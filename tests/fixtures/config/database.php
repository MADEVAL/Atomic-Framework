<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'default'     => 'mysql',
    'connections' => [
        'mysql' => [
            'driver'      => 'mysql',
            'host'        => env('DB_HOST', '127.0.0.1'),
            'port'        => env('DB_PORT', 3306),
            'db'          => env('DB_DB', 'atomic'),
            'username'    => env('DB_USERNAME', 'root'),
            'password'    => env('DB_PASSWORD', ''),
            'unix_socket' => '',
            'charset'     => 'utf8mb4',
            'collation'   => 'utf8mb4_general_ci',
        ],
    ],
    'redis' => [
        'host'     => env('REDIS_HOST', '127.0.0.1'),
        'port'     => env('REDIS_PORT', 6379),
        'password' => env('REDIS_PASSWORD', ''),
        'db'       => 0,
        'prefix'   => 'atomic.',
    ],
    'memcached' => [
        'host'     => env('MEMCACHED_HOST', '127.0.0.1'),
        'port'     => env('MEMCACHED_PORT', 11211),
        'username' => env('MEMCACHED_USERNAME', ''),
        'password' => env('MEMCACHED_PASSWORD', ''),
        'prefix'   => 'atomic.',
    ],
    'prefix' => 'atomic_',
    'mutex' => [
        'driver' => env('MUTEX_DRIVER', 'redis'),
    ],
];
