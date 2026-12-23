<?php

declare(strict_types=1);

namespace Modules\Media\Support\Downloaders;

use InvalidArgumentException;

/**
 * Contract for fetching a remote file into a local temporary file.
 *
 * Implementations are swapped through media.downloader.driver.
 */
interface MediaDownloader
{
    /**
     * Download a remote file to a local temporary file.
     *
     * The caller owns the returned path and is responsible for deleting it
     * after use. Implementations must not buffer whole remote files in memory.
     *
     * @param array<string, string> $headers
     *
     * @throws InvalidArgumentException When the file cannot be fetched.
     *
     * @return array{path: string, filename: string, mime_type: string, size: int}
     */
    public function download(string $url, array $headers = []): array;
}
