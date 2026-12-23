<?php

declare(strict_types=1);

namespace Modules\Media\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\Limits\FileSizeLimit;

/**
 * Applies the per-type upload limit, falling back to the global max_file_size.
 *
 * Configured limits are in bytes. The type comes from the MIME detected from
 * the file bytes, never from the client-supplied MIME or extension. The
 * failure message keeps Laravel's `validation.max.file` key and reports the
 * limit in kilobytes, the unit of the built-in `max` rule for files.
 */
final class MaxFileSizeByType implements ValidationRule
{
    /**
     * Reject files above the per-type or global byte limit.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $realPath = $value->getRealPath();
        $detected = is_string($realPath) && $realPath !== ''
            ? MediaMimeType::detect($realPath)
            : null;

        $limit = is_string($detected) && $detected !== ''
            ? FileSizeLimit::forMime($detected)
            : config()->integer('media.limits.max_file_size');

        if ($value->getSize() > $limit) {
            $fail(__('validation.max.file', [
                'attribute' => $attribute,
                'max'       => intdiv($limit, 1024),
            ]));
        }
    }
}
