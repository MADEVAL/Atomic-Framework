<?php

declare(strict_types=1);

namespace Engine\Atomic\Core;

if (!defined('ATOMIC_START')) {
    exit;
}

use Engine\Atomic\Core\Config\ConfigException;
use Engine\Atomic\Core\Config\Env;
use Engine\Atomic\Core\Config\PhpConfigLoader;
use Engine\Atomic\Core\Health\HealthCheck;
use Engine\Atomic\Core\Health\HealthCheckRenderer;
use Engine\Atomic\Core\Providers\AppBootstrappedServiceProvider;
use Engine\Atomic\Core\Providers\AuthServiceProvider;
use Engine\Atomic\Core\Providers\ConfigServiceProvider;
use Engine\Atomic\Core\Providers\CorePluginServiceProvider;
use Engine\Atomic\Core\Providers\CoreReadyServiceProvider;
use Engine\Atomic\Core\Providers\DatabaseServiceProvider;
use Engine\Atomic\Core\Providers\ExceptionServiceProvider;
use Engine\Atomic\Core\Providers\LocaleServiceProvider;
use Engine\Atomic\Core\Providers\LogServiceProvider;
use Engine\Atomic\Core\Providers\MiddlewareServiceProvider;
use Engine\Atomic\Core\Providers\PluginServiceProvider;
use Engine\Atomic\Core\Providers\PreflyServiceProvider;
use Engine\Atomic\Core\Providers\RouteServiceProvider;
use Engine\Atomic\Core\Providers\ScheduleServiceProvider;
use Engine\Atomic\Core\Providers\SessionServiceProvider;
use Engine\Atomic\Core\Providers\UnloadServiceProvider;

final class Bootstrap
{
    public static function boot(): App
    {
        self::load_helpers();
        self::configure_error_logging();

        $container = new Container();
        Container::setGlobal($container);

        $atomic = \Base::instance();
        $validator = new BootstrapConfigurationValidator();
        $health = PHP_SAPI === 'cli'
            ? $validator->command_from_argv((array)($_SERVER['argv'] ?? [])) === '/health'
            : self::is_health_request($atomic);
        if ($health) {
            self::run_health_check($atomic);
        }
        try {
            self::load_configuration($atomic);
        } catch (ConfigException $e) {
            self::render_configuration_errors($e->errors(), false);
        }
        self::validate_configuration($atomic);

        $application = App::instance($atomic);

        $container->instance(\Base::class, $atomic);
        $container->instance(App::class, $application);

        $runtime = new Application($container);
        self::register_core_providers($runtime);
        self::register_application_providers($runtime);
        $runtime->boot();

        return $application;
    }

    public static function configure_error_logging(): void
    {
        $base_log_file = ATOMIC_ENGINE . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'php_errors.log';
        $log_dir = dirname($base_log_file);

        if (!is_dir($log_dir)) {
            @mkdir($log_dir, 0775, true);
        }

        $daily_log_file = $log_dir . DIRECTORY_SEPARATOR . 'php_errors-' . date('Y-m-d') . '.log';

        ini_set('log_errors', '1');
        ini_set('html_errors', '0');
        ini_set('ignore_repeated_errors', '1');
        ini_set('log_errors_max_len', '16384');
        ini_set('error_log', $daily_log_file);

        if (!file_exists($daily_log_file)) {
            @file_put_contents($daily_log_file, '');
            @chmod($daily_log_file, 0664);
        }
        @chmod($log_dir, 0775);

        $logs = glob($log_dir . DIRECTORY_SEPARATOR . 'php_errors-*.log');
        if (is_array($logs) && count($logs) > 10) {
            natsort($logs);
            $excess = array_slice(array_values($logs), 0, count($logs) - 10);
            foreach ($excess as $old) {
                @unlink($old);
            }
        }
    }

    private static function load_helpers(): void
    {
        require_once ATOMIC_SUPPORT . 'helpers.php';
    }

    private static function load_configuration(\Base $atomic, bool $initialize_cache = true): void
    {
        // Secrets first, so config/*.php can read them with env_string()/env_int()/env_bool().
        Env::load(ATOMIC_ENV);
        (new PhpConfigLoader($atomic, $initialize_cache))->load();
    }

