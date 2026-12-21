# Media Usage Guide

Practical guide for using the Media module: defining collections and conversions, uploading files, reading URLs, serving private media, and maintaining stored files.

For the configuration reference and extension points see [customization.md](customization.md). Operations (logs, queue retries, cleanup) are covered in [operations.md](operations.md).

## Concepts

- A **media item** is one row in the `media` table plus one stored file. It belongs to an owning model (polymorphic `model`), optionally records an uploader (`uploadedBy`), and has a `collection_name`.
- A **collection** groups media on a model and carries rules: single file, size limit, accepted types, disk, visibility, fallbacks, responsive opt-in.
- A **conversion** is a derived image (thumbnail, medium, ...) generated from a media item. Its outcome is tracked in `generated_conversions` as `{name: true|false}`.
- **Responsive siblings** are width variants of the original or of a conversion, stored in `responsive_images` keyed by conversion (or `original`) and then width.
- A **modifier** is an anonymous conversion requested through the URL, for ad-hoc sizes that were not defined in code.

## Preparing a model

```php
use Modules\Media\Contracts\HasMedia;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Models\Media;
use Modules\Media\Concerns\InteractsWithMedia;

class Post extends Model implements HasMedia
{
    use InteractsWithMedia;

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('cover')
            ->singleFile()
            ->visibility('public')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->useFallbackUrl('/images/cover-default.jpg');

        $this->addMediaCollection('documents')
            ->acceptsExtensions(['pdf'])
            ->onlyKeepLatest(10);

        $this->addMediaCollection('gallery')
            ->useDisk('s3')
            ->storeConversionsOnDisk('public')
            ->withResponsiveImages();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(320)
            ->height(320)
            ->fit('cover')
            ->format('webp')
            ->quality(80)
            ->performOnCollections('cover', 'gallery');

        $this->addMediaConversion('hero')
            ->width(1200)
            ->withResponsiveImages()
            ->nonQueued();
    }
}
```

Collection methods: `singleFile()`, `onlyKeepLatest(int)`, `visibility(string)`, `acceptsMimeTypes(array)`, `acceptsExtensions(array)`, `acceptsFile(callable)`, `useDisk(string)`, `storeConversionsOnDisk(string)`, `registerMediaConversions(Closure)`, `useFallbackUrl(string, ?string $conversion = null)`, `useFallbackPath(string, ?string $conversion = null)`, `withResponsiveImages(bool)`.

Conversion methods: `width(int)`, `height(int)`, `fit(contain|cover|fill, aliases inside/outside)`, `format(webp|jpg|jpeg|png|avif|gif)`, `quality(int)`, `performOnCollections(...)`, `queued()`, `nonQueued()`, `deferred()`, `keepOriginalImageFormat()`, `allowAnimated()`, `withResponsiveImages(bool)`, `background(hex)`, `position(alignment)`, and the manipulation methods `sharpen`, `blur`, `grayscale`, `brightness`, `contrast`, `gamma`, `pixelate`, `tint`, `invert`, `sepia`, `rotate`, `flip`, `flop`, `crop`, `trim`.

## Uploading

### HTTP

| Method | Path | Notes |
| --- | --- | --- |
| POST | `/api/v1/media` | `multipart/form-data` with `file` and optional `collection_name`; requires `media.create` |

The response is a `SuccessResponse` containing `media` (the resource) and `url`.

### FileAdder (server-side)

```php
use Illuminate\Http\UploadedFile;

// Uploaded file
$media = $user->addMedia($request->file('avatar'))->toMediaCollection('avatars');

// Local path: the source file is moved (deleted) after a successful store
$media = $user->addMedia('/tmp/photo.jpg')->toMediaCollection('gallery');

// Keep the source file
$media = $user->copyMedia('/tmp/photo.jpg')->toMediaCollection('gallery');

// Another storage disk: the disk source is deleted unless preservingOriginal()
$media = $user->addMediaFromDisk('incoming/photo.jpg', 's3')->toMediaCollection('gallery');

// Remote URL (SSRF-guarded downloader)
$media = $user->addMediaFromUrl('https://example.com/photo.jpg')->toMediaCollection('gallery');

// Base64 / data URI, optionally restricted to MIME types
$media = $user->addMediaFromBase64($data, 'image/png')->toMediaCollection('gallery');

// Open stream resource
$media = $user->addMediaFromStream($stream, 'photo.jpg')->toMediaCollection('gallery');

// Raw string content (default filename text.txt)
$media = $user->addMediaFromString($csv)->toMediaCollection('documents');
```

