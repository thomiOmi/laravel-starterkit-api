<?php

declare(strict_types=1);

use Modules\Media\Jobs\GenerateConversionJob;
use Modules\Media\Jobs\GenerateResponsiveImagesJob;
use Modules\Media\Support\Conversions\ImageGenerators\RasterImageGenerator;
use Modules\Media\Support\Conversions\WidthCalculator\FixedWidthCalculator;
use Modules\Media\Support\Detection\FileTypeRegistry;
use Modules\Media\Support\Downloaders\DefaultDownloader;
use Modules\Media\Support\FileNamer\DefaultFileNamer;
use Modules\Media\Support\FileRemover\DefaultFileRemover;
use Modules\Media\Support\PathGenerator\DefaultPathGenerator;
use Modules\Media\Support\Placeholders\BlurredPlaceholder;
use Modules\Media\Support\Scanners\NullScanner;
use Modules\Media\Support\UrlGenerator\DefaultUrlGenerator;

return [
    'name' => 'Media',

    /*
    |--------------------------------------------------------------------------
    | Upload limits
    |--------------------------------------------------------------------------
    |
    | Values are in BYTES, matching filesize() and Storage::size(). The HTTP
    | validation rule converts them to kilobytes for Laravel's "max" rule.
    | "max_file_size_by_type" is keyed by MediaType value; a type without an
    | entry (including "other") falls back to "max_file_size". PHP's
    | upload_max_filesize, post_max_size, and web server body limits still
    | apply and can be lower.
    |
    | Images whose probed dimensions exceed the "image" limits are rejected
    | before the GD/Imagick pipeline allocates memory (decompression-bomb
    | protection). Width and height are in PIXELS; pixel count caps
    | width x height regardless of shape. Animation detection scans at most
    | "animated_scan_bytes" BYTES of a file; keep it at least as large as the
    | image upload limit, otherwise a large animated GIF can be classified as
    | static and lose its animation.
    |
    | Supported: any positive byte size; "allowed_extensions" null disables
    | the allowlist; "disallowed_extensions" rejects a segment anywhere in the
    | file name, case-insensitively.
    |
    */
    'limits' => [
        'max_file_size' => 1024 * 1024 * 10, // 10MB
        'max_file_size_by_type' => [
            'document' => 1024 * 1024 * 10, // 10MB
            'audio' => 1024 * 1024 * 20, // 20MB
            'video' => 1024 * 1024 * 50, // 50MB
        ],
        'allowed_extensions' => null,
        'disallowed_extensions' => FileTypeRegistry::DEFAULT_DISALLOWED_EXTENSIONS,
        'image' => [
            'max_width' => 8000,
            'max_height' => 8000,
            'max_pixels' => 16000000,
            'animated_scan_bytes' => 10 * 1024 * 1024, // 10MB, at least max_file_size
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | "disk" receives public uploads and "private_disk" receives everything
    | else, so private files are never reachable by direct URL. A collection
    | or a single upload may override the disk; these are the fallbacks.
    | "conversions_disk" stores derivatives elsewhere (null keeps them on the
    | original's disk). "prefix" is prepended to every stored media path.
    |
    | "path_generator" owns the original path plus the derivative directories
    | (eager conversions, derived cache, responsive images); per-model
    | overrides are keyed by model class OR by morph alias exactly as stored
    | in media.model_type. "file_namer" names original, conversion, and
    | responsive files. "file_remover" removes files and derivative
    | directories on delete.
    |
    | Supported: any disk defined in config/filesystems.php;
    | "path_generator" any MediaPathGenerator implementation;
    | "file_namer" any MediaFileNamer implementation;
    | "file_remover" any FileRemover implementation.
    |
    */
    'storage' => [
        'disk' => env('MEDIA_DISK', 'public'),
        'private_disk' => env('MEDIA_PRIVATE_DISK', 'local'),
        'conversions_disk' => env('MEDIA_CONVERSIONS_DISK'),
        'prefix' => env('MEDIA_PREFIX', ''),
        'path_generator' => DefaultPathGenerator::class,
        'custom_path_generators' => [
            // User::class => CustomPathGenerator::class,
        ],
        'file_namer' => DefaultFileNamer::class,
        'file_remover' => DefaultFileRemover::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Conversions are queued by default. Set "conversions_by_default" to false
    | to run them during the request, or use per-conversion
    | queued()/nonQueued()/deferred() definitions. An empty connection or queue
    | name uses the application default. An explicit per-upload queue name
    | (FileAdder::onQueue) overrides the queue for that upload.
    | "after_commit" dispatches after the surrounding transaction commits.
    |
    | Supported: any connection in config/queue.php.
    |
    */
    'queue' => [
        'connection' => env('MEDIA_QUEUE_CONNECTION', ''),
        'name' => env('MEDIA_QUEUE_NAME', ''),
        'conversions_by_default' => env('MEDIA_QUEUE_CONVERSIONS_BY_DEFAULT', true),
        'after_commit' => env('MEDIA_QUEUE_AFTER_COMMIT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | URLs
    |--------------------------------------------------------------------------
    |
    | "generator" builds public, temporary, and conversion URLs.
    | "versioned" appends ?v={updated_at timestamp} for cache busting.
    | "temporary_lifetime" is the default signed-url lifetime in MINUTES when
    | the caller passes no TTL.
    |
    | Supported: "generator" any MediaUrlGenerator implementation.
    |
    */
    'urls' => [
        'generator' => DefaultUrlGenerator::class,
        'versioned' => env('MEDIA_URLS_VERSIONED', false),
        'temporary_lifetime' => env('MEDIA_TEMPORARY_URL_LIFETIME', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media downloader
    |--------------------------------------------------------------------------
    |
    | Fetches remote files for addMediaFromUrl. "driver" can be swapped for a
    | custom MediaDownloader implementation, e.g. when the URL sits behind a
    | firewall. "timeout" is in SECONDS and is clamped to 1..60.
    |
    | TLS verification and https-only are fixed on purpose: an env toggle
    | here could silently disable transport security in production. Tests
    | that need plain HTTP override the config at runtime.
    |
    | Supported: any MediaDownloader implementation.
    |
    */
    'downloader' => [
        'driver' => DefaultDownloader::class,
        'ssl' => true,
        'timeout' => min(60, max(1, (int) env('MEDIA_DOWNLOADER_TIMEOUT', 10))),
        'allow_http' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Image generators
    |--------------------------------------------------------------------------
    |
    | Generators that extract a decodable still image from a media file
    | before conversion. PDF, SVG, and video generators can be added here
    | later without engine changes.
    |
    | Supported: any ImageGenerator implementation.
    |
    */
    'image_generators' => [RasterImageGenerator::class],

    /*
    |--------------------------------------------------------------------------
    | Generation jobs
    |--------------------------------------------------------------------------
    |
    | Substitutes for the queued classes. Custom jobs must implement the
    | matching contract and accept the same constructor arguments as the
    | defaults.
    |
    | Supported: "generate_conversion" any GeneratesConversion implementation;
    | "generate_responsive_images" any GeneratesResponsiveImages implementation.
    |
    */
    'jobs' => [
        'generate_conversion' => GenerateConversionJob::class,
        'generate_responsive_images' => GenerateResponsiveImagesJob::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Malware scanner
    |--------------------------------------------------------------------------
    |
    | Hook inspected on every upload before anything is stored. "driver" is any
    | MediaScanner implementation; "enabled" false skips scanning entirely.
    | Both are code decisions with no env override. The default is a no-op;
    | implement MediaScanner to wire ClamAV or another engine.
    |
    | In production a no-op or disabled scanner always fails the upload:
    | running production without malware scanning is not supported. Use
    | "enabled" only for local and testing.
    |
    | Supported: any MediaScanner implementation.
    |
    */
    'scanner' => [
        'driver' => NullScanner::class,
        'enabled' => true,
        // ClamAV daemon connection used by ClamAvScanner.
        'clamav' => [
            'host' => env('MEDIA_CLAMAV_HOST', '127.0.0.1'),
            'port' => env('MEDIA_CLAMAV_PORT', 3310),
            'timeout' => env('MEDIA_CLAMAV_TIMEOUT', 10),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Responsive images
    |--------------------------------------------------------------------------
    |
    | Target widths are in PIXELS and only apply to collections or
    | conversions opted in via withResponsiveImages(). Widths larger than
    | the source are skipped: images are never upscaled. The width
    | calculator decides the ladder.
    |
    | Supported: "generator" any WidthCalculator implementation.
    |
    */
    'responsive' => [
        'widths' => [320, 640, 1024, 1600],
        'generator' => FixedWidthCalculator::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tiny placeholders
    |--------------------------------------------------------------------------
    |
    | Low-quality image placeholders stored next to each responsive entry so
    | clients can show something while the full image loads. "generator" is
    | any TinyPlaceholderGenerator implementation; the blurred one uses
    | width/quality/format below. Independent from responsive generation:
    | enable it even when you only want placeholders for originals.
    |
    | Supported: "generator" any TinyPlaceholderGenerator implementation;
    | "format" any image format supported by the active driver.
    |
    */
    'placeholder' => [
        'enabled' => env('MEDIA_PLACEHOLDER_ENABLED', false),
        'generator' => BlurredPlaceholder::class,
        'width' => 20,
        'quality' => 60,
        'format' => 'webp',
    ],

    /*
    |--------------------------------------------------------------------------
    | Derived conversions
    |--------------------------------------------------------------------------
    |
    | On-demand modifier conversions are regenerable cache. Each media keeps at
    | most "max_files_per_media" derived files; the oldest are removed when a
    | new one is written. Expired files (30 days by default) are pruned by the
    | scheduled media:cleanup --prune-derived run.
    |
    */
    'derived' => [
        'max_files_per_media' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Remote storage headers
    |--------------------------------------------------------------------------
    |
    | Extra headers sent when uploading to a remote disk. Supported by S3:
    | CacheControl, Expires, StorageClass, ServerSideEncryption, Metadata,
    | ACL, ContentEncoding. Local disks ignore them.
    |
    */
    'remote' => [
        'extra_headers' => [
            'CacheControl' => 'max-age=604800',
        ],
    ],
];
