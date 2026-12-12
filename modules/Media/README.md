# Media Module

Polymorphic media library: one `media` table stores files for any owning model, plus image conversions, responsive variants, and signed streaming. Status: core module (`config/modules.php` `core` list), declares no module dependencies (`modules/Media/module.json`); IAM depends on it (`modules/IAM/module.json`).

## Layers

| Layer | Responsibility |
| --- | --- |
| Actions | upload, delete, reorder, reprocess, eager/on-demand conversion, responsive images |
| Builders | query allow-lists and searchable columns (`MediaBuilder`) |
| Console | `media:cleanup`, `media:reprocess` |
| Contracts | `HasMedia` seam |
| Enums | processing status, media type, visibility |
| Events | created, uploaded, processed, processing failed, deleted |
| Http | V1 controllers, V1 form requests, API resource |
| Jobs | `ProcessMediaJob` |
| Models | `Media`, `MediaConversion` |
| Observers | snapshot captured in `deleting`, files removed in the after-commit `deleted` handler (`MediaObserver`) |
| Payloads | `MediaUploadPayload` |
| Policies | `MediaPolicy` |
| Providers | module, route, event wiring |
| Rules | `AllowedFileName`, `DetectedMimeType`, `ImageDimensionLimits`, `MaxFileSizeByType` |
| Services | `MediaConversionService` |
| Support | path, naming, URL, download, removal, scanning, detection, value objects |
| Traits | `InteractsWithMedia` |

The file count changes often; list the directory (`modules/Media/app`) instead of relying on a number here.

## Public seams and owner usage

Cross-module references are allowed only into `Contracts`, `Models`, `Traits`, and `Rules` (ADR-0045).

- `HasMedia` contract: morph relation `media()`, fluent `addMedia()`, `addMediaFromRequest()`, `addMediaFromUrl()`, reads `getMedia()` and `getFirstMedia()`, URL helper `getFirstMediaUrl()`, ordering `reorderMedia()`, model registration hooks.
- `InteractsWithMedia` implements the contract: `media()`, `addMedia()`, `addMediaFromRequest()`, `addMediaFromUrl()`, `addMediaFromString()`, `getMedia()`, `getFirstMediaUrl()`, `getFirstMediaSignedUrl()`, `clearMediaCollection()`, `reorderMedia()`, `registerMediaCollections()`, `registerMediaConversions()`, `addMediaCollection()`, `addMediaConversion()`.
- `Media` model: polymorphic owner `model()`, uploader `uploadedBy()`, conversions `conversions()`, ownership check `belongsToModel()`, visibility check `isPublic()`. `MediaConversion::media()`.

Owner example: `User` implements the contract and uses the trait. It registers a single-file public `avatars` collection accepting image types and a `default` collection, plus `thumbnail` 320x320 cover webp q80 and `medium` width 1024 webp q85 for avatars and default.

Boundary rule: Media must not import IAM (ADR-0045). No production file under `modules/Media` references `Modules\IAM`.

## Storage and URLs

- Disk selection: public media uses `media.disk` (default `public`), everything else uses `media.private_disk` (default `local`) (`UploadMediaAction::resolveDisk`); explicit mismatches between disk and visibility are rejected (`UploadMediaAction::guardDiskAlignment`).
- Path layout: original `{media.prefix}/{collection_name}/{file_name}` (`DefaultPathGenerator::getPath`, `MediaPrefix::basePath`); eager conversions under `conversions/{id}` (`getPathForConversions`); on-demand cache under `conversions/derived/{id}` (`getPathForDerivedConversions`); responsive siblings under `{original dir}/responsive-images` (`getPathForResponsiveImages`). The path generator owns all four directories (`MediaPathGenerator`) and per-model overrides come from `media.custom_path_generators` (`Media` model).
- Upload flow: guards run first (`UploadMediaAction`); supported images are re-encoded, animated images are stored byte-for-byte without re-encode, other files are stored unchanged; `MediaUploaded` and `MediaCreated` fire before conversion work is dispatched.
- Eager conversions: `MediaConversionService::generate()` skips non-image media, animated images and formats known to be undecodable, and logs per-conversion failures without aborting the rest.
- On-demand modifiers: cache key and ETag derive from version, id, modifiers, and format (`MediaModifierController`), `If-None-Match` returns 304, generation is guarded by a 60 second lock with a 10 second block, public responses get max-age while private ones get `private, no-store`.
- Responsive images: target widths come from `media.responsive.widths` and never exceed the source width (`GenerateResponsiveImagesAction`).
- URLs: `Media::url()` returns null for private media and resolves conversions through the conversion disk; `signedUrl()` signs route `api.v1.media.file`; `DefaultUrlGenerator` tries the disk temporary URL and falls back to the signed route for local disks; `media.version_urls` appends `?v={timestamp}`; `getSrcset()` builds `w` descriptors from generated siblings.

