# Deployment

This guide describes a single-server deployment of the Laravel Starterkit API: nginx serving `public/`, php-fpm running the application, a queue worker, and a cron entry for the scheduler.

## Scope and target

The target is one Linux server:

- nginx terminates HTTP(S) and forwards requests to php-fpm.
- One or more queue worker processes run `php artisan queue:work`.
- One cron entry runs the scheduler every minute.
- The database and cache stores run on the same server or are reachable from it.

Running in containers is possible but outside the scope of this guide. In short: mount `storage/` as a persistent volume, run the web container, the queue worker, and the scheduler as separate processes (the scheduler needs a cron-like loop, for example `php artisan schedule:work` inside a dedicated container), and keep one shared cache store so rate limits and locks work across containers.

## Prerequisites

- PHP 8.4 or newer (the project requires PHP 8.4.1+ in `composer.json`).
- A database supported by Laravel (MySQL, MariaDB, PostgreSQL, SQLite, SQL Server).
- nginx and php-fpm.
- Composer.

Extensions:

| Extension | Why |
|-----------|-----|
| `intl` | Declared in `composer.json`; used for locale-aware formatting. |
| `pdo` plus the driver for your database (`pdo_mysql`, `pdo_pgsql`, ...) | Declared in `composer.json`; database access. |
| `fileinfo` (libmagic) | MIME detection for uploads (`MediaMimeType` uses `finfo`). |
| `gd` or `imagick` | Image processing. `config/images.php` defaults to `gd`; set `IMAGE_DRIVER=imagick` when Imagick is installed. |
| `openssl`, `mbstring` | Required by the framework and its dependencies (`mbstring` may come from the Symfony polyfill). |

`composer.json` only requires `ext-intl` and `ext-pdo`, and `composer check-platform-reqs` cannot prove that `fileinfo` or an image driver is present. Check the others with `php -m` on the server.

