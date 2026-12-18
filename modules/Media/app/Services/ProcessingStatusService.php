<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Modules\Media\Models\Media;

/**
 * Derives the processing state of a media item from its stored flags.
 *
 * Nothing is persisted here. The generated-conversions flags are the single
 * source of truth, and the queue's failed_jobs table owns exception details.
 */
final readonly class ProcessingStatusService
{
    /**
     * Report the processing state of one media item.
     *
     * A flag key exists only after its conversion was attempted. A complete
     * set without a false flag means success. A complete set with a false
     * flag means failure. Anything else is still in progress.
     *
     * @param  array<int, string>  $plannedNames  Conversion names planned for this media.
     * @return array{complete: bool, failed: list<string>} Completion and the failed names.
     */
    public function report(Media $media, array $plannedNames): array
    {
        $flags = is_array($media->generated_conversions) ? $media->generated_conversions : [];
        $failed = [];
        $complete = true;

        foreach ($plannedNames as $plannedName) {
            if (! array_key_exists($plannedName, $flags)) {
                $complete = false;

                continue;
            }

            if (! (bool) $flags[$plannedName]) {
                $failed[] = $plannedName;
            }
        }

        return ['complete' => $complete, 'failed' => $failed];
    }
}
