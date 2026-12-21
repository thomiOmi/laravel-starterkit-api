# Media Module

Polymorphic media library: one `media` table stores files for any owning model, plus image conversions, responsive variants, and signed streaming. Status: core module (`config/modules.php` `core` list), declares no module dependencies (`modules/Media/module.json`); IAM depends on it (`modules/IAM/module.json`).

## Layers

| Layer | Responsibility |
| --- | --- |
| Actions | upload, update, delete, reorder, reprocess, eager/on-demand conversion, responsive images |
| Builders | query allow-lists and searchable columns (`MediaBuilder`) |
| Console | `media:cleanup`, `media:reprocess`, `media:regenerate` |
| Contracts | `HasMedia` seam, `GeneratesConversion` and `GeneratesResponsiveImages` job contracts |
| Enums | processing status, media type, visibility |
| Events | media added, conversion will start/completed, responsive images generated, collection cleared, processing failed, deleted |
| Http | V1 controllers, V1 form requests, API resource |
| Jobs | `GenerateConversionJob`, `GenerateResponsiveImagesJob` |
| Models | `Media` |
| Observers | snapshot captured in `deleting`, files removed in the after-commit `deleted` handler (`MediaObserver`) |
| Payloads | `MediaUploadPayload`, `MediaUpdatePayload` |
| Policies | `MediaPolicy` |
| Providers | module, route, event wiring |
| Rules | `AllowedFileName`, `DetectedMimeType`, `MaxFileSizeByType`, `MaxImagePixelCount` (width/height use Laravel's `dimensions` rule in the upload request) |
| MediaCollections | collection definitions and value objects (`MediaCollection`, `File`), fluent `FileAdder`, and the collection rejection exception |
| Services | `ConversionService`: conversion planning, dispatch, generation, status aggregation |
| Support | path, prefix strategy, naming, URL, download, removal, scanning, guards, detection, placeholders, temporary files, plus the pure conversion value objects (`Support/Conversions`) |
| Concerns | `InteractsWithMedia` (`Traits` remains an allowed legacy seam) |

The file count changes often; list the directory (`modules/Media/app`) instead of relying on a number here.

## Public seams and owner usage

Cross-module references are allowed only into `Contracts`, `Models`, `Traits`, `Concerns`, and `Rules` (ADR-0045; `Traits` stays allowed as a legacy seam).

- `HasMedia` contract: morph relation `media()`, fluent `addMedia()` (uploaded file or path), `addMediaFromDisk()`, `addMediaFromRequest()`, `addMediaFromUrl()`, `addMediaFromBase64()`, `addMediaFromStream()`, `addMediaFromString()`, `copyMedia()`, reads `getMedia()` (including `'*'`), `getFirstMedia()`, `getLastMedia()`, `loadMedia()`, URL helpers `getFirstMediaUrl()`/`getLastMediaUrl()` with collection fallbacks, ordering `reorderMedia()`, lifecycle `deletePreservingMedia()`, model registration hooks.
- `InteractsWithMedia` implements the contract: all of the above plus `getFirstMediaPath()`, `getFirstMediaSignedUrl()`, `clearMediaCollection()`, `clearMediaCollectionExcept()`, `registerMediaCollections()`, `registerMediaConversions()`, `addMediaCollection()`, `addMediaConversion()`. Owners may declare `public bool $registerMediaConversionsUsingModelInstance = true` to let definitions read the persisted owner's attributes (at the cost of one owner query per resolution). Definitions are built statelessly on every call.
- `Media` model: polymorphic owner `model()`, uploader `uploadedBy()`, generation flags via `hasGeneratedConversion()`/`markAsConversionNotGenerated()`/`conversionPath()`, dimensions via `width()`/`height()`/`dimensions()` (from `metadata`), `human_readable_size`, `copy()`/`move()` between owners, `getAvailableUrl()`, ownership check `belongsToModel()`, visibility check `isPublic()`.

Owner example: `User` implements the contract and uses the trait. It registers a single-file public `avatars` collection accepting image types and a `default` collection, plus `thumbnail` 320x320 cover webp q80 and `medium` width 1024 webp q85 for avatars and default.

Boundary rule: Media must not import IAM (ADR-0045). No production file under `modules/Media` references `Modules\IAM`.

## Storage and URLs

- Disk selection precedence: per-upload disk argument, then `FileAdder::withDisk()`, then the collection's `useDisk()`, then the visibility fallback (`media.storage.disk`, env `MEDIA_DISK`, default `public` for public media; `media.storage.private_disk`, env `MEDIA_PRIVATE_DISK`, default `local` otherwise) (`UploadMediaAction::resolveDisk`). Conversions disk follows the same shape (`storingConversionsOnDisk()` per upload, collection `storeConversionsOnDisk()`, `media.storage.conversions_disk`, then the original's disk). Explicit mismatches between the configured public/private disks and visibility are rejected (`UploadMediaAction::guardDiskAlignment`); third-party disks are allowed for either visibility.
- Path layout: original `{media.storage.prefix}/{collection_name}/{file_name}` (`DefaultPathGenerator::getPath`, `DefaultMediaPrefix::basePath`); eager conversions under `conversions/{id}` (`getPathForConversions`); on-demand cache under `conversions/derived/{id}` (`getPathForDerivedConversions`); responsive siblings under `{original dir}/responsive-images` (`getPathForResponsiveImages`), with an extra `{conversion}` subfolder for per-conversion responsive sets. The path generator owns all four directories (`MediaPathGenerator`, four methods) and per-model overrides come from `media.storage.custom_path_generators` (`Media` model). The split is deliberate: `collection_name` is mutable, so conversions are keyed by the immutable media id, while responsive siblings stay next to the original they derive from.
- Upload flow: guards run first (`UploadMediaAction`, including the per-type size limit for programmatic uploads); decodable still images (JPEG/PNG/WebP/BMP/AVIF/HEIC) are re-encoded in their original format with EXIF orientation applied, which drops embedded metadata such as GPS from the stored bytes, while animated images, GIF, non-images, undecodable bytes, and explicit `preservingOriginal()` uploads are stored as-is; uploads carrying manipulations for the original itself additionally go through the optimizing pipeline; `MediaHasBeenAdded` fires after the single save, before conversion dispatch. Attachments made on an unsaved model are queued and flushed when the model is saved (the adder then returns an unsaved placeholder media).
- Eager conversions: `ConversionService` resolves definitions (model-level plus collection-level, statelessly built), filters by collection, image-generator support, and animation (`allowAnimated()`), and dispatches each conversion by its mode (`queued`, `nonQueued`, `deferred`, or the `media.queue.conversions_by_default` default; a per-call `onQueue()` forces queued for definitions without an explicit mode). Generation applies per-media manipulations, then the definition's recorded manipulation pipeline (Intervention), then sizing, then format/quality, and records the outcome in `generated_conversions` atomically. Deterministic failures are flags, not job retries.
- On-demand modifiers: cache key and ETag derive from version, id, modifiers, and format (`MediaModifierController`), `If-None-Match` returns 304, generation is guarded by a 60 second lock with a 10 second block, public responses get max-age while private ones get `private, no-store`. The endpoint reuses the conversion engine with an anonymous definition built from the URL.
- Responsive images: target widths come from the configured `WidthCalculator` (`media.responsive.generator`; `FixedWidthCalculator` uses `media.responsive.widths`, `FileSizeOptimizedWidthCalculator` steps down roughly 30 percent per width) and never exceed the source width (`GenerateResponsiveImagesAction`). Generation runs for the original when the collection opted in with `withResponsiveImages()`, and per conversion when the conversion opted in. Optional placeholders (`media.placeholder.enabled`, with a `TinyPlaceholderGenerator` strategy such as `BlurredPlaceholder` or `DominantColorPlaceholder`) are embedded per entry and exposed through `MediaPresentationService::placeholder()`/`placeholderColor()`.
- URLs: `Media::getUrl()` returns null for private media and resolves conversions through the conversion-aware `MediaUrlGenerator`; `getFullUrl()` runs that through the URL generator so the result always includes the application domain; `signedUrl($ttl, $conversion)` signs `api.v1.media.file` or `api.v1.media.file.conversion`; `getTemporaryUrl($expiration, $conversion)` tries the disk temporary URL and falls back to the signed routes for local disks; `media.urls.versioned` appends `?v={timestamp}`; `MediaPresentationService::srcset($media, $conversion)` and `responsiveUrls($media, $conversion)` read the per-conversion responsive entries (responsive sibling URLs are built from the conversion disk directly).

