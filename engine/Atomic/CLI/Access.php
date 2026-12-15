<?php
declare(strict_types=1);
namespace Engine\Atomic\CLI;

if (!defined('ATOMIC_START')) exit;

use Engine\Atomic\Auth\ConfigUserStore;
use Engine\Atomic\Core\App;
use Engine\Atomic\Core\Hash;
use Engine\Atomic\Core\ID;

trait Access
{
    protected ?string $access_root = null;

    public function access_user_create(): void
    {
        $this->prepare_access_config_io();
        $parsed = $this->parse_access_args(
            'access/user/create',
            ['role', 'roles', 'secret'],
            ['force', 'help'],
        );
        if ($parsed === null) {
            return;
        }
        [$positionals, $options] = $parsed;

        if (isset($options['help'])) {
            $this->write_access_command_help('access/user/create');
            return;
        }

        $guard = $this->validated_access_name($positionals[0] ?? null, 'guard', 'access/user/create');
        if ($guard === null) {
            return;
        }

        $username = $this->validated_access_name($positionals[1] ?? null, 'username', 'access/user/create');
        if ($username === null) {
            return;
        }

        $roles = $this->roles_from_args($positionals[2] ?? '', $options);
        if ($roles === []) {
            $this->output->failure('At least one role is required. Pass roles positionally or use --role=<slug>.');
            $this->output->usage('access/user/create');
            return;
        }
        $roles = $this->validated_roles($roles, 'access/user/create');
        if ($roles === null) {
            return;
        }

        $secret = $options['secret'] ?? null;
        if ($secret !== null) {
            if (!is_string($secret) || $secret === '') {
                $this->output->failure("Option '--secret' requires a value.");
                $this->output->usage('access/user/create');
                return;
            }
        } else {
            $secret = bin2hex(random_bytes(32));
        }

        $store = $this->config_user_store();
        if ($store->exists($guard, $username) && !isset($options['force'])) {
            $this->output->err("Config user '{$guard}.{$username}' already exists. Use --force to overwrite.");
            return;
        }

        $this->warn_if_telemetry_roles_denied($guard, $roles);

        $id = ID::uuid_v4();
        $secret_hash = Hash::password($secret);

        if (!$store->upsert_user($guard, $username, $id, $secret_hash, $roles)) {
            $this->output->err("Could not write config user '{$guard}.{$username}' to " . $store->path() . '.');
            return;
        }

        $this->output->writeln("Created config user '{$guard}.{$username}'.");
        $this->output->writeln('Store this secret securely. It will not be shown again:');
        $this->output->writeln('  guard: ' . $guard);
        $this->output->writeln('  username: ' . $username);
        $this->output->writeln('  roles: ' . implode(',', $roles));
        $this->output->writeln('  secret: ' . $secret);
    }

    public function access_user_reset_secret(): void
    {
        $this->prepare_access_config_io();
        $parsed = $this->parse_access_args(
            'access/user/reset',
            ['secret'],
            ['help'],
        );
        if ($parsed === null) {
            return;
        }
        [$positionals, $options] = $parsed;

        if (isset($options['help'])) {
            $this->write_access_command_help('access/user/reset');
            return;
        }

        $guard = $this->validated_access_name($positionals[0] ?? null, 'guard', 'access/user/reset');
        if ($guard === null) {
            return;
        }

        $username = $this->validated_access_name($positionals[1] ?? null, 'username', 'access/user/reset');
        if ($username === null) {
            return;
        }

        $secret = $options['secret'] ?? null;
        if ($secret === null) {
            $secret = bin2hex(random_bytes(32));
        } elseif (!is_string($secret) || $secret === '') {
            $this->output->failure("Option '--secret' requires a value.");
            $this->output->usage('access/user/reset');
            return;
        }

        $store = $this->config_user_store();
        if (!$store->exists($guard, $username)) {
            $this->output->err("Config user '{$guard}.{$username}' does not exist.");
            return;
        }

        if (!$store->reset_secret($guard, $username, Hash::password($secret))) {
            $this->output->err("Could not reset secret for config user '{$guard}.{$username}'.");
            return;
        }

        $this->output->writeln("Reset secret for config user '{$guard}.{$username}'.");
        $this->output->writeln('Store this secret securely. It will not be shown again:');
        $this->output->writeln('  guard: ' . $guard);
        $this->output->writeln('  username: ' . $username);
        $this->output->writeln('  secret: ' . $secret);
    }

