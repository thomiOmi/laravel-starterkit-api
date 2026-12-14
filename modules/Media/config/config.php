<?php

declare(strict_types=1);

use Modules\Media\Conversions\ImageGenerators\RasterImageGenerator;
use Modules\Media\Conversions\WidthCalculator\FixedWidthCalculator;
use Modules\Media\Jobs\GenerateConversionJob;
use Modules\Media\Jobs\GenerateResponsiveImagesJob;
use Modules\Media\Observers\MediaObserver;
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
    | Storage disks
    |--------------------------------------------------------------------------
    |
    | "disk" receives public uploads and "private_disk" receives everything
    | else, so private files are never reachable by direct URL. A collection
    | or a single upload may override the disk; these are the fallbacks.
    | "conversions_disk_name" stores derivatives elsewhere (null keeps them
    | on the original's disk).
    |
    */
    'disk' => 'public',
    'private_disk' => 'local',
    'conversions_disk_name' => env('MEDIA_CONVERSIONS_DISK'),

    /*
    |--------------------------------------------------------------------------
    | Upload size limits
    |--------------------------------------------------------------------------
    |
    | Values are in BYTES, matching filesize() and Storage::size(). The HTTP
    | validation rule converts them to kilobytes for Laravel's "max" rule.
    | "max_file_size_by_type" is keyed by MediaType value; a type without an
    | entry (including "other") falls back to "max_file_size". PHP's
    | upload_max_filesize, post_max_size, and web server body limits still
    | apply and can be lower.
    |
    */
    'max_file_size' => 1024 * 1024 * 10,
    'max_file_size_by_type' => [
        'document' => 10 * 1024 * 1024,
        'audio' => 20 * 1024 * 1024,
        'video' => 50 * 1024 * 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed extensions
    |--------------------------------------------------------------------------
    |
    | Restricts the final file extension globally. Null disables the
    | allowlist and defers to collection rules plus the disallowed list.
    |
    */
    'allowed_extensions' => null,

    /*
    |--------------------------------------------------------------------------
    | Disallowed extensions
    |--------------------------------------------------------------------------
    |
    | Every extension segment of a file name is checked against this list,
    | so shell.php.jpg is rejected even though its final extension is
    | allowed. Matching is case-insensitive. Referenced from the static
    | default so config and code cannot drift.
    |
    */
    'disallowed_extensions' => FileTypeRegistry::DEFAULT_DISALLOWED_EXTENSIONS,

    /*
    |--------------------------------------------------------------------------
    | Image dimension limits
    |--------------------------------------------------------------------------
    |
    | Images whose probed dimensions exceed these limits are rejected before
    | the GD/Imagick pipeline allocates memory (decompression-bomb
    | protection). Width and height are in PIXELS; pixel count caps
    | width x height regardless of shape.
    |
    */
    'image' => [
        'max_width' => 8000,
        'max_height' => 8000,
        'max_pixels' => 25000000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Animated image scan budget
    |--------------------------------------------------------------------------
    |
    | Animation detection scans at most this many BYTES of a file. Keep it at
    | least as large as the image upload limit, otherwise a large animated
    | GIF can be classified as static and lose its animation.
    |
    */
    'animated_scan_bytes' => 2 * 1024 * 1024,

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Conversions are queued by default. Set "queue_conversions_by_default"
    | to false to run them during the request, or use per-conversion
    | queued()/nonQueued()/deferred() definitions. An empty connection or
    | queue name uses the application default. An explicit per-upload queue
    | name (FileAdder::onQueue) overrides the queue for that upload.
    |
    */
    'queue_conversions_by_default' => env('QUEUE_CONVERSIONS_BY_DEFAULT', true),
    'queue_connection_name' => env('MEDIA_QUEUE_CONNECTION', ''),
    'queue_name' => env('MEDIA_QUEUE_NAME', ''),
    'queue_conversions_after_database_commit' => env('QUEUE_CONVERSIONS_AFTER_DB_COMMIT', true),

    /*
    |--------------------------------------------------------------------------
    | Image generators
    |--------------------------------------------------------------------------
    |
    | Generators that extract a decodable still image from a media file
    | before conversion. Only the raster generator ships today; PDF, SVG,
    | and video generators can be added here later without engine changes.
    |
    */
    'image_generators' => [RasterImageGenerator::class],

    /*
    |--------------------------------------------------------------------------
    | Media model observer and jobs
    |--------------------------------------------------------------------------
    |
    | "media_observer" handles media model events (file cleanup after delete).
    | Custom observers must expose the same lifecycle methods as MediaObserver.
    | "jobs" lets you substitute the queued classes; custom jobs must implement
    | the matching contract (GeneratesConversion / GeneratesResponsiveImages)
    | and accept the same constructor arguments as the defaults.
    |
    */
    'media_observer' => MediaObserver::class,
    'jobs' => [
        'generate_conversion' => GenerateConversionJob::class,
        'generate_responsive_images' => GenerateResponsiveImagesJob::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Path generator
    |--------------------------------------------------------------------------
    |
    | Determines a media file's path. It owns the original path plus the
    | derivative directories (eager conversions, derived cache, responsive
    | images). Swap it for a custom MediaPathGenerator implementation.
    |
    */
    'path_generator' => DefaultPathGenerator::class,

    /*
    |--------------------------------------------------------------------------
    | Custom path generators
    |--------------------------------------------------------------------------
    |
    | Per-model overrides keyed by model class OR by morph alias (when a
    | morph map is configured) exactly as stored in media.model_type:
    |
    |   'custom_path_generators' => [
    |       Model::class => PathGenerator::class,
    |       'model_morph_alias' => PathGenerator::class,
    |   ],
    |
    | Models without an entry use "path_generator" above.
    |
    */
    'custom_path_generators' => [
        // User::class => CustomPathGenerator::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage prefix
    |--------------------------------------------------------------------------
    |
    | Prefix prepended to every stored media path (originals, eager
    | conversions and derived on-demand conversions). Resolved through the
    | MediaPrefix strategy. Empty by default.
    |
    */
    'prefix' => env('MEDIA_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | File namer
    |--------------------------------------------------------------------------
    |
    | Names original, conversion, and responsive image files. Swap it for a
    | custom MediaFileNamer implementation to control naming globally.
    |
    */
    'file_namer' => DefaultFileNamer::class,

    /*
    |--------------------------------------------------------------------------
    | URL generator
    |--------------------------------------------------------------------------
    |
    | Builds public, temporary, and conversion URLs. Swap it for a custom
    | MediaUrlGenerator implementation (for example a CDN-aware one).
    |
    */
    'url_generator' => DefaultUrlGenerator::class,

    /*
    |--------------------------------------------------------------------------
    | URL options
    |--------------------------------------------------------------------------
    |
    | "version_urls" appends ?v={updated_at timestamp} for cache busting.
    | "temporary_url_default_lifetime" is the default signed-url lifetime in
    | MINUTES when the caller passes no TTL.
    |
    */
    'version_urls' => false,
    'temporary_url_default_lifetime' => env('MEDIA_TEMPORARY_URL_DEFAULT_LIFETIME', 10),

    /*
    |--------------------------------------------------------------------------
    | File remover
    |--------------------------------------------------------------------------
    |
    | Strategy for removing media files and derivative directories.
    |
    */
    'file_remover' => DefaultFileRemover::class,

    /*
    |--------------------------------------------------------------------------
    | Media downloader
    |--------------------------------------------------------------------------
    |
    | Fetches remote files for addMediaFromUrl. Swap it for a custom
    | MediaDownloader implementation, e.g. when the URL sits behind a
    | firewall. SSL verification is on by default; disable it only locally.
    | "downloader_timeout" is in SECONDS. Only https is fetched unless
    | "downloader_allow_http" is enabled.
    |
    */
    'media_downloader' => DefaultDownloader::class,
    'media_downloader_ssl' => true,
    'downloader_timeout' => 10,
    'downloader_allow_http' => false,

    /*
    |--------------------------------------------------------------------------
    | Malware scanner
    |--------------------------------------------------------------------------
    |
    | Hook inspected on every upload before anything is stored. The default
    | is a no-op; implement MediaScanner to wire ClamAV or another engine.
    | No env override on purpose: swapping scanners is a code decision.
    |
    */
    'scanner' => NullScanner::class,

    /*
    |--------------------------------------------------------------------------
    | Responsive images
    |--------------------------------------------------------------------------
    |
    | Target widths are in PIXELS and only apply to collections or
    | conversions opted in via withResponsiveImages(). Widths larger than
    | the source are skipped: images are never upscaled. The width
    | calculator decides the ladder; FixedWidthCalculator reads the list.
    |
    */
    'responsive' => [
        'widths' => [320, 640, 1024, 1600],
        'width_calculator' => FixedWidthCalculator::class,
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
    */
    'placeholder' => [
        'enabled' => env('MEDIA_PLACEHOLDER_ENABLED', false),
        'generator' => BlurredPlaceholder::class,
        'width' => 20,
        'quality' => 60,
        'format' => 'jpg',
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
