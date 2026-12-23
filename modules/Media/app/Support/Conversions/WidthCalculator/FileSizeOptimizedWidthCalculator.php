<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions\WidthCalculator;

use Override;

/**
 * Width ladder where each step is roughly 30 percent smaller than the
 * previous one, so browsers pick a candidate close to their viewport
 * without generating a file-size analysis pass.
 */
final readonly class FileSizeOptimizedWidthCalculator implements WidthCalculator
{
    private const int MIN_WIDTH = 20;

    /**
     * @return int[]
     */
    #[Override]
    public function calculate(int $sourceWidth, int $sourceHeight, int $sourceSize): array
    {
        $widths = [];
        $current = $sourceWidth;

        while ($current > self::MIN_WIDTH) {
            $current = (int) round($current * 0.7);

            if ($current < self::MIN_WIDTH) {
                break;
            }

            $widths[] = $current;
        }

        sort($widths);

        return $widths;
    }
}
