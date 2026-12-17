<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Modules\Media\Enums\ImageFormat;
use Modules\Media\Events\ResponsiveImagesGenerated;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Conversions\WidthCalculator\FixedWidthCalculator;
use Modules\Media\Support\Conversions\WidthCalculator\WidthCalculator;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\Placeholders\BlurredPlaceholder;
use Modules\Media\Support\Placeholders\TinyPlaceholderGenerator;
use Modules\Media\Support\StorageOptions;
use RuntimeException;
use Throwable;

/**
 * Generate width-capped responsive siblings for an image media item.
 *
 * Widths come from the configured WidthCalculator and never exceed the
 * source width. Results are persisted under the conversion key ('original'
 * or the conversion name) in the responsive_images JSON as
 * {width: {path, size, placeholder?}}; URLs are built on read via
 * Media::getSrcset() / Media::getResponsiveImageUrls().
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

        $sourceDisk = $conversion instanceof Conversion ? ($media->conversions_disk ?? $media->disk) : $media->disk;
        $conversionDisk = $media->conversions_disk ?? $media->disk;

        try {
            $source = Image::fromStorage($sourcePath, $sourceDisk);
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
                $entry = $this->generateOne($media, $sourceDisk, $conversionDisk, $sourcePath, $width, $conversion);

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
        $configured = config()->string('media.responsive.width_calculator', FixedWidthCalculator::class);

        throw_unless(is_a($configured, WidthCalculator::class, true), InvalidArgumentException::class, "Invalid media width calculator class [{$configured}] configured for [media.responsive.width_calculator].");

        $calculator = resolve($configured);

        throw_unless($calculator instanceof WidthCalculator, InvalidArgumentException::class, "Invalid media width calculator class [{$configured}] configured for [media.responsive.width_calculator].");

        return $calculator;
    }

    /**
     * @return array{placeholder?: string, color?: string}|null
     */
    private function tinyPlaceholder(string $sourcePath, string $sourceDisk): ?array
    {
        if (! config()->boolean('media.placeholder.enabled', false)) {
            return null;
        }

        $configured = config()->string('media.placeholder.generator', BlurredPlaceholder::class);

        throw_unless(is_a($configured, TinyPlaceholderGenerator::class, true), InvalidArgumentException::class, "Invalid media placeholder generator class [{$configured}] configured for [media.placeholder.generator].");

        $generator = resolve($configured);

        throw_unless($generator instanceof TinyPlaceholderGenerator, InvalidArgumentException::class, "Invalid media placeholder generator class [{$configured}] configured for [media.placeholder.generator].");

        return $generator->generate($sourcePath, $sourceDisk);
    }

    /**
     * @return array{path: string, size: int|null}
     */
    private function generateOne(Media $media, string $sourceDisk, string $conversionDisk, string $path, int $width, ?Conversion $conversion): array
    {
        $width = max(1, $width);
        $format = $conversion instanceof Conversion
            ? (ImageFormat::fromExtension(pathinfo($path, PATHINFO_EXTENSION)) ?? $conversion->format)->encoderName()
            : $this->responsiveFormat($media);

        // Per-conversion siblings follow the conversion's own format and
        // quality; originals keep the historical quality default.
        $quality = $conversion instanceof Conversion ? $conversion->quality : 80;
        $quality = min(100, max(1, $quality));

        $image = Image::fromStorage($path, $sourceDisk)->orient()->scale(width: $width)->toFormat($format)->quality($quality);

        $fileName = pathinfo(resolve(MediaFileNamer::class)->responsiveFileName($media->file_name, $width), PATHINFO_FILENAME).'.'.$format;
        $directory = $conversion instanceof Conversion
            ? $media->getResponsiveImagesDirectory().'/'.$conversion->name
            : $media->getResponsiveImagesDirectory();

        $responsivePath = $image->storeAs($directory, $fileName, $conversionDisk, StorageOptions::forVisibility($media->visibility->value));
        throw_if($responsivePath === false, RuntimeException::class, __('validation.media_store_failed'));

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
            'media_id' => $media->id,
            'conversion' => $conversion,
            'error' => $throwable->getMessage(),
        ]);
    }

    private function responsiveFormat(Media $media): string
    {
        $format = ImageFormat::fromExtension(pathinfo($media->original_name ?? $media->file_name, PATHINFO_EXTENSION));

        // Responsive siblings stay on jpg/png/webp; other sources use webp.
        if ($format instanceof ImageFormat && in_array($format, [ImageFormat::Jpeg, ImageFormat::Png, ImageFormat::Webp], true)) {
            return $format->encoderName();
        }

        return ImageFormat::Webp->encoderName();
    }
}
