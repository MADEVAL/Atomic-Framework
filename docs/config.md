## Config ##

Atomic provides a small configuration layer that loads application settings into the F3 hive.

Configuration follows the usual split:

- `config/*.php` holds the settings and is committed.
- `.env` holds secrets and per-machine values (keys, passwords, hosts, drivers) and is never committed.

At boot, `Engine\Atomic\Core\Bootstrap` loads `.env` into `Engine\Atomic\Core\Config\Env`, then `Engine\Atomic\Core\Config\PhpConfigLoader` reads `config/*.php` into the F3 hive. There is no other config source.

#### Reading `.env` in config files

Use the typed readers. They throw when the value has the wrong type, so a bad `.env` stops boot instead of loading garbage:

```php
// config/database.php
'host'     => env_string('DB_HOST', '127.0.0.1'),
'port'     => env_int('DB_PORT', 3306),
'password' => env_string('DB_PASSWORD', ''),
// config/app.php
'debug'    => env_bool('DEBUG_MODE', false),
```

| Reader | Accepts | Rejects |
|--------|---------|---------|
| `env_string()` | any text | an unquoted `true`/`false` (quote it to keep it literal) |
| `env_int()` | `3306`, `-5`, `+7` | `abc`, `12x`, `1.5` |
| `env_bool()` | `true`/`false`, `1`/`0`, `yes`/`no`, `on`/`off` | anything else |

For all of them the real process environment wins over `.env`, and a missing or empty key returns the default. Errors name the key, never the value.

The untyped `env()` is still available: it returns strings and turns `true`, `false`, `null` and `empty` (optionally in parentheses) into `true`, `false`, `null` and `''`.

The skeleton `.env.example` lists exactly the keys the default config reads (checked by `EnvExampleCoverageTest`).

#### Validation

`PhpConfigLoader` reads every framework key with its type and allowed values. Boot stops with one message listing every problem when:

- a value has the wrong type (`'debug' => 'maybe'`, `'ttl' => 1.5`, a password given as an array), or is out of range (negative TTLs, ports outside 1-65535);
- a value is not one of the allowed options: `cache.default` (`folder`, `redis`, `memcached`, `db`), `session.driver` and `queue.driver` (`db`, `redis`), `database.mutex.driver` (`redis`, `memcached`, `db`, `file`, or `''` for auto), `mail.encryption` (`tls`, `ssl`, `''`), `session.cookie_samesite`, `app.telemetry.access_mode`, `i18n.url_mode`, the `fail` modes and rate limiter policy `strategy`/`key`;
- `app.timezone` is not a timezone, `i18n.default` is not in `i18n.languages`, `database.default` names a connection that is not defined, or a rate limiter policy is missing `strategy`, `key`, `limit` or `window`;
- a framework file has a key the framework does not read, such as a typo (`'debgu'`). `auth.php`, `filesystems.php`, `middleware.php` and `providers.php` are read by other components and are not checked;
- a config file does not return an array, or a typed `env_*()` reader in it fails.

Numeric strings are accepted for integers and `'true'`/`'false'`/`'1'`/`'0'` for booleans, so plain `env()` values still work. Messages never include the value.

`DOMAIN`, `APP_KEY`, `APP_UUID` and `APP_ENCRYPTION_KEY` are then checked on the loaded hive by `BootstrapConfigurationValidator`, whichever file or `.env` key they came from. `php atomic health` reports config errors without stopping.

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

Custom files are not type-checked, but each one must return an array; otherwise boot stops.

Custom files can read secrets the same way:

```php
// config/billing.php
return [
    'mode'    => 'live',
    'api_key' => env_string('BILLING_API_KEY', ''),
];
```
