<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'driver'       => 'smtp',
    'host'         => env_string('MAIL_HOST', '127.0.0.1'),
    'port'         => env_int('MAIL_PORT', 587),
    'username'     => env_string('MAIL_USERNAME', ''),
    'password'     => env_string('MAIL_PASSWORD', ''),
    'encryption'   => 'tls',
    'from_address' => 'no-reply@example.com',
    'from_name'    => env_string('MAIL_FROM_NAME', 'Atomic'),
];
