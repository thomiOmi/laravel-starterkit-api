<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Modules\Media\Enums\MediaProcessingStatus;
use Modules\Media\Models\Media;

/**
 * Derives the processing state of a media item from its stored flags.
 *
 * Nothing is persisted here. The generated-conversions flags are the single
 * source of truth, and the queue's failed_jobs table owns exception details.
 */
final readonly class ProcessingReportService
{
    /**
     * Report the processing state of one media item.
     *
     * A flag key exists only after its conversion was attempted. A complete
     * set without a false flag means success. A complete set with a false
     * flag means failure. Anything else is still in progress, or pending when
     * nothing was attempted yet.
     *
     * @param array<int, string> $plannedNames Conversion names planned for this media.
     *
     * @return array{status: MediaProcessingStatus, failed: list<string>} Derived status and failed names.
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

        $status = match (true) {
            ! $complete    => $flags === [] ? MediaProcessingStatus::Pending : MediaProcessingStatus::Processing,
            $failed !== [] => MediaProcessingStatus::Failed,
            default        => MediaProcessingStatus::Processed,
        };

        return ['status' => $status, 'failed' => $failed];
    }
}
