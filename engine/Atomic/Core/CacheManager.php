<?php
declare(strict_types=1);
namespace Engine\Atomic\Core;

if (!defined('ATOMIC_START')) exit;

use Engine\Atomic\Cache\Drivers\DB;
use Engine\Atomic\Cache\Interfaces\CacheStoreInterface;
use Engine\Atomic\Cache\Interfaces\WritableProbeCacheStoreInterface;
use Engine\Atomic\Cache\Drivers\Folder;
use Engine\Atomic\Cache\Drivers\Memcached;
use Engine\Atomic\Cache\Drivers\Redis as RedisCache;
use Engine\Atomic\Core\Traits\Singleton;

class CacheManager
{
    use Singleton;

    private function __construct() {}

    public const FAT_FREE_CACHE_BRIDGE_SENTINEL = 'atomic';

    private const DRIVER_REDIS = 'redis';
    private const DRIVER_MEMCACHED = 'memcached';
    private const DRIVER_FOLDER = 'folder';
    private const DRIVER_DB = 'db';
    private const SUPPORTED_DRIVERS = [
        self::DRIVER_REDIS,
        self::DRIVER_MEMCACHED,
        self::DRIVER_FOLDER,
        self::DRIVER_DB,
    ];
    private const DRIVER_PRIORITY = [
        self::DRIVER_REDIS,
        self::DRIVER_MEMCACHED,
        self::DRIVER_DB,
        self::DRIVER_FOLDER,
    ];
    
    /** @return list<string> */
    public static function supported_drivers(): array
    {
        return self::SUPPORTED_DRIVERS;
    }

    public static function supports_driver(string $driver): bool
    {
        return in_array(strtolower(trim($driver)), self::SUPPORTED_DRIVERS, true);
    }

    protected array $hive = [];
    protected ?CacheStoreInterface $store = null;

    public function redis(): RedisCache
    {
        if (isset($this->hive[self::DRIVER_REDIS])) {
            return $this->hive[self::DRIVER_REDIS];
        }

        if (!extension_loaded(self::DRIVER_REDIS)) {
            throw new \RuntimeException('The redis PHP extension is not loaded.');
        }

        $atomic = App::instance();
        try {
            $redis = ConnectionManager::instance()->get_redis();
            $namespace = (string)$atomic->get('REDIS.prefix');
            $cache = new RedisCache($redis, $namespace);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Redis cache unavailable: ' . $e->getMessage(), 0, $e);
        }

        $this->hive[self::DRIVER_REDIS] = $cache;

        return $cache;
    }


    public function db(): DB {
        if (isset($this->hive[self::DRIVER_DB])) {
            return $this->hive[self::DRIVER_DB];
        }

        $this->hive[self::DRIVER_DB] = new DB(ConnectionManager::instance()->get_db(false));
        return $this->hive[self::DRIVER_DB];
    }

    public function folder(): Folder
    {
        if (isset($this->hive[self::DRIVER_FOLDER])) {
            return $this->hive[self::DRIVER_FOLDER];
        }

        $config = $this->cache_config(App::instance());
        $path = (string)($config['path'] ?? '');
        $namespace = (string)($config['prefix'] ?? '');

        $this->hive[self::DRIVER_FOLDER] = new Folder($path, $namespace);
        return $this->hive[self::DRIVER_FOLDER];
    }

    public function memcached(): Memcached
    {
        if (isset($this->hive[self::DRIVER_MEMCACHED])) {
            return $this->hive[self::DRIVER_MEMCACHED];
        }

        if (!extension_loaded(self::DRIVER_MEMCACHED)) {
            throw new \RuntimeException('The memcached PHP extension is not loaded.');
        }

        $atomic = App::instance();

        try {
            $mc = ConnectionManager::instance()->get_memcached();
        } catch (\Throwable $e) {
            throw new \RuntimeException('Memcached cache unavailable: ' . $e->getMessage(), 0, $e);
        }

        $namespace = (string)$atomic->get('MEMCACHED.prefix');
        $cache = new Memcached($mc, $namespace);

        $this->hive[self::DRIVER_MEMCACHED] = $cache;

        return $cache;
    }

    public function cascade(): CacheStoreInterface
    {
        $drivers = $this->cascade_drivers();
        foreach ($drivers as $driver) {
            try {
                $cache = $this->driver($driver);

                if ($cache !== null && $this->health_check($cache)) {
                    return $cache;
                }
            } catch (\Throwable $e) {
                Log::error(ucfirst($driver) . ' health check error: ' . $e->getMessage());
            }
        }

        return $this->folder();
    }

    private function health_check(CacheStoreInterface $cache): bool
    {
        /*
         * A failing can_write() behaves exactly like a failed generic probe:
         * the cascade falls through to the next driver.
         */
        if ($cache instanceof WritableProbeCacheStoreInterface) {
            try {
                if ($cache->can_write()) {
                    return true;
                }
                Log::warning('Cache health check failed: store is not writable.');
                return false;
            } catch (\Throwable $e) {
                Log::warning('Cache health check failed: ' . $e->getMessage());
                return false;
            }
        }

        $test_key = '_atomic_healthcheck';

        try {
            if (!$cache->set($test_key, '1', 3)) {
                Log::warning('Cache health check write failed.');
                return false;
            }

            if ($cache->get($test_key) != '1') {
                Log::warning('Cache health check read verification failed.');
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Cache health check failed: ' . $e->getMessage());
            return false;
        } finally {
            try {
                $cache->clear($test_key);
            } catch (\Throwable $e) {
                Log::warning('Cache health check cleanup failed: ' . $e->getMessage());
            }
        }
    }

    public function resolve(): CacheStoreInterface
    {
        return $this->store = $this->cascade();
    }

    public function store(): CacheStoreInterface
    {
        return $this->store ?? $this->resolve();
    }

    public function configured(): ?CacheStoreInterface
    {
        $driver = $this->configured_driver(App::instance());

        return $driver !== null ? $this->driver($driver) : null;
    }

    protected function driver(string $driver): ?CacheStoreInterface
    {
        return match ($driver) {
            self::DRIVER_REDIS => extension_loaded(self::DRIVER_REDIS) ? $this->redis() : null,
            self::DRIVER_MEMCACHED => extension_loaded(self::DRIVER_MEMCACHED) ? $this->memcached() : null,
            self::DRIVER_FOLDER => $this->folder(),
            self::DRIVER_DB => $this->db(),
            default => null,
        };
    }

    protected function cascade_drivers(): array
    {
        $configured = $this->configured_driver(App::instance());
        $drivers = $configured !== null ? [$configured] : [];

        foreach (self::DRIVER_PRIORITY as $driver) {
            if (!in_array($driver, $drivers, true)) {
                $drivers[] = $driver;
            }
        }

        return $drivers;
    }

    private function configured_driver(object $atomic): ?string
    {
        $config = $this->cache_config($atomic);
        $raw_driver = $config['default'] ?? null;
        $driver = is_scalar($raw_driver) ? strtolower(trim((string)$raw_driver)) : '';

        return in_array($driver, self::SUPPORTED_DRIVERS, true) ? $driver : null;
    }

    private function cache_config(object $atomic): array
    {
        $config = $atomic->get('CACHE_CONFIG');

        return is_array($config) ? $config : [];
    }
}
