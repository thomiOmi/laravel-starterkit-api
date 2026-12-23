<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions\WidthCalculator;

use Override;

/**
 * Responsive width ladder taken from the configured fixed list.
 *
 * Widths above the source are dropped so images are never upscaled.
 */
final readonly class FixedWidthCalculator implements WidthCalculator
{
    /**
     * @return int[]
     */
    #[Override]
    public function calculate(int $sourceWidth, int $sourceHeight, int $sourceSize): array
    {
        $widths = [];

        foreach (config()->array('media.responsive.widths', []) as $width) {
            if (is_int($width) && $width > 0 && $width <= $sourceWidth) {
                $widths[] = $width;
            }
        }

        $widths = array_values(array_unique($widths));
        sort($widths);

        return $widths;
    }
}