## Limits

- Extension allowlist: `media.allowed_extensions` is null by default, so only the disallowed-extension list and the content MIME guard apply.
- Sizes: limits are per type in kilobytes (`media.max_size_by_type`); PHP (`upload_max_filesize`, `post_max_size`) and web server limits can be lower and then win. A type without an entry (including `other`) uses `media.max_size`.
- Non-image files (document, audio, video, other) are accepted and served, but get no derivatives: no PDF thumbnails, video posters or audio waveforms.
- Animated images are stored as they are. HEIC/HEIF and animated WebP can fail on the GD driver.
- Private media has signed URLs only, and the signed file route skips ownership checks until the signature expires.
- Modifiers (`w`, `h`, `fit`, `f`, `q`) work for images only; width and height are 32 to 2000 and quality is 1 to 100.
- `MEDIA_QUEUE=false` runs conversions inside the upload request.
- Responsive images exist only for collections that opt in with `withResponsiveImages()`.
- On the local disk, temporary URLs are signed routes, so `APP_URL` and `APP_KEY` must be correct.
- Media has no soft delete: deleting removes the row and the files.
- `model_type` and `uploaded_by_type` contain full PHP class names. The kit does not use a morph map, and Media has not been tested with one.

## HTTP surface

Base path `api/v1/media`, route names prefixed `api.v1.media.` (`RouteServiceProvider`).

| Method | Path | Middleware | Handler |
| --- | --- | --- | --- |
| POST | `/api/v1/media` | `auth:sanctum`, `active`, `throttle:api`, `permission:media.create` (`modules/Media/routes/V1.php`) | `MediaUploadController` with `MediaUploadRequest` |
| GET | `/api/v1/media` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaListController`, scoped to the current user as owner (`MediaListController`) |
| GET | `/api/v1/media/{media}` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaShowController`; `?expires=1..1440` swaps in a signed URL (`MediaShowRequest`, `MediaShowController`) |
| GET | `/api/v1/media/{media}/s/{modifiers}` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaModifierController` |
| DELETE | `/api/v1/media/{media}` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaDeleteController` calling `DeleteMediaAction` |
| GET | `/api/v1/media/{media}/file` | `signed`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaFileController`; no bearer token, the signature is the credential |

Sparse field selection (`?fields[media]=id,name`) only narrows the columns read from the media table; `MediaResource` still needs its relation and presentation columns, so the builder always selects those too. A response may therefore contain attributes beyond the requested fields.

Authorization lives in `MediaPolicy`: view allows public media, the owning model, the uploader, or `media.view`; delete allows the owner, the uploader, or `media.delete`; update has no permission and no route exposes it. The policy is bound with `#[UsePolicy]` on the `Media` model.

Permissions are `media.view`, `media.create`, `media.delete` (`PermissionEnum`), seeded for every enum case (`IAMSeeder`); the `user` role receives create only, and views its own media through the owner/uploader branches of `MediaPolicy` instead of `media.view`.

### 1.0.0 contract notes