## Limits

- Extension allowlist: `media.limits.allowed_extensions` is null by default, so only the disallowed-extension list and the content MIME guard apply.
- Sizes: limits are in bytes (`media.limits.max_file_size` and `media.limits.max_file_size_by_type`), enforced by the form request on HTTP uploads and by `UploadMediaAction` for every programmatic source; PHP (`upload_max_filesize`, `post_max_size`) and web server limits can be lower and then win. A type without an entry (including `other`, and `image` by default) uses `media.limits.max_file_size`.
- Non-image files (document, audio, video, other) are accepted and served, but get no derivatives: no PDF thumbnails, video posters or audio waveforms. SVG uploads are rejected: both the `svg` extension segment and the `image/svg+xml` MIME type are blocked, because SVG can embed scripts.
- Animated images are stored as they are. Conversions are skipped for animated sources unless the definition calls `allowAnimated()`; animated GIF frames are preserved through the Intervention GIF encoder on the GD driver, animated WebP cannot be decoded on GD, APNG preservation is not verified, and HEIC/HEIF have no still-image derivative path on GD.
- HEIC/HEIF uploads are accepted only when the active driver cannot decode them; they are then stored raw. When the driver can decode them but their dimensions cannot be probed, the upload is rejected before any decode, because the dimension limits cannot protect that path.
- Private media has signed URLs only, and the signed file routes skip ownership checks until the signature expires.
- Modifiers work for images only: `w`, `h`, `s`, `fit` (`contain`/`cover`/`fill`, aliases `inside`/`outside`), `pos`, `f`, `q`, `rotate`, `flip`, `flop`, `grayscale`, `blur`, `sharpen`, `gamma`, `tint`, `negate`, `brightness`, `contrast`, `trim`, `extract`, `b` (IPX style). Width and height are 1 to 2000, quality is 1 to 100, extract crops are capped at 2000 in both dimensions and gamma at 10, and unknown modifier keys are rejected with 422. Modifiers never upscale.
- Conversions run on the queue by default (`MEDIA_QUEUE_CONVERSIONS_BY_DEFAULT=true`); set it to `false` to run them inside the upload request, or set a per-conversion mode with `queued()`/`nonQueued()`/`deferred()`.
- Responsive images exist only for collections that opt in with `withResponsiveImages()` and for conversions that opt in individually.
- On the local disk, temporary URLs are signed routes, so `APP_URL` and `APP_KEY` must be correct.
- Media has no soft delete: deleting removes the row and the files. Owner lifecycle follows the owner model: soft-deleting an owner keeps its media, force-deleting removes it, and `deletePreservingMedia()` keeps it through either.
- `model_type` and `uploaded_by_type` store the morph class (alias when a morph map is configured, full class name otherwise); morph maps are supported and tested.

