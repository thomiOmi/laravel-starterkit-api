# Media Customization Guide

Reference for every configuration key and for replacing the module's strategy seams. For day-to-day usage see [usage.md](usage.md).

## Configuration reference

All keys live in `modules/Media/config/config.php` and are read as `media.*`.

### Disks

| Key | Default | Meaning |
| --- | --- | --- |
| `disk` | `public` | Disk for public media (fallback when no collection/upload disk is set) |
| `private_disk` | `local` | Disk for everything that is not public |
| `conversions_disk_name` | `null` | Disk for derivatives; `null` keeps them on the original disk |

Disk precedence: per-upload argument, `FileAdder::withDisk()`, collection `useDisk()`, then the visibility fallback. Conversions follow `storingConversionsOnDisk()`, collection `storeConversionsOnDisk()`, `conversions_disk_name`, then the original disk.

### Upload limits (bytes)

| Key | Default | Meaning |
| --- | --- | --- |
| `max_file_size` | `1024 * 1024 * 10` (10 MB) | Global upload limit |
| `max_file_size_by_type` | document 10 MB, audio 20 MB, video 50 MB | Per `MediaType` limit; a missing type (including `other` and `image`) uses `max_file_size` |
| `allowed_extensions` | `null` | Final-extension allowlist; `null` disables it |
| `disallowed_extensions` | registry default | Rejected anywhere in the file name |
| `image.max_width` / `image.max_height` / `image.max_pixels` | 8000 / 8000 / 25 000 000 | Decompression-bomb limits (pixels) |
| `animated_scan_bytes` | `2 * 1024 * 1024` | Animation detection scan budget; keep it at least the image upload limit |

PHP (`upload_max_filesize`, `post_max_size`) and web server limits still apply and can be lower.

### Queue

| Key | Default | Meaning |
| --- | --- | --- |
| `queue_conversions_by_default` | `true` | Queue conversions unless a definition says otherwise |
| `queue_connection_name` | `''` | Queue connection; empty uses the app default |
| `queue_name` | `''` | Queue name; empty uses the app default |
| `queue_conversions_after_database_commit` | `true` | Dispatch after the surrounding transaction commits |

### Engine and strategies

| Key | Default | Meaning |
| --- | --- | --- |
| `image_generators` | raster generator | Ordered generators that turn a stored file into a decodable image |
| `path_generator` | `DefaultPathGenerator` | Owns original and derivative directories |
| `custom_path_generators` | `[]` | Per-model override keyed by class or morph alias |
| `prefix` | `''` | Storage path prefix read by the default `MediaPrefix` strategy |
| `file_namer` | `DefaultFileNamer` | Names original, conversion, and responsive files |
| `url_generator` | `DefaultUrlGenerator` | Builds public, temporary, and conversion URLs |
| `version_urls` | `false` | Append `?v={updated_at}` for cache busting |
| `temporary_url_default_lifetime` | `10` | Default signed URL lifetime in minutes |
| `file_remover` | `DefaultFileRemover` | Removes files and derivative directories |
| `media_downloader` | `DefaultDownloader` | Fetches remote files (SSRF-guarded) |
| `media_downloader_ssl` | `true` | Verify TLS certificates when downloading |
| `downloader_timeout` | `10` | Download timeout in seconds |
| `downloader_allow_http` | `false` | Allow plain HTTP downloads |
| `scanner` | `NullScanner` | Malware scanner hook run before storing |
| `media_observer` | `MediaObserver` | Handles media model events (file cleanup after delete) |
| `jobs.generate_conversion` | `GenerateConversionJob` | Queued job for one named conversion |
| `jobs.generate_responsive_images` | `GenerateResponsiveImagesJob` | Queued job for responsive siblings |

### Responsive, placeholder, remote

