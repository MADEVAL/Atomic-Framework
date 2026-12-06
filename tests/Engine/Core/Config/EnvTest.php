<?php
declare(strict_types=1);

namespace Tests\Engine\Core\Config;

use Engine\Atomic\Core\Config\ConfigException;
use Engine\Atomic\Core\Config\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'atomic_env_' . uniqid() . '.env';
        Env::reset();
    }

    protected function tearDown(): void
    {
        Env::reset();
        putenv('ATOMIC_ENV_TEST_REAL');
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    private function load(string $contents): void
    {
        file_put_contents($this->file, $contents);
        Env::load($this->file);
    }

    public function test_get_returns_value_from_loaded_file(): void
    {
        $this->load("ATOMIC_ENV_TEST_SECRET=secret\n");

        $this->assertSame('secret', Env::get('ATOMIC_ENV_TEST_SECRET'));
    }

    public function test_get_returns_default_for_missing_or_empty_key(): void
    {
        $this->load("EMPTY=\n");

        $this->assertSame('fallback', Env::get('MISSING', 'fallback'));
        $this->assertSame(3306, Env::get('EMPTY', 3306));
    }

    public function test_get_strips_quotes_and_inline_comments(): void
    {
        $this->load("A=\"quoted # not a comment\"\nB='single'\nC=value # comment\n# D=ignored\n");

        $this->assertSame('quoted # not a comment', Env::get('A'));
        $this->assertSame('single', Env::get('B'));
        $this->assertSame('value', Env::get('C'));
        $this->assertNull(Env::get('D'));
    }

    public function test_get_casts_keyword_values(): void
    {
        $this->load("T=true\nF=(false)\nN=null\nE=empty\nQ=\"true\"\n");

        $this->assertTrue(Env::get('T'));
        $this->assertFalse(Env::get('F'));
        $this->assertNull(Env::get('N', 'default'));
        $this->assertSame('', Env::get('E', 'default'));
        $this->assertSame('true', Env::get('Q'));
    }

    public function test_real_environment_overrides_file(): void
    {
        $this->load("ATOMIC_ENV_TEST_REAL=from-file\n");
        putenv('ATOMIC_ENV_TEST_REAL=from-process');

        $this->assertSame('from-process', Env::get('ATOMIC_ENV_TEST_REAL'));
    }

    public function test_load_ignores_missing_file(): void
    {
        Env::load($this->file);

        $this->assertSame('x', Env::get('ANY', 'x'));
    }

    public function test_env_helper_delegates_to_env(): void
    {
        $this->load("APP_KEY=abc\n");

        $this->assertSame('abc', env('APP_KEY'));
        $this->assertSame('d', env('NOPE', 'd'));
    }

    #[DataProvider('quote_characters')]
    public function test_get_preserves_hash_inside_quoted_values(string $quote): void
    {
        $password = 'p@ss#word=42!$%&*?';
        $this->load('ATOMIC_ENV_TEST_PASSWORD=' . $quote . $password . $quote . " # database password
");

        $this->assertSame($password, Env::get('ATOMIC_ENV_TEST_PASSWORD'));
    }

    public static function quote_characters(): array
    {
        return ['double quoted' => ['"'], 'single quoted' => ["'"]];
    }

    public function test_get_preserves_other_special_characters(): void
    {
        $password = 'p@ss=word:42/\!$%&*?[]{}()';
        $this->load('ATOMIC_ENV_TEST_PASSWORD="' . $password . "\"
");

        $this->assertSame($password, Env::get('ATOMIC_ENV_TEST_PASSWORD'));
    }

    public function test_parse_trims_keys_and_values_and_skips_comments_and_blank_lines(): void
    {
        file_put_contents($this->file, "# comment

PLAIN=value
SPACES =  spaced  
INLINE=keep # trailing
NO_EQUALS
");

        $this->assertSame(['PLAIN' => 'value', 'SPACES' => 'spaced', 'INLINE' => 'keep'], Env::parse($this->file));
    }

    public function test_int_reads_integer_strings_and_defaults(): void
    {
        $this->load("PORT=3306\nNEG=-5\nPLUS=+7\nEMPTY=\n");

        $this->assertSame(3306, Env::int('PORT', 1));
        $this->assertSame(-5, Env::int('NEG', 1));
        $this->assertSame(7, Env::int('PLUS', 1));
        $this->assertSame(42, Env::int('EMPTY', 42));
        $this->assertSame(42, Env::int('MISSING', 42));
    }

    #[DataProvider('non_integers')]
    public function test_int_rejects_non_integer_values(string $raw): void
    {
        $this->load("PORT={$raw}\n");

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('.env PORT must be an integer');
        Env::int('PORT', 3306);
    }

    public static function non_integers(): array
    {
        return ['word' => ['abc'], 'trailing text' => ['12x'], 'float' => ['1.5'], 'bool keyword' => ['true']];
    }

    public function test_bool_reads_boolean_words_and_defaults(): void
    {
        $this->load("A=true\nB=false\nC=1\nD=0\nE=yes\nF=off\nG=\n");

        $this->assertTrue(Env::bool('A', false));
        $this->assertFalse(Env::bool('B', true));
        $this->assertTrue(Env::bool('C', false));
        $this->assertFalse(Env::bool('D', true));
        $this->assertTrue(Env::bool('E', false));
        $this->assertFalse(Env::bool('F', true));
        $this->assertTrue(Env::bool('G', true));
        $this->assertFalse(Env::bool('MISSING', false));
    }

    public function test_bool_rejects_non_boolean_values(): void
    {
        $this->load("DEBUG_MODE=maybe\n");

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('.env DEBUG_MODE must be a boolean');
        Env::bool('DEBUG_MODE', false);
    }

    public function test_string_returns_raw_text_and_defaults(): void
    {
        $this->load("NAME=Atomic\nQUOTED=\"true\"\nEMPTY=\n");

        $this->assertSame('Atomic', Env::string('NAME'));
        $this->assertSame('true', Env::string('QUOTED'));
        $this->assertSame('fallback', Env::string('EMPTY', 'fallback'));
        $this->assertSame('', Env::string('MISSING'));
    }

    public function test_string_rejects_unquoted_keyword_that_casts_to_bool(): void
    {
        $this->load("ATOMIC_ENV_TEST_PASSWORD=true\n");

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('.env ATOMIC_ENV_TEST_PASSWORD must be a string (quote it');
        Env::string('ATOMIC_ENV_TEST_PASSWORD');
    }

    public function test_type_errors_never_include_the_value(): void
    {
        $this->load("ATOMIC_ENV_TEST_PASSWORD=s3cr3t-value\n");

        try {
            Env::int('ATOMIC_ENV_TEST_PASSWORD', 0);
            $this->fail('Expected ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringNotContainsString('s3cr3t-value', $e->getMessage());
        }
    }

    public function test_typed_helpers_delegate_to_env(): void
    {
        $this->load("P=8080\nD=true\nS=text\n");

        $this->assertSame(8080, env_int('P', 1));
        $this->assertTrue(env_bool('D', false));
        $this->assertSame('text', env_string('S'));
    }
}
