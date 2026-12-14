<?php

declare(strict_types=1);

namespace Modules\Media\Support\Downloaders;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Media\Support\Detection\MediaMimeType;
use Override;
use Throwable;

final readonly class DefaultDownloader implements MediaDownloader
{
    #[Override]
    public function download(string $url, array $headers = []): array
    {
        $this->guardUrl($url);

        $maxBytes = config()->integer('media.max_size') * 1024;
        Storage::disk('local')->makeDirectory('media-downloads');
        $tempPath = Storage::disk('local')->path('media-downloads/'.Str::ulid());

        try {
            $response = Http::withHeaders($headers)
                ->withOptions([
                    'verify' => config()->boolean('media.media_downloader_ssl', true),
                    // Redirects are disabled so every destination remains subject to SSRF validation.
                    'allow_redirects' => false,
                    'stream' => true,
                ])
                ->timeout(config()->integer('media.downloader_timeout', 10))
                ->get($url);
        } catch (Throwable $throwable) {
            File::delete($tempPath);
            Log::warning('Media download failed.', ['url' => $url, 'error' => $throwable->getMessage()]);

            throw new InvalidArgumentException('Failed to fetch remote file.', $throwable->getCode(), $throwable);
        }

        if (! $response->successful()) {
            File::delete($tempPath);
            Log::warning('Media download failed.', ['url' => $url, 'status' => $response->status()]);

            throw new InvalidArgumentException('Failed to fetch remote file.');
        }

        $contentLength = $response->header('Content-Length');

        if (ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
            File::delete($tempPath);

            throw new InvalidArgumentException('Failed to fetch remote file.');
        }

        // Stream to the temp file with the byte cap enforced during the copy,
        // so a hostile or endless body cannot exhaust memory or fill the disk
        // beyond the configured limit before validation runs.
        $out = @fopen($tempPath, 'wb');

        if ($out === false) {
            File::delete($tempPath);

            throw new InvalidArgumentException('Failed to fetch remote file.');
        }

        $stream = $response->toPsrResponse()->getBody();
        $written = 0;

        while (! $stream->eof()) {
            $chunk = $stream->read(8192);

            if ($chunk === '') {
                break;
            }

            $written += strlen($chunk);

            if ($written > $maxBytes) {
                fclose($out);
                File::delete($tempPath);

                throw new InvalidArgumentException('Failed to fetch remote file.');
            }

            fwrite($out, $chunk);
        }

        fclose($out);

        if ($written === 0) {
            File::delete($tempPath);

            throw new InvalidArgumentException('Failed to fetch remote file.');
        }

        $rawPath = parse_url($url, PHP_URL_PATH);
        $path = is_string($rawPath) && $rawPath !== '' ? $rawPath : 'file';
        $filename = basename($path);

        $detected = MediaMimeType::detect($tempPath);

        if ($detected === null || MediaMimeType::isBlocked($detected)) {
            File::delete($tempPath);

            throw new InvalidArgumentException('Failed to fetch remote file.');
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($extension !== '' && ! MediaMimeType::extensionMatchesMime($extension, $detected)) {
            File::delete($tempPath);

            throw new InvalidArgumentException('Failed to fetch remote file.');
        }

        return ['path' => $tempPath, 'filename' => $filename, 'mime_type' => $detected, 'size' => $written];
    }

    /**
     * Reject non-public targets before any request is made. DNS
     * resolution is point-in-time: a rebinding host between check
     * and request is a documented residual risk.
     */
    private function guardUrl(string $url): void
    {
        $parts = parse_url($url);

        throw_unless(is_array($parts), InvalidArgumentException::class, 'Failed to fetch remote file.');

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowHttp = config()->boolean('media.downloader_allow_http', false);

        throw_if($scheme !== 'https' && (! $allowHttp || $scheme !== 'http'), InvalidArgumentException::class, 'Failed to fetch remote file.');

        $host = (string) ($parts['host'] ?? '');

        throw_if($host === '' || $this->isBlockedHost($host), InvalidArgumentException::class, 'Failed to fetch remote file.');
    }

    private function isBlockedHost(string $host): bool
    {
        $lower = strtolower($host);

        if ($lower === 'localhost' || str_ends_with($lower, '.localhost') || str_ends_with($lower, '.local')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        $records = dns_get_record($host, DNS_A | DNS_AAAA);

        // Unresolvable hosts fail open: the request itself will fail
        // naturally. Only positively-identified private targets block.
        if (! is_array($records)) {
            return false;
        }

        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return true;
            }
        }

        return false;
    }
}