## HTTP surface

Base path `api/v1/media`, route names prefixed `api.v1.media.` (`RouteServiceProvider`).

| Method | Path | Middleware | Handler |
| --- | --- | --- | --- |
| POST | `/api/v1/media` | `auth:sanctum`, `active`, `throttle:api`, `permission:media.create` (`modules/Media/routes/V1.php`) | `MediaUploadController` with `MediaUploadRequest` |
| GET | `/api/v1/media` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaListController`, scoped to the current user as owner (`MediaListController`) |
| GET | `/api/v1/media/{media}` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaShowController`; `?expires=1..1440` swaps in a signed URL (`MediaShowRequest`, `MediaShowController`) |
| GET | `/api/v1/media/{media}/s/{modifiers}` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaModifierController` |
| PATCH | `/api/v1/media/{media}` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaUpdateController` with `MediaUpdateRequest`; updates `name`, `custom_properties`, `order_column` only |
| DELETE | `/api/v1/media/{media}` | `auth:sanctum`, `active`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaDeleteController` calling `DeleteMediaAction` |
| GET | `/api/v1/media/{media}/file` | `signed`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaFileController`; no bearer token, the signature is the credential |
| GET | `/api/v1/media/{media}/file/{conversion}` | `signed`, `throttle:api` (`modules/Media/routes/V1.php`) | `MediaFileController` for a named conversion; no bearer token, the signature is the credential |

Sparse field selection (`?fields[media]=id,name`) only narrows the columns read from the media table; `MediaResource` still needs its relation and presentation columns, so the builder always selects those too. A response may therefore contain attributes beyond the requested fields.

`MediaResource` intentionally omits the raw `metadata` column: it is engine probe data (the oriented width/height are exposed as `width`/`height`), while `custom_properties` is the application metadata and the only one writable through `PATCH`.

Pagination follows the application convention (`App\Http\Requests\PaginationRequest`): `?page[number]=2` and `?page[size]=25`. A bare `?page=2` is rejected with 422.

Authorization lives in `MediaPolicy`: view allows public media, the owning model, the uploader, or `media.view`; delete allows the owner, the uploader, or `media.delete`; update allows only the owner or the uploader (no permission exists for it) and is exposed through `PATCH /api/v1/media/{media}`. The policy is bound with `#[UsePolicy]` on the `Media` model.

Permissions are `media.view`, `media.create`, `media.delete` (`PermissionEnum`), seeded for every enum case (`IAMSeeder`); the `user` role receives create only, and views its own media through the owner/uploader branches of `MediaPolicy` instead of `media.view`.

### 1.0.0 contract notes

