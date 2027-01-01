# Media Customization Guide

Reference for every configuration key and for replacing the module's strategy seams. For day-to-day usage see [usage.md](usage.md).

## Configuration reference

All keys live in `modules/Media/config/config.php` and are read as `media.*`.

### Limits

| Key | Default | Meaning |
| --- | --- | --- |
| `limits.max_file_size` | `1024 * 1024 * 10` (10 MB) | Global upload limit |
| `limits.max_file_size_by_type` | document 10 MB, audio 20 MB, video 50 MB | Per `MediaType` limit; a missing type (including `other` and `image`) uses `limits.max_file_size` |
| `limits.allowed_extensions` | `null` | Final-extension allowlist; `null` disables it |
| `limits.disallowed_extensions` | registry default | Rejected anywhere in the file name |
| `limits.image.max_width` / `max_height` / `max_pixels` | 8000 / 8000 / 16 000 000 | Decompression-bomb limits (pixels) |
| `limits.image.animated_scan_bytes` | `10 * 1024 * 1024` | Animation detection scan budget; keep it at least the image upload limit |

PHP (`upload_max_filesize`, `post_max_size`) and web server limits still apply and can be lower.

### Storage

| Key | Default | Meaning |
| --- | --- | --- |
| `storage.disk` | `public` (env `MEDIA_DISK`) | Disk for public media (fallback when no collection/upload disk is set) |
| `storage.private_disk` | `local` (env `MEDIA_PRIVATE_DISK`) | Disk for everything that is not public |
| `storage.conversions_disk` | `null` (env `MEDIA_CONVERSIONS_DISK`) | Disk for derivatives; `null` keeps them on the original disk |
| `storage.prefix` | `''` (env `MEDIA_PREFIX`) | Storage path prefix read by the default `MediaPrefix` strategy |
| `storage.path_generator` | `DefaultPathGenerator` | Owns original and derivative directories |
| `storage.custom_path_generators` | `[]` | Per-model override keyed by class or morph alias |
| `storage.file_namer` | `DefaultFileNamer` | Names original, conversion, and responsive files |
| `storage.file_remover` | `DefaultFileRemover` | Removes files and derivative directories |

Disk precedence: per-upload argument, `FileAdder::withDisk()`, collection `useDisk()`, then the visibility fallback. Conversions follow `storingConversionsOnDisk()`, collection `storeConversionsOnDisk()`, `storage.conversions_disk`, then the original disk.

Selecting an `s3` driver disk requires the optional `league/flysystem-aws-s3-v3` package. Install it only when using `MEDIA_DISK=s3`, `MEDIA_PRIVATE_DISK=s3`, or `MEDIA_CONVERSIONS_DISK=s3`. Without that package, disk resolution fails with an actionable warning in the log.

### Queue

| Key | Default | Meaning |
| --- | --- | --- |
| `queue.conversions_by_default` | `true` (env `MEDIA_QUEUE_CONVERSIONS_BY_DEFAULT`) | Queue conversions unless a definition says otherwise |
| `queue.connection` | `''` (env `MEDIA_QUEUE_CONNECTION`) | Queue connection; empty uses the app default |
| `queue.name` | `''` (env `MEDIA_QUEUE_NAME`) | Queue name; empty uses the app default |
| `queue.after_commit` | `true` (env `MEDIA_QUEUE_AFTER_COMMIT`) | Dispatch after the surrounding transaction commits |

### URLs

| Key | Default | Meaning |
| --- | --- | --- |
| `urls.generator` | `DefaultUrlGenerator` | Builds public, temporary, and conversion URLs |
| `urls.versioned` | `false` (env `MEDIA_URLS_VERSIONED`) | Append `?v={updated_at}` for cache busting |
| `urls.temporary_lifetime` | `10` (env `MEDIA_TEMPORARY_URL_LIFETIME`) | Default signed URL lifetime in minutes |

### Downloader

