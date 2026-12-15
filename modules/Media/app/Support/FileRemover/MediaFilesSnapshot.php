<?php

declare(strict_types=1);

namespace Modules\Media\Support\FileRemover;

use Modules\Media\Models\Media;

/**
 * Storage targets captured while the media row still exists.
 *
 * Conversion files live under the conversions directory captured below, so
 * no per-conversion path lookup is needed after the delete commits. The
 * snapshot keeps every path together with the disk it lives on so cleanup
 * stays on the correct storage.
 */
final readonly class MediaFilesSnapshot
{
    /**
     * @param  list<array{path: string, disk: string}>  $files
     * @param  list<array{directory: string, disk: string}>  $directories
     */
    public function __construct(
        public string $mediaId,
        public array $files,
        public array $directories,
    ) {}

    public static function capture(Media $media): self
    {
        $files = [];
        $originalPath = $media->getPath();

        if (is_string($originalPath) && $originalPath !== '') {
            $files[] = ['path' => $originalPath, 'disk' => $media->disk];
        }

        $conversionDisk = $media->conversions_disk ?? $media->disk;
        $responsive = $media->responsive_images;

        if (is_array($responsive)) {
            foreach ($responsive as $entries) {
                foreach ($entries as $info) {
                    if ($info['path'] !== '') {
                        $files[] = ['path' => $info['path'], 'disk' => $conversionDisk];
                    }
                }
            }
        }

        return new self(
            $media->id,
            $files,
            [
                ['directory' => $media->getDerivedConversionsDirectory(), 'disk' => $conversionDisk],
                ['directory' => $media->getConversionsDirectory(), 'disk' => $conversionDisk],
            ],
        );
    }
}
