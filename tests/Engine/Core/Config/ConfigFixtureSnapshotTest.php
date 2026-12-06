<?php
declare(strict_types=1);

namespace Tests\Engine\Core\Config;

use Engine\Atomic\Core\Config\Env;
use Engine\Atomic\Core\Config\PhpConfigLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * tests/fixtures/config/*.php + tests/fixtures/.env must produce the hive
 * recorded in tests/fixtures/config_snapshot.json. Absolute paths are stored
 * as {ATOMIC_DIR}/... with forward slashes.
 *
 * A change here is a change to what every app gets from the same config:
 * update the snapshot only on purpose.
 */
final class ConfigFixtureSnapshotTest extends TestCase
{
    private static array $expected = [];
    private static array $actual = [];

    public static function setUpBeforeClass(): void
    {
        $fixtures = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR;
        self::$expected = json_decode((string)file_get_contents($fixtures . 'config_snapshot.json'), true, 512, JSON_THROW_ON_ERROR);

        $f3 = \Base::instance();
        $get_hive = \Closure::bind(fn() => $this->hive, $f3, \Base::class);
        $set_hive = \Closure::bind(fn(array $h) => ($this->hive = $h), $f3, \Base::class);
        $clean_hive = $get_hive();
        $timezone = date_default_timezone_get();

        $loader = new class($f3) extends PhpConfigLoader {
            public function set_config_path(string $path): void
            {
                $this->config_path = $path;
            }
        };
        $loader->set_config_path($fixtures . 'config' . DIRECTORY_SEPARATOR);

        // Same boot order as Bootstrap: secrets first, then config/*.php.
        Env::load($fixtures . '.env');
        try {
            // Earlier tests may leave entries behind and set() merges into
            // existing arrays. JAR is an F3 system array set field by field.
            foreach (self::$expected as $key => $value) {
                if (is_array($value) && $key !== 'JAR') {
                    $f3->clear($key);
                }
            }
            $loader->load();
            foreach (array_keys(self::$expected) as $key) {
                self::$actual[$key] = self::normalize_paths($f3->get($key));
            }
            // F3 derives JAR.expire from the current time.
            unset(self::$actual['JAR']['expire']);
        } finally {
            Env::reset();
            $set_hive($clean_hive);
            date_default_timezone_set($timezone);
        }
    }

    private static function normalize_paths(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::normalize_paths(...), $value);
        }
        if (is_string($value) && str_starts_with($value, ATOMIC_DIR)) {
            return '{ATOMIC_DIR}' . str_replace('\\', '/', substr($value, strlen(ATOMIC_DIR)));
        }
        return $value;
    }

    public static function hive_keys(): array
    {
        $fixtures = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR;
        $snapshot = json_decode((string)file_get_contents($fixtures . 'config_snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
        return array_combine(array_keys($snapshot), array_map(static fn (string $k): array => [$k], array_keys($snapshot)));
    }

    #[DataProvider('hive_keys')]
    public function test_hive_key_matches_snapshot(string $key): void
    {
        $this->assertSame(
            self::$expected[$key],
            self::$actual[$key],
            "Hive key '{$key}' differs from tests/fixtures/config_snapshot.json"
        );
    }

    public function test_secrets_come_from_fixture_env(): void
    {
        $this->assertSame('71d2b9b65208e039407c2a98700f691c', self::$actual['APP_KEY']);
        $this->assertSame('atomic_test_pass', self::$actual['DB_CONFIG']['password']);
        $this->assertSame('fixture-google-client-id', self::$actual['OAUTH']['google']['client_id']);
    }
}
