<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Media\Models\Media;

/**
 * Reorder media within a collection for a given model.
 *
 * The given ids are renumbered from one in their listed order; media that
 * were not sent follow afterwards, keeping their previous relative order, so
 * every collection always ends up with a unique 1..n sequence.
 */
final readonly class ReorderMediaAction
{
    /**
     * @param  array<int, string>  $orderedIds  Ordered list of media ULIDs.
     *
     * @throws InvalidArgumentException When an id is duplicated, missing, or
     *                                  belongs to another collection or model.
     */
    public function handle(Model $model, string $collection, array $orderedIds): void
    {
        if ($orderedIds === []) {
            return;
        }

        if (count($orderedIds) !== count(array_unique($orderedIds))) {
            throw new InvalidArgumentException(__('validation.media_unavailable'));
        }

        DB::transaction(function () use ($model, $collection, $orderedIds): void {
            $rows = Media::query()
                ->where('model_type', $model->getMorphClass())
                ->where('model_id', $model->getKey())
                ->where('collection_name', $collection)
                ->orderBy('order_column')
                ->oldest()
                ->lockForUpdate()
                ->pluck('id');

            $existingIds = [];

            foreach ($rows as $id) {
                if (is_string($id)) {
                    $existingIds[] = $id;
                }
            }

            $existingSet = array_flip($existingIds);

            foreach ($orderedIds as $id) {
                if (! isset($existingSet[$id])) {
                    throw new InvalidArgumentException(__('validation.media_unavailable'));
                }
            }

            $remaining = array_values(array_diff($existingIds, $orderedIds));

            foreach ([...$orderedIds, ...$remaining] as $index => $id) {
                Media::query()->whereKey($id)->update(['order_column' => $index + 1]);
            }
        });
    }
}
