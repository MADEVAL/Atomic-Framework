<?php
declare(strict_types=1);
namespace Engine\Atomic\CLI\Init;

if (!defined('ATOMIC_START')) exit;

use DB\SQL;
use Engine\Atomic\CLI\Style;
use Engine\Atomic\Core\App;
use Engine\Atomic\Core\BootstrapConfigurationValidator;
use Engine\Atomic\Core\ConnectionManager;

trait InitInstaller
{
    private string $init_root        = '';
    private string $init_env_path    = '';
    private function ask(string $label, ?string $default = null): string
    {
        if (!$this->input->is_interactive()) {
            return (string)($default ?? '');
        }

        $text = "  {$label}";
        if ($default !== null && $default !== '') {
            $text .= " [{$default}]";
        }
        $text .= ': ';

        $this->output->prompt($text);
        $value = $this->input->read_line();
        return $value === '' ? (string)($default ?? '') : $value;
    }

    private function confirm(string $label, bool $default = true): bool
    {
        if (!$this->input->is_interactive()) {
            return $default;
        }

        $this->output->prompt("  {$label} [" . ($default ? 'Y/n' : 'y/N') . ']: ');
        $value = strtolower($this->input->read_line());

        if ($value === '') {
            return $default;
        }

        return in_array($value, ['y', 'yes'], true);
    }

    private function report_init_issue(string $message, bool $warning = false): void
    {
        $label = $warning ? Style::warning_label() : Style::error_label();
        $this->output->err('  ' . $label . ' ' . $message);
    }

    private function ensure_env_file(string $root): string
    {
        $env_path = $root . DIRECTORY_SEPARATOR . '.env';
        if (file_exists($env_path)) {
            return $env_path;
        }

        $example_path = $root . DIRECTORY_SEPARATOR . '.env.example';
        if (file_exists($example_path)) {
            if (@copy($example_path, $env_path)) {
                $this->output->writeln("        .env generated from .env.example");
                return $env_path;
            }
            $error = error_get_last()['message'] ?? 'unknown error';
            $this->report_init_issue("Could not copy .env.example to .env: {$error}");
            return '';
        }

        $this->report_init_issue("No .env found at {$env_path} and no .env.example to generate from.");
        return '';
    }

    private function set_env_value(string $env_path, string $key, string $value): void
    {
        if ($env_path === '' || !file_exists($env_path)) {
            $this->report_init_issue("Cannot update {$key}; .env file is missing.");
            return;
        }

        $contents = (string)@file_get_contents($env_path);
        $line     = $key . '=' . $value;
        $pattern  = '/^' . preg_quote($key, '/') . '=.*$/m';

        if (preg_match($pattern, $contents) === 1) {
            $contents = (string)preg_replace($pattern, $line, $contents, 1);
        } else {
            $contents = rtrim($contents) . PHP_EOL . $line . PHP_EOL;
        }

        if (@file_put_contents($env_path, $contents) === false) {
            $error = error_get_last()['message'] ?? 'unknown error';
            $this->report_init_issue("Could not write {$key} to {$env_path}: {$error}");
        }
    }

    private function read_env_value(string $env_path, string $key, string $default = ''): string
    {
        if ($env_path === '' || !file_exists($env_path)) {
            $this->report_init_issue("Cannot read {$key}; .env file is missing.");
            return $default;
        }

        $contents = (string)file_get_contents($env_path);
        if (preg_match('/^' . preg_quote($key, '/') . '=(.*)$/m', $contents, $matches) !== 1) {
            return $default;
        }

        return trim($matches[1]);
    }

    private function configure_basic_env(string $env_path): void
    {
        $app_name = $this->read_env_value($this->init_env_path, 'APP_NAME', 'Atomic');
        $this->set_env_value($this->init_env_path, 'APP_NAME', $app_name);
        $this->set_env_value($this->init_env_path, 'MAIL_FROM_NAME', $this->read_env_value($this->init_env_path, 'MAIL_FROM_NAME', $app_name));

        $validator = new BootstrapConfigurationValidator();
        $default_domain = $this->read_env_value($this->init_env_path, 'DOMAIN', 'localhost:8000');
        if (!$validator->is_valid_domain($default_domain)) {
            $default_domain = 'localhost:8000';
        }

        if (!$this->input->is_interactive()) {
            $this->set_env_value($this->init_env_path, 'DOMAIN', $default_domain);
            return;
        }

        while (true) {
            $domain = $this->ask('Public domain', $default_domain);
            if ($validator->is_valid_domain($domain)) {
                $this->set_env_value($this->init_env_path, 'DOMAIN', $domain);
                break;
            }

            $this->output->err('  ' . Style::warning_label() . ' Enter a host with an optional port, or an HTTP(S) origin without a path.');
        }
    }

    private function initialize_env(string $root): bool
    {
        $this->init_root     = $root;
        $this->init_env_path = $this->ensure_env_file($root);

        return $this->init_env_path !== '';
    }

    private function choose_main_driver(): string
    {
        if (!$this->input->is_interactive()) {
            return 'db';
        }

        while (true) {
            $this->output->prompt("  Main backend driver [db/redis] [db]: ");
            $value = strtolower($this->input->read_line());

            if ($value === '' || $value === 'db') {
                return 'db';
            }

            if ($value === 'redis') {
                if (!extension_loaded('redis')) {
                    $this->output->err('  ' . Style::error_label() . ' Redis backend requires the PHP redis extension (ext-redis).');
                    $this->output->err("  Install/enable ext-redis and try again, or choose 'db'.");
                    continue;
                }

                return 'redis';
            }

            $this->output->err('  ' . Style::warning_label() . " Please enter 'db' or 'redis'.");
        }
    }

