<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'default'     => 'mysql',
    'connections' => [
        'mysql' => [
            'driver'      => 'mysql',
            'host'        => env_string('DB_HOST', '127.0.0.1'),
            'port'        => env_int('DB_PORT', 3306),
            'db'          => env_string('DB_DB', 'atomic'),
            'username'    => env_string('DB_USERNAME', 'root'),
            'password'    => env_string('DB_PASSWORD', ''),
            'unix_socket' => '',
            'charset'     => 'utf8mb4',
            'collation'   => 'utf8mb4_general_ci',
        ],
    ],
    'redis' => [
        'host'     => env_string('REDIS_HOST', '127.0.0.1'),
        'port'     => env_int('REDIS_PORT', 6379),
        'password' => env_string('REDIS_PASSWORD', ''),
        'db'       => 0,
        'prefix'   => 'atomic.',
    ],
    'memcached' => [
        'host'     => env_string('MEMCACHED_HOST', '127.0.0.1'),
        'port'     => env_int('MEMCACHED_PORT', 11211),
        'username' => env_string('MEMCACHED_USERNAME', ''),
        'password' => env_string('MEMCACHED_PASSWORD', ''),
        'prefix'   => 'atomic.',
    ],
    'prefix' => 'atomic_',
    'mutex' => [
        'driver' => env_string('MUTEX_DRIVER', 'redis'),
    ],
];