    public function access_user_list(): void
    {
        $parsed = $this->parse_access_args('access/user/list', [], ['help']);
        if ($parsed === null) {
            return;
        }
        [$positionals, $options] = $parsed;

        if (isset($options['help'])) {
            $this->write_access_command_help('access/user/list');
            return;
        }

        if ($positionals !== []) {
            $this->output->failure("Unexpected argument '{$positionals[0]}'.");
            $this->output->usage('access/user/list');
            return;
        }

        $guards = $this->config_user_store()->guards();
        if ($guards === []) {
            $this->output->writeln('No config users found.');
            return;
        }

        foreach ($guards as $guard => $config) {
            $users = is_array($config) && is_array($config['users'] ?? null) ? $config['users'] : [];
            if ($users === []) {
                continue;
            }

            $this->output->writeln((string)$guard . ':');
            foreach ($users as $username => $user_config) {
                $roles = is_array($user_config) && is_array($user_config['roles'] ?? null)
                    ? implode(',', array_map('strval', $user_config['roles']))
                    : '';
                $this->output->writeln('  ' . (string)$username . ($roles !== '' ? " ({$roles})" : ''));
            }
        }
    }

    private function prepare_access_config_io(): void
    {
        $root = $this->access_root ?? ATOMIC_DIR;
        $this->init_root = $root;
        $this->init_env_path = $root . DIRECTORY_SEPARATOR . '.env';
    }

    /**
     * @param list<string> $value_options
     * @param list<string> $boolean_options
     * @return array{0: list<string>, 1: array<string, string|true>}|null
     */
    private function parse_access_args(string $command, array $value_options, array $boolean_options): ?array
    {
        $args = array_values($this->get_cli_args());
        $positionals = [];
        $options = [];
        $literal = false;
        $count = count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if (!is_string($arg) || $arg === '') {
                continue;
            }

            if ($literal) {
                $positionals[] = $arg;
                continue;
            }

            if ($arg === '--') {
                $literal = true;
                continue;
            }

            if ($arg === '-h') {
                $options['help'] = true;
                continue;
            }

            if (str_starts_with($arg, '--')) {
                $raw = substr($arg, 2);
                $parts = explode('=', $raw, 2);
                $key = $parts[0];
                $has_value = array_key_exists(1, $parts);
                $value = $parts[1] ?? '';

                if ($key === '' || !in_array($key, $value_options, true) && !in_array($key, $boolean_options, true)) {
                    $this->output->failure("Unknown option '--{$key}'.");
                    $this->output->err("Run 'php atomic {$command} --help' for usage.");
                    return null;
                }

                if (in_array($key, $boolean_options, true)) {
                    if ($has_value) {
                        $this->output->failure("Option '--{$key}' does not take a value.");
                        $this->output->err("Run 'php atomic {$command} --help' for usage.");
                        return null;
                    }
                    $options[$key] = true;
                    continue;
                }

                if (!$has_value) {
                    $next = $args[$i + 1] ?? null;
                    if (!is_string($next) || $next === '' || str_starts_with($next, '-')) {
                        $this->output->failure("Option '--{$key}' requires a value.");
                        $this->output->err("Run 'php atomic {$command} --help' for usage.");
                        return null;
                    }
                    $value = $next;
                    $i++;
                }

                if ($value === '') {
                    $this->output->failure("Option '--{$key}' requires a value.");
                    $this->output->err("Run 'php atomic {$command} --help' for usage.");
                    return null;
                }

                if (isset($options[$key]) && in_array($key, ['role', 'roles'], true)) {
                    $options[$key] = (string)$options[$key] . ',' . $value;
                } else {
                    $options[$key] = $value;
                }
                continue;
            }

            if (str_starts_with($arg, '-')) {
                $this->output->failure("Unknown option '{$arg}'.");
                $this->output->err("Run 'php atomic {$command} --help' for usage.");
                return null;
            }

            $positionals[] = $arg;
        }

