<?php

declare(strict_types=1);

namespace Modules\Media\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Modules\Media\Enums\MediaType;
use Modules\Media\Support\Detection\MediaMimeType;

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
    /** Reject files above the per-type or global byte limit. */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $realPath = $value->getRealPath();
        $detected = is_string($realPath) && $realPath !== ''
            ? MediaMimeType::detect($realPath)
            : null;

        $type = is_string($detected) && $detected !== ''
            ? MediaType::fromMime($detected)
            : null;

        $limit = $this->resolveLimit($type);

        if ($value->getSize() > $limit) {
            $fail(__('validation.max.file', [
                'attribute' => $attribute,
                'max' => intdiv($limit, 1024),
            ]));
        }
    }

    private function resolveLimit(?MediaType $type): int
    {
        $configured = config('media.max_file_size_by_type');

        if ($type instanceof MediaType && is_array($configured)) {
            $candidate = $configured[$type->value] ?? null;

            if (is_int($candidate) && $candidate > 0) {
                return $candidate;
            }
        }

        // Read the global default only when no valid per-type limit exists.
        // config()->integer() throws on a malformed value, matching the
        // behaviour of the original 'max:' rule before this package change.
        return config()->integer('media.max_file_size');
    }
}
