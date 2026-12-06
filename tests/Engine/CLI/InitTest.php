<?php
declare(strict_types=1);
namespace Tests\Engine\CLI;

use PHPUnit\Framework\TestCase;
use Engine\Atomic\CLI\Console\Output;
use Engine\Atomic\CLI\Console\Input;
use Engine\Atomic\Core\ID;

class InitTest extends TestCase
{
    private string $tmp_dir;
    private object $cli;
    private Input $input;
    private mixed $stdin;
    private mixed $stderr;

    protected function setUp(): void
    {
        $this->tmp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'atomic_init_test_' . uniqid();
        mkdir($this->tmp_dir, 0755, true);

        // Memory streams: non-TTY stdin → is_interactive() = false (no prompts issued)
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        $stdin  = fopen('php://memory', 'r+');

        $output = new Output($stdout, $stderr);
        $input  = new Input($output, $stdin);
        $this->input = $input;
        $this->stdin = $stdin;
        $this->stderr = $stderr;

        $this->cli = new class($output, $input) {
            use \Engine\Atomic\CLI\Init {
                // InitScaffold methods
                create_skeleton_directories  as public exposeCreateDirs;
                create_app_stubs             as public exposeCreateStubs;
                write_stub_if_missing         as public exposeWriteStub;
                generate_encryption_key      as public exposeGenEncKey;
                // Init.php methods
                read_keys_from_env            as public exposeReadEnvKeys;
                write_keys_to_env             as public exposeWriteEnvKeys;
                are_keys_valid               as public exposeAreKeysValid;
                ensure_application_keys      as public exposeEnsureKeys;
                initialize_env               as public exposeInitializeEnv;
                configure_basic_env          as public exposeConfigureBasicEnv;
            }

            protected Output $output;
            protected Input  $input;

            public function __construct(Output $output, Input $input)
            {
                $this->output = $output;
                $this->input  = $input;
            }
        };
    }

    protected function tearDown(): void
    {
        $this->rimraf($this->tmp_dir);
    }

    // ── Fixtures ──────────────────────────────────────────────────────────────

    private function make_env(array $values): void
    {
        $content = '';
        foreach ($values as $k => $v) {
            $content .= "{$k}={$v}\n";
        }
        file_put_contents($this->tmp_dir . DIRECTORY_SEPARATOR . '.env', $content);
    }

    private function make_env_example(array $values = []): void
    {
        $content = '';
        foreach ($values as $k => $v) {
            $content .= "{$k}={$v}\n";
        }
        file_put_contents($this->tmp_dir . DIRECTORY_SEPARATOR . '.env.example', $content);
    }

    private function valid_keys(): array
    {
        return [
            'APP_UUID'           => ID::uuid_v4(),
            'APP_KEY'            => bin2hex(random_bytes(16)),
            'APP_ENCRYPTION_KEY' => base64_encode(random_bytes(32)),
        ];
    }

    // ── create_skeleton_directories ─────────────────────────────────────────────

