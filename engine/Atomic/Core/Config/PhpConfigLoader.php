<?php
declare(strict_types=1);
namespace Engine\Atomic\Core\Config;

use Engine\Atomic\Auth\ConfigUserStore;
use Engine\Atomic\Core\CacheManager;
use Engine\Atomic\Quota\QuotaLimiter;
use Engine\Atomic\RateLimit\Middleware\RateLimitMiddleware;
use Engine\Atomic\RateLimit\RateLimiter;

if (!defined( 'ATOMIC_START' ) ) exit;

/**
 * Loads config/*.php into the hive. Every framework key is read through a
 * typed reader: a value of the wrong type, outside its allowed set, or an
 * unknown key in a framework file is collected and thrown as one
 * ConfigException, instead of being cast silently.
 */
class PhpConfigLoader {
    use PathResolutionTrait;
    use ConfigHiveTrait;

    /** Framework config files, loaded in this order. */
    private const FRAMEWORK_FILES = [
        'app', 'auth', 'cache', 'database', 'filesystems', 'i18n', 'logging', 'mail', 'middleware',
        'queue', 'session', 'tools', 'providers', 'rate_limiter', 'quota',
    ];

    /** Files read by other components too: keys the loader does not read are not reported. */
    private const UNCHECKED_FILES = ['auth', 'filesystems', 'middleware', 'providers'];

    private const QUEUE_DEFAULTS = [
        'delay' => 0, 'priority' => 10, 'timeout' => 20,
        'max_attempts' => 3, 'retry_delay' => 2,
        'worker_cnt' => 5, 'ttl' => 604800,
    ];

    protected \Base $atomic;
    protected string $config_path;
    protected array $configs = [];
    /** @var list<string> */
    private array $errors = [];
    /** @var array<string, array<string, true>> file => dot paths read by a typed reader */
    private array $read = [];
    /** @var array<string, array<string, true>> file => dot paths with a read below them */
    private array $read_parents = [];
    /** @var array<string, array<string, true>> file => dot paths whose whole array is passed on */
    private array $read_whole = [];

    public function __construct(\Base $atomic, private readonly bool $initialize_cache = true) {
        $this->atomic = $atomic;
        $this->config_path = ATOMIC_CONFIG;
    }

    public function load_config(string $name): array {
        $config_file = $this->config_path . $name . '.php';
        $resolved_config_file = realpath($config_file);
        if ($resolved_config_file === false || !is_file($resolved_config_file) || !is_readable($resolved_config_file)) {
            return [];
        }
        $config = $this->require_config($name, $resolved_config_file);
        return is_array($config) ? $config : [];
    }

    /** Runs a config file; typed env*() errors are collected with the file name. */
    private function require_config(string $name, string $path): ?array
    {
        try {
            $config = require $path;
        } catch (ConfigException $e) {
            foreach ($e->errors() as $error) {
                $this->errors[] = "config/{$name}.php: {$error}";
            }
            return null;
        }
        if (!is_array($config)) {
            $this->errors[] = "config/{$name}.php must return an array";
            return null;
        }
        return $config;
    }

    protected function cfg(string $file, string $key, mixed $default = null): mixed {
        return $this->configs[$file][$key] ?? $default;
    }

    protected function cfg_nested(string $file, string $dot_path, mixed $default = null): mixed {
        $keys = explode('.', $dot_path);
        $this->mark_read($file, $keys);
        $value = $this->configs[$file] ?? [];
        foreach ($keys as $k) {
            if (!is_array($value) || !array_key_exists($k, $value)) {
                return $default;
            }
            $value = $value[$k];
        }
        return $value;
    }

