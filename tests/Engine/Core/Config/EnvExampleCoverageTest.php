<?php
declare(strict_types=1);

namespace Tests\Engine\Core\Config;

use Engine\Atomic\Core\Config\Env;
use PHPUnit\Framework\TestCase;

/**
 * The skeleton .env.example documents exactly the keys its config/*.php read
 * through env_string()/env_int()/env_bool(), and every example value passes
 * the reader the config uses for it.
 */
final class EnvExampleCoverageTest extends TestCase
{
    private const SKELETON = ATOMIC_DIR . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . 'skeleton' . DIRECTORY_SEPARATOR;

    protected function tearDown(): void
    {
        Env::reset();
    }

    /** @return array<string, string> key => reader (env, env_string, env_int, env_bool) */
    private function config_reads(): array
    {
        $reads = [];
        foreach (glob(self::SKELETON . 'config' . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
            preg_match_all('/\b(env(?:_string|_int|_bool)?)\(\s*\'([A-Z][A-Z0-9_]*)\'/', (string)file_get_contents($file), $matches, PREG_SET_ORDER);
            foreach ($matches as [, $reader, $key]) {
                $reads[$key] = $reader;
            }
        }
        ksort($reads);
        return $reads;
    }

    /** @return list<string> */
    private function example_keys(): array
    {
        $keys = array_keys(Env::parse(self::SKELETON . '.env.example'));
        sort($keys);
        return $keys;
    }

    public function test_env_example_lists_exactly_the_keys_config_files_read(): void
    {
        $this->assertSame(array_keys($this->config_reads()), $this->example_keys());
    }

    public function test_config_files_read_env_only_through_typed_readers(): void
    {
        $untyped = array_keys(array_filter($this->config_reads(), static fn (string $reader): bool => $reader === 'env'));

        $this->assertSame([], $untyped, 'Use env_string/env_int/env_bool so a wrong .env type fails at boot');
    }

    public function test_env_example_values_pass_their_typed_reader(): void
    {
        Env::load(self::SKELETON . '.env.example');

        foreach ($this->config_reads() as $key => $reader) {
            match ($reader) {
                'env_int' => Env::int($key, 0),
                'env_bool' => Env::bool($key, false),
                default => Env::string($key),
            };
        }

        $this->addToAssertionCount(1);
    }
}
