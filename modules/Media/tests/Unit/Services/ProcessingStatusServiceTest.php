<?php

declare(strict_types=1);

use Modules\Media\Models\Media;
use Modules\Media\Services\ProcessingStatusService;

covers(ProcessingStatusService::class);

describe('ProcessingStatusService', function (): void {
    it('reports progress while a planned conversion has no flag', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['thumb' => true]]);

        $report = (new ProcessingStatusService)->report($media, ['thumb', 'medium']);

        expect($report)->toBe(['complete' => false, 'failed' => []]);
    });

    it('reports completion without failures when every flag is true', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['thumb' => true, 'medium' => true]]);

        $report = (new ProcessingStatusService)->report($media, ['thumb', 'medium']);

        expect($report)->toBe(['complete' => true, 'failed' => []]);
    });

    it('reports completion and the failed names when a flag is false', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['thumb' => false, 'medium' => true]]);

        $report = (new ProcessingStatusService)->report($media, ['thumb', 'medium']);

        expect($report)->toBe(['complete' => true, 'failed' => ['thumb']]);
    });

    it('ignores flags that are not planned', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['other' => false]]);

        $report = (new ProcessingStatusService)->report($media, []);

        expect($report)->toBe(['complete' => true, 'failed' => []]);
    });
});
