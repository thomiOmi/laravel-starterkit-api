<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Interfaces\ImageInterface;
use Modules\Media\Enums\ImageFormat;
use Modules\Media\Events\ResponsiveImagesGenerated;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Conversions\WidthCalculator\WidthCalculator;
use Modules\Media\Support\Image\MediaImageFactory;
use Modules\Media\Support\MediaManager;
use Modules\Media\Support\StorageOptions;
use RuntimeException;
use Throwable;

/**
 * Generate width-capped responsive siblings for an image media item.
 *
 * Widths come from the configured WidthCalculator and never exceed the
 * source width. Results are persisted under the conversion key ('original'
 * or the conversion name) in the responsive_images JSON as
 * {width: {path, size, placeholder?}}. URLs are built on read by
 * MediaPresentationService::srcset() / responsiveUrls().
 */
final readonly class GenerateResponsiveImagesAction
{
    /**
     * @return array<int, array{path: string, size: int|null, placeholder?: string, color?: string}>
     */
    public function handle(Media $media, ?Conversion $conversion = null): array
    {
        $version = (string) $media->file_name;

        if (! str_starts_with($media->mime_type, 'image/')) {
            return [];
        }

        $sourcePath = $conversion instanceof Conversion ? $media->conversionPath($conversion->name) : $media->getPath();

        if (! is_string($sourcePath)) {
            return [];
        }

        $sourceDisk = $conversion instanceof Conversion ? $media->getConversionsDisk() : $media->disk;
        $conversionDisk = $media->getConversionsDisk();

        try {
            // Decode the source once: every width clones the decoded image
            // instead of reading and decoding the file again.
            $sourceBytes = Storage::disk($sourceDisk)->get($sourcePath);
            throw_unless(is_string($sourceBytes), RuntimeException::class, 'Media source could not be read.');
            $decodeAnimation = $conversion instanceof Conversion && $conversion->allowAnimated;
            $source = MediaImageFactory::make(decodeAnimation: $decodeAnimation)
                ->decodeBinary($sourceBytes)
                ->orient();
            $sourceWidth = $source->width();
            $sourceHeight = $source->height();
        } catch (Throwable $throwable) {
            $this->reportFailure($media, 'source', $throwable);

            return [];
        }

        $widths = $this->widthCalculator()->calculate($sourceWidth, $sourceHeight, $media->size);

        if ($widths === []) {
            return [];
        }

        $placeholder = $this->tinyPlaceholder($sourcePath, $sourceDisk);

        $results = [];

        foreach ($widths as $width) {
            try {
                $entry = $this->generateOne($media, $source, $sourcePath, $conversionDisk, $width, $conversion);

                if (is_array($placeholder)) {
                    $entry = array_merge($entry, $placeholder);
                }

                $results[$width] = $entry;
            } catch (Throwable $throwable) {
                $this->reportFailure($media, (string) $width, $throwable);

                continue;
            }
        }

        if ($results !== []) {
            $key = $conversion instanceof Conversion ? $conversion->name : 'original';
            // Lock the row around the read-merge-write: parallel responsive
            // jobs for the same media would otherwise overwrite each other's
            // entries between the read and the save.
            $fresh = DB::transaction(function () use ($media, $key, $results, $version): ?Media {
                $locked = Media::query()->whereKey($media->getKey())->lockForUpdate()->first();

                if (! $locked instanceof Media || $locked->file_name !== $version) {
                    return null;
                }

                $all = is_array($locked->responsive_images) ? $locked->responsive_images : [];
                $all[$key] = $results;
                $locked->responsive_images = $all;
                $locked->save();

                return $locked;
            });

            if (! $fresh instanceof Media) {
                // Files are named after the old file_name, so they cannot
                // belong to the replacement; remove them instead of leaving
                // orphans behind.
                foreach ($results as $entry) {
                    Storage::disk($conversionDisk)->delete($entry['path']);
                }

                Log::info('Responsive images skipped: media was replaced.', ['media_id' => $media->id]);

                return $results;
            }

            event(new ResponsiveImagesGenerated($fresh));
        }

        return $results;
    }

    private function widthCalculator(): WidthCalculator
    {
        return resolve(MediaManager::class)->widthCalculator();
    }

    /**
     * @return array{placeholder?: string, color?: string}|null
     */
    private function tinyPlaceholder(string $sourcePath, string $sourceDisk): ?array
    {
        if (! config()->boolean('media.placeholder.enabled', false)) {
            return null;
        }

        return resolve(MediaManager::class)->placeholderGenerator()->generate($sourcePath, $sourceDisk);
    }

    /**
     * @return array{path: string, size: int|null}
     */
    private function generateOne(Media $media, ImageInterface $source, string $sourcePath, string $conversionDisk, int $width, ?Conversion $conversion): array
    {
        $width = max(1, $width);
        $format = $conversion instanceof Conversion
            ? (ImageFormat::fromExtension(pathinfo($sourcePath, PATHINFO_EXTENSION)) ?? $conversion->format)
            : $this->responsiveImageFormat($media);

        // Per-conversion siblings follow the conversion's own format and
        // quality; originals keep the historical quality default.
        $quality = $conversion instanceof Conversion ? $conversion->quality : 80;
        $quality = min(100, max(1, $quality));

        // The clone copies the already decoded pixels, so scaling never
        // decodes the source file again.
        $variant = clone $source;
        $variant = $variant->scaleDown(width: $width);

        $encoded = $variant->encodeUsingFormat($format->interventionFormat(), quality: $quality);

        $fileName = pathinfo(resolve(MediaManager::class)->fileNamer()->responsiveFileName($media->file_name, $width), PATHINFO_FILENAME).'.'.$format->encoderName();
        $directory = $conversion instanceof Conversion
            ? $media->getResponsiveImagesDirectory().'/'.$conversion->name
            : $media->getResponsiveImagesDirectory();
        $responsivePath = $directory.'/'.$fileName;
        $stored = Storage::disk($conversionDisk)->put($responsivePath, $encoded->toString(), StorageOptions::forVisibility($media->visibility->value));
        throw_if($stored === false, RuntimeException::class, __('validation.media_store_failed'));

        try {
            $size = (int) Storage::disk($conversionDisk)->size($responsivePath);
        } catch (Throwable) {
            $size = null;
        }

        return ['path' => $responsivePath, 'size' => $size];
    }

    /**
     * Keep a failed sibling visible without failing the whole conversion job.
     *
     * Responsive siblings are optional, and ConversionService already
     * logs and skips failed named conversions, so matching that behavior
     * avoids turning a partial image failure into a failed media record.
     */
    private function reportFailure(Media $media, string $conversion, Throwable $throwable): void
    {
        Log::warning('Media responsive image generation failed.', [
            'media_id'   => $media->id,
            'conversion' => $conversion,
            'error'      => $throwable->getMessage(),
        ]);
    }

    private function responsiveImageFormat(Media $media): ImageFormat
    {
        $format = ImageFormat::fromExtension(pathinfo($media->original_name ?? $media->file_name, PATHINFO_EXTENSION));

        // Responsive siblings stay on jpg/png/webp; other sources use webp.
        if ($format instanceof ImageFormat && in_array($format, [ImageFormat::Jpeg, ImageFormat::Png, ImageFormat::Webp], true)) {
            return $format;
        }

        return ImageFormat::Webp;
    }
}
