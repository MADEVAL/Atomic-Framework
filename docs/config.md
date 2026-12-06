## Config ##

Atomic provides a small configuration layer that loads application settings into the F3 hive.

Configuration follows the usual split:

- `config/*.php` holds the settings and is committed.
- `.env` holds secrets and per-machine values (keys, passwords, hosts, drivers) and is never committed.

At boot, `Engine\Atomic\Core\Bootstrap` loads `.env` into `Engine\Atomic\Core\Config\Env`, then `Engine\Atomic\Core\Config\PhpConfigLoader` reads `config/*.php` into the F3 hive. Config files read secrets with the `env()` helper:

```php
// config/database.php
'password' => env('DB_PASSWORD', ''),
```

`env()` behaves like Laravel's: the real process environment wins over `.env`, a missing or empty key returns the default, and `true`, `false`, `null` and `empty` (optionally in parentheses) become `true`, `false`, `null` and `''`. Quote a value to keep it a string.

The skeleton `.env.example` lists every key the default config reads.



Application-specific config belongs under the `CONFIG` hive key. This keeps custom values separate from framework-owned root keys such as `DB_CONFIG`, `QUEUE`, `RATE_LIMITER`, `MAIL`, `CACHE_CONFIG`, and `SESSION_CONFIG`.

#### Custom config files

Atomic loads the known framework config files first. It then scans only the top level of `config/` for additional `.php` files.

Custom files must return arrays:

```php
// config/feature_flags.php
return [
    'enabled' => true,
    'providers' => ['primary', 'backup'],
    'monthly_quota' => 1000,
];
```

The file is available at:

```php
$features = $f3->get('CONFIG.feature_flags');
$quota = $f3->get('CONFIG.feature_flags.monthly_quota');
```

Framework-owned files are not treated as custom config. Files such as `app.php`, `database.php`, `queue.php`, `rate_limiter.php`, `tools.php`, and `index.php` keep their existing framework behavior and do not override custom config namespaces.

If a custom PHP config file does not return an array, Atomic logs a warning and skips that file.

Custom files can read secrets the same way:

```php
// config/billing.php
return [
    'mode'    => 'live',
    'api_key' => env('BILLING_API_KEY', ''),
];
```
