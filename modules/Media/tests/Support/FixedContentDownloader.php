<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Support;

use Illuminate\Http\UploadedFile;
use Modules\Media\Support\Downloaders\MediaDownloader;

final class FixedContentDownloader implements MediaDownloader
{
    public function download(string $url, array $headers = []): array
    {
        $jpeg = (string) UploadedFile::fake()->image('fixed.jpg', 20, 20)->getContent();
        $path = (string) tempnam(sys_get_temp_dir(), 'media-fixed-download-');
        file_put_contents($path, $jpeg);

        return [
            'path' => $path,
            'filename' => basename((string) parse_url($url, PHP_URL_PATH)),
            'mime_type' => 'image/jpeg',
            'size' => strlen($jpeg),
        ];
    }
}