    /**
     * @throws ConfigException when a framework config value is invalid
     */
    public function load(): array {
        $this->errors = [];
        $this->read = $this->read_parents = $this->read_whole = [];
        foreach (self::FRAMEWORK_FILES as $config) {
            $this->configs[$config] = $this->load_config($config);
        }
        $custom_config = $this->load_custom_configs();
        $this->configs['_custom'] = $custom_config;

        $settings = $this->build_settings();
        $hive = $this->build_hive();
        $this->check_unread_keys();

        if ($this->errors !== []) {
            throw new ConfigException($this->errors);
        }

        $this->atomic->set('THEME.ENQ_UI', $settings['UI']);
        $settings['UI'] = ATOMIC_DIR . DIRECTORY_SEPARATOR . $settings['UI'];
        $settings['ENQ_UI_FIX'] = $settings['UI'];

        foreach ($hive as $key => $value) {
            $this->atomic->set($key, $value);
        }

        $this->apply_settings_to_hive($this->atomic, $settings, $this->initialize_cache);
        $this->apply_mail_settings_to_hive($this->atomic, $hive['MAIL']);

        $this->atomic->set('ACCESS', [
            'guards' => (new ConfigUserStore(ATOMIC_DIR))->guards(),
        ]);
        $this->atomic->set('CONFIG', $custom_config);

        return $this->configs;
    }

    public function get(string $key, mixed $default = null): mixed {
        $parts = explode('.', $key);
        $config = $this->configs;

        foreach ($parts as $part) {
            if (!isset($config[$part])) {
                return $default;
            }
            $config = $config[$part];
        }

        return $config;
    }

