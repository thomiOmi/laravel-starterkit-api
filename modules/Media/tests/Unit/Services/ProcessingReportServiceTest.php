<?php

declare(strict_types=1);

use Modules\Media\Enums\MediaProcessingStatus;
use Modules\Media\Models\Media;
use Modules\Media\Services\ProcessingReportService;

covers(ProcessingReportService::class);

describe('ProcessingReportService', function (): void {
    it('reports pending when nothing was attempted', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => []]);

        $report = resolve(ProcessingReportService::class)->report($media, ['thumb']);

        expect($report)->toBe(['status' => MediaProcessingStatus::Pending, 'failed' => []]);
    });

    it('reports processing while a planned conversion has no flag', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['thumb' => true]]);

        $report = resolve(ProcessingReportService::class)->report($media, ['thumb', 'medium']);

        expect($report)->toBe(['status' => MediaProcessingStatus::Processing, 'failed' => []]);
    });

    it('reports processed when every flag is true', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['thumb' => true, 'medium' => true]]);

        $report = resolve(ProcessingReportService::class)->report($media, ['thumb', 'medium']);

        expect($report)->toBe(['status' => MediaProcessingStatus::Processed, 'failed' => []]);
    });

    it('reports failed with the failed names when a flag is false', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['thumb' => false, 'medium' => true]]);

        $report = resolve(ProcessingReportService::class)->report($media, ['thumb', 'medium']);

        expect($report)->toBe(['status' => MediaProcessingStatus::Failed, 'failed' => ['thumb']]);
    });

    it('ignores flags that are not planned', function (): void {
        $media = (new Media)->forceFill(['generated_conversions' => ['other' => false]]);

        $report = resolve(ProcessingReportService::class)->report($media, []);

        expect($report)->toBe(['status' => MediaProcessingStatus::Processed, 'failed' => []]);
    });
});