    private function configure_database(string $env_path): ?array
    {
        if (!$this->input->is_interactive()) {
            return null;
        }

        $this->output->writeln();
        if (!$this->confirm('Configure database now?', true)) {
            $this->output->writeln();
            return null;
        }

        while (true) {
            $config = [
                'driver'   => 'mysql',
                'host'     => $this->ask('DB host',     $this->read_env_value($this->init_env_path, 'DB_HOST',     '127.0.0.1')),
                'port'     => $this->ask('DB port',     $this->read_env_value($this->init_env_path, 'DB_PORT',     '3306')),
                'db'       => $this->ask('DB name',     $this->read_env_value($this->init_env_path, 'DB_DB', 'atomic')),
                'username' => $this->ask('DB user',     $this->read_env_value($this->init_env_path, 'DB_USERNAME', 'root')),
                'password' => $this->input->read_secret('DB password', $this->read_env_value($this->init_env_path, 'DB_PASSWORD', '')),
            ];

            $error = $this->test_database_connection($config);
            if ($error === null) {
                $this->set_env_value($this->init_env_path, 'DB_HOST',     $config['host']);
                $this->set_env_value($this->init_env_path, 'DB_PORT',     $config['port']);
                $this->set_env_value($this->init_env_path, 'DB_DB',       $config['db']);
                $this->set_env_value($this->init_env_path, 'DB_USERNAME', $config['username']);
                $this->set_env_value($this->init_env_path, 'DB_PASSWORD', $config['password']);
                $this->output->writeln('  ' . Style::success_label() . " Database is ready.");
                $this->output->writeln();
                return $config;
            }

            $this->output->err('  ' . Style::error_label() . " Could not connect.");
            $this->output->err("  {$error}");
            $this->output->err("  Please retry and check your credentials.");

            if (!$this->confirm('Try again?', true)) {
                $this->output->writeln();
                return null;
            }
        }
    }

    private function test_database_connection(array $config): ?string
    {
        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $config['host'],
                $config['port'],
                $config['db']
            );

            new \PDO($dsn, $config['username'], $config['password'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 3,
            ]);

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    private function boot_database(array $config): SQL
    {
        $atomic   = App::instance();
        $db_config = [
            'driver'                  => $config['driver'],
            'host'                    => $config['host'],
            'port'                    => $config['port'],
            'db'                      => $config['db'],
            'username'                => $config['username'],
            'password'                => $config['password'],
            'unix_socket'             => '',
            'charset'                 => 'utf8mb4',
            'collation'               => 'utf8mb4_general_ci',
            'prefix'                  => 'atomic_',
        ];

        $atomic->set('DB_CONFIG', $db_config);

        $db = ConnectionManager::instance()->get_db();
        if (!$db instanceof SQL) {
            throw new \RuntimeException('Database bootstrap did not return a SQL connection.');
        }

        return $db;
    }

    private function initialize_migration_database(): bool
    {
        $migrations = $this->migration_manager();
        if (!$migrations->db()) {
            $this->output->err('  ' . Style::error_label() . " Could not initialize migration database.");
            return false;
        }

        $this->output->writeln('  ' . Style::success_label() . " Migration database initialized.");
        return true;
    }

    private function setup_optional_database_systems(string $root): void
    {
        $this->run_user_setup_branch($root);
    }

    private function setup_database_backends_migrations(bool $run = true): void
    {
        $options = [
            ['label' => 'session', 'method' => 'db_sessions'],
            ['label' => 'mutex',   'method' => 'db_mutex'],
            ['label' => 'queue',   'method' => 'db_queue'],
        ];

        $queued = 0;
        foreach ($options as $option) {
            $verb = $run ? 'Run' : 'Create';
            if (!$this->confirm("{$verb} " . $option['label'] . ' migration?', false)) {
                continue;
            }

            if (!$run) {
                $queued++;
                continue;
            }

            $method = $option['method'];
            if (!method_exists($this, $method)) {
                $this->output->err('  ' . Style::warning_label() . " Missing CLI method '{$method}', skipping.");
                continue;
            }

            $this->{$method}();
            $queued++;
        }

        if ($queued > 0) {
            $this->output->writeln();
            if ($run) {
                $migrations = $this->migration_manager();
                $migrations->migrate();
                $this->output->writeln('  ' . Style::success_label() . " {$queued} backend migration(s) applied.");
            } else {
                $this->output->writeln('  ' . Style::warning_label() . " {$queued} migration(s) pending. Configure your database first, then run migrations.");
                $this->output->writeln();
                $this->output->writeln('  Set these values in your .env file:');
                $this->output->writeln('    DB_HOST=');
                $this->output->writeln('    DB_PORT=');
                $this->output->writeln('    DB_DB=');
                $this->output->writeln('    DB_USERNAME=');
                $this->output->writeln('    DB_PASSWORD=');
                $this->output->writeln();
                $this->output->writeln('  Then check pending migrations:');
                $this->output->writeln('    php atomic migrations/status');
                $this->output->writeln();
                $this->output->writeln('  Then run migrations:');
                $this->output->writeln('    php atomic migrations/migrate');
            }
        }
    }
}