    /** @return array<string, mixed> flat settings applied through apply_settings_to_hive() */
    private function build_settings(): array
    {
        $cache_prefix = $this->str('cache', 'prefix', 'atomic.');

        return [
            'APP_UUID'              => $this->str('app', 'uuid', ''),
            'APP_ENCRYPTION_KEY'    => $this->str('app', 'encryption_key', ''),
            'CACHE_CONFIG'          => [
                'default' => $this->one_of('cache', 'default', 'folder', CacheManager::supported_drivers()),
                'path'    => $this->fix_path($this->str('cache', 'path', 'storage/framework/cache/')),
                'prefix'  => $cache_prefix,
                // Preserve F3's cross-request hive TTL fallback by default.
                'f3_hive_ttl' => $this->bool('cache', 'f3_hive_ttl', true),
            ],
            'CACHE_PREFIX'          => $cache_prefix,
            'DOMAIN'                => $this->str('app', 'domain', ''),
            'LANGUAGE'              => $this->str('app', 'language', 'en'),
            'ENCODING'              => $this->str('app', 'encoding', 'UTF-8'),
            'TZ'                    => $this->timezone('app', 'timezone', 'UTC'),
            'APP_NAME'              => $this->str('app', 'name', 'Atomic'),
            'APP_KEY'               => $this->str('app', 'key', ''),
            'DEBUG_MODE'            => $this->bool('app', 'debug', false) ? 'true' : 'false',
            'DEBUG_LEVEL'           => $this->one_of('app', 'debug_level', 'error', ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency']),
            'TELEMETRY_ACCESS_MODE' => $this->one_of('app', 'telemetry.access_mode', 'none', ['config', 'auth', 'none']),
            'TELEMETRY_ACCESS_ALLOWED_ROLES' => $this->string_list('app', 'telemetry.access_allowed_roles', ['admin']),
            'TELEMETRY_STATS_ENABLED' => $this->bool('app', 'telemetry.stats.enabled', true),
            'TELEMETRY_STATS_RETENTION_DAYS' => $this->int('app', 'telemetry.stats.retention_days', 35, 0),
            'TELEMETRY_STATS_EVENT_RETENTION_DAYS' => $this->int('app', 'telemetry.stats.event_retention_days', 30, 0),
            'THEME.envname'         => $this->str('app', 'theme', 'default'),
            'QUEUE_DRIVER'          => $this->one_of('queue', 'driver', 'redis', ['db', 'redis']),
            'QUEUE_NAME'            => $this->str('queue', 'name', 'default'),
            'UI'                    => $this->str('app', 'paths.ui', 'public/themes/'),
            'TEMP'                  => $this->path('temp', 'storage/framework/cache/data/'),
            'LOGS'                  => $this->path('logs', 'storage/logs/'),
            'LOCALES'               => $this->path('locales', 'engine/Atomic/Lang/locales/'),
            'FONTS'                 => $this->path('fonts', 'storage/framework/fonts/'),
            'FONTS_TEMP'            => $this->path('fonts_temp', 'storage/framework/cache/fonts/'),
            'MIGRATIONS'            => $this->path('migrations', 'database/migrations/'),
            'MIGRATIONS_BUNDLED'    => $this->fix_path($this->str('app', 'paths.migrations', 'database/migrations/') . 'atomic/'),
            'MIGRATIONS_CORE'       => $this->path('migrations_core', 'Atomic/Core/Database/Migrations/'),
            'SEEDS'                 => $this->path('seeds', 'database/seeds/'),
            'SEEDS_BUNDLED'         => $this->fix_path($this->str('app', 'paths.seeds', 'database/seeds/') . 'atomic/'),
            'USER_PLUGINS'          => $this->path('user_plugins', 'plugins/'),
            'FRAMEWORK_ROUTES'      => $this->path('framework_routes', 'Atomic/Core/Routes/'),
        ];
    }

    /** @return array<string, mixed> structured hive keys set as-is */
    private function build_hive(): array
    {
        $default_conn = $this->str('database', 'default', 'mysql');
        $connections = $this->arr('database', 'connections', []);
        if ($connections !== [] && !array_key_exists($default_conn, $connections)) {
            $this->errors[] = "config/database.php: 'default' names connection '{$default_conn}', which is not defined in 'connections'";
        }
        $conn = "connections.{$default_conn}";

        $redis_prefix = $this->str('database', 'redis.prefix',
            $this->str('database', 'atomic_redis_prefix', $this->str('cache', 'prefix', 'atomic.')));

        $ports = [
            'db'        => $this->port('database', "{$conn}.port", 3306),
            'redis'     => $this->port('database', 'redis.port', 6379),
            'memcached' => $this->port('database', 'memcached.port', 11211),
            'mail'      => $this->port('mail', 'port', 587),
            'ws'        => $this->port('app', 'websocket.port', 8080),
        ];
        $ws_host = $this->str('app', 'websocket.host', '0.0.0.0');
        $ws_client_host = $this->str('app', 'websocket.client_host', '127.0.0.1');

        return [
            'PORTS' => $ports,
            'WS' => [
                'host' => $ws_host,
                'client_host' => $ws_client_host,
                'port' => (int)$ports['ws'],
                'listen' => 'tcp://' . $ws_host . ':' . $ports['ws'],
                'url' => 'ws://' . $ws_client_host . ':' . $ports['ws'],
            ],
            'DB_CONFIG' => [
                'driver'      => $this->str('database', "{$conn}.driver", $default_conn),
                'host'        => $this->str('database', "{$conn}.host", '127.0.0.1'),
                'port'        => $ports['db'],
                // 'database' is accepted as an alias of 'db'.
                'db'          => $this->str('database', "{$conn}.db", $this->str('database', "{$conn}.database", '')),
                'username'    => $this->str('database', "{$conn}.username", ''),
                'password'    => $this->str('database', "{$conn}.password", ''),
                'unix_socket' => $this->str('database', "{$conn}.unix_socket", ''),
                'charset'     => $this->str('database', "{$conn}.charset", 'utf8mb4'),
                'collation'   => $this->str('database', "{$conn}.collation", 'utf8mb4_general_ci'),
                'prefix'      => $this->str('database', 'prefix', $this->str('database', 'atomic_db_prefix', 'atomic_')),
            ],
            'REDIS' => [
                'host'     => $this->str('database', 'redis.host', '127.0.0.1'),
                'port'     => $ports['redis'],
                'password' => $this->str('database', 'redis.password', ''),
                'db'       => $this->int('database', 'redis.db', 0, 0),
                'prefix'   => $redis_prefix,
            ],
            'MEMCACHED' => [
                'port'     => $ports['memcached'],
                'host'     => $this->str('database', 'memcached.host', '127.0.0.1'),
                'username' => $this->str('database', 'memcached.username', ''),
                'password' => $this->str('database', 'memcached.password', ''),
                'prefix'   => $this->str('database', 'memcached.prefix', $this->str('database', 'atomic_memcached_prefix', 'atomic.')),
            ],
            // '' lets Mutex pick the first available driver.
            'MUTEX' => ['driver' => $this->one_of('database', 'mutex.driver', '', ['', 'redis', 'memcached', 'db', 'file'])],
            'MAIL' => [
                'driver'       => $this->one_of('mail', 'driver', 'smtp', ['smtp']),
                'host'         => $this->str('mail', 'host', '127.0.0.1'),
                'port'         => $ports['mail'],
                'username'     => $this->str('mail', 'username', ''),
                'password'     => $this->str('mail', 'password', ''),
                'encryption'   => $this->one_of('mail', 'encryption', 'tls', ['tls', 'ssl', '']),
                'from_address' => $this->str('mail', 'from_address', 'no-reply@example.com'),
                'from_name'    => $this->str('mail', 'from_name', 'Atomic'),
            ],
            'SESSION_CONFIG' => [
                'driver'          => $this->one_of('session', 'driver', 'db', ['db', 'redis']),
                'lifetime'        => (string)$this->int('session', 'lifetime', 259200, 0),
                'cookie'          => $this->str('session', 'cookie', 'Atomic_Session'),
                'kill_on_suspect' => $this->bool('session', 'kill_on_suspect', true),
                'redis_prefix'    => $this->str('session', 'redis_prefix', $redis_prefix . 'session.'),
            ],
            'JAR' => [
                'lifetime' => $this->int('session', 'cookie_expire', 259200, 0),
                'path'     => $this->str('session', 'cookie_path', '/'),
                'domain'   => $this->str('session', 'cookie_domain', ''),
                'secure'   => $this->bool('session', 'cookie_secure', true),
                'httponly' => $this->bool('session', 'cookie_httponly', true),
                'samesite' => $this->one_of('session', 'cookie_samesite', 'Lax', ['Lax', 'Strict', 'None']),
            ],
            'CORS' => [
                'headers'     => $this->str('app', 'cors.headers', 'Content-Type,Authorization'),
                'origin'      => $this->str('app', 'cors.origin', '*'),
                'credentials' => $this->bool('app', 'cors.credentials', false),
                'expose'      => $this->str('app', 'cors.expose', 'Authorization'),
                'ttl'         => $this->int('app', 'cors.ttl', 86400, 0),
            ],
            'RATE_LIMITER' => [
                'fail'     => $this->one_of('rate_limiter', 'fail', RateLimiter::FAIL_OPEN, ['open', 'closed']),
                'policies' => $this->rate_limiter_policies(),
            ],
            'QUOTA' => [
                'fail'       => $this->one_of('quota', 'fail', QuotaLimiter::FAIL_OPEN, ['open', 'closed']),
                'operations' => $this->string_list('quota', 'operations', []),
                // Plan shape is validated by QuotaLimiter::plan().
                'quotas'     => $this->arr('quota', 'quotas', []),
            ],
            'AUTH_RATE_LIMIT' => [
                'max_attempts'    => $this->int('rate_limiter', 'auth.max_attempts', 5, 1),
                'window_seconds'  => $this->int('rate_limiter', 'auth.window_seconds', 300, 1),
                'lockout_seconds' => $this->int('rate_limiter', 'auth.lockout_seconds', 900, 0),
            ],
            'QUEUE' => [
                'db' => ['queues' => $this->queues('db')],
                'redis' => [
                    'prefix' => $this->str('queue', 'redis.prefix', $redis_prefix . 'queue.'),
                    'queues' => $this->queues('redis'),
                ],
            ],
            'i18n' => $this->i18n(),
            'OAUTH' => [
                'google' => [
                    'client_id'     => $this->str('auth', 'oauth.google.client_id', ''),
                    'client_secret' => $this->str('auth', 'oauth.google.client_secret', ''),
                    'redirect_uri'  => $this->str('auth', 'oauth.google.redirect_uri', ''),
                ],
                'telegram' => [
                    'bot_username'  => $this->str('auth', 'oauth.telegram.bot_username', ''),
                    'bot_token'     => $this->str('auth', 'oauth.telegram.bot_token', ''),
                    'callback_url'  => $this->str('auth', 'oauth.telegram.callback_url', '/auth/telegram/callback'),
                    'auth_max_age'  => $this->int('auth', 'oauth.telegram.auth_max_age', 300, 1, 86400),
                ],
            ],
            'LOG_CHANNELS' => [
                'default'        => $this->str('logging', 'default', 'atomic'),
                'dumps_max_days' => $this->int('logging', 'dumps_max_days', 30, 0),
                'channels'       => $this->arr('logging', 'channels', []),
            ],
            'TELEGRAM_BOT_TOKEN' => $this->str('tools', 'telegram.bot_token', ''),
            'TELEGRAM_CHAT_ID'   => $this->str('tools', 'telegram.chat_id', ''),
            'HTTP_ALLOWED_PRIVATE_HOSTS' => $this->string_list('app', 'http.allowed_private_hosts', []),
            'MONOPAY.TOKEN'        => $this->str('tools', 'monopay.token', ''),
            'MONOPAY.TEST_MODE'    => $this->bool('tools', 'monopay.test_mode', false),
            'MONOPAY.WEBHOOK_URL'  => $this->str('tools', 'monopay.webhook_url', ''),
            'MONOPAY.REDIRECT_URL' => $this->str('tools', 'monopay.redirect_url', ''),
            'ai' => [
                'openai'     => ['api_key' => $this->str('tools', 'ai.openai.api_key', '')],
                'groq'       => ['api_key' => $this->str('tools', 'ai.groq.api_key', '')],
                'openrouter' => ['api_key' => $this->str('tools', 'ai.openrouter.api_key', '')],
                'globus'     => ['api_key' => $this->str('tools', 'ai.globus.api_key', '')],
            ],
        ];
    }

    /** @return array<string, array{strategy: string, key: string, limit: int, window: int}> */
    private function rate_limiter_policies(): array
    {
        $policies = [];
        foreach (array_keys($this->arr('rate_limiter', 'policies', [])) as $policy) {
            $path = "policies.{$policy}";
            if (!is_array($this->cfg_nested('rate_limiter', $path))) {
                $this->invalid('rate_limiter', $path, 'an array');
                continue;
            }
            $this->require_keys('rate_limiter', $path, ['strategy', 'key', 'limit', 'window']);
            $policies[$policy] = [
                'strategy' => $this->one_of('rate_limiter', "{$path}.strategy", RateLimiter::STRATEGY_FIXED, [
                    RateLimiter::STRATEGY_FIXED, RateLimiter::STRATEGY_SLIDING,
                    RateLimiter::STRATEGY_COOLDOWN, RateLimiter::STRATEGY_CONCURRENCY,
                ]),
                'key'      => $this->one_of('rate_limiter', "{$path}.key", RateLimitMiddleware::KEY_IP, [
                    RateLimitMiddleware::KEY_IP, RateLimitMiddleware::KEY_USER, RateLimitMiddleware::KEY_ROUTE,
                ]),
                'limit'    => $this->int('rate_limiter', "{$path}.limit", 1, 1),
                'window'   => $this->int('rate_limiter', "{$path}.window", 1, 1),
            ];
        }
        return $policies;
    }

    /** @return array<string, array<string, int>> */
    private function queues(string $driver): array
    {
        $queues = $this->arr('queue', "{$driver}.queues", [], whole: false);
        $default = $this->queue_settings($driver, 'default', self::QUEUE_DEFAULTS);
        $processed = ['default' => $default];
        foreach (array_keys($queues) as $name) {
            if ($name !== 'default') {
                $processed[$name] = $this->queue_settings($driver, (string)$name, $default);
            }
        }
        return $processed;
    }

    /**
     * @param array<string, int> $defaults
     * @return array<string, int>
     */
    private function queue_settings(string $driver, string $name, array $defaults): array
    {
        $path = "{$driver}.queues.{$name}";
        $settings = [];
        foreach ($defaults as $key => $default) {
            $settings[$key] = $this->int('queue', "{$path}.{$key}", $default, 0);
        }
        return $settings;
    }

    /** @return array{languages: list<string>, default: string, url_mode: string, ttl: int, cookie: string, session: string} */
    private function i18n(): array
    {
        $languages = $this->string_list('i18n', 'i18n.languages', ['en', 'ru']);
        $default = $this->str('i18n', 'i18n.default', 'en');
        if (!in_array($default, $languages, true)) {
            $this->errors[] = "config/i18n.php: 'i18n.default' must be one of 'i18n.languages'";
        }

        return [
            'languages' => $languages,
            'default'   => $default,
            'url_mode'  => $this->one_of('i18n', 'i18n.url_mode', 'prefix', ['prefix', 'param', 'none']),
            'ttl'       => $this->int('i18n', 'i18n.ttl', 0, 0),
            'cookie'    => $this->str('i18n', 'i18n.cookie', 'lang'),
            'session'   => $this->str('i18n', 'i18n.session', 'lang'),
        ];
    }

    // ── Typed readers: null/missing → default; wrong type → error + default ──

    private function str(string $file, string $path, string $default): string
    {
        $value = $this->cfg_nested($file, $path);
        if ($value === null) {
            return $default;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string)$value;
        }
        return $this->invalid($file, $path, 'a string', $value, $default);
    }

