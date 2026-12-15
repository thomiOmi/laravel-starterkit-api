<?php

declare(strict_types=1);

namespace Modules\Media\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Actions\ReprocessMediaAction;
use Modules\Media\Models\Media;
use Throwable;

#[Signature('media:regenerate {--id= : ULID of a single media to regenerate} {--collection= : Only regenerate media in this collection} {--conversion= : Only regenerate a single named conversion} {--queued : Dispatch as queued jobs instead of sync} {--force : Delete existing conversion files and reset flags before regenerating}')]
#[Description('Regenerate media conversions, optionally deleting stale conversion files first')]
final class MediaRegenerateCommand extends Command
{
    public function handle(ReprocessMediaAction $reprocess): int
    {
        $mediaId = $this->option('id');
        $collection = $this->option('collection');
        $queued = (bool) $this->option('queued');
        $force = (bool) $this->option('force');

        $query = Media::query()->where('mime_type', 'like', 'image/%');

        if (is_string($mediaId) && $mediaId !== '') {
            $query->where('id', $mediaId);
        }

        if (is_string($collection) && $collection !== '') {
            $query->where('collection_name', $collection);
        }

        $conversionName = $this->option('conversion');
        $conversionName = is_string($conversionName) && $conversionName !== '' ? $conversionName : null;

        if ($conversionName !== null && $queued) {
            $this->warn('--conversion is ignored when --queued is used; the jobs regenerate everything.');
            $conversionName = null;
        }

        $count = 0;
        $failed = 0;

        foreach ($query->cursor() as $media) {
            try {
                if ($force) {
                    Storage::disk($media->conversions_disk ?? $media->disk)
                        ->deleteDirectory($media->getConversionsDirectory());
                    $media->forceFill(['generated_conversions' => []])->save();
                }

                $reprocess->handle($media, $queued, $conversionName);
                $count++;
                $this->line(sprintf('Regenerated %s (%s)', $media->id, $media->collection_name));
            } catch (Throwable $exception) {
                $failed++;
                $this->warn(sprintf('Failed %s: %s', $media->id, $exception->getMessage()));
            }
        }

        $this->info(sprintf('Regenerated %d media item(s), %d failed.', $count, $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
