<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    // Supported drivers: folder, redis, memcached.
    'default'  => env_string('CACHE_DRIVER', 'folder'),
    'path'     => 'storage/framework/cache/',
    'prefix'   => 'atomic.',
    'f3_hive_ttl' => true,
];