| Key | Default | Meaning |
| --- | --- | --- |
| `downloader.driver` | `DefaultDownloader` | Fetches remote files (SSRF-guarded) |
| `downloader.ssl` | `true` | Verify TLS certificates when downloading (fixed, no env) |
| `downloader.timeout` | `10` (env `MEDIA_DOWNLOADER_TIMEOUT`, clamped 1..60) | Download timeout in seconds |
| `downloader.allow_http` | `false` | Allow plain HTTP downloads (fixed, no env; override at runtime in tests) |

Remote downloads are capped at `limits.max_file_size` for every media type (the type is only known after sniffing the downloaded bytes), enforced while streaming.

Remote downloads reject loopback, private, link-local, and reserved addresses, including obfuscated IPv4 forms and bracketed IPv6 literals, and fail closed when a host cannot be resolved. Redirects are not followed, so every destination passes the same check. Every resolved address is validated and then pinned to the connection through `CURLOPT_RESOLVE`, so a rebinding host cannot connect to a different address than the one that was checked; proxies are explicitly disabled for these downloads. A custom `HostResolver` can be bound in the container when an application needs its own resolution strategy.

### Engine

| Key | Default | Meaning |
| --- | --- | --- |
| `image_generators` | raster generator | Ordered generators that turn a stored file into a decodable image |
| `scanner.driver` | `NullScanner` | Malware scanner hook run before storing; a no-op scanner fails uploads outside local and testing |
| `scanner.enabled` | `true` | Run the scanner; no env override. `false` uses the no-op scanner, so a shared environment without a real scanner fails uploads |
| `jobs.generate_conversion` | `GenerateConversionJob` | Queued job for one named conversion |
| `jobs.generate_responsive_images` | `GenerateResponsiveImagesJob` | Queued job for responsive siblings |

### Responsive, placeholder, remote

| Key | Default | Meaning |
| --- | --- | --- |
| `responsive.widths` | `[320, 640, 1024, 1600]` | Widths used by `FixedWidthCalculator` (pixels) |
| `responsive.generator` | `FixedWidthCalculator` | Width ladder strategy |
| `placeholder.enabled` | `false` (`MEDIA_PLACEHOLDER_ENABLED`) | Generate tiny placeholders |
| `placeholder.generator` | `BlurredPlaceholder` | `TinyPlaceholderGenerator` implementation |
| `placeholder.width` / `quality` / `format` | 20 / 60 / `webp` | Blurred placeholder output options |
| `remote.extra_headers` | `CacheControl: max-age=604800` | Headers added when writing to remote disks |

## Replacing strategies

Every strategy is resolved from the container or config, so an application (or module) can swap it without touching Media code.

### Path generator

```php
// modules/Media/config/config.php
'storage' => [
    'path_generator' => \App\Support\Media\CdnPathGenerator::class,

    // per model, by class or by morph alias
    'custom_path_generators' => [
        \App\Models\Post::class => \App\Support\Media\PostPathGenerator::class,
        'member' => \App\Support\Media\MemberPathGenerator::class,
    ],
],
```

Implement `Modules\Media\Support\PathGenerator\MediaPathGenerator`: original path plus eager conversions, derived cache, and responsive directories.

A Spatie-style layout (everything for one media under its id) is a small custom generator:

```php
final class IdGroupedPathGenerator implements MediaPathGenerator
{
    public function getPath(Media $media): string
    {
        return $media->id.'/'.$media->file_name;
    }

    public function getPathForConversions(Media $media): string
    {
        return $media->id.'/conversions';
    }

    public function getPathForDerivedConversions(Media $media): string
    {
        return $media->id.'/conversions/derived';
    }

    public function getPathForResponsiveImages(Media $media): string
    {
        return $media->id.'/responsive-images';
    }
}
```

### Prefix strategy

`MediaPrefix` is an interface with `DefaultMediaPrefix` (reads `media.storage.prefix`). It is bound directly in the container, not through `MediaManager`, because it has no configurable strategy class and is a constructor dependency of the path generator and the cleanup command. To compute prefixes differently (for example per tenant), bind your own implementation:

```php
// AppServiceProvider::register()
$this->app->singleton(\Modules\Media\Support\Prefix\MediaPrefix::class, \App\Support\Media\TenantMediaPrefix::class);
```

