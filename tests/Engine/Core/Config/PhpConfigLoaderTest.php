<?php
declare(strict_types=1);

namespace Tests\Engine\Core\Config;

use Engine\Atomic\Auth\ConfigUserStore;
use Engine\Atomic\Cache\Drivers\Redis as RedisCache;
use Engine\Atomic\Core\CacheManager;
use Engine\Atomic\Core\Config\PhpConfigLoader;
use Engine\Atomic\Core\ConnectionManager;
use Engine\Atomic\Quota\QuotaLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\QuotaPlans;
use Tests\Support\ReflectionHelper;
use Tests\Support\TempPath;
use Tests\Support\TestConfig;
use Tests\Support\TestQuotaStore;

final class PhpConfigLoaderTest extends TestCase
{
    private \Base $f3;
    /** @var list<string> */
    private array $config_dirs = [];

    protected function setUp(): void
    {
        $this->f3 = \Base::instance();
    }

    protected function tearDown(): void
    {
        foreach ($this->config_dirs as $dir) {
            TempPath::remove($dir);
        }
        $this->f3->set('CACHE', false);
        $this->f3->clear('CACHE_CONFIG');
        ReflectionHelper::set(CacheManager::instance(), 'hive', []);
        ReflectionHelper::set(CacheManager::instance(), 'store', null);
        TempPath::remove(ATOMIC_DIR . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'cache');
    }

    /**
     * Writes each entry as config/<name>.php (arrays are exported, strings are
     * written verbatim) and returns a loader pointed at that directory.
     *
     * @param array<string, array<mixed>|string> $files
     */
    private function loader(array $files, bool $initialize_cache = true): PhpConfigLoader
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'atomic_php_cfg_' . uniqid('', true) . DIRECTORY_SEPARATOR;
        mkdir($dir);
        $this->config_dirs[] = $dir;
        foreach ($files as $name => $config) {
            $source = is_string($config) ? $config : "<?php\nreturn " . var_export($config, true) . ";\n";
            file_put_contents($dir . $name . '.php', $source);
        }

