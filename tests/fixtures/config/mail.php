<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'driver'       => 'smtp',
    'host'         => env('MAIL_HOST', '127.0.0.1'),
    'port'         => env('MAIL_PORT', 587),
    'username'     => env('MAIL_USERNAME', ''),
    'password'     => env('MAIL_PASSWORD', ''),
    'encryption'   => 'tls',
    'from_address' => 'no-reply@example.com',
    'from_name'    => env('MAIL_FROM_NAME', 'Atomic'),
];