### Other strategies

| Seam | Interface | Config key |
| --- | --- | --- |
| File naming | `Support\FileNamer\MediaFileNamer` | `storage.file_namer` |
| URLs | `Support\UrlGenerator\MediaUrlGenerator` | `urls.generator` |
| File removal | `Support\FileRemover\MediaFileRemover` | `storage.file_remover` |
| Downloading | `Support\Downloaders\MediaDownloader` | `downloader.driver` |
| Malware scanning | `Support\Scanners\MediaScanner` | `scanner.driver` |
| Width ladder | `Support\Conversions\WidthCalculator\WidthCalculator` | `responsive.generator` |
| Placeholder | `Support\Placeholders\TinyPlaceholderGenerator` | `placeholder.generator` |
| Image extraction | `Support\Conversions\ImageGenerators\ImageGenerator` | `image_generators` (ordered list) |
| Jobs | `Contracts\GeneratesConversion`, `Contracts\GeneratesResponsiveImages` | `jobs.*` |

Custom jobs must be queueable, implement the matching contract, and accept the same constructor arguments as the defaults (`mediaId`, `conversionName`).

## Extending an owner model

```php
public function registerMediaCollections(): void
{
    $this->addMediaCollection('gallery')
        ->acceptsFile(function (\Modules\Media\MediaCollections\File $file, Model $owner): bool {
            return $file->mimeType === 'image/jpeg' && $file->size < 5_000_000;
        })
        ->registerMediaConversions(function (?Media $media = null): void {
            $this->addMediaConversion('card')->width(400)->height(400)->fit('cover');
        });
}
```

- `acceptsFile` receives a `File` value object (`name`, `size`, `mimeType` detected from contents) and the owning model.
- Definitions are rebuilt on every call, so they may depend on the media or, when the owner overrides `usesModelInstanceForMediaConversions()`, on the persisted owner's attributes (costs one owner query per resolution).
- Collection definitions and model-level definitions are merged; a conversion can be restricted with `performOnCollections()`.

### Where to register a conversion

- Use the collection callback for a conversion that belongs to one collection. It receives the media item and runs only while that collection is built, so `performOnCollections()` is not needed.
- Use the model-level override for a conversion shared by several collections or one that depends on owner state. Restrict it with `performOnCollections()` when it should not apply everywhere.
- Both run in the same build, the model-level override first and the collection callback after it. A conversion with the same name in the callback replaces the earlier one.

## Morph map

`model_type` and `uploaded_by_type` store the morph alias. Each module registers aliases for its models through `App\Concerns\HasModuleMorphMap`, which delegates to `App\Support\MorphMapRegistry`. The kit registers `user` for the IAM `User`, and a data migration normalized rows written before the map. `Relation::requireMorphMap()` is on, so a polymorphic target without an alias throws `ClassMorphViolationException` instead of storing its class name. `custom_path_generators` keys match the stored alias:

```php
Relation::enforceMorphMap(['member' => User::class]);

'custom_path_generators' => [
    'member' => MemberPathGenerator::class,
],
```

## Known limitations

- No derivatives for non-image media: no PDF thumbnails, video posters, or audio waveforms. SVG is rejected at upload (blocked extension segment and MIME type), so no SVG rasterization path exists.
- Range requests are answered only on local disks (single byte range, 206/416); on remote disks the signed file route streams the whole body and seeking is left to the CDN.
- The `Media` model is concrete (no custom media model or custom database connection yet).
- On the GD driver, animated WebP cannot be decoded and APNG multi-frame preservation is unverified.
- Responsive sibling URLs are built from the conversion disk directly and do not pass through a custom `MediaUrlGenerator`.
- The default signed file route streams the original or a named conversion; it does not verify ownership, by design (the signature is the credential).

## Testing seams

The module's tests use fake strategies under `tests/Feature/Support` (path generators, file namers, URL generators, downloader, scanner, job). The same pattern applies in an application: bind a fake implementation through the container or config and assert the observable behavior instead of mocking final actions.