Multiple URLs are not batched: loop over them so every URL keeps its own guard, size check, and cleanup semantics.

```php
foreach ($urls as $url) {
    $user->addMediaFromUrl($url)->toMediaCollection('gallery');
}
```

Middle methods on the adder: `usingName(string)`, `usingFileName(string)`, `preservingOriginal(bool = true)`, `sanitizingFileName(callable)`, `withCustomProperties(array)`, `withManipulations(array)`, `withProperties(array)`, `withDisk(string)`, `storingConversionsOnDisk(string)`, `withResponsiveImages(bool)`, `withResponsiveImagesIf(bool|callable)`, `addCustomHeaders(array)`, `setOrder(?int)`, `onQueue(?string)`.

Finishing method: `toMediaCollection(string $collection = 'default', ?string $disk = null)`.

Attaching to an unsaved model is queued and completed when the model is saved; the adder returns an unsaved `Media` placeholder in that case.

## Reading media

```php
$all = $model->getMedia('gallery');            // one collection
$everyCollection = $model->getMedia('*');
$first = $model->getFirstMedia('cover');
$last = $model->getLastMedia('gallery');
$exists = $model->hasMedia('cover');

$url = $model->getFirstMediaUrl('cover');       // falls back to the collection fallback
$thumbUrl = $model->getFirstMediaUrl('cover', 'thumb');
$path = $model->getFirstMediaPath('cover');

$model->loadMedia('gallery');                  // eager-load the relation
```

On a media item:

```php
$media->getUrl();              // null for private media
$media->getUrl('thumb');       // null when the conversion is not generated
$media->getFullUrl('thumb');   // absolute URL, including the application domain
$media->getAvailableUrl(['thumb', 'medium']); // first available, then original
$media->getPath();             // storage-relative path, unlike Spatie's absolute getPath()
$media->getPath('thumb');      // conversion path (null when not generated)
$media->getAbsolutePath();     // absolute filesystem path on a local disk
$media->hasGeneratedConversion('thumb');
$media->getGeneratedConversions(); // conversion flags by name
$media->getMediaConversionNames(); // conversion names defined by the owner
$media->hasResponsiveImages();     // responsive entries exist for the original
resolve(MediaPresentationService::class)->srcset($media);        // responsive widths of the original
resolve(MediaPresentationService::class)->srcset($media, 'thumb'); // responsive widths of a conversion
resolve(MediaPresentationService::class)->responsiveUrls($media, 'thumb');
resolve(MediaPresentationService::class)->placeholder($media);      // tiny data URI when placeholders are enabled
resolve(MediaPresentationService::class)->placeholderColor($media);
$media->width(); $media->height(); $media->dimensions(); // from metadata
$media->getCustomProperty('alt', 'default');
$media->setCustomProperty('alt', 'new');   // persist with save()
$media->forgetCustomProperty('alt');        // persist with save()
$media->hasCustomProperty('alt');
$media->human_readable_size;
$media->signedUrl(15);         // 15-minute signed URL for the original
$media->signedUrl(15, 'thumb'); // signed URL for a conversion
$media->copy($otherModel, 'gallery');
$media->move($otherModel, 'gallery');
```

## Private media and signed URLs

Media without a public collection visibility is private: `url()` returns `null`, and files are served through signed routes.

- `GET /api/v1/media/{media}/file` (middleware `signed`) streams the original.
- `GET /api/v1/media/{media}/file/{conversion}` streams a named conversion.
- `GET /api/v1/media/{media}?expires=15` returns the resource with a signed URL valid for 1..1440 minutes.

