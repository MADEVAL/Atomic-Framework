# AGENTS.md — Atomic Framework

## Hard-Gates
- Skill `caveman` always on! Mode`ultra`.

## What is this?

A modular PHP framework built on **Fat-Free Framework (F3)**, not Laravel. Composer package: `globus-studio/atomic-framework`. Designed as a Composer dependency consumed by a separate application skeleton package.

The framework lives at the **repo root**. The application skeleton lives in `packages/skeleton/` as a dev-only subdirectory. On release tag, sync skeleton manually (or via CI when GitHub Actions runners are available).

## Architecture

- **Framework core**: `engine/Atomic/` — the only code that ships in the framework Composer package. PSR-4 namespace `Engine\Atomic\` maps here.
- **Application skeleton**: `packages/skeleton/` — app code (`app/`, `bootstrap/`, `config/`, `routes/`, `public/`, `resources/`, `database/`). Published as `globus-studio/atomic-framework-application` via auto-split.
- **Tests**: `tests/Engine/` mirrors `engine/Atomic/`. Test support classes in `tests/Support/`. Integration tests in `tests/Integration/`.
- **F3 integration**: `Engine\Atomic\Core\App` wraps F3's `\Base` as a singleton (has its own `instance()` — does NOT use the `Singleton` trait). It proxies unknown method calls to `\Base` via `__call`.
- **Entry point**: `packages/skeleton/public/index.php` — bootstraps app via `bootstrap/app.php`.

## Repo layout

```
atomic-framework/                          ← single git repo (IS the framework package)
├── composer.json                          ← globus-studio/atomic-framework
├── phpunit.xml.dist                       ← root PHPUnit (runs all tests)
├── engine/Atomic/                         ← framework source
├── tests/
│   ├── Engine/                            ← framework unit tests
│   ├── Support/                           ← test support classes
│   ├── fixtures/                          ← test fixtures
│   └── Integration/                       ← cross-package integration tests
├── docs/                                  ← framework documentation
│
├── packages/
│   └── skeleton/                          ← dev-only, split to MADEVAL/Atomic-Framework-Application on tag
│       ├── composer.json
│       ├── app/                           ← app code (controllers, models, middleware)
│       ├── bootstrap/                     ← app bootstrap (const.php, app.php, error.php)
│       ├── config/                        ← config files
│       ├── routes/                        ← route definitions
│       └── public/                        ← web root (index.php entry point)
│
└── .github/workflows/sync-skeleton.yml       ← sync skeleton on tag
```

## Publishing

- **Framework** (`globus-studio/atomic-framework`) — Packagist reads `composer.json` from repo root. No split needed.
- **Skeleton** (`globus-studio/atomic-framework-application`) — on release tag, the CI workflow `.github/workflows/sync-skeleton.yml` pushes `packages/skeleton/` to `MADEVAL/Atomic-Framework-Application`. Packagist auto-updates from that repo.

**Manual sync (fallback):**
```bash
git clone https://github.com/MADEVAL/Atomic-Framework-Application.git /tmp/skel
rm -rf /tmp/skel/*
cp -r packages/skeleton/* /tmp/skel/
cd /tmp/skel && git add -A && git commit -m "Sync v0.1.x" && git tag v0.1.x
git push origin main --tags
```

## Bootstrap chain (skeleton canonical order)

The framework `Engine\Atomic\Core\Bootstrap` owns the lifecycle. The skeleton `packages/skeleton/bootstrap/app.php` only delegates to it. Application-specific hooks and events are registered by providers listed in `config/providers.php`:

```
application service provider register()
config_loaded → register_logger → register_exception_handler → prefly
→ register_locales → register_locale_hrefs → register_unload_handler
→ register_middleware → core_ready → register_core_plugins
→ register_plugins → register_routes → register_schedule
→ init_session → open_connections → register_user_provider → app_bootstrapped
```

## Configuration

Settings live in `config/*.php`; secrets and per-machine values live in `.env`. Bootstrap loads `.env` into `Config\Env`, then `PhpConfigLoader` reads `config/*.php`, which pulls secrets with the typed `env_string()`/`env_int()`/`env_bool()` readers. The loader validates types, allowed values and unknown keys in framework files and stops boot with a `ConfigException` listing every error (see `docs/config.md`).

Config values become F3 variables (accessible via `$atomic->get('KEY')`). The skeleton `.env.example` lists every key the default config reads. For tests in this repo, `tests/fixtures/config/` + `tests/fixtures/.env` hold the test defaults; `tests/fixtures/config_snapshot.json` records the hive they produce.

## Route loading order

1. Framework routes: `engine/Atomic/Core/Routes/` (resolved from `FRAMEWORK_ROUTES` F3 hive variable)
2. App routes: `routes/` (skeleton, via `ATOMIC_APP_ROUTES`)
3. Plugin routes: loaded from each registered plugin's `routes/` directory

Request type detection in `App::detect_request_type()` — checks the **first URL segment** (not prefix):
- First segment is `api` → `api` (route file: `api.php`)
- First segment is `telemetry` → `telemetry` (`telemetry.php`)
- CLI → `cli` (`cli.php`)
- Everything else → `web` (`web.php`, `web.error.php`)

### Route registration API

Use `$this->route()` in route files, **not** `$atomic->route()`:
```php
// Without middleware
$this->route('GET /dashboard', 'App\Http\Controllers\DashboardController->index');
// With middleware (3rd arg as array)
$this->route('GET /dashboard', 'App\Http\Controllers\DashboardController->index', ['auth']);
```

`App::route()` wraps F3's route — it registers middleware aliases and disables TTL caching when controllers define custom `beforeroute`/`afterroute`.

## Plugins

- Plugins are **not** auto-discovered. Only classes listed in `config/providers.php` → `'plugins'` array are loaded.
- Load order: core plugins (`register_core_plugins`) → user plugins (`register_plugins` → `register_all` → `boot_all`).
- Plugin lifecycle managed by `Engine\Atomic\App\PluginManager`.
- Plugin dependencies live in the plugin's own `vendor/autoload.php`; Atomic loads it if it exists. Missing deps surface via `required_dependencies()`.

## App base classes

- Controllers extend `Engine\Atomic\App\Controller` (namespace: `App\Http\Controllers` in skeleton)
- Models extend `Engine\Atomic\App\Model` (namespace: `App\Http\Models` in skeleton)
- Middleware implements `Engine\Atomic\Core\Middleware\MiddlewareInterface` with `handle(\Base $atomic): bool`
- Plugins extend `Engine\Atomic\App\Plugin`
- Auth providers implement `Engine\Atomic\Auth\Interfaces\UserProviderInterface`:
  - `find_by_credentials(array $credentials): ?AuthenticatableInterface`
  - `find_by_id(string $auth_id): ?AuthenticatableInterface`

## Dev commands

```bash
# Install (from repo root)
composer install

# Run all tests (requires MySQL)
composer test

# Run framework tests only
composer test-fw

# Run integration tests only
composer test-integration

# Run a specific test group
php vendor/bin/phpunit --filter "Auth"

# Run a single test file
php vendor/bin/phpunit tests/Engine/Core/CryptoTest.php
```

## Testing & coverage requirements

- **Every bug fix MUST include a failing test first** (TDD — red-green-refactor).
- **Every new feature MUST have test coverage** before merging.
- **Framework tests** go in `tests/Engine/`, mirroring the namespace structure of `engine/Atomic/`.
- **Integration tests** go in `tests/Integration/`.
- Test classes extend `PHPUnit\Framework\TestCase`. No custom base class.
- Use `assertSame` over `assertEquals` when possible (strict type checks).
- Test methods use `snake_case` naming: `test_<what>_<expected_behavior>`.
- Platform-specific tests (pcntl, Redis, Memcached) MUST guard with `markTestSkipped()` or `#[RequiresPhpExtension]` in `setUp()` — never let them ERROR on unsupported platforms.
- After any code change, run the full test suite and verify: `PASS` count does not decrease, `FAIL` and `ERROR` counts do not increase.
- Current baseline: **2399 PASS, 2 FAIL, 125 SKIP** (2526 tests; the two known QueueDbDriverEdgeTest/QueueTelemetryDbTest failures) on Windows with MySQL.

## Test output formats

| Config | Output | When to use |
|--------|--------|-------------|
| `phpunit.xml.dist` (root) | Dots + summary | All tests (framework + integration) |
| `--no-extensions` flag | Standard PHPUnit dots | Quick debug without custom printer |

## Test prerequisites

Tests are integration-style and require **MySQL** running on `127.0.0.1:3306` with:
- Database: `atomic_test`
- User: `atomic_test_user` / `atomic_test_pass`
- Tables are auto-created by `tests/bootstrap.php`

Credentials are set in `phpunit.xml.dist` `<php><env>` block and can be overridden via the real `.env` or environment variables. Test fixture `.env` exists at `tests/fixtures/.env`.

No linter or static analysis are present in this repo. A CI workflow (`.github/workflows/sync-skeleton.yml`) handles skeleton sync to `MADEVAL/Atomic-Framework-Application` on release tags.

## Key conventions

- Every file guarded by `if (!defined('ATOMIC_START')) exit;`
- `declare(strict_types=1)` in all PHP files
- Hook system (`Engine\Atomic\Hook\Hook`) is WordPress-compatible (actions + filters)
- Event system (`Engine\Atomic\Event\Event`) is hierarchical with priorities
- Cache: use `Transient` or `CacheManager::instance()->cascade()`, **not** F3's `\Cache::instance()` directly
- PHP ≥ 8.1 required with extensions: json, session, mbstring, fileinfo, pdo, pdo_mysql, curl

## Documentation

Docs in `docs/`. Root `README.md` is the comprehensive reference. `docs/testing_guide.md` covers test patterns. Application skeleton: https://github.com/MADEVAL/Atomic-Framework-Application
