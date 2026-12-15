<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use DateTimeInterface;
use Modules\Media\Models\Media;
use Modules\Media\Support\UrlGenerator\MediaUrlGenerator;

final class FixedUrlGeneratorFake implements MediaUrlGenerator
{
    public function getUrl(Media $media, string $conversion = ''): string
    {
        return 'https://cdn.example.test/'.$media->file_name.($conversion !== '' ? '?conversion='.$conversion : '');
    }

    public function getTemporaryUrl(Media $media, DateTimeInterface $expiration, string $conversion = ''): string
    {
        return 'https://cdn.example.test/'.$media->file_name.'?expires='.$expiration->getTimestamp().($conversion !== '' ? '&conversion='.$conversion : '');
    }

    public function getTemporaryUrlForMinutes(Media $media, int $ttlMinutes, string $conversion = ''): string
    {
        return $this->getTemporaryUrl($media, now()->addMinutes($ttlMinutes), $conversion);
    }
}
