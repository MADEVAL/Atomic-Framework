## Telemetry ##

Atomic telemetry is a built-in diagnostics panel that provides live visibility into the application's runtime state, queue jobs, and log output. It is a separate read-only interface served under `/telemetry`, distinct from the main application.

All data returned by telemetry endpoints is sanitized through the Redactor before
being served - sensitive values, secrets, and filesystem paths are masked.

### Access

Telemetry is public by default:

```env
TELEMETRY_ACCESS_MODE=none
```

It can be hidden in two ways:

- `config` - use framework config users (`access:telemetry`) and a role whitelist.
- `auth` - use the application's auth system and a role whitelist.

Config-user middleware behavior:
[`middleware.md#config-backed-access-middleware`](middleware.md#config-backed-access-middleware).

CLI for creating and maintaining config users:
[Config user commands](#config-user-commands).

Allowed roles are configured with one list. The default allowed role is `admin`.
Every protected telemetry route uses the same list.

Env loader:

```env
TELEMETRY_ACCESS_MODE=auth
TELEMETRY_ACCESS_ALLOWED_ROLES=admin
```

Multiple env roles are comma-separated:

```env
TELEMETRY_ACCESS_ALLOWED_ROLES=admin,support,viewer
```

PHP config loader:

```php
'telemetry' => [
    'access_mode' => 'auth',
    'access_allowed_roles' => ['admin'],
],
```

In `auth` mode, the application must register its normal auth user provider and
the current user must implement `HasRolesInterface`.

### Config user commands

Use config users when telemetry runs with `TELEMETRY_ACCESS_MODE=config`, or
for any route protected by `access:<guard>`. HTTP login behavior for
`access:telemetry` is described in
[`middleware.md#config-backed-access-middleware`](middleware.md#config-backed-access-middleware).

End-to-end telemetry `config` setup:

```env
TELEMETRY_ACCESS_MODE=config
TELEMETRY_ACCESS_ALLOWED_ROLES=admin
```

Equivalent PHP config (`config/app.php`):

```php
'telemetry' => [
    'access_mode' => 'config',
    'access_allowed_roles' => ['admin'],
],
```

Create a user whose role matches the whitelist:

```bash
php atomic access/user/create telemetry admin admin
```

What each value means:

- `<guard>` selects the guard bucket written to the store. Routes check it with `access:<guard>`; framework telemetry routes use `access:telemetry`. Required.
- `<username>` is the login name, lowercased and stored as the key. Allowed characters are `a-z`, `0-9`, `_`. Invalid names fail instead of being silently rewritten.
- Roles are role slugs. Pass them comma-separated as the third argument, or with `--role=<slug>` / `--roles=<a,b>`; all inputs are merged and deduplicated. At least one role is required. Slugs are lowercased; allowed characters are `a-z`, `0-9`, `.`, `-`, `_`.
- `--secret=<secret>` sets an explicit secret. If omitted, a random 64-hex-character secret is generated. The secret is printed once; only its hash is stored. Prefer the generated secret; an explicit value stays in shell history.
- `--force` overwrites an existing user for the same guard/username, replacing `id`, `secret_hash`, and roles. Without `--force`, creating an existing user fails.
- `--help` prints full help with flags, examples, and the current allowed telemetry roles; `php atomic help access/user/create` shows the same details.

Options accept both `--role=admin` and `--role admin` (same for `--roles` and
`--secret`). Unknown options, missing option values, empty roles, invalid names,
and role slugs fail before anything is written.

Examples:

```bash
# Create user admin under guard telemetry with role admin
php atomic access/user/create telemetry admin admin

# Multiple roles and an explicit secret
php atomic access/user/create telemetry ops admin,support --secret="replace-me"

# Space-separated options and repeated --role
php atomic access/user/create telemetry viewer viewer --role admin --role ops.audit --secret replace-me

# Overwrite an existing user
php atomic access/user/create telemetry ops admin,support --force

# Rotate the secret only (roles stay unchanged)
php atomic access/user/reset telemetry admin

# Rotate the secret with an explicit value
php atomic access/user/reset telemetry admin --secret replace-me

# List guards, users, and roles
php atomic access/user/list
```

Telemetry whitelist note: when `<guard>` is `telemetry` and none of the
user's roles matches `TELEMETRY_ACCESS_ALLOWED_ROLES` /
`telemetry.access_allowed_roles`, the command creates the user but prints a
warning. The user can sign in, then `role:<whitelisted>` middleware returns
403. Add at least one whitelisted role or recreate the user with `--force`.

Framework structures used by these commands (CLI and persistence only):

- `engine/Atomic/CLI/Access.php` parses options/positionals, validates names and roles, derives roles, and dispatches create/reset/list behavior.
- `engine/Atomic/Auth/ConfigUserStore.php` persists data to `storage/framework/access_users.php` under `guards.<guard>.users.<username>`.
- `engine/Atomic/Core/Hash.php` hashes secrets before storage (`secret_hash`); cleartext secrets are shown once and never persisted.
- `engine/Atomic/Core/ID.php` generates stable per-user auth IDs (`id`) on create.

At request time, records are loaded into `ACCESS.guards.<guard>.users`, resolved
by `ConfigUserProvider`, and enforced with `access:<guard>` and `role:<slug>`
middleware; see
[`middleware.md#config-backed-access-middleware`](middleware.md#config-backed-access-middleware)
and
[`middleware.md#built-in-role-middleware`](middleware.md#built-in-role-middleware).

Config shape written by `access/user/create`:

```php
<?php
return [
    'guards' => [
        'telemetry' => [
            'users' => [
                'viewer' => [
                    'id' => 'uuid-v4',
                    'username' => 'viewer',
                    'secret_hash' => 'hashed-secret',
                    'roles' => ['admin'],
                ],
            ],
        ],
    ],
];
```

### What it provides

Thirteen tabs, each also available as a JSON endpoint:

- **Dashboard** - what needs attention (failed jobs, pending migrations, limited keys, locks) and the runtime environment: PHP, framework, database and system.
- **Queues** - today's jobs per queue and hour, the job list with state filters, and each job's payload, error, stack trace and event timeline.
- **Scheduled** - scheduled tasks with their recent runs, durations and failures.
- **Migrations** - applied and pending migrations by batch, integrity problems, and each migration's source file.
- **Quota**, **Exceptions**, **Security** - history over the last 24 hours, 7 days or 30 days (the range bar): credit balances and denials; exceptions grouped by fingerprint with trends and the hive dump of an occurrence; failed logins, lockouts, active sessions and the security policy.
- **Rate limits**, **Plugins**, **Mutex** - keys that were blocked, plugin load state and dependencies, held and expired locks.
- **Database** - the read-only schema of the default connection: tables, columns, indexes and foreign keys, with a relation diagram. No row data is read.
- **Hive** - the F3 hive of the request as a tree, with secrets masked.
- **Logs** - every channel or one, by day, filtered by level and text. Older lines load as you scroll; lines with a hive dump open it inline.

### How it works

The panel is a theme (`Telemetry`) rendered on the server. `GET /telemetry` returns the whole page with the tab named by `?tab=` already rendered; `GET /telemetry/view/@tab` returns one tab, and `GET /telemetry/part/@part` returns a piece loaded on demand (a migration file, a job timeline, a hive dump, older log lines).

Each tab is a typed template in `views/<tab>.php`: a closure that takes the tab's data objects (`Engine\Atomic\Telemetry\Data`) and composes components from `Engine\Atomic\Telemetry\View\Ui`. Every text is escaped on output. A custom theme can override any template.

One script, `assets/js/server.js`, swaps tab content in place (prefetching a tab while the pointer rests on its button), filters and searches the rendered rows, opens drawers and popups, and runs refresh, auto refresh, the range bar and the theme switch. It never builds markup from strings.

Secrets are masked twice: reporters redact their data like the JSON endpoints do, and every text the templates print passes through `Redactor::redact_secrets()`. Migration source files are shown as written.

Queue state totals are always computed against the full dataset, not just the loaded page. Log pages are cached based on file modification time; a changed file invalidates the cached pages of that channel.

### Routes

| Route | Purpose |
|---|---|
| `GET /telemetry` | The panel (`?tab=` opens a tab) |
| `POST /telemetry` | Reserved POST endpoint |
| `GET /telemetry/view/@tab` | One tab's HTML (`?range=24h\|7d\|30d` for history tabs, `?channel=`, `?date=` for Logs) |
| `GET /telemetry/part/@part` | HTML loaded on demand: `job-events`, `migration-source`, `dump`, `log-lines` |
| `GET\|POST /telemetry/summary` | Counts behind the navigation badges |
| `GET\|POST /telemetry/jobs` | Newest queue jobs |
| `GET\|POST /telemetry/events/@driver/@job_uuid` | Job event timeline |
| `GET\|POST /telemetry/schedule` | Scheduled tasks and run history |
| `GET\|POST /telemetry/migrations` | Migrations by batch |
| `GET /telemetry/migration-source` | A migration's source file |
| `GET\|POST /telemetry/quota`, `/exceptions`, `/security` | History tabs (`?range=`) |
| `GET\|POST /telemetry/rate-limits`, `/plugins`, `/mutex` | Current state |
| `GET /telemetry/database` | Database schema |
| `GET\|POST /telemetry/dashboard` | Runtime environment snapshot |
| `GET\|POST /telemetry/hive` | Sanitized hive dump |
| `GET\|POST /telemetry/logs` | Paginated log output (`channel`, optional `date=YYYY-MM-DD`) |
| `GET\|POST /telemetry/log-channels` | Configured log channels with line counts |
| `GET\|POST /telemetry/log-stat` | Line count and mtime for a channel/date |
| `GET\|POST /telemetry/dumps/@dump_id` | Retrieve a JSON dump by UUID |

### Usage notes

- Telemetry access roles are enforced only when `TELEMETRY_ACCESS_MODE` is `config` or `auth`.
- `TELEMETRY_ACCESS_ALLOWED_ROLES` and `telemetry.access_allowed_roles` are whitelists; any matching user role grants access.
- `LOGS` must be writable for the log viewer to function.
- Telemetry output is diagnostic - it reflects live runtime state and should not be used as an application data source.
