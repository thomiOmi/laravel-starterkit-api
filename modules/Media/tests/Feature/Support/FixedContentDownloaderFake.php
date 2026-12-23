<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Support\Downloaders\MediaDownloader;

final class FixedContentDownloaderFake implements MediaDownloader
{
    public function download(string $url, array $headers = []): array
    {
        $jpeg = (string) UploadedFile::fake()->image('fixed.jpg', 20, 20)->getContent();
        Storage::disk('local')->put('fixed-download.jpg', $jpeg);

        return [
            'path'      => Storage::disk('local')->path('fixed-download.jpg'),
            'filename'  => basename((string) parse_url($url, PHP_URL_PATH)),
            'mime_type' => 'image/jpeg',
            'size'      => strlen($jpeg),
        ];
    }
}
