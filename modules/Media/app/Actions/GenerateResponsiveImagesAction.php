<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Events\ResponsiveImagesGenerated;
use Modules\Media\Models\Media;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\StorageOptions;
use Throwable;

/**
 * Generate width-capped responsive siblings for an image media item.
 *
 * Widths come from the media.responsive.widths config; anything larger
 * than the original file is skipped so images are never upscaled.
 * Results are persisted on the media responsive_images JSON as
 * {width: {path, size}}; URLs are built on read via Media::getSrcset().
 */
final readonly class GenerateResponsiveImagesAction
{
    /**
     * @return array<int, array{path: string, size: int|null}>
     */
    public function handle(Media $media): array
    {
        if (! str_starts_with($media->mime_type, 'image/')) {
            return [];
        }

        $path = $media->getPath();

        if (! is_string($path)) {
            return [];
        }

        $sourceDisk = $media->disk;
        $conversionDisk = $media->conversions_disk ?? $media->disk;

        try {
            $sourceWidth = Image::fromStorage($path, $sourceDisk)->width();
        } catch (Throwable $throwable) {
            $this->reportFailure($media, 'source', $throwable);

            return [];
        }

        $widths = $this->targetWidths($sourceWidth);

        if ($widths === []) {
            return [];
        }

        $results = [];

        foreach ($widths as $width) {
            try {
                $results[$width] = $this->generateOne($media, $sourceDisk, $conversionDisk, $path, $width);
            } catch (Throwable $throwable) {
                $this->reportFailure($media, (string) $width, $throwable);

                continue;
            }
        }

        if ($results !== []) {
            $media->responsive_images = $results;
            $media->save();

            event(new ResponsiveImagesGenerated($media));
        }

        return $results;
    }

    /**
     * @return array<int, int>
     */
    private function targetWidths(int $sourceWidth): array
    {
        $widths = [];

        foreach (config()->array('media.responsive.widths', []) as $width) {
            if (is_int($width) && $width > 0 && $width <= $sourceWidth) {
                $widths[] = $width;
            }
        }

        $widths = array_values(array_unique($widths));
        sort($widths);

        return $widths;
    }

    /**
     * @return array{path: string, size: int|null}
     */
    private function generateOne(Media $media, string $sourceDisk, string $conversionDisk, string $path, int $width): array
    {
        $width = max(1, $width);
        $format = $this->responsiveFormat($media);

        $image = Image::fromStorage($path, $sourceDisk)->orient()->scale(width: $width)->toFormat($format)->quality(80);

        $fileName = $width.'-'.resolve(MediaFileNamer::class)->responsiveFileName($media->file_name);
        $directory = $media->getResponsiveImagesDirectory();

        $image->storeAs($directory, $fileName, $conversionDisk, StorageOptions::forVisibility($media->visibility->value));

        $responsivePath = $directory.'/'.$fileName;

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