    public function test_create_dirs_makes_full_structure(): void
    {
        $this->cli->exposeCreateDirs($this->tmp_dir);

        foreach ([
            'app/Providers', 'app/Http/Controllers', 'app/Http/Middleware',
            'app/Models', 'bootstrap', 'config', 'database/migrations', 'database/seeds',
            'plugins', 'public/themes', 'public/uploads',
            'resources/views', 'routes',
            'storage/framework/cache/data', 'storage/framework/cache/fonts',
            'storage/framework/fonts', 'storage/logs',
        ] as $dir) {
            $this->assertDirectoryExists(
                $this->tmp_dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dir),
                "Expected directory: {$dir}"
            );
        }
    }

    public function test_create_dirs_returns_count_of_new_dirs(): void
    {
        $count = $this->cli->exposeCreateDirs($this->tmp_dir);

        $this->assertGreaterThan(0, $count);
    }

    public function test_create_dirs_idempotent(): void
    {
        $this->cli->exposeCreateDirs($this->tmp_dir);

        $count = $this->cli->exposeCreateDirs($this->tmp_dir);

        $this->assertSame(0, $count, 'Second run must report zero new directories');
    }

    // ── create_app_stubs ────────────────────────────────────────────────────────

    public function test_create_stubs_makes_all_files(): void
    {
        $this->cli->exposeCreateDirs($this->tmp_dir);
        $this->cli->exposeCreateStubs($this->tmp_dir);

        foreach ([
            'routes/web.php', 'routes/api.php', 'routes/cli.php',
            'app/Providers/ApplicationServiceProvider.php',
        ] as $stub) {
            $this->assertFileExists(
                $this->tmp_dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stub),
                "Expected stub: {$stub}"
            );
        }
    }

    public function test_create_stubs_returns_correct_count(): void
    {
        $this->cli->exposeCreateDirs($this->tmp_dir);

        $count = $this->cli->exposeCreateStubs($this->tmp_dir);

        $this->assertSame(4, $count);
    }

    public function test_create_stubs_does_not_overwrite_existing(): void
    {
        $this->cli->exposeCreateDirs($this->tmp_dir);
        file_put_contents($this->tmp_dir . '/routes/web.php', '<?php // custom');

        $count = $this->cli->exposeCreateStubs($this->tmp_dir);

        $this->assertSame(3, $count, 'Existing stub must be skipped');
        $this->assertStringContainsString(
            '// custom',
            file_get_contents($this->tmp_dir . '/routes/web.php')
        );
    }

    // ── write_stub_if_missing ────────────────────────────────────────────────────

    public function test_write_stub_creates_file_and_parent_dirs(): void
    {
        $path   = $this->tmp_dir . '/deep/nested/file.php';
        $result = $this->cli->exposeWriteStub($path, "<?php\n// hello\n");

        $this->assertSame(1, $result);
        $this->assertFileExists($path);
        $this->assertStringContainsString('// hello', file_get_contents($path));
    }

    public function test_write_stub_returns_zero_and_preserves_existing(): void
    {
        $path = $this->tmp_dir . '/existing.php';
        file_put_contents($path, 'original');

        $result = $this->cli->exposeWriteStub($path, 'overwritten');

        $this->assertSame(0, $result);
        $this->assertSame('original', file_get_contents($path));
    }

    // ── generate_encryption_key ─────────────────────────────────────────────────

    public function test_generate_enc_key_returns_valid_base64_key_without_requiring_sodium(): void
    {
        $key = $this->cli->exposeGenEncKey();

        $this->assertNotEmpty($key);
        $decoded = base64_decode($key, true);
        $this->assertNotFalse($decoded, 'Must be valid base64');
        $this->assertSame(32, strlen($decoded));
    }

    // ── are_keys_valid ──────────────────────────────────────────────────────────

    public function test_keys_valid_with_real_values(): void
    {
        $this->assertTrue($this->cli->exposeAreKeysValid($this->valid_keys()));
    }

    public function test_keys_invalid_when_uuid_empty(): void
    {
        $keys = $this->valid_keys();
        $keys['APP_UUID'] = '';

        $this->assertFalse($this->cli->exposeAreKeysValid($keys));
    }

    public function test_keys_invalid_when_app_key_empty(): void
    {
        $keys = $this->valid_keys();
        $keys['APP_KEY'] = '';

        $this->assertFalse($this->cli->exposeAreKeysValid($keys));
    }

    public function test_keys_invalid_when_enc_key_empty(): void
    {
        $keys = $this->valid_keys();
        $keys['APP_ENCRYPTION_KEY'] = '';

        $this->assertFalse($this->cli->exposeAreKeysValid($keys));
    }

    public function test_keys_invalid_with_known_placeholder_values(): void
    {
        $this->assertFalse($this->cli->exposeAreKeysValid([
            'APP_UUID'           => 'your-uuid-here',
            'APP_KEY'            => 'default-key',
            'APP_ENCRYPTION_KEY' => 'your-encryption-key-here',
        ]));
    }

    public function test_keys_invalid_with_your_key_here_placeholder(): void
    {
        $keys = $this->valid_keys();
        $keys['APP_KEY'] = 'your-key-here';

        $this->assertFalse($this->cli->exposeAreKeysValid($keys));
    }

    // ── find_key_mismatches ─────────────────────────────────────────────────────

    // ── read_keys_from_env / write_keys_to_env ──────────────────────────────────────

    public function test_read_env_keys_returns_empty_strings_when_no_file(): void
    {
        $result = $this->cli->exposeReadEnvKeys($this->tmp_dir);

        $this->assertSame('', $result['APP_UUID']);
        $this->assertSame('', $result['APP_KEY']);
        $this->assertSame('', $result['APP_ENCRYPTION_KEY']);
    }

    public function test_read_env_keys_parses_all_three_fields(): void
    {
        $keys = $this->valid_keys();
        $this->make_env($keys);

        $result = $this->cli->exposeReadEnvKeys($this->tmp_dir);

        $this->assertSame($keys['APP_UUID'],           $result['APP_UUID']);
        $this->assertSame($keys['APP_KEY'],            $result['APP_KEY']);
        $this->assertSame($keys['APP_ENCRYPTION_KEY'], $result['APP_ENCRYPTION_KEY']);
    }

    public function test_write_env_keys_updates_existing_lines(): void
    {
        $this->make_env(['APP_UUID' => 'old-uuid', 'APP_KEY' => 'old-key', 'APP_ENCRYPTION_KEY' => 'old-enc']);
        $new = $this->valid_keys();

        $this->cli->exposeWriteEnvKeys($this->tmp_dir, $new);

        $result = $this->cli->exposeReadEnvKeys($this->tmp_dir);
        $this->assertSame($new['APP_UUID'],           $result['APP_UUID']);
        $this->assertSame($new['APP_KEY'],            $result['APP_KEY']);
        $this->assertSame($new['APP_ENCRYPTION_KEY'], $result['APP_ENCRYPTION_KEY']);
    }

    public function test_write_env_keys_appends_missing_fields(): void
    {
        $this->make_env(['APP_NAME' => 'MyApp']); // no key fields

        $new = $this->valid_keys();
        $this->cli->exposeWriteEnvKeys($this->tmp_dir, $new);

        $content = file_get_contents($this->tmp_dir . '/.env');
        $this->assertStringContainsString('APP_NAME=MyApp', $content, 'Existing field preserved');
        $this->assertStringContainsString('APP_UUID=' . $new['APP_UUID'], $content);
    }

    public function test_write_env_keys_noop_when_no_env_or_example(): void
    {
        $this->cli->exposeWriteEnvKeys($this->tmp_dir, $this->valid_keys());

        $this->assertFileDoesNotExist($this->tmp_dir . '/.env');
    }

    public function test_write_env_keys_copies_example_when_env_missing(): void
    {
        $this->make_env_example([
            'APP_UUID' => '', 'APP_KEY' => '', 'APP_ENCRYPTION_KEY' => '',
            'DB_HOST'  => '127.0.0.1',
        ]);
        $new = $this->valid_keys();

        $this->cli->exposeWriteEnvKeys($this->tmp_dir, $new);

        $env_path = $this->tmp_dir . '/.env';
        $this->assertFileExists($env_path);
        $content = file_get_contents($env_path);
        $this->assertStringContainsString('DB_HOST=127.0.0.1', $content, '.env.example content preserved');
        $this->assertStringContainsString('APP_UUID=' . $new['APP_UUID'], $content);
    }

    public function test_basic_configuration_persists_default_domain_to_env(): void
    {
        $this->make_env_example(['APP_NAME' => 'Atomic', 'DOMAIN' => '']);
        $this->cli->exposeInitializeEnv($this->tmp_dir);

        $this->cli->exposeConfigureBasicEnv('');

        $content = (string)file_get_contents($this->tmp_dir . DIRECTORY_SEPARATOR . '.env');
        $this->assertStringContainsString('DOMAIN=localhost:8000', $content);
    }

    public function test_basic_configuration_reprompts_until_domain_is_valid(): void
    {
        $this->make_env_example(['APP_NAME' => 'Atomic', 'DOMAIN' => '']);
        $this->cli->exposeInitializeEnv($this->tmp_dir);
        fwrite($this->stdin, "https://example.com/admin\nhttps://example.com\n");
        rewind($this->stdin);

        $interactive = new \ReflectionProperty(Input::class, 'interactive');
        $interactive->setValue($this->input, true);

        $this->cli->exposeConfigureBasicEnv('');

        $content = (string)file_get_contents($this->tmp_dir . DIRECTORY_SEPARATOR . '.env');
        $this->assertStringContainsString('DOMAIN=https://example.com', $content);

        rewind($this->stderr);
        $this->assertStringContainsString('Enter a host with an optional port', (string)stream_get_contents($this->stderr));
    }

    // ── ensure_application_keys ─────────────────────────────────────────────────

    public function test_ensure_keys_generates_keys_when_env_has_none(): void
    {
        $this->make_env(['APP_UUID' => '', 'APP_KEY' => '', 'APP_ENCRYPTION_KEY' => '']);

        $this->cli->exposeEnsureKeys($this->tmp_dir);

        $keys = $this->cli->exposeReadEnvKeys($this->tmp_dir);
        $this->assertTrue(ID::is_valid_uuid_v4($keys['APP_UUID']), 'Generated UUID must be valid');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $keys['APP_KEY']);
        $this->assertNotSame('', $keys['APP_ENCRYPTION_KEY']);
    }

    public function test_ensure_keys_keeps_existing_valid_keys(): void
    {
        $keys = $this->valid_keys();
        $this->make_env($keys);

        $this->cli->exposeEnsureKeys($this->tmp_dir);

        $this->assertSame($keys, $this->cli->exposeReadEnvKeys($this->tmp_dir));
    }

    public function test_initialize_env_fails_without_env_or_example(): void
    {
        $this->assertFalse($this->cli->exposeInitializeEnv($this->tmp_dir));
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function rimraf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
