<?php
declare(strict_types=1);

namespace Tests\Engine\CLI;

use Engine\Atomic\Auth\ConfigUserStore;
use Engine\Atomic\CLI\Console\Output;
use Engine\Atomic\Core\App;
use Engine\Atomic\Core\Hash;
use PHPUnit\Framework\TestCase;
use Tests\Support\StreamCapture;
use Tests\Support\TempPath;

final class AccessTest extends TestCase
{
    private string $root;
    private mixed $stdout;
    private mixed $stderr;
    private object $cli;
    private mixed $previous_allowed_roles;

    protected function setUp(): void
    {
        $this->root = rtrim(TempPath::make_dir('atomic_access_cli_'), DIRECTORY_SEPARATOR);
        $this->stdout = StreamCapture::memory();
        $this->stderr = StreamCapture::memory();
        $output = new Output($this->stdout, $this->stderr);

        $this->cli = new class($output, $this->root) {
            use \Engine\Atomic\CLI\Access;

            /** @var list<string> */
            public array $args = [];

            private string $init_root = '';
            private string $init_env_path = '';

            public function __construct(protected Output $output, string $root)
            {
                $this->access_root = $root;
            }

            public function get_cli_args(): array
            {
                return $this->args;
            }
        };

        $app = App::instance();
        $this->previous_allowed_roles = $app->get('TELEMETRY_ACCESS_ALLOWED_ROLES');
        $app->set('TELEMETRY_ACCESS_ALLOWED_ROLES', ['admin']);
    }

    protected function tearDown(): void
    {
        $app = App::instance();
        if ($this->previous_allowed_roles === null) {
            $app->clear('TELEMETRY_ACCESS_ALLOWED_ROLES');
        } else {
            $app->set('TELEMETRY_ACCESS_ALLOWED_ROLES', $this->previous_allowed_roles);
        }

        fclose($this->stdout);
        fclose($this->stderr);
        TempPath::remove($this->root);
    }

    private function invoke_cli(string $method, array $args): string
    {
        $this->cli->args = $args;
        $this->cli->$method();

        return Output::plain(
            StreamCapture::read($this->stdout, true) . StreamCapture::read($this->stderr, true)
        );
    }

    private function store(): ConfigUserStore
    {
        return new ConfigUserStore($this->root);
    }

    public function test_create_accepts_space_separated_secret_and_role_options(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'ops',
            '--secret',
            's3cret-value',
            '--role',
            'admin',
        ]);

        $this->assertStringContainsString("Created config user 'telemetry.ops'.", $output);
        $this->assertStringContainsString('secret: s3cret-value', $output);

        $users = $this->store()->users('telemetry');
        $this->assertSame(['admin'], $users['ops']['roles']);
        $this->assertTrue(Hash::verify_password('s3cret-value', $users['ops']['secret_hash']));
    }

    public function test_create_merges_repeated_role_options_and_positional_roles(): void
    {
        $this->invoke_cli('access_user_create', [
            'telemetry',
            'ops',
            'viewer',
            '--role',
            'admin',
            '--roles=support,viewer',
        ]);

        $users = $this->store()->users('telemetry');
        $this->assertSame(['admin', 'support', 'viewer'], $users['ops']['roles']);
    }

    public function test_create_rejects_unknown_options(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'admin',
            'admin',
            '--secert=oops',
        ]);

        $this->assertStringContainsString("Unknown option '--secert'.", $output);
        $this->assertFalse($this->store()->exists('telemetry', 'admin'));
    }

    public function test_create_rejects_value_option_without_value(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'admin',
            'admin',
            '--secret',
        ]);

        $this->assertStringContainsString("Option '--secret' requires a value.", $output);
        $this->assertFalse($this->store()->exists('telemetry', 'admin'));
    }

    public function test_create_rejects_empty_secret(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'admin',
            'admin',
            '--secret=',
        ]);

        $this->assertStringContainsString("Option '--secret' requires a value.", $output);
        $this->assertFalse($this->store()->exists('telemetry', 'admin'));
    }

    public function test_create_rejects_invalid_username_instead_of_rewriting_it(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'john.doe',
            'admin',
        ]);

        $this->assertStringContainsString("Invalid username 'john.doe'.", $output);
        $this->assertFalse($this->store()->exists('telemetry', 'john_doe'));
    }

    public function test_create_requires_at_least_one_role(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'admin',
        ]);

        $this->assertStringContainsString('At least one role is required.', $output);
        $this->assertFalse($this->store()->exists('telemetry', 'admin'));
    }

    public function test_create_warns_when_telemetry_roles_cannot_access_panel(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'viewer',
            'viewer',
        ]);

        $this->assertStringContainsString("Created config user 'telemetry.viewer'.", $output);
        $this->assertStringContainsString('TELEMETRY_ACCESS_ALLOWED_ROLES', $output);
        $this->assertStringContainsString('admin', $output);
        $this->assertTrue($this->store()->exists('telemetry', 'viewer'));
    }

    public function test_create_does_not_warn_when_telemetry_role_matches_whitelist(): void
    {
        $output = $this->invoke_cli('access_user_create', [
            'telemetry',
            'admin',
            'admin',
        ]);

        $this->assertStringNotContainsString('TELEMETRY_ACCESS_ALLOWED_ROLES', $output);
    }

    public function test_create_help_lists_flags_examples_and_allowed_roles(): void
    {
        $output = $this->invoke_cli('access_user_create', ['--help']);

        $this->assertStringContainsString('Usage: php atomic access/user/create <guard> <username>', $output);
        $this->assertStringContainsString('--secret=<secret>', $output);
        $this->assertStringContainsString('--force', $output);
        $this->assertStringContainsString('Examples:', $output);
        $this->assertStringContainsString('php atomic access/user/create telemetry admin admin', $output);
        $this->assertStringContainsString('TELEMETRY_ACCESS_ALLOWED_ROLES', $output);
        $this->assertStringContainsString('admin', $output);
        $this->assertFalse($this->store()->exists('telemetry', 'admin'));
    }

    public function test_reset_accepts_space_separated_secret(): void
    {
        $this->invoke_cli('access_user_create', ['telemetry', 'admin', 'admin', '--secret=old-secret']);

        $output = $this->invoke_cli('access_user_reset_secret', [
            'telemetry',
            'admin',
            '--secret',
            'new-secret',
        ]);

        $this->assertStringContainsString("Reset secret for config user 'telemetry.admin'.", $output);
        $this->assertStringContainsString('secret: new-secret', $output);
        $this->assertTrue(Hash::verify_password('new-secret', $this->store()->users('telemetry')['admin']['secret_hash']));
    }

    public function test_reset_help_is_available(): void
    {
        $output = $this->invoke_cli('access_user_reset_secret', ['--help']);

        $this->assertStringContainsString('Usage: php atomic access/user/reset', $output);
        $this->assertStringContainsString('--secret=<secret>', $output);
    }

    public function test_list_help_is_available(): void
    {
        $output = $this->invoke_cli('access_user_list', ['--help']);

        $this->assertStringContainsString('Usage: php atomic access/user/list', $output);
        $this->assertStringContainsString('Examples:', $output);
    }
}
