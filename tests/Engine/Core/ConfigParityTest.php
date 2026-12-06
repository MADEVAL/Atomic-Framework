<?php
declare(strict_types=1);

namespace Tests\Engine\Core;

use Engine\Atomic\Core\Config\ConfigLoader;
use Engine\Atomic\Core\Config\Env;
use Engine\Atomic\Core\Config\PhpConfigLoader;
use Engine\Atomic\Core\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Config Parity Test
 *
 * Verifies that ConfigLoader (env-based) and PhpConfigLoader (PHP-based)
 * produce identical F3 hive values when reading tests/fixtures/.env and tests/fixtures/config/.
 * Fixtures match Atomic-Framework-Application defaults (config/ and .env.example) with APP_* keys,
 * DB_PASSWORD, and related secrets filled in tests only so ENV and PHP loaders can be compared.
 */
class ConfigParityTest extends TestCase
{
    /** Hive values captured after ConfigLoader runs */
    private static array $env_data = [];

    /** Hive values captured after PhpConfigLoader runs */
    private static array $php_data = [];

    /**
     * Every top-level hive key that both loaders write.
     * Flat scalars and nested arrays are both included; capture uses $f3->get()
     * which returns the full value regardless of depth.
     */
    private static array $all_keys = [
        // ── Flat scalars ──────────────────────────────────────────────────────
        'APP_UUID', 'CACHE', 'CACHE_CONFIG', 'CACHE_PREFIX', 'DOMAIN', 'LANGUAGE',
        'ENCODING', 'TZ', 'APP_NAME', 'APP_KEY', 'APP_ENCRYPTION_KEY', 'DEBUG_MODE', 'DEBUG_LEVEL',
        'TELEMETRY_ACCESS_MODE', 'TELEMETRY_ACCESS_ALLOWED_ROLES', 'HTTP_ALLOWED_PRIVATE_HOSTS',
        'TELEMETRY_STATS_ENABLED', 'TELEMETRY_STATS_RETENTION_DAYS', 'TELEMETRY_STATS_EVENT_RETENTION_DAYS',
        'QUEUE_DRIVER', 'QUEUE_NAME',
        'TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT_ID',
        'UI', 'ENQ_UI_FIX', 'TEMP', 'LOGS', 'LOCALES', 'FONTS', 'FONTS_TEMP',
        'MIGRATIONS', 'MIGRATIONS_BUNDLED', 'MIGRATIONS_CORE',
        'SEEDS', 'SEEDS_BUNDLED', 'USER_PLUGINS', 'FRAMEWORK_ROUTES',
        // ── Arrays / nested ───────────────────────────────────────────────────
        'THEME', 'PORTS', 'WS',
        'DB_CONFIG', 'REDIS', 'MEMCACHED', 'MUTEX', 'MAIL',
        'MAILER', 'SESSION_CONFIG', 'JAR', 'CORS', 'RATE_LIMITER', 'QUOTA', 'QUEUE',
        'ACCESS', 'i18n', 'OAUTH', 'MONOPAY', 'CONFIG',
    ];

    // ── Setup ─────────────────────────────────────────────────────────────────

    public static function setUpBeforeClass(): void
    {
        $fixtures_dir = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'fixtures');
        if ($fixtures_dir === false) {
            self::fail('Could not resolve tests/fixtures/ directory');
        }
        $fixture_config_dir = $fixtures_dir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR;

        defined('ATOMIC_DIR')       || define('ATOMIC_DIR', $fixtures_dir);
        defined('ATOMIC_CONFIG')    || define('ATOMIC_CONFIG', $fixture_config_dir);

        $framework = realpath(dirname(__DIR__, 3));
        self::assertNotFalse($framework, 'Framework root not found');

        defined('ATOMIC_FRAMEWORK') || define('ATOMIC_FRAMEWORK', $framework . DIRECTORY_SEPARATOR);
        defined('ATOMIC_ENGINE')    || define('ATOMIC_ENGINE', ATOMIC_FRAMEWORK . 'engine' . DIRECTORY_SEPARATOR);

        $env_file = $fixtures_dir . DIRECTORY_SEPARATOR . '.env';

        self::assertFileExists($env_file,    'Fixture .env must exist');
        self::assertDirectoryExists($fixture_config_dir, 'Fixture config/ directory must exist');

        $f3 = \Base::instance();

        $get_hive = \Closure::bind(fn() => $this->hive, $f3, \Base::class);
        $set_hive = \Closure::bind(fn(array $h) => ($this->hive = $h), $f3, \Base::class);

