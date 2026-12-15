<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions\WidthCalculator;

/**
 * Calculates responsive target widths for a source image.
 */
interface WidthCalculator
{
    /**
     * Target widths in ascending order, never exceeding the source width.
     *
     * @return list<int>
     */
    public function calculate(int $sourceWidth, int $sourceHeight, int $sourceSize): array;
}
