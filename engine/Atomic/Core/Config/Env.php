<?php
declare(strict_types=1);

namespace Engine\Atomic\Core\Config;

if (!defined('ATOMIC_START')) exit;

/**
 * Secrets and per-machine values from `.env`, read by config/*.php via env().
 * The real process environment wins over the file.
 */
final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    public static function load(string $file): void
    {
        self::$values = self::parse($file);
    }

    public static function reset(): void
    {
        self::$values = [];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);
        if ($value === false) {
            $value = self::$values[$key] ?? null;
        }
        if ($value === null || $value === '') {
            return $default;
        }

        return match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => self::strip_quotes($value),
        };
    }

    /**
     * Text value. An unquoted keyword (true/false) is a type error: quote it.
     *
     * @throws ConfigException
     */
    public static function string(string $key, string $default = ''): string
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (!is_string($value)) {
            throw new ConfigException([".env {$key} must be a string (quote it to keep a literal true/false)"]);
        }
        return $value;
    }

    /** @throws ConfigException */
    public static function int(string $key, int $default): int
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (!is_string($value) || preg_match('/^[+-]?\d+$/', $value) !== 1) {
            throw new ConfigException([".env {$key} must be an integer"]);
        }
        return (int)$value;
    }

    /**
     * true/false, 1/0, yes/no, on/off.
     *
     * @throws ConfigException
     */
    public static function bool(string $key, bool $default): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        $bool = is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        if ($bool === null || $value === '') {
            throw new ConfigException([".env {$key} must be a boolean (true/false, 1/0, yes/no, on/off)"]);
        }
        return $bool;
    }

    /** @return array<string, string> */
    public static function parse(string $file): array
    {
        $data = [];
        if (!is_file($file) || !is_readable($file)) {
            return $data;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $comment_pos = self::find_unquoted_comment($line);
            if ($comment_pos !== false) {
                $line = trim(substr($line, 0, $comment_pos));
            }
            $parts = explode('=', $line, 2);
            if (count($parts) === 2) {
                // Keep quotes so get() can tell "true" (string) from true (bool).
                $data[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $data;
    }

    private static function find_unquoted_comment(string $line): int|false
    {
        $quote = null;
        $escaped = false;

        for ($i = 0, $length = strlen($line); $i < $length; $i++) {
            $character = $line[$i];

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '#') {
                return $i;
            }
        }

        return false;
    }

    private static function strip_quotes(string $value): string
    {
        $length = strlen($value);
        if ($length >= 2) {
            $first = $value[0];
            if (($first === '"' || $first === "'") && $value[$length - 1] === $first) {
                return substr($value, 1, -1);
            }
        }

        return $value;
    }
}