        $clean_hive = $get_hive();

        // ── Run ENV loader, capture hive ──────────────────────────────────────
        ConfigLoader::init($f3, $env_file);
        self::$env_data = self::capture_hive($f3);

        // ── Full hive reset ───────────────────────────────────────────────────
        $set_hive($clean_hive);

        // ── Run PHP loader against fixture config, capture hive ───────────────
        $php_loader = new class($f3) extends PhpConfigLoader {
            public function set_config_path(string $path): void
            {
                $this->config_path = $path;
            }
        };
        $php_loader->set_config_path($fixture_config_dir);
        // Same boot order as Bootstrap: secrets from .env, read by config/*.php via env().
        Env::load($env_file);
        try {
            $php_loader->load();
        } finally {
            Env::reset();
        }
        self::$php_data = self::capture_hive($f3);

        $set_hive($clean_hive);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function capture_hive(\Base $f3): array
    {
        $result = [];
        foreach (self::$all_keys as $key) {
            $result[$key] = $f3->get($key);
        }
        return $result;
    }

    // ── Parity tests (one per hive key) ───────────────────────────────────────

    public static function all_keys_provider(): array
    {
        return array_map(fn($k) => [$k], self::$all_keys);
    }

    #[DataProvider('all_keys_provider')]
    public function test_hive_key_parity(string $key): void
    {
        $env_val = self::$env_data[$key] ?? null;
        $php_val = self::$php_data[$key] ?? null;

        $this->assertSame(
            $env_val,
            $php_val,
            "Hive key '{$key}' differs between ENV and PHP loaders.\n"
            . '  ENV: ' . json_encode($env_val, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
            . '  PHP: ' . json_encode($php_val, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );
    }

    // ── Sanity: loaders actually loaded real values (not empty stubs) ─────────

    public function test_http_allowed_private_hosts_env_string_and_php_array_give_same_list(): void
    {
        foreach (['ENV' => self::$env_data, 'PHP' => self::$php_data] as $loader => $data) {
            $this->assertSame(['Atomic-Woo.local', 'shop.test'], $data['HTTP_ALLOWED_PRIVATE_HOSTS'], $loader);
        }
    }

    public function test_oauth_values_are_read_from_fixtures_not_defaults(): void
    {
        foreach (['ENV' => self::$env_data, 'PHP' => self::$php_data] as $loader => $data) {
            $this->assertSame(120, $data['OAUTH']['telegram']['auth_max_age'] ?? null, "{$loader} auth_max_age");
            $this->assertSame('fixture_bot', $data['OAUTH']['telegram']['bot_username'] ?? null, "{$loader} bot_username");
            $this->assertSame('/auth/telegram/fixture-callback', $data['OAUTH']['telegram']['callback_url'] ?? null, "{$loader} callback_url");
            $this->assertSame('fixture-google-client-id', $data['OAUTH']['google']['client_id'] ?? null, "{$loader} client_id");
        }
        $this->assertSame(self::$env_data['OAUTH'], self::$php_data['OAUTH']);
    }

    public function test_app_name_is_non_empty(): void
    {
        $this->assertNotEmpty(self::$env_data['APP_NAME'], 'ENV APP_NAME must not be empty');
        $this->assertNotEmpty(self::$php_data['APP_NAME'], 'PHP APP_NAME must not be empty');
    }

    public function test_domain_is_non_empty(): void
    {
        $this->assertNotEmpty(self::$env_data['DOMAIN'], 'ENV DOMAIN must not be empty');
        $this->assertNotEmpty(self::$php_data['DOMAIN'], 'PHP DOMAIN must not be empty');
    }

    public function test_db_config_has_required_keys(): void
    {
        $required = ['driver', 'host', 'port', 'db', 'username', 'charset', 'collation',
                     'prefix'];
        foreach ($required as $k) {
            $this->assertArrayHasKey($k, self::$php_data['DB_CONFIG'], "DB_CONFIG missing '{$k}'");
        }
        $this->assertSame('atomic_',       self::$php_data['DB_CONFIG']['prefix']);
    }

    public function test_redis_has_constant_prefix_fields(): void
    {
        $this->assertArrayHasKey('password', self::$php_data['REDIS']);
        $this->assertArrayHasKey('db', self::$php_data['REDIS']);
        $this->assertSame('atomic.',       self::$php_data['REDIS']['prefix']);
    }

    public function test_f3_hive_ttl_is_enabled_in_both_loader_fixtures(): void
    {
        $this->assertSame(true, self::$env_data['CACHE_CONFIG']['f3_hive_ttl']);
        $this->assertSame(true, self::$php_data['CACHE_CONFIG']['f3_hive_ttl']);
    }

    public function test_mailer_bridge_is_populated(): void
    {
        $this->assertSame('127.0.0.1', self::$php_data['MAILER']['smtp']['host']);
        $this->assertSame(587, self::$php_data['MAILER']['smtp']['port']);
        $this->assertSame('tls', self::$php_data['MAILER']['smtp']['scheme']);
        $this->assertSame('no-reply@example.com', self::$php_data['MAILER']['from_mail']);
        $this->assertTrue(self::$php_data['MAILER']['force_tls']);
    }

    public function test_session_kill_on_suspect_is_bool(): void
    {
        $this->assertIsBool(self::$env_data['SESSION_CONFIG']['kill_on_suspect']);
        $this->assertIsBool(self::$php_data['SESSION_CONFIG']['kill_on_suspect']);
    }

    public function test_session_redis_prefix_matches_between_loaders(): void
    {
        $this->assertSame('atomic.session.', self::$env_data['SESSION_CONFIG']['redis_prefix']);
        $this->assertSame('atomic.session.', self::$php_data['SESSION_CONFIG']['redis_prefix']);
    }

    public function test_cors_credentials_is_bool(): void
    {
        $this->assertIsBool(self::$env_data['CORS']['credentials']);
        $this->assertIsBool(self::$php_data['CORS']['credentials']);
    }

    public function test_rate_limiter_has_default_policies(): void
    {
        $this->assertSame('open', self::$php_data['RATE_LIMITER']['fail']);
        $this->assertArrayHasKey('default', self::$php_data['RATE_LIMITER']['policies']);
        $this->assertArrayHasKey('api', self::$php_data['RATE_LIMITER']['policies']);
        $this->assertArrayHasKey('user', self::$php_data['RATE_LIMITER']['policies']);
    }

    public function test_quota_config_defaults_empty(): void
    {
        $this->assertSame([], self::$env_data['QUOTA']['operations']);
        $this->assertSame([], self::$env_data['QUOTA']['quotas']);
        $this->assertSame([], self::$php_data['QUOTA']['operations']);
        $this->assertSame([], self::$php_data['QUOTA']['quotas']);
    }

    public function test_queue_has_db_and_redis_drivers(): void
    {
        $this->assertArrayHasKey('db', self::$php_data['QUEUE']);
        $this->assertArrayHasKey('redis',    self::$php_data['QUEUE']);
        $this->assertSame('atomic.queue.', self::$env_data['QUEUE']['redis']['prefix']);
        $this->assertSame('atomic.queue.', self::$php_data['QUEUE']['redis']['prefix']);
    }

    public function test_i18n_languages_is_array_with_values(): void
    {
        $this->assertIsArray(self::$php_data['i18n']['languages']);
        $this->assertNotEmpty(self::$php_data['i18n']['languages']);
    }

    public function test_jar_stable_cookie_fields(): void
    {
        $jar = self::$php_data['JAR'];
        foreach (['lifetime', 'path', 'secure', 'httponly', 'samesite'] as $k) {
            $this->assertArrayHasKey($k, $jar, "JAR missing key '{$k}'");
        }
        $this->assertIsBool($jar['secure']);
        $this->assertIsBool($jar['httponly']);
        $this->assertIsInt($jar['lifetime']);
        $this->assertNotEmpty($jar['path']);
    }

    // ── F3 cache bridge unit tests ────────────────────────────────────────────

    #[DataProvider('f3_cache_setting_provider')]
    public function test_build_f3_cache_setting(array $cache_config, string|false $expected): void
    {
        $loader = new class(\Base::instance()) extends ConfigLoader {
            public function public_build_f3_cache_setting(array $cache_config): string|false
            {
                return $this->build_f3_cache_setting($cache_config);
            }
        };

        $this->assertSame($expected, $loader->public_build_f3_cache_setting($cache_config));
    }

    public static function f3_cache_setting_provider(): array
    {
        return [
            'folder driver' => [['default' => 'folder'], CacheManager::FAT_FREE_CACHE_BRIDGE_SENTINEL],
            'redis driver' => [['default' => 'redis'], CacheManager::FAT_FREE_CACHE_BRIDGE_SENTINEL],
            'memcached driver' => [['default' => 'memcached'], CacheManager::FAT_FREE_CACHE_BRIDGE_SENTINEL],
            'db driver' => [['default' => 'db'], CacheManager::FAT_FREE_CACHE_BRIDGE_SENTINEL],
            'legacy memcache driver' => [['default' => 'memcache'], false],
            'false string driver' => [['default' => 'false'], false],
            'missing driver' => [[], false],
        ];
    }

    // ── parse_env unit tests ──────────────────────────────────────────────────

    public function test_parse_env_reads_key_value_pairs(): void
    {
        $file = sys_get_temp_dir() . '/test_parse_env_' . uniqid() . '.env';
        file_put_contents($file, "FOO=bar\nBAZ=qux\n");

        $loader = new class(\Base::instance()) extends ConfigLoader {
            public function public_parse_env(string $file): array { return $this->parse_env($file); }
        };

        $result = $loader->public_parse_env($file);
        unlink($file);

        $this->assertSame(['FOO' => 'bar', 'BAZ' => 'qux'], $result);
    }

    public function test_parse_env_skips_comments_and_blank_lines(): void
    {
        $file = sys_get_temp_dir() . '/test_parse_env_comments_' . uniqid() . '.env';
        file_put_contents($file, "# comment\n\nFOO=bar\n# another\nBAZ=qux\n");

        $loader = new class(\Base::instance()) extends ConfigLoader {
            public function public_parse_env(string $file): array { return $this->parse_env($file); }
        };

        $result = $loader->public_parse_env($file);
        unlink($file);

        $this->assertSame(['FOO' => 'bar', 'BAZ' => 'qux'], $result);
    }

    public function test_parse_env_strips_inline_comments(): void
    {
        $file = sys_get_temp_dir() . '/test_parse_env_inline_' . uniqid() . '.env';
        file_put_contents($file, "FOO=bar # inline comment\nBAZ=qux\n");

        $loader = new class(\Base::instance()) extends ConfigLoader {
            public function public_parse_env(string $file): array { return $this->parse_env($file); }
        };

        $result = $loader->public_parse_env($file);
        unlink($file);

        $this->assertSame(['FOO' => 'bar', 'BAZ' => 'qux'], $result);
    }

    public function test_parse_env_returns_empty_for_missing_file(): void
    {
        $loader = new class(\Base::instance()) extends ConfigLoader {
            public function public_parse_env(string $file): array { return $this->parse_env($file); }
        };

        $this->assertSame([], $loader->public_parse_env('/nonexistent/path/.env'));
    }

    // ── PhpConfigLoader cfg / cfg_nested unit tests ───────────────────────────

    public function test_php_loader_cfg_returns_value(): void
    {
        $loader = new class(\Base::instance()) extends PhpConfigLoader {
            public function set_configs(array $c): void { $this->configs = $c; }
            public function public_cfg(string $file, string $key, mixed $default = null): mixed
            {
                return $this->cfg($file, $key, $default);
            }
        };
        $loader->set_configs(['app' => ['name' => 'MyApp', 'debug' => true]]);

        $this->assertSame('MyApp', $loader->public_cfg('app', 'name'));
        $this->assertSame(true,    $loader->public_cfg('app', 'debug'));
        $this->assertSame('def',   $loader->public_cfg('app', 'missing', 'def'));
        $this->assertNull($loader->public_cfg('nonexistent', 'key'));
    }

    public function test_php_loader_cfg_nested_resolves_dot_path(): void
    {
        $loader = new class(\Base::instance()) extends PhpConfigLoader {
            public function set_configs(array $c): void { $this->configs = $c; }
            public function public_cfg_nested(string $file, string $dot_path, mixed $default = null): mixed
            {
                return $this->cfg_nested($file, $dot_path, $default);
            }
        };
        $loader->set_configs([
            'database' => [
                'connections' => [
                    'mysql' => ['host' => 'db.example.com', 'port' => 3306],
                ],
            ],
        ]);

        $this->assertSame(
            ['host' => 'db.example.com', 'port' => 3306],
            $loader->public_cfg_nested('database', 'connections.mysql')
        );
        $this->assertSame(
            'db.example.com',
            $loader->public_cfg_nested('database', 'connections.mysql.host')
        );
        $this->assertSame(
            'fallback',
            $loader->public_cfg_nested('database', 'connections.mysql.missing', 'fallback')
        );
    }
}