        $loader = new class($this->f3, $initialize_cache) extends PhpConfigLoader {
            public function set_config_path(string $path): void
            {
                $this->config_path = $path;
            }
            public function set_configs(array $configs): void
            {
                $this->configs = $configs;
            }
            public function public_cfg(string $file, string $key, mixed $default = null): mixed
            {
                return $this->cfg($file, $key, $default);
            }
            public function public_cfg_nested(string $file, string $dot_path, mixed $default = null): mixed
            {
                return $this->cfg_nested($file, $dot_path, $default);
            }
            public function public_build_f3_cache_setting(array $cache_config): string|false
            {
                return $this->build_f3_cache_setting($cache_config);
            }
        };
        $loader->set_config_path($dir);
        return $loader;
    }

    /** @param array<string, array<mixed>|string> $files */
    private function load(array $files): array
    {
        return $this->loader($files)->load();
    }

    public function test_load_sets_hive_values(): void
    {
        $this->load([
            'app' => ['name' => 'LoadTest', 'key' => 'my-key', 'uuid' => 'test-uuid', 'domain' => 'https://load.test/', 'debug' => true],
            'database' => [
                'default' => 'mysql',
                'connections' => ['mysql' => ['driver' => 'mysql', 'db' => 'testdb', 'username' => 'root', 'password' => 'secret']],
                'prefix' => 'custom_',
            ],
        ]);

        $this->assertSame('LoadTest', $this->f3->get('APP_NAME'));
        $this->assertSame('my-key', $this->f3->get('APP_KEY'));
        $this->assertSame('test-uuid', $this->f3->get('APP_UUID'));
        $this->assertSame('true', $this->f3->get('DEBUG_MODE'));

        $db_config = $this->f3->get('DB_CONFIG');
        $this->assertSame('mysql', $db_config['driver']);
        $this->assertSame('testdb', $db_config['db']);
        $this->assertSame('root', $db_config['username']);
        $this->assertSame('custom_', $db_config['prefix']);
    }

    public function test_load_normalizes_bare_domain_to_http_origin(): void
    {
        $this->load(['app' => ['domain' => 'localhost:8000']]);

        $this->assertSame('http://localhost:8000/', $this->f3->get('DOMAIN'));
        $this->assertSame('localhost', $this->f3->get('HOST'));
        $this->assertSame('http', $this->f3->get('SCHEME'));
        $this->assertSame(8000, $this->f3->get('PORT'));
    }

    public function test_load_preserves_explicit_https_domain_origin(): void
    {
        $this->load(['app' => ['domain' => 'https://example.com']]);

        $this->assertSame('https://example.com/', $this->f3->get('DOMAIN'));
        $this->assertSame('https', $this->f3->get('SCHEME'));
        $this->assertSame(443, $this->f3->get('PORT'));
    }

    public function test_load_sets_telemetry_access_roles(): void
    {
        $this->load(['app' => ['telemetry' => ['access_mode' => 'auth', 'access_allowed_roles' => ['admin', ' support ', '', 'viewer']]]]);

        $this->assertSame('auth', $this->f3->get('TELEMETRY_ACCESS_MODE'));
        $this->assertSame(['admin', 'support', 'viewer'], $this->f3->get('TELEMETRY_ACCESS_ALLOWED_ROLES'));
    }

    public function test_load_sets_dump_retention_without_creating_a_dump_channel(): void
    {
        $this->load(['logging' => [
            'dumps_max_days' => 11,
            'channels' => ['atomic' => ['driver' => 'file', 'path' => 'atomic.log', 'level' => 'debug', 'max_days' => 30]],
        ]]);

        $logging = $this->f3->get('LOG_CHANNELS');
        $this->assertSame(11, $logging['dumps_max_days']);
        $this->assertArrayNotHasKey('dumps', $logging['channels']);
        $this->assertArrayHasKey('atomic', $logging['channels']);
    }

    public function test_load_sets_auth_rate_limit_from_config(): void
    {
        $this->load(['rate_limiter' => ['auth' => ['max_attempts' => 4, 'window_seconds' => 150, 'lockout_seconds' => 700]]]);

        $this->assertSame(['max_attempts' => 4, 'window_seconds' => 150, 'lockout_seconds' => 700], $this->f3->get('AUTH_RATE_LIMIT'));
    }

    public function test_load_sets_auth_rate_limit_defaults_when_missing(): void
    {
        $this->load([]);

        $this->assertSame(['max_attempts' => 5, 'window_seconds' => 300, 'lockout_seconds' => 900], $this->f3->get('AUTH_RATE_LIMIT'));
    }

    public function test_load_accepts_database_key_alias(): void
    {
        $this->load(['database' => ['default' => 'mysql', 'connections' => ['mysql' => ['driver' => 'mysql', 'database' => 'alias_db', 'port' => 3306]]]]);

        $this->assertSame('alias_db', $this->f3->get('DB_CONFIG.db'));
    }

    public function test_load_reads_access_guards_from_storage(): void
    {
        $store = new ConfigUserStore(ATOMIC_DIR);
        $path = $store->path();
        $backup = is_file($path) ? (string)file_get_contents($path) : null;

        try {
            $store->upsert_user(
                'telemetry',
                'viewer',
                '11111111-1111-4111-8111-111111111111',
                password_hash('secret', PASSWORD_DEFAULT),
                ['telemetry.viewer', 'telemetry.admin'],
            );

            $this->load([]);

            $user = $this->f3->get('ACCESS.guards.telemetry.users.viewer');
            $this->assertSame('11111111-1111-4111-8111-111111111111', $user['id']);
            $this->assertSame('viewer', $user['username']);
            $this->assertSame(['telemetry.viewer', 'telemetry.admin'], $user['roles']);
        } finally {
            if ($backup === null) {
                @unlink($path);
            } else {
                @file_put_contents($path, $backup);
            }
        }
    }

    public function test_load_sets_redis_config(): void
    {
        $this->load([
            'cache' => ['prefix' => 'atomic.cache.'],
            'database' => ['redis' => ['host' => '10.0.0.1', 'port' => 6380, 'password' => 'secret', 'db' => 2, 'prefix' => 'atomic.redis.']],
        ]);

        $this->assertSame([
            'host' => '10.0.0.1',
            'port' => '6380',
            'password' => 'secret',
            'db' => 2,
            'prefix' => 'atomic.redis.',
        ], $this->f3->get('REDIS'));
    }

    public function test_load_enables_f3_cache_bridge_for_folder_cache(): void
    {
        $this->load(['cache' => ['default' => 'folder', 'path' => 'tmp/cache/', 'prefix' => 'atomic.cache.']]);

        $this->assertSame(CacheManager::FAT_FREE_CACHE_BRIDGE_SENTINEL, $this->f3->get('CACHE'));
        $cache_config = $this->f3->get('CACHE_CONFIG');
        $this->assertSame('folder', $cache_config['default']);
        $this->assertSame('atomic.cache.', $cache_config['prefix']);
        $this->assertStringEndsWith('/tmp/cache/', $cache_config['path']);
    }

    #[DataProvider('bridged_cache_drivers')]
    public function test_load_enables_f3_cache_bridge_for_supported_drivers(string $driver): void
    {
        $this->load(['cache' => ['default' => $driver]]);

        $this->assertSame(CacheManager::FAT_FREE_CACHE_BRIDGE_SENTINEL, $this->f3->get('CACHE'));
        $this->assertSame($driver, $this->f3->get('CACHE_CONFIG.default'));
    }

    public static function bridged_cache_drivers(): array
    {
        return ['redis' => ['redis'], 'memcached' => ['memcached'], 'db' => ['db']];
    }

    #[DataProvider('f3_cache_setting_provider')]
    public function test_build_f3_cache_setting(array $cache_config, string|false $expected): void
    {
        $this->assertSame($expected, $this->loader([])->public_build_f3_cache_setting($cache_config));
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

    public function test_load_resolves_configured_redis_cache_after_loading_connection_config(): void
    {
        $this->skip_if_redis_unavailable();
        $redis_config = TestConfig::redis(['prefix' => 'atomic.config_loader_regression.']);

        $this->load([
            'app' => ['key' => 'cache-order-test'],
            'cache' => ['default' => 'redis', 'path' => 'tmp/cache/', 'prefix' => 'atomic.config_loader_regression.'],
            'database' => ['default' => 'mysql', 'connections' => ['mysql' => ['driver' => 'mysql']], 'redis' => $redis_config],
        ]);

        $this->assertInstanceOf(RedisCache::class, CacheManager::instance()->store());
    }

    public function test_load_sets_mail_config(): void
    {
        $this->load(['mail' => ['driver' => 'smtp', 'host' => 'mail.test.com', 'port' => 465, 'from_address' => 'test@test.com']]);

        $mail = $this->f3->get('MAIL');
        $this->assertSame('smtp', $mail['driver']);
        $this->assertSame('mail.test.com', $mail['host']);
        $this->assertSame('test@test.com', $mail['from_address']);

        $this->assertSame('mail.test.com', $this->f3->get('MAILER.smtp.host'));
        $this->assertSame(465, $this->f3->get('MAILER.smtp.port'));
        $this->assertSame('test@test.com', $this->f3->get('MAILER.from_mail'));
    }

    public function test_load_sets_session_config(): void
    {
        $this->load(['session' => ['driver' => 'redis', 'lifetime' => 7200, 'cookie' => 'my_session']]);

        $session = $this->f3->get('SESSION_CONFIG');
        $this->assertSame('redis', $session['driver']);
        $this->assertSame('7200', $session['lifetime']);
        $this->assertSame('my_session', $session['cookie']);
        $this->assertSame('atomic.session.', $session['redis_prefix']);
    }

    public function test_load_sets_cors(): void
    {
        $this->load(['app' => ['cors' => ['origin' => 'https://allowed.com', 'credentials' => true, 'ttl' => 3600]]]);

        $cors = $this->f3->get('CORS');
        $this->assertSame('https://allowed.com', $cors['origin']);
        $this->assertTrue($cors['credentials']);
        $this->assertSame(3600, $cors['ttl']);
    }

    public function test_load_sets_i18n(): void
    {
        $this->load(['i18n' => ['i18n' => ['languages' => ['en', 'fr', 'de'], 'default' => 'fr', 'url_mode' => 'prefix']]]);

        $i18n = $this->f3->get('i18n');
        $this->assertSame(['en', 'fr', 'de'], $i18n['languages']);
        $this->assertSame('fr', $i18n['default']);
    }

    public function test_load_builds_queue_config_with_named_queues_inheriting_default(): void
    {
        $this->load(['queue' => [
            'db' => ['queues' => [
                'default' => ['delay' => 5, 'max_attempts' => 3],
                'email' => ['delay' => 10, 'max_attempts' => 5],
            ]],
            'redis' => ['prefix' => 'atomic.queue.'],
        ]]);

        $queue = $this->f3->get('QUEUE');
        $db_queues = $queue['db']['queues'];
        $this->assertSame(5, $db_queues['default']['delay']);
        $this->assertSame(10, $db_queues['email']['delay']);
        $this->assertSame(5, $db_queues['email']['max_attempts']);
        $this->assertSame(20, $db_queues['email']['timeout']);
        $this->assertSame('atomic.queue.', $queue['redis']['prefix']);
    }

    public function test_quota_docs_example_is_usable(): void
    {
        $this->load([
            'quota' => QuotaPlans::docs_hive(),
            'cache' => ['default' => 'folder', 'prefix' => 'atomic.'],
        ]);

        try {
            $quota = $this->f3->get('QUOTA');
            $this->assertSame(['spam_check', 'seo_headline'], $quota['operations']);
            $this->assertSame(500, $quota['quotas']['free']['credits']);
            $this->assertSame(20000, $quota['quotas']['pro']['credits']);
            $this->assertSame(
                [['limit' => 30, 'window' => 3600]],
                $quota['quotas']['pro']['operations']['seo_headline']['pacing']
            );

            $limiter = new QuotaLimiter(new TestQuotaStore());
            $this->assertSame(500, $limiter->plan('free')->credits);
            $this->assertSame(20000, $limiter->plan('pro')->credits);
            $limiter->quota_set('user:1', 500, 60);
            $this->assertTrue($limiter->quota_reserve('user:1', 'a', $limiter->plan('free'), 'spam_check')->allowed);
            $this->assertSame(499, $limiter->quota_get('user:1'));
        } finally {
            QuotaLimiter::reset();
        }
    }

    public function test_quota_fail_mode_is_loaded(): void
    {
        $this->load(['quota' => ['fail' => 'closed', 'operations' => [], 'quotas' => []]]);

        $this->assertSame('closed', $this->f3->get('QUOTA')['fail']);
        $this->assertSame([], $this->f3->get('QUOTA')['operations']);
        $this->assertSame([], $this->f3->get('QUOTA')['quotas']);
    }

    public function test_custom_configs_load_under_config_namespace_only(): void
    {
        $configs = $this->load([
            'feature_flags' => ['enabled' => true, 'quota' => 1000, 'providers' => ['primary']],
            'billing' => ['mode' => 'test'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite']]],
            'index' => "<?php\nreturn ['ignored' => true];\n",
        ]);

        $this->assertSame([
            'billing' => ['mode' => 'test'],
            'feature_flags' => ['enabled' => true, 'quota' => 1000, 'providers' => ['primary']],
        ], $this->f3->get('CONFIG'));
        $this->assertSame($this->f3->get('CONFIG'), $configs['_custom']);
    }

    public function test_load_config_preserves_special_characters(): void
    {
        $password = 'p@ss#word=42!$%&*?:/\\[]{}()';
        $loader = $this->loader(['database' => [
            'default' => 'mysql',
            'connections' => ['mysql' => ['driver' => 'mysql', 'password' => $password]],
        ]], false);

        $this->assertSame($password, $loader->load_config('database')['connections']['mysql']['password'] ?? null);
    }

    public function test_cfg_returns_value(): void
    {
        $loader = $this->loader([]);
        $loader->set_configs(['app' => ['name' => 'MyApp', 'debug' => true]]);

        $this->assertSame('MyApp', $loader->public_cfg('app', 'name'));
        $this->assertSame(true, $loader->public_cfg('app', 'debug'));
        $this->assertSame('def', $loader->public_cfg('app', 'missing', 'def'));
        $this->assertNull($loader->public_cfg('nonexistent', 'key'));
    }

    public function test_cfg_nested_resolves_dot_path(): void
    {
        $loader = $this->loader([]);
        $loader->set_configs(['database' => ['connections' => ['mysql' => ['host' => 'db.example.com', 'port' => 3306]]]]);

        $this->assertSame(['host' => 'db.example.com', 'port' => 3306], $loader->public_cfg_nested('database', 'connections.mysql'));
        $this->assertSame('db.example.com', $loader->public_cfg_nested('database', 'connections.mysql.host'));
        $this->assertSame('fallback', $loader->public_cfg_nested('database', 'connections.mysql.missing', 'fallback'));
    }

    private function skip_if_redis_unavailable(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('ext-redis not loaded');
        }

        $this->f3->set('REDIS', TestConfig::redis());

        $redis = ConnectionManager::instance()->get_redis(false);
        TestConfig::reset_managers();

        if (!$redis instanceof \Redis) {
            $this->markTestSkipped('Redis is not reachable through ConnectionManager');
        }
    }
}