- Access to another user's media returns 403, not 404, for show, delete and modifier. This distinction is part of the 1.0.0 contract.
- The `/api/v1/media/{media}/file` route is governed by the signed middleware: a valid signature is the credential, so it is not gated by ownership (ADR-0032).
- `MediaResource` exposes identifiers and the stored-bytes checksum (`sha256`, `model_id`, `uploaded_by_id`) to any caller allowed to view the media. They are identifiers, not secrets, and removing them would be a breaking API change.
- Still-image originals are re-encoded in their original format (orientation applied, embedded EXIF/metadata dropped); animated images, GIF, non-images, undecodable bytes, and explicit `preservingOriginal()` uploads are stored byte-for-byte. Uploads carrying manipulations for the original itself additionally go through the optimizing pipeline. Eager conversions are not created for animated sources unless the definition calls `allowAnimated()`; animated GIF conversions in GIF format preserve frames where the driver supports it. The on-demand modifier route returns a static derivative of the first frame for animated GIF and APNG where the installed driver can decode them, but returns 422 for images that cannot be decoded, such as HEIC/HEIF and animated WebP on a GD installation.
- GIF animation detection walks at most `media.limits.image.animated_scan_bytes` (10 MiB by default, matching the default upload limit). Keep it at least as large as the image upload limit; otherwise an animated GIF whose animation markers fall beyond the scan budget can be treated as static, so its conversions are generated as stills.

## Commands and queue

- `media:cleanup` (`MediaCleanupCommand`): dry-run by default, deletes only with `--force`; derived on-demand conversions are excluded from orphan detection; it scans `media.storage.disk` and `media.storage.private_disk`, and `--force` deletes orphans on both, including when `storage.private_disk` is a shared disk such as `local`.
- `media:reprocess` (`MediaReprocessCommand`): filters by `--id`, `--collection`, `--conversion`; `--conversion` is ignored with `--queued` and a warning is printed.
- `media:regenerate` (`MediaRegenerateCommand`): same filters as reprocess, plus `--force` to delete the conversions directory and reset `generated_conversions` flags before regenerating (removes stale files that regeneration alone would leave behind).
- All three commands are registered by the module provider (`MediaServiceProvider`).
- `GenerateConversionJob` (one named conversion) and `GenerateResponsiveImagesJob` (responsive siblings for the original or one conversion) implement `ShouldQueue` with an explicit backoff, timeout, and try limit (`#[Backoff]`, `#[Timeout]`, `#[Tries]` attributes). Deterministic generation failures are recorded as flags by the generator and do not consume retries; unexpected throwables are re-thrown for the queue retry policy.
- Queueing per conversion follows its mode: `queued()` always queues, `nonQueued()` always runs inline, `deferred()` runs after the response through Laravel's `defer()` helper (no retry; failures are flags), and definitions without a mode follow `media.queue.conversions_by_default` (default `true`) — an explicit per-upload `onQueue()` name forces queued for those. Connection and queue name come from `media.queue.connection` / `media.queue.name` unless the upload names a queue.
- Deletion captures the original, conversion, responsive, and directory paths with their disks in `deleting` (`MediaObserver`), then removes them in `deleted`: the dispatcher defers that handler until commit when a transaction is active and runs it immediately after the row is gone otherwise. Storage failures are logged with media id, path, disk, and error (`DefaultFileRemover`); an orphan left by a failed storage delete is accepted.

## Known gaps

1. Media permissions and role grants are seeded by IAM, not by Media: `IAMSeeder` creates every `PermissionEnum` case and grants the `user` role create only; Media's own seeder has an empty `run()` (`MediaSeeder`). Separately, `media.delete` (`PermissionEnum`) is not granted to `user`, so for a regular user deletion rests on ownership: `MediaPolicy::delete()` allows the owning model or the uploader before checking the permission.
2. Deferred conversions run through Laravel's `defer()` helper in the current process: they have no queue retry and no persistence if the process dies after the response. Use `queued()` when retry/persistence matters.
3. APNG animated preservation is unverified (the test fixture carries a single real frame plus an `acTL` chunk); animated GIF preservation is verified on GD, animated WebP remains undecodable on GD, and the imagick driver paths are exercised in CI tests while APNG preservation remains unverified on both drivers.
4. Custom media models and custom database connections are not supported yet (the `Media` model is concrete in the trait, actions, and provider bindings); morph maps are supported. Responsive sibling URLs are built from the conversion disk directly instead of through a custom `MediaUrlGenerator`.
## Tests

Module tests live under `tests/Feature` and `tests/Unit` only. Feature tests are grouped by domain (list `tests/Feature` for the current groups, for example `Upload`, `Download`, `Conversion`, `Storage`, and `Collections`), shared test doubles live in `tests/Feature/Support` with `Fake`/`Spy`/`Stub` suffixes, and unit tests mirror the `app` namespaces.

## Documentation

- [Usage guide](docs/usage.md): collections, conversions, upload sources, retrieval, private media, modifiers, responsive images, commands, recipes.
- [Customization guide](docs/customization.md): full config reference, replacing every strategy, morph maps, known limitations.
- [Operations runbook](docs/operations.md): structured logs, processing states, queue retries, cleanup, incident playbook.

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