- Access to another user's media returns 403, not 404, for show, delete and modifier. This distinction is part of the 1.0.0 contract.
- The `/api/v1/media/{media}/file` route is governed by the signed middleware: a valid signature is the credential, so it is not gated by ownership (ADR-0032).
- Animated GIF, APNG and WebP uploads are stored byte-for-byte without re-encoding. Registered eager conversions (for example a thumbnail) are not created for them. The on-demand modifier route `/api/v1/media/{media}/s/{modifiers}` returns a static WebP derivative of the first frame for animated GIF and APNG where the installed image driver can decode them, but returns 422 for images that cannot be decoded, such as HEIC/HEIF and animated WebP on a GD installation. Metadata, including EXIF and location, is **not** stripped from these raw files, unlike static images that go through the WebP re-encode path.
- GIF animation detection walks at most `AnimatedImage::MAX_SCAN_BYTES` (2 MiB). If `media.max_size_by_type.image` is raised above the default 2048 KB, an animated GIF whose first frame exceeds the scan budget will be treated as static and re-encoded, losing its animation.

## Commands and queue

- `media:cleanup` (`MediaCleanupCommand`): dry-run by default, deletes only with `--force`; derived on-demand conversions are excluded from orphan detection; it scans `media.disk` and `media.private_disk`, and `--force` deletes orphans on both, including when `private_disk` is a shared disk such as `local`.
- `media:reprocess` (`MediaReprocessCommand`): filters by `--id`, `--collection`, `--conversion`; `--conversion` is ignored with `--queued` and a warning is printed.
- Both commands are registered by the module provider (`MediaServiceProvider`).
- `ProcessMediaJob` implements `ShouldQueue` with an explicit backoff, timeout, and try limit (`#[Backoff]`, `#[Timeout]`, `#[Tries]` attributes on the job). It marks the media processing, generates conversions, builds responsive images when wanted, then marks it processed.
- Queueing happens when a queue name is resolved from the upload payload or `media.queue` (`UploadMediaAction`); `media.queue` defaults to false (`modules/Media/config/config.php`).
- Deletion captures the original, conversion, responsive, and directory paths with their disks in `deleting` (`MediaObserver`), then removes them in `deleted`: the dispatcher defers that handler until commit when a transaction is active and runs it immediately after the row is gone otherwise. Conversion rows cascade with the media row (`modules/Media/database/migrations/2026_08_30_000001_create_media_conversions_table.php`). Storage failures are logged with media id, path, disk, and error (`DefaultFileRemover`); an orphan left by a failed storage delete is accepted.

## Known gaps

1. Media permissions and role grants are seeded by IAM, not by Media: `IAMSeeder` creates every `PermissionEnum` case and grants the `user` role create only; Media's own seeder has an empty `run()` (`MediaSeeder`). Separately, `media.delete` (`PermissionEnum`) is not granted to `user`, so for a regular user deletion rests on ownership: `MediaPolicy::delete()` allows the owning model or the uploader before checking the permission.
## Related ADRs

- [ADR-0031: First-party image processing](../../docs/adr/0031-first-party-image-processing.md)
- [ADR-0032: Signed media URLs, events, cached variants](../../docs/adr/0032-signed-media-events-cached-variants.md)
- [ADR-0036: Media polymorphic squash](../../docs/adr/0036-media-polymorphic-squash.md)
- [ADR-0037: Collection and file name structure](../../docs/adr/0037-media-opsi-b-collection-filename-structure.md)
- [ADR-0038: Responsive images](../../docs/adr/0038-responsive-images.md)
- [ADR-0039: Path generator owns the original path only (superseded by ADR-0040)](../../docs/adr/0039-media-path-generator-owns-original-path-only.md)
- [ADR-0040: Path generator owns derivative directories](../../docs/adr/0040-media-path-generator-owns-derivative-directories.md)
- [ADR-0041: Upload original resolves through the path generator](../../docs/adr/0041-upload-original-writes-through-path-generator.md)
- [ADR-0045: Module boundaries](../../docs/adr/0045-module-boundaries.md)
