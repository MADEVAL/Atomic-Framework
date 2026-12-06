<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN', ''),
        'chat_id'   => env('TELEGRAM_CHAT_ID', ''),
    ],
    'monopay' => [
        'token'        => env('MONOPAY_TOKEN', ''),
        'test_mode'    => env('MONOPAY_TEST_MODE', false),
        'webhook_url'  => '',
        'redirect_url' => '',
    ],
    'ai' => [
        'openai'     => ['api_key' => env('AI_OPENAI_API_KEY', '')],
        'groq'       => ['api_key' => env('AI_GROQ_API_KEY', '')],
        'openrouter' => ['api_key' => env('AI_OPENROUTER_API_KEY', '')],
        'globus'     => ['api_key' => env('AI_GLOBUS_API_KEY', '')],
    ],
];
