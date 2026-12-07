<?php
declare(strict_types=1);

namespace Engine\Atomic\Core\Config;

if (!defined('ATOMIC_START')) exit;

/**
 * Secrets and per-machine values from `.env`, read by config/*.php through
 * the typed env_string()/env_int()/env_bool() readers. Nothing is guessed:
 * the caller names the type. The real process environment wins over the file.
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

    /**
     * Text exactly as written, minus surrounding quotes. No keyword casting:
     * `null`, `true` or `empty` stay those words.
     */
    public static function string(string $key, string $default = ''): string
    {
        return self::raw($key) ?? $default;
    }

    /** @throws ConfigException */
    public static function int(string $key, int $default): int
    {
        $value = self::raw($key);
        if ($value === null) {
            return $default;
        }
        if (preg_match('/^[+-]?\d+$/', $value) !== 1) {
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
        $value = self::raw($key);
        if ($value === null) {
            return $default;
        }
        $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($bool === null) {
            throw new ConfigException([".env {$key} must be a boolean (true/false, 1/0, yes/no, on/off)"]);
        }
        return $bool;
    }

    /** Unquoted value; null when the key is missing or empty. The real environment wins. */
    private static function raw(string $key): ?string
    {
        $value = getenv($key);
        if ($value === false) {
            $value = self::$values[$key] ?? null;
        }
        if ($value === null) {
            return null;
        }
        $value = self::strip_quotes($value);
        return $value === '' ? null : $value;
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