| Key | Default | Meaning |
| --- | --- | --- |
| `responsive.widths` | `[320, 640, 1024, 1600]` | Widths used by `FixedWidthCalculator` (pixels) |
| `responsive.width_calculator` | `FixedWidthCalculator` | Width ladder strategy |
| `placeholder.enabled` | `false` (`MEDIA_PLACEHOLDER_ENABLED`) | Generate tiny placeholders |
| `placeholder.generator` | `BlurredPlaceholder` | `TinyPlaceholderGenerator` implementation |
| `placeholder.width` / `quality` / `format` | 20 / 60 / `jpg` | Blurred placeholder output options |
| `remote.extra_headers` | `CacheControl: max-age=604800` | Headers added when writing to remote disks |

## Replacing strategies

Every strategy is resolved from the container or config, so an application (or module) can swap it without touching Media code.

### Path generator

```php
// modules/Media/config/config.php
'path_generator' => \App\Support\Media\CdnPathGenerator::class,

// per model, by class or by morph alias
'custom_path_generators' => [
    \App\Models\Post::class => \App\Support\Media\PostPathGenerator::class,
    'member' => \App\Support\Media\MemberPathGenerator::class,
],
```

Implement `Modules\Media\Support\PathGenerator\MediaPathGenerator`: original path plus eager conversions, derived cache, and responsive directories.

### Prefix strategy

`MediaPrefix` is an interface with `DefaultMediaPrefix` (reads `media.prefix`). To compute prefixes differently (for example per tenant), bind your own implementation:

```php
// AppServiceProvider::register()
$this->app->singleton(\Modules\Media\Support\Prefix\MediaPrefix::class, \App\Support\Media\TenantMediaPrefix::class);
```

### Other strategies

| Seam | Interface | Config key |
| --- | --- | --- |
| File naming | `Support\FileNamer\MediaFileNamer` | `file_namer` |
| URLs | `Support\UrlGenerator\MediaUrlGenerator` | `url_generator` |
| File removal | `Support\FileRemover\MediaFileRemover` | `file_remover` |
| Downloading | `Support\Downloaders\MediaDownloader` | `media_downloader` |
| Malware scanning | `Support\Scanners\MediaScanner` | `scanner` |
| Width ladder | `Conversions\WidthCalculator\WidthCalculator` | `responsive.width_calculator` |
| Placeholder | `Support\Placeholders\TinyPlaceholderGenerator` | `placeholder.generator` |
| Image extraction | `Conversions\ImageGenerators\ImageGenerator` | `image_generators` (ordered list) |
| Jobs | `Contracts\GeneratesConversion`, `Contracts\GeneratesResponsiveImages` | `jobs.*` |
| Observer | Same lifecycle methods as `Observers\MediaObserver` | `media_observer` |

Custom jobs must be queueable, implement the matching contract, and accept the same constructor arguments as the defaults (`mediaId`, `conversionName`). Custom observers are registered on the model at boot; they must expose the `deleted` (and optionally `deleting`) methods they need.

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
- Definitions are rebuilt on every call, so they may depend on the media or, with `public bool $registerMediaConversionsUsingModelInstance = true;` declared on the model, on the persisted owner's attributes (costs one owner query per resolution).
- Collection definitions and model-level definitions are merged; a conversion can be restricted with `performOnCollections()`.

## Morph map

`model_type` and `uploaded_by_type` store the morph class: the alias when a morph map is configured, the FQCN otherwise. `custom_path_generators` keys match that stored value, so both forms work:

```php
Relation::enforceMorphMap(['member' => User::class]);

'custom_path_generators' => [
    'member' => MemberPathGenerator::class,
],
```

## Known limitations

- No derivatives for non-image media: no PDF thumbnails, SVG rasterization, video posters, or audio waveforms.
- No range requests: file routes stream the whole body.
- The `Media` model is concrete (no custom media model or custom database connection yet).
- On the GD driver, animated WebP cannot be decoded and APNG multi-frame preservation is unverified.
- Responsive sibling URLs are built from the conversion disk directly and do not pass through a custom `MediaUrlGenerator`.
- The default signed file route streams the original or a named conversion; it does not verify ownership, by design (the signature is the credential).

## Testing seams

The module's tests use fake strategies under `tests/Feature/Support` (path generators, file namers, URL generators, downloader, scanner, observer, job). The same pattern applies in an application: bind a fake implementation through the container or config and assert the observable behavior instead of mocking final actions.