    private static function run_health_check(\Base $atomic): never
    {
        // F3's normal warning handler can render an error and exit before a
        // diagnostic report is produced. Keep failures inside this boundary.
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            self::load_configuration($atomic, false);
            $report = HealthCheck::inspect($atomic);
        } catch (\Throwable $exception) {
            $message = PHP_SAPI === 'cli'
                ? sprintf(
                    '%s: %s [%s:%d]',
                    $exception::class,
                    $exception->getMessage(),
                    $exception->getFile(),
                    $exception->getLine(),
                )
                : 'Configuration or diagnostic initialization failed.';
            $report = [
                'healthy' => false,
                'required' => [[
                    'name' => 'Configuration source', 'status' => 'fail',
                    'message' => $message,
                    'suggestion' => 'Check configuration file readability, PHP syntax, and setting types. Remaining checks could not complete.',
                ]],
                'recommended' => [], 'optional' => [],
            ];
        } finally {
            restore_error_handler();
        }

        if (PHP_SAPI === 'cli') {
            HealthCheckRenderer::render_cli($report);
            exit($report['healthy'] ? 0 : 1);
        }
        HealthCheckRenderer::render_web($report);
        exit;
    }

    private static function validate_configuration(\Base $atomic): void
    {
        $validator = new BootstrapConfigurationValidator();
        $configuration = $validator->configuration_from_base($atomic);

        if (PHP_SAPI === 'cli') {
            $argv = isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : [];
            $command = $validator->command_from_argv($argv);
            $errors = $validator->validate_cli($configuration, $command);
            if ($errors !== []) {
                BootstrapConfigurationErrorRenderer::render_cli($errors);
                exit(1);
            }
            return;
        }

        $errors = $validator->validate_web($configuration);
        if ($errors !== []) {
            $debug = filter_var($atomic->get('DEBUG_MODE'), FILTER_VALIDATE_BOOLEAN);
            BootstrapConfigurationErrorRenderer::render_web($errors, $debug);
            exit(1);
        }
    }

    /** @param list<string> $errors */
    private static function render_configuration_errors(array $errors, bool $debug): never
    {
        if (PHP_SAPI === 'cli') {
            BootstrapConfigurationErrorRenderer::render_cli($errors);
        } else {
            BootstrapConfigurationErrorRenderer::render_web($errors, $debug);
        }
        exit(1);
    }

    private static function is_health_request(\Base $atomic): bool
    {
        if (strtoupper((string)($atomic->get('VERB') ?? '')) !== 'GET') {
            return false;
        }

        $path = parse_url((string)($atomic->get('PATH') ?? ''), PHP_URL_PATH);
        $path = '/' . trim(is_string($path) ? $path : '', '/');

        return $path === '/health' || $path === '/index.php/health';
    }

    private static function register_core_providers(Application $runtime): void
    {
        $runtime
            ->registerProvider(new ConfigServiceProvider())
            ->registerProvider(new LogServiceProvider())
            ->registerProvider(new ExceptionServiceProvider())
            ->registerProvider(new PreflyServiceProvider())
            ->registerProvider(new LocaleServiceProvider())
            ->registerProvider(new UnloadServiceProvider())
            ->registerProvider(new MiddlewareServiceProvider())
            ->registerProvider(new CoreReadyServiceProvider())
            ->registerProvider(new CorePluginServiceProvider())
            ->registerProvider(new PluginServiceProvider())
            ->registerProvider(new RouteServiceProvider())
            ->registerProvider(new ScheduleServiceProvider())
            ->registerProvider(new SessionServiceProvider())
            ->registerProvider(new DatabaseServiceProvider())
            ->registerProvider(new AuthServiceProvider())
            ->registerProvider(new AppBootstrappedServiceProvider());
    }

    private static function register_application_providers(Application $runtime): void
    {
        $providers_file = ATOMIC_CONFIG . 'providers.php';
        $resolved_providers_file = realpath($providers_file);

        if ($resolved_providers_file === false || !is_file($resolved_providers_file) || !is_readable($resolved_providers_file)) {
            return;
        }

        $config = require $resolved_providers_file;
        $providers = is_array($config) ? (array)($config['providers'] ?? []) : [];

        foreach ($providers as $provider) {
            if (!is_string($provider) || !is_a($provider, ServiceProvider::class, true)) {
                throw new \RuntimeException('Invalid application service provider: ' . (is_string($provider) ? $provider : get_debug_type($provider)));
            }

            $runtime->registerProvider(new $provider());
        }
    }
}
