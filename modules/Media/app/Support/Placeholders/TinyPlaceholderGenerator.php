<?php

declare(strict_types=1);

namespace Modules\Media\Support\Placeholders;

/**
 * Strategy for generating low-quality image placeholders (LQIP).
 *
 * Implementations receive the stored source path and disk, not the Media
 * model, so this stays a purely technical Support seam. The returned array
 * may carry a data-URI placeholder, a dominant color, or both; null means
 * no placeholder could be produced.
 */
interface TinyPlaceholderGenerator
{
    /**
     * @return array{placeholder?: string, color?: string}|null
     */
    public function generate(string $sourcePath, string $sourceDisk): ?array;
}