        return [$positionals, $options];
    }

    private function validated_access_name(?string $raw, string $label, string $command): ?string
    {
        $value = strtolower(trim((string)($raw ?? '')));
        if ($value === '') {
            $this->output->failure("Missing required <{$label}> argument.");
            $this->output->usage($command);
            return null;
        }

        if (preg_match('/^[a-z0-9_]+$/', $value) !== 1) {
            $this->output->failure("Invalid {$label} '{$raw}'. Use only letters, numbers, and underscores (a-z, 0-9, _).");
            $this->output->usage($command);
            return null;
        }

        return $value;
    }

    /** @param list<string> $roles @return list<string>|null */
    private function validated_roles(array $roles, string $command): ?array
    {
        foreach ($roles as $role) {
            if (preg_match('/^[a-z0-9][a-z0-9_.-]*$/', $role) !== 1) {
                $this->output->failure("Invalid role '{$role}'. Use lowercase letters, numbers, dots, dashes, and underscores.");
                $this->output->usage($command);
                return null;
            }
        }

        return $roles;
    }

    /** @param array<string, string|true> $options */
    private function roles_from_args(string $role_arg, array $options): array
    {
        $roles = [];
        foreach (['role', 'roles'] as $key) {
            if (isset($options[$key]) && is_string($options[$key])) {
                $roles[] = $options[$key];
            }
        }
        if ($role_arg !== '') {
            $roles[] = $role_arg;
        }

        $merged = [];
        foreach ($roles as $chunk) {
            foreach (explode(',', $chunk) as $role) {
                $role = strtolower(trim($role));
                if ($role !== '') {
                    $merged[] = $role;
                }
            }
        }

        return array_values(array_unique($merged));
    }

    /** @param list<string> $roles */
    private function warn_if_telemetry_roles_denied(string $guard, array $roles): void
    {
        if ($guard !== 'telemetry') {
            return;
        }

        $allowed = $this->telemetry_allowed_roles();
        if (array_intersect($roles, $allowed) !== []) {
            return;
        }

        $this->output->err(
            '  ' . Style::warning_label()
            . ' Warning: none of the roles (' . implode(',', $roles)
            . ') match TELEMETRY_ACCESS_ALLOWED_ROLES (' . implode(',', $allowed)
            . '). This user cannot access the telemetry panel.'
        );
    }

    /** @return list<string> */
    private function telemetry_allowed_roles(): array
    {
        $configured = App::instance()->get('TELEMETRY_ACCESS_ALLOWED_ROLES');
        if (!is_array($configured)) {
            $configured = [];
        }

        $roles = [];
        foreach ($configured as $role) {
            if (!is_string($role)) {
                continue;
            }
            $role = trim($role);
            if ($role !== '') {
                $roles[] = $role;
            }
        }

        return $roles !== [] ? array_values(array_unique($roles)) : ['admin'];
    }

    private function write_access_command_help(string $command): void
    {
        $allowed = implode(', ', $this->telemetry_allowed_roles());

        if ($command === 'access/user/create') {
            $lines = [
                'Usage: php atomic access/user/create <guard> <username> [roles] [options]',
                '',
                'Create a config-backed user for access:<guard> middleware.',
                '',
                'Arguments:',
                '  <guard>      Guard bucket, required (use telemetry for the telemetry panel).',
                '  <username>   Login name: letters, numbers, underscores. Lowercased.',
                '  [roles]      Comma-separated role slugs. At least one role is required.',
                '',
                'Options:',
                '  --role=<slug>       Add a role. Repeatable; comma-separated values allowed.',
                '  --roles=<a,b>       Comma-separated roles merged with positional roles.',
                '  --secret=<secret>   Explicit secret. Omit to generate a random 64-hex secret.',
                '  --force             Overwrite an existing user for the same guard and username.',
                '  --help              Show this help.',
                '',
                'Notes:',
                '  - The store is storage/framework/access_users.php; the secret is hashed.',
                '  - The secret is printed once and cannot be shown again.',
                "  - Telemetry guard needs a role from TELEMETRY_ACCESS_ALLOWED_ROLES (currently: {$allowed}).",
                '  - Roles are lowercased and matched exactly against role:<slug> middleware.',
                '',
                'Examples:',
                '  php atomic access/user/create telemetry admin admin',
                '  php atomic access/user/create telemetry ops admin,support --secret="replace-me"',
                '  php atomic access/user/create telemetry viewer admin --secret replace-me --force',
            ];
        } elseif ($command === 'access/user/reset') {
            $lines = [
                'Usage: php atomic access/user/reset <guard> <username> [options]',
                '',
                'Reset the secret for an existing config auth user.',
                '',
                'Arguments:',
                '  <guard>      Guard bucket, required.',
                '  <username>   Existing login name for that guard.',
                '',
                'Options:',
                '  --secret=<secret>   Explicit secret. Omit to generate a random 64-hex secret.',
                '  --help              Show this help.',
                '',
                'Examples:',
                '  php atomic access/user/reset telemetry admin',
                '  php atomic access/user/reset telemetry admin --secret replace-me',
            ];
        } else {
            $lines = [
                'Usage: php atomic access/user/list',
                '',
                'List config auth users, their guards, and their roles.',
                '',
                'Options:',
                '  --help              Show this help.',
                '',
                'Examples:',
                '  php atomic access/user/list',
            ];
        }

        foreach ($lines as $line) {
            $this->output->writeln($line);
        }
    }

    private function config_user_store(): ConfigUserStore
    {
        return new ConfigUserStore($this->access_root ?? ATOMIC_DIR);
    }
}
