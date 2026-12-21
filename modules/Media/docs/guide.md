# Media Module Guide

Entry point for everyone working with the Media module: developers, API consumers, and operators.
It covers purpose, setup, a first working flow, configuration, and common errors.
Deep dives live in the existing docs and are linked from each section.

## Purpose

Media stores files for any Eloquent model through one polymorphic `media` table (`modules/Media/README.md:3`).
It also generates image conversions, responsive width variants, signed URLs, and an on-demand modifier cache.
It is a core module and declares no module dependencies (`modules/Media/module.json`).
IAM depends on Media, not the other way around.

## Setup

Requirements come from `composer.json`: PHP 8.4 or newer, `ext-intl`, and `ext-pdo`.
Image work needs `ext-gd` (default driver) or optionally `ext-imagick`.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan storage:link
php artisan queue:work
```

These setup commands were not run while writing this guide, because they change the local environment.
Only the commands marked as run below were executed.

Environment variables read by `modules/Media/config/config.php`:

| Variable | Default | Purpose |
| --- | --- | --- |
| `MEDIA_DISK` | `public` | Disk for public uploads |
| `MEDIA_PRIVATE_DISK` | `local` | Disk for everything not public |
| `MEDIA_CONVERSIONS_DISK` | unset | Separate disk for derivatives |
| `MEDIA_PREFIX` | empty | Prefix for every stored path |
| `MEDIA_QUEUE_CONNECTION` | app default | Queue connection for conversions |
| `MEDIA_QUEUE_NAME` | app default | Queue name for conversions |
| `MEDIA_QUEUE_CONVERSIONS_BY_DEFAULT` | `true` | Queue conversions by default |
| `MEDIA_QUEUE_AFTER_COMMIT` | `true` | Dispatch conversions after commit |
| `MEDIA_URLS_VERSIONED` | `false` | Append `?v=` for cache busting |
| `MEDIA_TEMPORARY_URL_LIFETIME` | `10` | Default signed URL lifetime in minutes |
| `MEDIA_DOWNLOADER_TIMEOUT` | `10` | Remote download timeout in seconds, clamped 1 to 60 |
| `MEDIA_PLACEHOLDER_ENABLED` | `false` | Generate tiny placeholders |

The malware scanner is a code decision with no env override (`modules/Media/config/config.php:203`).
Outside `local` and `testing` a no-op scanner rejects every upload (`modules/Media/app/Support/MediaManager.php:96`).
Configure a real `MediaScanner` such as `ClamAvScanner` before deploying.

## First use for a developer

```php
use Illuminate\Database\Eloquent\Model;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;

class Post extends Model implements HasMedia
{
    use InteractsWithMedia;

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('cover')->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->width(320)->height(320)->fit('cover');
    }
}
```

```php
$media = $post->addMedia($request->file('cover'))->toMediaCollection('cover');

$url = $post->getFirstMediaUrl('cover', 'thumb');
$signed = $post->getFirstMedia('cover')?->signedUrl(15);
```

This pattern mirrors `modules/Media/tests/Feature/Concerns/InteractsWithMediaTest.php`.
The snippets were not executed while writing this guide.
The full collection and conversion API is in [usage.md](usage.md).

## HTTP API for API users

The routes below come from `php artisan route:list --path=api/v1/media`, which was run while writing this guide.

| Method | Path | Route name |
| --- | --- | --- |
| POST | `/api/v1/media` | `api.v1.media.upload` |
| GET | `/api/v1/media` | `api.v1.media.index` |
| GET | `/api/v1/media/{media}` | `api.v1.media.show` |
| PATCH | `/api/v1/media/{media}` | `api.v1.media.update` |
| DELETE | `/api/v1/media/{media}` | `api.v1.media.delete` |
| GET | `/api/v1/media/{media}/file` | `api.v1.media.file` |
| GET | `/api/v1/media/{media}/file/{conversion}` | `api.v1.media.file.conversion` |
| GET | `/api/v1/media/{media}/s/{modifiers}` | `api.v1.media.modifier` |

Upload example, not run:

```bash
curl -X POST "$APP_URL/api/v1/media" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json" \
  -F "file=@photo.jpg" \
  -F "collection_name=avatars"