The signature is the credential: it grants access until it expires, regardless of ownership. Mint URLs only for identities already allowed to see the media.

## On-demand modifiers

`GET /api/v1/media/{media}/s/{modifiers}` (authenticated, `view` policy ability checked in `MediaModifierRequest`) generates and caches an anonymous conversion.

- Size: `w_320`, `h_200`, `s_320x200`, combined with other keys as in `w_320,h_200,fit_cover,f_webp`. Only the IPX style is accepted; slash-style modifiers are rejected.
- `fit_contain|cover|fill` (aliases `inside`, `outside`), `pos_center|top|bottom|left|right|top-left|...`.
- `f_webp|jpg|jpeg|png|avif|gif`, `q_1..100`.
- Pipeline: `rotate_45`, `flip`, `flop`, `grayscale`, `blur_5`, `sharpen_10`, `gamma_2.2`, `tint_ff8800`, `negate`, `brightness_10`, `contrast_10`, `trim_5`, `extract_left_top_width_height`, `b_ffffff`.
- Width and height are 1..2000 and never upscale. Unknown keys are rejected with 422.

## Responsive images and placeholders

```php
// config/media.php
'responsive' => [
    'widths' => [320, 640, 1024, 1600],
    'generator' => FixedWidthCalculator::class, // or FileSizeOptimizedWidthCalculator
],
'placeholder' => [
    'enabled' => true,
    'generator' => BlurredPlaceholder::class, // or DominantColorPlaceholder
    'width' => 20,
    'quality' => 60,
    'format' => 'jpg',
],
```

Enable per collection with `->withResponsiveImages()` or per conversion. Widths never exceed the source. The `placeholder` block is independent: placeholders can be stored even when responsive generation is off, as long as a responsive target is generated.

## Processing state

- `generated_conversions`: per-conversion flag. Key presence means the conversion was attempted; `true` means the file exists.
- No aggregate status is stored. `ProcessingReportService::report()` derives a `MediaProcessingStatus` enum from the flags when needed.
- Exception details live in the queue's `failed_jobs` table, not on the media row.
- `MediaProcessingFailed` is dispatched when a conversion fails or a planned set completes with a false flag.

## Queue modes

Conversions are queued by default (`media.queue.conversions_by_default`). A conversion can override this with `queued()`, `nonQueued()` (inline during the request), or `deferred()` (after the response through Laravel `defer()`; no retry). `FileAdder::onQueue('name')` forces queued processing for definitions without an explicit mode and selects the queue.

## Artisan commands

```bash
php artisan media:cleanup            # dry-run orphan report
php artisan media:cleanup --force    # delete listed orphans
php artisan media:reprocess --id=01H... --conversion=thumb
php artisan media:regenerate --force # delete old conversion files, reset flags, regenerate
php artisan media:reprocess --collection=avatars --queued
```

## Recipes

### Avatar (single public file)

```php
$this->addMediaCollection('avatars')
    ->singleFile()
    ->visibility('public')
    ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);

$this->addMediaConversion('thumb')->width(320)->height(320)->fit('cover');
```

```php
$user->addMedia($file)->toMediaCollection('avatars');
$avatarUrl = $user->getFirstMediaUrl('avatars', 'thumb');
```

### Gallery with responsive images

```php
$this->addMediaCollection('gallery')->withResponsiveImages();
$model->addMedia($file)->withCustomProperties(['alt' => $alt])->toMediaCollection('gallery');
$media = $model->getFirstMedia('gallery');
$srcset = $media instanceof \Modules\Media\Models\Media
    ? resolve(\Modules\Media\Services\MediaPresentationService::class)->srcset($media)
    : null;
```

### Documents

```php
$this->addMediaCollection('documents')->acceptsExtensions(['pdf', 'csv', 'md']);
$model->addMediaFromRequest('file')->toMediaCollection('documents');
$downloadUrl = $model->getFirstMedia('documents')?->signedUrl(30);
```

Non-image files are stored and served but get no derivatives (no PDF thumbnails, video posters, or waveforms).
