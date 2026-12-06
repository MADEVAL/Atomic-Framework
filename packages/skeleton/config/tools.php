<?php
declare(strict_types=1);
if (!defined('ATOMIC_START')) exit;

return [
    'telegram' => [
        'bot_token' => env_string('TELEGRAM_BOT_TOKEN', ''),
        'chat_id'   => env_string('TELEGRAM_CHAT_ID', ''),
    ],
    'monopay' => [
        'token'        => env_string('MONOPAY_TOKEN', ''),
        'test_mode'    => env_bool('MONOPAY_TEST_MODE', false),
        'webhook_url'  => '',
        'redirect_url' => '',
    ],
    'ai' => [
        'openai'     => ['api_key' => env_string('AI_OPENAI_API_KEY', '')],
        'groq'       => ['api_key' => env_string('AI_GROQ_API_KEY', '')],
        'openrouter' => ['api_key' => env_string('AI_OPENROUTER_API_KEY', '')],
        'globus'     => ['api_key' => env_string('AI_GLOBUS_API_KEY', '')],
    ],
];
