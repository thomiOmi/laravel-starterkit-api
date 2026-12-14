<?php

declare(strict_types=1);

namespace Modules\Media\Conversions\WidthCalculator;

use Override;

/**
 * Width ladder where each step is roughly 30 percent smaller than the
 * previous one, mirroring the step strategy of Spatie's calculator of the
 * same name without its file-size analysis pass.
 */
final readonly class FileSizeOptimizedWidthCalculator implements WidthCalculator
{
    private const int MIN_WIDTH = 20;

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
