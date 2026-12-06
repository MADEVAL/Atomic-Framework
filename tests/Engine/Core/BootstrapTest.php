<?php

declare(strict_types=1);

namespace Tests\Engine\Core;

use Engine\Atomic\Core\Bootstrap;
use Engine\Atomic\Core\Config\ConfigSchema;
use PHPUnit\Framework\TestCase;
use Tests\Support\TempPath;

final class BootstrapTest extends TestCase
{
    protected function setUp(): void
    {
        ConfigSchema::reset();
    }

    protected function tearDown(): void
    {
        ConfigSchema::reset();
    }

    public function test_framework_bootstrap_registers_configuration_schema(): void
    {
        Bootstrap::register_config_schema();

        $defaults = ConfigSchema::defaults();

        $this->assertSame('Atomic', $defaults['APP_NAME']);
        $this->assertSame('mysql', $defaults['DB_DRIVER']);
        $this->assertSame(300, $defaults['AUTH_RATE_LIMIT_WINDOW_SECONDS']);
        $this->assertTrue(ConfigSchema::has('APP_KEY'));
        $this->assertArrayNotHasKey('APP_KEY', $defaults);
        $this->assertTrue(ConfigSchema::definitions()['DOMAIN']->isRequired());
        $this->assertArrayNotHasKey('DOMAIN', $defaults);
    }

    public function test_application_bootstrap_is_only_a_skeleton_adapter(): void
    {
        $source = (string)file_get_contents(
            ATOMIC_DIR . DIRECTORY_SEPARATOR . 'packages' . DIRECTORY_SEPARATOR . 'skeleton'
                . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'app.php'
        );

        $this->assertStringContainsString('Bootstrap::boot', $source);
        $this->assertStringNotContainsString('ConfigSchema::', $source);
        $this->assertStringNotContainsString('registerProvider', $source);
        $this->assertStringContainsString('Bootstrap::boot();', $source);
        $this->assertStringNotContainsString('initialize_application', $source);
    }

    public function test_skeleton_registers_application_provider(): void
    {
        $providers = require ATOMIC_CONFIG . 'providers.php';

        $this->assertSame([
            'App\\Providers\\ApplicationServiceProvider',
        ], $providers['providers']);
    }

    public function test_health_endpoint_only_intercepts_get_requests_on_the_exact_path(): void
    {
        $atomic = \Base::instance();
        $original_path = $atomic->get('PATH');
        $original_verb = $atomic->get('VERB');
        $method = new \ReflectionMethod(Bootstrap::class, 'is_health_request');

        try {
            $atomic->set('VERB', 'GET');
            $atomic->set('PATH', '/health');
            $this->assertTrue($method->invoke(null, $atomic));

            $atomic->set('PATH', '/index.php/health/');
            $this->assertTrue($method->invoke(null, $atomic));

            $atomic->set('VERB', 'POST');
            $this->assertFalse($method->invoke(null, $atomic));

            $atomic->set('VERB', 'GET');
            $atomic->set('PATH', '/api/health');
            $this->assertFalse($method->invoke(null, $atomic));
        } finally {
            $atomic->set('PATH', $original_path);
            $atomic->set('VERB', $original_verb);
        }
    }

    public function test_boot_stops_with_every_invalid_config_value_listed(): void
    {
        $directory = sys_get_temp_dir() . '/atomic-boot-config-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/.env', "APP_PORT_TEST=abc\n");
        file_put_contents($directory . '/app.php', "<?php return ['debug' => 'maybe', 'debgu' => true];");
        file_put_contents($directory . '/mail.php', "<?php return ['port' => env_int('APP_PORT_TEST', 587)];");
        $constants = [
            'ATOMIC_START' => 1, 'ATOMIC_DIR' => $directory, 'ATOMIC_ROOT' => $directory,
            'ATOMIC_ENGINE' => ATOMIC_ENGINE, 'ATOMIC_FRAMEWORK' => ATOMIC_FRAMEWORK,
            'ATOMIC_SUPPORT' => ATOMIC_SUPPORT, 'ATOMIC_CONFIG' => $directory . '/',
            'ATOMIC_ENV' => $directory . '/.env',
        ];
        $code = '';
        foreach ($constants as $name => $value) {
            $code .= 'define(' . var_export($name, true) . ',' . var_export($value, true) . ');';
        }
        $code .= 'require ' . var_export(ATOMIC_VENDOR . 'autoload.php', true) . ';';
        $code .= '\Engine\Atomic\Core\Bootstrap::boot();';

        try {
            $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-r', $code, 'version'], [
                1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
            ], $pipes);
            $this->assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
        } finally {
            foreach (['.env', 'app.php', 'mail.php'] as $file) {
                @unlink($directory . '/' . $file);
            }
            TempPath::remove($directory);
        }

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString('[Atomic] Application configuration error', $output);
        $this->assertStringContainsString(" - config/mail.php: .env APP_PORT_TEST must be an integer", $output);
        $this->assertStringContainsString(" - config/app.php: 'debug' must be a boolean, got string", $output);
        $this->assertStringContainsString(" - config/app.php: unknown key 'debgu'", $output);
        $this->assertStringNotContainsString('Stack trace', $output);
    }
}