```

- Upload requires the `media.create` permission (`app/Enums/PermissionEnum.php:26`).
- The list endpoint is scoped to the current user as owner.
- Show, update, delete, and modifier are authorized by `MediaPolicy` through form requests.
- The file routes use the `signed` middleware instead of a bearer token.

## Configuration

The full reference with every key and strategy seam is in [customization.md](customization.md).
Everything lives in `modules/Media/config/config.php` and is read as `media.*`.

Most important keys:

- `limits.max_file_size`: global upload limit in bytes, default 10 MB.
- `limits.max_file_size_by_type`: per type limits, video 50 MB by default.
- `limits.image.max_width`, `max_height`, `max_pixels`: decompression bomb protection.
- `storage.disk` and `storage.private_disk`: public and private upload disks.
- `storage.conversions_disk`: optional separate derivative disk.
- `queue.conversions_by_default`: queue conversions unless a definition overrides.
- `scanner.driver`: must be a real scanner outside local and testing.
- `responsive.widths`: ladder for `FixedWidthCalculator`, default `[320, 640, 1024, 1600]`.
- `derived.max_files_per_media`: derived cache cap per media, default 20.

PHP settings `upload_max_filesize` and `post_max_size` still apply and can be lower than the module limits.

## Artisan commands

```bash
php artisan media:cleanup            # dry-run orphan report
php artisan media:cleanup --force    # delete listed orphans
php artisan media:reprocess --id=01H... --conversion=thumb
php artisan media:regenerate --force
```

- `media:cleanup` scans `media.storage.disk` and `media.storage.private_disk` and never touches derived cache unless `--prune-derived` is passed.
- The shipped schedule runs `media:cleanup --prune-derived --force-prune-derived` daily at 03:00 with `withoutOverlapping` (`routes/console.php:20`).
- None of these commands were run while writing this guide. The local database was unavailable.
- `php artisan schedule:list` was attempted and failed with `Unknown database 'laravel_stater_api'` on the local MariaDB connection, so the schedule is documented from the code above.

## Common errors

- 401: missing or invalid Sanctum token.
- 403 on show, update, delete, or modifier: `MediaPolicy` denies access. You must be the owner, the uploader, or hold the matching permission.
- 404 on a media route: wrong id or the row was deleted.
- 422 on upload with errors on `file`: mime mismatch, blocked or disallowed extension, size limit, image dimensions, pixel count, or a stored name collision. The message names the rule.
- 422 on `?page=2`: pagination uses `page[number]` and `page[size]`.
- 503 `media_unavailable`: the scanner is unavailable or misconfigured, for example a no-op scanner outside local and testing, or an unreachable ClamAV daemon.
- Upload accepted but no conversion appears: the queue worker is not running, or the conversion failed. Check `generated_conversions`, the logs, and `failed_jobs`, then rerun `media:reprocess`.
- `getUrl()` returns null: the media is private. Use `signedUrl()` or the show endpoint with `?expires=`.
- Orphans grow over time: run `media:cleanup` without `--force` and review the report first.

## Production checklist

- Bind a real malware scanner, never `NullScanner`.
- Run a queue worker for the media queue.
- Set correct `APP_URL` and `APP_KEY`, because local temporary URLs are signed routes.
- Keep the private disk out of the public web root.
- Schedule the cleanup command.
- Raise `memory_limit` above one maximum-size image decode and keep `max_pixels` aligned with it.
- Configure the S3 extra headers if uploads go to a remote disk (`media.remote.extra_headers`).

## Related docs

- [Usage](usage.md): collections, conversions, upload sources, URLs, modifiers, recipes.
- [Customization](customization.md): full configuration reference and strategy seams.
- [Operations](operations.md): logs, queue retries, cleanup, incident playbook.
- [Module README](../README.md): layers, boundaries, limits, known gaps.