    private function int(string $file, string $path, int $default, ?int $min = null, ?int $max = null): int
    {
        $value = $this->cfg_nested($file, $path);
        if ($value === null) {
            return $default;
        }
        if (is_string($value) && preg_match('/^[+-]?\d+$/', trim($value)) === 1) {
            $value = (int)trim($value);
        }
        $expected = match (true) {
            $min !== null && $max !== null => "an integer between {$min} and {$max}",
            $min !== null => "an integer >= {$min}",
            default => 'an integer',
        };
        if (!is_int($value) || ($min !== null && $value < $min) || ($max !== null && $value > $max)) {
            return $this->invalid($file, $path, $expected, $value, $default);
        }
        return $value;
    }

    private function port(string $file, string $path, int $default): string
    {
        return (string)$this->int($file, $path, $default, 1, 65535);
    }

    private function bool(string $file, string $path, bool $default): bool
    {
        $value = $this->cfg_nested($file, $path);
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value) || is_int($value)) {
            $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool !== null && (is_string($value) || $value === 0 || $value === 1)) {
                return $bool;
            }
        }
        return $this->invalid($file, $path, 'a boolean', $value, $default);
    }

    /** @param list<string> $allowed */
    private function one_of(string $file, string $path, string $default, array $allowed): string
    {
        $value = $this->str($file, $path, $default);
        foreach ($allowed as $candidate) {
            if (strcasecmp(trim($value), $candidate) === 0) {
                return $candidate;
            }
        }
        $quoted = implode(', ', array_map(static fn (string $v): string => "'{$v}'", $allowed));
        $this->errors[] = "config/{$file}.php: '{$path}' must be one of {$quoted}, got '{$value}'";
        return $default;
    }

    /** $whole: the array is passed on as-is, so keys inside it are not reported as unread. */
    private function arr(string $file, string $path, array $default, bool $whole = true): array
    {
        if ($whole) {
            $this->read_whole[$file][$path] = true;
        }
        $value = $this->cfg_nested($file, $path);
        if ($value === null) {
            return $default;
        }
        if (is_array($value)) {
            return $value;
        }
        return $this->invalid($file, $path, 'an array', $value, $default);
    }

    /**
     * Trimmed non-empty strings; blank entries are dropped.
     *
     * @param list<string> $default
     * @return list<string>
     */
    private function string_list(string $file, string $path, array $default): array
    {
        $value = $this->arr($file, $path, $default);
        $list = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                return $this->invalid($file, $path, 'a list of strings', $value, $default);
            }
            $item = trim($item);
            if ($item !== '') {
                $list[] = $item;
            }
        }
        return $list;
    }

    private function path(string $key, string $default): string
    {
        return $this->fix_path($this->str('app', "paths.{$key}", $default));
    }

    private function timezone(string $file, string $path, string $default): string
    {
        $value = $this->str($file, $path, $default);
        if (!in_array($value, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) && $value !== 'UTC') {
            $this->errors[] = "config/{$file}.php: '{$path}' must be a valid timezone identifier, got '{$value}'";
            return $default;
        }
        return $value;
    }

    private function invalid(string $file, string $path, string $expected, mixed $value = null, mixed $default = null): mixed
    {
        $this->errors[] = "config/{$file}.php: '{$path}' must be {$expected}, got " . get_debug_type($value);
        return $default;
    }

    // ── Unread keys ──

    /** @param list<string> $keys */
    private function mark_read(string $file, array $keys): void
    {
        $this->read[$file][implode('.', $keys)] = true;
        while (array_pop($keys) !== null && $keys !== []) {
            $this->read_parents[$file][implode('.', $keys)] = true;
        }
    }

    /** A key in a framework file that no typed reader read is a typo or a dead setting. */
    private function check_unread_keys(): void
    {
        foreach (self::FRAMEWORK_FILES as $file) {
            if (!in_array($file, self::UNCHECKED_FILES, true)) {
                $this->check_unread($file, $this->configs[$file] ?? [], '');
            }
        }
    }

    private function check_unread(string $file, array $config, string $prefix): void
    {
        foreach ($config as $key => $value) {
            $path = $prefix === '' ? (string)$key : "{$prefix}.{$key}";
            if (isset($this->read_whole[$file][$path])) {
                continue;
            }
            if (isset($this->read_parents[$file][$path])) {
                if (is_array($value)) {
                    $this->check_unread($file, $value, $path);
                }
                continue;
            }
            if (!isset($this->read[$file][$path])) {
                $hint = $prefix === '' ? ' (app settings belong in their own config/<name>.php, read via CONFIG)' : '';
                $this->errors[] = "config/{$file}.php: unknown key '{$path}'{$hint}";
            }
        }
    }

    /** @param list<string> $required */
    private function require_keys(string $file, string $path, array $required): void
    {
        $value = $this->cfg_nested($file, $path, []);
        foreach ($required as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                $this->errors[] = "config/{$file}.php: '{$path}.{$key}' is required";
            }
        }
    }

    // ── Custom configs ──

    private function load_custom_configs(): array
    {
        $custom_configs = [];
        $paths = glob(rtrim($this->config_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.php') ?: [];

        foreach ($paths as $path) {
            $name = $this->config_name_from_file($path);
            if ($name === 'index' || in_array($name, self::FRAMEWORK_FILES, true)) {
                continue;
            }

            $resolved_path = realpath($path);
            if ($resolved_path === false || !is_file($resolved_path) || !is_readable($resolved_path)) {
                continue;
            }

            $config = $this->require_config($name, $resolved_path);
            if ($config === null) {
                continue;
            }

            $custom_configs[$name] = $config;
        }

        return $custom_configs;
    }

    private function config_name_from_file(string $path): string
    {
        $name = pathinfo($path, PATHINFO_FILENAME);
        $name = preg_replace('/(?<!^)[A-Z]/', '_$0', $name) ?? $name;
        $name = strtolower((string)$name);
        $name = preg_replace('/[^a-z0-9]+/', '_', $name) ?? $name;
        return trim($name, '_');
    }
}
