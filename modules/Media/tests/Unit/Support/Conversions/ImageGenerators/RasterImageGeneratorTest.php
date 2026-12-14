<?php

declare(strict_types=1);

use Modules\Media\Support\Conversions\ImageGenerators\RasterImageGenerator;

covers(RasterImageGenerator::class);

beforeEach(function (): void {
    config(['images.default' => 'gd']);
});

it('rejects raster formats the GD driver cannot decode', function (string $mimeType): void {
    expect((new RasterImageGenerator)->supports($mimeType))->toBeFalse();
})->with([
    'image/tiff',
    'image/psd',
    'image/jp2',
    'image/jxl',
    'image/eps',
    'image/heic',
    'image/svg+xml',
]);

it('accepts common raster formats the GD driver can decode', function (string $mimeType): void {
    expect((new RasterImageGenerator)->supports($mimeType))->toBeTrue();
})->with([
    'image/jpeg',
    'image/png',
    'image/webp',
    'image/gif',
    'image/bmp',
]);

it('accepts formats only the Imagick driver can decode when Imagick is active', function (string $mimeType): void {
    config(['images.default' => 'imagick']);

    expect((new RasterImageGenerator)->supports($mimeType))->toBeTrue();
})->with([
    'image/tiff',
    'image/heic',
    'image/psd',
    'image/jp2',
]);
