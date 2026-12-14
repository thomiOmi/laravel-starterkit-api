<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Conversions\Conversion;
use Modules\Media\Conversions\WidthCalculator\FixedWidthCalculator;
use Modules\Media\Conversions\WidthCalculator\WidthCalculator;
use Modules\Media\Events\ResponsiveImagesGenerated;
use Modules\Media\Models\Media;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\StorageOptions;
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
     * @return array<int, array{path: string, size: int|null, placeholder?: string}>
     */
    public function handle(Media $media, ?Conversion $conversion = null): array
    {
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

                if (is_string($placeholder)) {
                    $entry['placeholder'] = $placeholder;
                }

                $results[$width] = $entry;
            } catch (Throwable $throwable) {
                $this->reportFailure($media, (string) $width, $throwable);

                continue;
            }
        }

        if ($results !== []) {
            $key = $conversion instanceof Conversion ? $conversion->name : 'original';
            $all = is_array($media->responsive_images) ? $media->responsive_images : [];
            $all[$key] = $results;
            $media->responsive_images = $all;
            $media->save();

            event(new ResponsiveImagesGenerated($media));
        }

        return $results;
    }

    private function widthCalculator(): WidthCalculator
    {
        $configured = config()->string('media.responsive.width_calculator', FixedWidthCalculator::class);

        if (is_a($configured, WidthCalculator::class, true)) {
            $calculator = resolve($configured);

            if ($calculator instanceof WidthCalculator) {
                return $calculator;
            }
        }

        return new FixedWidthCalculator;
    }

    private function tinyPlaceholder(string $sourcePath, string $sourceDisk): ?string
    {
        if (! config()->boolean('media.responsive.use_tiny_placeholders', false)) {
            return null;
        }

        try {
            return Image::fromStorage($sourcePath, $sourceDisk)
                ->scale(width: 20)
                ->blur(5)
                ->toJpg()
                ->quality(60)
                ->toDataUri();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{path: string, size: int|null}
     */
    private function generateOne(Media $media, string $sourceDisk, string $conversionDisk, string $path, int $width, ?Conversion $conversion): array
    {
        $width = max(1, $width);
        $format = $conversion instanceof Conversion
            ? $this->formatFromExtension(pathinfo($path, PATHINFO_EXTENSION))
            : $this->responsiveFormat($media);

        $image = Image::fromStorage($path, $sourceDisk)->orient()->scale(width: $width)->toFormat($format)->quality(80);

        $fileName = $width.'-'.resolve(MediaFileNamer::class)->responsiveFileName($media->file_name);
        $directory = $conversion instanceof Conversion
            ? $media->getResponsiveImagesDirectory().'/'.$conversion->name
            : $media->getResponsiveImagesDirectory();

        $image->storeAs($directory, $fileName, $conversionDisk, StorageOptions::forVisibility($media->visibility->value));

        $responsivePath = $directory.'/'.$fileName;

        try {
            $size = (int) Storage::disk($conversionDisk)->size($responsivePath);
        } catch (Throwable) {
            $size = null;
        }

        return ['path' => $responsivePath, 'size' => $size];
    }

    private function formatFromExtension(string $extension): string
    {
        return match (strtolower($extension)) {
            'jpg', 'jpeg' => 'jpg',
            'png' => 'png',
            'webp' => 'webp',
            'gif' => 'gif',
            'avif' => 'avif',
            default => 'webp',
        };
    }

    /**
     * Keep a failed sibling visible without failing the whole conversion job.
     *
     * Responsive siblings are optional, and ConversionGenerator already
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
        $extension = strtolower(pathinfo($media->original_name ?? $media->file_name, PATHINFO_EXTENSION));

        if ($extension === 'jpeg') {
            return 'jpg';
        }

        if (in_array($extension, ['jpg', 'png', 'webp'], true)) {
            return $extension;
        }

        return 'webp';
    }
}