Database runtime support is described in [Database notes](#database-notes).

## Preparing the application

Place the project outside the web root, for example `/var/www/laravel-starterkit-api`, and point nginx at its `public/` directory.

```bash
composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
php artisan storage:link
```

- `composer install --no-dev --optimize-autoloader` is the documented production install; it is not verified by the kit's maintainers on this machine.
- `php artisan migrate --force` is required in production because `DB::prohibitDestructiveCommands()` is enabled there: destructive commands such as `migrate:fresh` are refused (verified for `migrate:fresh`).
- `php artisan storage:link` creates `public/storage` pointing at `storage/app/public` (configured in `config/filesystems.php`). The Media module stores public files on the `public` disk, so without the link their URLs do not resolve.
- On Linux, the php-fpm user and the queue worker user must be able to write to `storage/` and `bootstrap/cache/`. Directory permissions cannot be verified by the kit's maintainers; this is the standard Laravel requirement.

### Do not seed production

`php artisan migrate --seed` (or `db:seed`) runs `DatabaseSeeder`, which calls every enabled module seeder. `IAMSeeder` creates demo roles, permissions and users, including `superadmin@example.com`, `admin@example.com`, `user@example.com` and an unverified user. Their password is `DEFAULT_USER_PASSWORD` when that variable is set (`.env.example` ships a known development value) and a random password otherwise.

If you seed anyway, set a strong `DEFAULT_USER_PASSWORD` first and delete the demo accounts afterwards. Creating the first real super-admin is an operational procedure covered by the future runbook; the IAM module README describes the roles and permissions involved.

## Production environment

Start from `.env.example`, then set production values. `php artisan security:check` validates most of the entries below; it only inspects configuration values, not the running system.

| Variable | Required | Safe production value | Notes |
|----------|----------|----------------------|-------|
| `APP_ENV` | yes | `production` | Enables production behavior (HSTS, strict passwords, destructive-command guard). |
| `APP_KEY` | yes | output of `php artisan key:generate` | Keep secret. |
| `APP_DEBUG` | yes | `false` | `true` exposes exception details. |
| `APP_URL` | yes | `https://api.example.com` | Must use HTTPS. Used by console/queue commands and the public disk URL. |
| `FRONTEND_URL` | yes | `https://app.example.com` | Must use HTTPS. Used for email verification and password reset links. |
| `APP_TRUSTED_HOSTS` | recommended | `api.example.com` | Plain comma-separated hostnames, see below. |
| `TRUSTED_PROXIES` | optional | unset, or the proxy IP/CIDR | See [Proxy and HTTPS](#proxy-and-https). |
| `APP_PREVIOUS_KEYS` | optional | unset | Comma-separated old keys during `APP_KEY` rotation. |
| `APP_TIMEZONE` | optional | `UTC` | |
| `APP_LOCALE`, `APP_FALLBACK_LOCALE` | optional | `en` | Must exist under `lang/`. |
| `CORS_ALLOWED_ORIGINS` | yes for browser clients | your frontend origin(s) | Comma-separated. Defaults only cover localhost ports. |
| `RATE_LIMIT_API`, `RATE_LIMIT_AUTH_PER_EMAIL`, `RATE_LIMIT_AUTH_PER_IP`, `RATE_LIMIT_AUTHENTICATED` | optional | defaults in `config/rate-limiting.php` | Cast to integers; use whole numbers only. |
| `ERROR_DOCS_URL` | optional | `https://api.example.com/problems` | Defaults to `APP_URL/problems`. |
| `LOG_CHANNEL` | yes | `stack` | |
| `LOG_STACK` | yes | `daily` | `single` never rotates. The security check only inspects `LOG_CHANNEL`, so a stack containing `single` passes while still not rotating. |
| `LOG_LEVEL` | yes | `info` or `warning` | `debug` is noisy in production. |
| `CACHE_STORE` | yes | `database` or `redis` | `array` is rejected by the security check. See [Cache and rate limiting](#cache-and-rate-limiting). |
| `QUEUE_CONNECTION` | yes | `database` or `redis` | `sync` is rejected by the security check; a worker is required. |
| `SESSION_DRIVER` | yes | `database` or `redis` | The API is bearer-token only and does not use sessions, but the security check rejects `file`. |
| `SESSION_SECURE_COOKIE` | yes | `true` | Not used at runtime, still checked. |
| `SESSION_SAME_SITE` | yes | `lax` or `strict` | Not used at runtime, still checked. |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | yes | your database | |
| `MAIL_MAILER` | yes | `smtp` (or another real transport) | `log`/`array` are rejected; verification and reset emails are queued. |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` | yes with SMTP | your SMTP server | |
| `MAIL_FROM_ADDRESS` | yes | a real sender address | |
| `SANCTUM_TOKEN_EXPIRATION` | optional | `1440` (default) or `null` | Minutes until bearer tokens expire. Tokens without expiry are never pruned by `sanctum:prune-expired`. |
| `MEDIA_QUEUE` | optional | `true` when a worker runs | Otherwise conversions run inside the upload request. |
| `MEDIA_PREFIX` | optional | empty | Prefix for every stored media path. |
| `MEDIA_CONVERSIONS_DISK` | optional | unset (same disk as the original) or an S3-like disk | |
| `MEDIA_TEMPORARY_URL_DEFAULT_LIFETIME` | optional | `10` | Minutes. |
| `IMAGE_DRIVER` | optional | `gd` (default) or `imagick` | Read by `config/images.php`; not listed in `.env.example`. |
| `DEFAULT_USER_PASSWORD` | no in production | do not set | Only used by seeders and factories. |

### APP_TRUSTED_HOSTS format

`config/app.php` accepts a comma-separated list of plain hostnames. Each entry is trimmed and escaped into an anchored pattern (`^api\.example\.com$`), empty entries are discarded, and duplicates are removed. Do not write the anchors yourself: `^api\.example\.com$` would be escaped again and never match the real host, while `security:check` would still accept it because it only checks the `^...$` shape.

Behavior verified against the current code:

- Unset: `localhost`, `127.0.0.1` and the `APP_URL` host are trusted.
- Set: the list replaces those defaults, but the `APP_URL` host and its subdomains are still trusted by the `TrustHosts` middleware.
- A whitespace-only value produces an empty list: `security:check` fails (`TRUSTED_HOSTS is empty`) and only the `APP_URL` host and its subdomains remain trusted.
- `security:check` fails when the list is empty or when an entry is not anchored. Entries produced by `config/app.php` are always anchored, so normally this only fails for empty lists or direct config overrides.

## Web server (nginx)

The following server block was validated with `nginx -t` (syntax only; runtime with php-fpm is not verified by the kit's maintainers). `fastcgi_pass` must match php-fpm's `listen` setting; `127.0.0.1:9000` is shown, and a Unix socket such as `unix:/run/php/php8.4-fpm.sock` is the common alternative on Linux.

```nginx
server {
    listen 80;
    server_name api.example.com;
    root /var/www/laravel-starterkit-api/public;
    index index.php;
    charset utf-8;

    # Must cover the largest accepted media upload plus multipart overhead.
    client_max_body_size 64m;

    add_header X-Frame-Options "DENY" always;
    add_header X-Content-Type-Options "nosniff" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ ^/index\.php(/|$) {
        fastcgi_pass 127.0.0.1:9000;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        # When this nginx terminates TLS, forward the scheme to PHP.
        fastcgi_param HTTPS $https;
        include fastcgi_params;
        fastcgi_buffer_size 32k;
        fastcgi_buffers 8 32k;
        fastcgi_busy_buffers_size 64k;
        fastcgi_hide_header X-Powered-By;
        internal;
    }

    location ~ \.php$ { return 404; }

    location ~ /\.(?!well-known).* { deny all; }
}
```

Upload limits are enforced in three places; the smallest one wins:

- nginx `client_max_body_size` (default 1 MB, far below the Media limits).
- PHP `upload_max_filesize` and `post_max_size`.
- The Media module: `media.max_size` and `media.max_size_by_type` (image, document, audio, video) in `modules/Media/config/config.php`.

Raise the nginx and PHP limits when you raise the Media limits, including multipart overhead.

`max_execution_time` matters when `MEDIA_QUEUE=false`: image conversions and responsive variants run inside the upload request, so the php-fpm limit must accommodate them. Prefer a queue worker.

## Proxy and HTTPS

`TRUSTED_PROXIES` controls whether `X-Forwarded-For`, `X-Forwarded-Proto`, `X-Forwarded-Host` and related headers are believed:

- Unset or empty: no proxy is trusted. The client IP is the address that connected to PHP, and the scheme is the connection scheme.
- A comma-separated list of IP addresses or CIDR ranges: those proxies are trusted.
- `*`: every proxy is trusted. Use it only when the application is never reachable except through a proxy.

It matters for two things:

- Rate limiting. The `auth` limiter keys the per-IP bucket on `$request->ip()` (and the `api` limiter falls back to it for guests). If a load balancer sits in front and is not trusted, every client shares the balancer's IP: one global bucket, and per-IP brute-force protection becomes meaningless. Verified: with `REMOTE_ADDR=10.0.0.5` and `X-Forwarded-For: 203.0.113.7`, the request IP is `10.0.0.5` by default and `203.0.113.7` when `10.0.0.5` is trusted.
- URL generation. Signed URLs (email verification, media streaming) are built from the request when one exists and from `APP_URL` in console/queue contexts. A wrong scheme produces signatures that fail validation. Set `APP_URL` to the real HTTPS URL.

When nginx is the only proxy and terminates TLS, `fastcgi_param HTTPS $https;` (as in the server block above) already tells Symfony the request is secure; `TRUSTED_PROXIES` is for a proxy in front of nginx (cloud load balancer, another nginx). Header order matters: `TrustHosts` runs before `TrustProxies`, so the `Host` header is validated before any `X-Forwarded-Host` is applied; only trust proxies you control.

The application sends HSTS (`Strict-Transport-Security`) only when `APP_ENV=production`, and only on API responses (the `AddSecurityHeaders` middleware is part of the `api` group). The health route does not get it.

## Caching and deploy commands

Cache the framework pieces individually:

```bash
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

Do not run plain `php artisan optimize`. It also runs `view:cache`, which fails because nwidart registers a view path for every active module even when the module has no `resources/views` directory. `config:cache`, `route:cache` and `event:cache` succeed with the module configuration and routes loaded.

To clear them:

```bash
php artisan config:clear
php artisan route:clear
php artisan event:clear
```

`php artisan optimize:clear` runs `cache:clear` first and stops with an error when the cache store is unavailable, leaving the route and event caches in place. Clear the pieces explicitly.

After caching configuration, `.env` is no longer loaded: only variables exported by the process environment are read by `env()`. Every `env()` call in this project is inside `config/*`, so this is safe, but set server-level environment variables if you rely on them.

Restart long-running workers after every deploy so they load the new code:

```bash
php artisan queue:restart
```

## Queue worker

The worker is not optional. Besides `ProcessMediaJob`, the email verification and password reset notifications implement `ShouldQueue`, so without a worker those emails are never sent.

Run workers under a process manager (Supervisor or systemd) with automatic restart. The kit does not ship unit files; configure:

- Command: `php artisan queue:work --queue=default --tries=3 --timeout=60 --memory=512`.
- `--tries=3`: the worker default is 1, and the notification jobs do not set their own retry count.
- `--timeout=60`: must stay below the connection `retry_after` (90 seconds in `config/queue.php`), or a stuck job can be delivered twice. `ProcessMediaJob` declares the same 60 second timeout, 3 tries and a 10/30 second backoff.
- `--memory=512`: a starting point, not a measured value. Decoding a maximum-size image (see [Media](#media)) needs roughly width x height x 4 bytes per image resource, plus copies during resize, so the worker default of 128 MB is too low for large images.
- `stopwaitsecs` (Supervisor) or `TimeoutStopSec` (systemd) must exceed the longest job timeout.

Failed jobs land in `failed_jobs` (`QUEUE_FAILED_DRIVER=database-uuids`), inspectable with `php artisan queue:failed` and retried with `php artisan queue:retry`. The scheduler prunes them (see below).

Set `MEDIA_QUEUE=true` when a worker is running; otherwise conversions run synchronously in the request.

## Scheduler

Add one cron entry for the application user:

```cron
* * * * * cd /var/www/laravel-starterkit-api && php artisan schedule:run >> /dev/null 2>&1
```

Defined in `routes/console.php`:

- `sanctum:prune-expired --hours=24` (daily)
- `queue:prune-failed --hours=168` (daily at 04:00)
- `auth:clear-resets` (every fifteen minutes)
- `media:cleanup` (daily at 03:00, without overlapping; it reports orphan files and only deletes with `--force`)

`php artisan schedule:list` shows the same entries on the server.

## Cache and rate limiting

The rate limiter, idempotency locks, Spatie permission cache and media conversion locks all use the default cache store. With more than one PHP process or server, the store must be shared: `database` or `redis` work, `file` and `array` do not (the security check already rejects `array`).

- `CACHE_STORE=database` uses the `cache` and `cache_locks` tables. Their migration ships with the project, so `php artisan migrate` creates them.
- `CACHE_STORE=redis` requires the Redis PHP extension and a reachable Redis server.
- If the store is unavailable, throttled requests fail with HTTP 500 instead of degrading. Verified by pointing the cache at an unavailable store.

Because `database` uses the application database, a database outage also disables throttling and idempotency.

## Media

Storage:

- Originals: `media.disk` (fixed to `public`) for public media, `media.private_disk` (fixed to `local`) for private media. The public disk URL is `APP_URL/storage`, which requires `storage:link`.
- `MEDIA_PREFIX` prefixes every stored path (originals, conversions, derived variants).
- `MEDIA_CONVERSIONS_DISK` moves generated conversions to another disk; unset keeps them next to the original.
- Temporary URLs try the disk's native temporary URL first (S3 and similar) and fall back to a signed route for local disks, so `APP_KEY` and `APP_URL` must be correct.
- `MEDIA_TEMPORARY_URL_DEFAULT_LIFETIME` is the default lifetime in minutes.

Processing:

- `IMAGE_DRIVER` selects `gd` (default) or `imagick` in `config/images.php`. Verify the extension with `php -m`.
- `fileinfo`/libmagic is used to detect upload MIME types; uploads are rejected when it cannot identify the content.
- Dimension limits (`media.image.max_width`, `max_height`, `max_pixels`) reject decompression bombs before decoding. Memory is still the limiting factor: with `max_pixels` at its default, a decoded image alone can take about width x height x 4 bytes (100 MB at 25 megapixels) before resize copies. Treat `memory_limit=512M` for workers as a starting point and raise it if large images fail.
- Animated GIF/APNG/WebP detection scans at most `AnimatedImage::MAX_SCAN_BYTES` (2 MiB), matching the default image size limit. If you raise `media.max_size_by_type.image`, a large animated GIF can be treated as static and lose its animation.

## Health and monitoring

`GET /up` is the liveness endpoint (`bootstrap/app.php`):

- It returns 200 when the application boots, and Laravel documents a 500 when it does not.
- It does not check the database or cache by default. Verified: it returns 200 with the database pointed at a missing SQLite file.
- `TrustHosts` applies to it. A probe whose `Host` header is not trusted gets 400. With `APP_TRUSTED_HOSTS=api.example.com`: `api.example.com` and `127.0.0.1` (the `APP_URL` host) return 200, while `localhost` and `evil.example.com` return 400. With the defaults, `localhost` and `127.0.0.1` return 200. Configure your load balancer or uptime monitor to send a trusted `Host`.

For readiness checks, listen for `Illuminate\Foundation\Events\DiagnosingHealth`. Laravel dispatches it on every `/up` request, and an exception thrown by a listener turns the response into 500 (with `APP_DEBUG=false`; with debug enabled the exception is rethrown instead). For example:

```php
<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CheckHealth
{
    public function handle(DiagnosingHealth $event): void
    {
        DB::select('select 1');

        Cache::put('health-probe', 'ok', 5);

        if (Cache::get('health-probe') !== 'ok') {
            throw new RuntimeException('Cache is not writable.');
        }
    }
}
```

Place it in `app/Listeners`: the framework's event provider discovers listeners there automatically (verified with `php artisan event:list`). For a listener inside a module, use that module's `EventServiceProvider` wiring instead. With this listener, `/up` returned 200 while healthy and 500 for a broken database and for a broken cache (verified with `APP_DEBUG=false`). Keep in mind that every probe then runs a database query and a cache write, so point the probe at a host you trust and keep the checks cheap.

## Security gate in CI/CD

Run these against the production environment values before or during deploy:

```bash
php artisan security:check
php artisan module:check-dependencies
```

- `security:check` exits 1 when any check fails and prints a PASS/FAIL table. It checks configuration values only: debug mode, environment, URLs, trusted hosts, app key format, cache/session/queue stores, secure/same-site cookies, mailer, log channel and mail sender.
- It does not check database connectivity, storage, media configuration, CORS, or whether `APP_URL` matches the trusted hosts. Verify those separately.
- `module:check-dependencies` validates `requires` declarations and that the module graph is acyclic.

At boot in production the application also runs the same checks but only writes warnings to the log; it never stops the application (a failing check, including a wrongly typed value, is caught and logged).

## Database notes

- SQLite is the development default (`DB_CONNECTION=sqlite`). It is fine for local work and tests.
- The migrations and seeders have been run against SQLite and MariaDB in this project. MySQL 8 and PostgreSQL are supported by the migrations but are not verified by the kit's maintainers.
- `users.status` is a native `enum` on MySQL/MariaDB. Adding a case to `UserStatusEnum` needs a new migration on those drivers.
- JSON columns are native JSON on MySQL and `longtext` with a `json_valid` check on MariaDB; Eloquent's `json`/`array` casts work with both.
- The Spatie permission pivot tables use composite primary keys on ULID columns. Their index size needs InnoDB with the 3072-byte index limit (DYNAMIC row format, the default on MySQL 5.7+/MariaDB 10.2+); servers with the legacy 767-byte limit are not supported (not verified by the kit's maintainers).

## Deploy checklist

A deploy sequence. `composer install --no-dev --optimize-autoloader` is the documented production install but is not verified by the kit's maintainers; `storage:link` was verified to resolve to the configured link and report an existing link. The other commands were run against this project.

```bash
# on the server, from the project root
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan storage:link

php artisan config:cache
php artisan route:cache
php artisan event:cache

php artisan queue:restart
```

After deploy:

1. Probe `/up` with a trusted `Host` header and expect 200.
2. Log in and perform one upload (or check `failed_jobs` after the first queued job).
3. Confirm `php artisan schedule:list` still shows the tasks.

To roll back configuration caches:

```bash
php artisan config:clear
php artisan route:clear
php artisan event:clear
php artisan queue:restart
```
