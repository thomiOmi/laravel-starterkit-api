<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Illuminate\Support\Facades\DB;
use Modules\Media\Enums\MediaProcessingStatus;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Models\Media;

/**
 * Owns the processing state recorded on a media row.
 *
 * Keeps the JSON flag initialization and the aggregate status recomputation
 * out of the conversion engine.
 */
final readonly class ProcessingStatusService
{
    /**
     * Ensure the generated-conversions column holds a JSON object.
     *
     * Atomic JSON path updates require a non-null object to add keys to;
     * the keys themselves are only created when a conversion is attempted,
     * so key presence means "attempted" for status aggregation. An empty
     * PHP array is stored as a JSON array, which JSON path updates cannot
     * extend, so it is rewritten as an object.
     */
    public function initializeFlags(Media $media): void
    {
        if (! is_array($media->generated_conversions) || $media->generated_conversions === []) {
            DB::table($media->getTable())
                ->where('id', $media->getKey())
                ->update(['generated_conversions' => '{}']);
            $media->refresh();
        }
    }

    /**
     * Recompute the aggregate processing status from conversion flags.
     *
     * Terminal states are reached only when every planned conversion has a
     * flag and (when responsive work is awaited) responsive generation has
     * signalled completion. Responsive failures alone never fail the media.
     *
     * @param  array<int, string>  $plannedNames
     */
    public function refreshStatus(Media $media, array $plannedNames, bool $awaitResponsive = false, bool $responsiveCompleted = false, bool $started = false): void
    {
        $fresh = Media::query()->find($media->id);

        if ($fresh === null) {
            $media->setAttribute('processing_status', MediaProcessingStatus::Failed);

            return;
        }

        $flags = is_array($fresh->generated_conversions) ? $fresh->generated_conversions : [];
        $allFlagged = true;

        foreach ($plannedNames as $plannedName) {
            if (! array_key_exists($plannedName, $flags)) {
                $allFlagged = false;
                break;
            }
        }

        if ($allFlagged && (! $awaitResponsive || $responsiveCompleted)) {
            $failed = [];

            foreach ($plannedNames as $plannedName) {
                if (! (bool) ($flags[$plannedName] ?? false)) {
                    $failed[] = $plannedName;
                }
            }

            if ($failed !== []) {
                if ($fresh->processing_status !== MediaProcessingStatus::Failed) {
                    $reason = 'Conversion failed: '.implode(', ', $failed);
                    $fresh->markProcessingFailed($reason);
                    event(new MediaProcessingFailed($fresh, $reason));
                }
            } else {
                $fresh->markProcessed();
            }

            $media->refresh();

            return;
        }

        if ($started && $fresh->processing_status !== MediaProcessingStatus::Processing) {
            $fresh->markProcessing();
            $media->refresh();
        }
    }
}
