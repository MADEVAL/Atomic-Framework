<?php
declare(strict_types=1);

namespace Engine\Atomic\Core\Config;

if (!defined('ATOMIC_START')) exit;

/**
 * Invalid configuration: a config/*.php value or a typed env_*() read has the
 * wrong type or a value outside the allowed set. Boot stops on it.
 * Messages name the key and the expected type, never the value itself,
 * so secrets don't end up in logs.
 */
final class ConfigException extends \RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(private readonly array $errors)
    {
        parent::__construct(count($errors) === 1
            ? $errors[0]
            : "Invalid configuration:\n  - " . implode("\n  - ", $errors));
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
