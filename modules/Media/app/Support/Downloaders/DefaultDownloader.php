<?php

declare(strict_types=1);

namespace Modules\Media\Support\Downloaders;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\TemporaryFiles;
use Override;
use Throwable;

/**
 * Streams a remote file into a local temporary file for addMediaFromUrl.
 *
 * Enforces the media size limit while streaming, honors the configured
 * timeout, verifies TLS unless disabled, and only fetches https unless
 * plain HTTP is explicitly allowed.
 */
final readonly class DefaultDownloader implements MediaDownloader
{
    #[Override]
    public function download(string $url, array $headers = []): array
    {
        $this->guardUrl($url);

        $maxBytes = config()->integer('media.limits.max_file_size');
        $tempPath = TemporaryFiles::create('media-download');
        $completed = false;

        try {
            try {
                $response = Http::withHeaders($headers)
                    ->withOptions([
                        'verify' => config()->boolean('media.downloader.class.ssl', true),
                        // Redirects are disabled so every destination remains subject to SSRF validation.
                        'allow_redirects' => false,
                        'stream' => true,
                    ])
                    ->timeout(config()->integer('media.downloader.class.timeout', 10))
                    ->get($url);
            } catch (Throwable $throwable) {
                Log::warning('Media download failed.', ['url' => $url, 'error' => $throwable->getMessage()]);

                throw new InvalidArgumentException('Failed to fetch remote file.', $throwable->getCode(), $throwable);
            }

            if (! $response->successful()) {
                Log::warning('Media download failed.', ['url' => $url, 'status' => $response->status()]);

                throw new InvalidArgumentException('Failed to fetch remote file.');
            }

            $contentLength = $response->header('Content-Length');

            throw_if(ctype_digit($contentLength) && (int) $contentLength > $maxBytes, InvalidArgumentException::class, 'Failed to fetch remote file.');

            // Stream to the temp file with the byte cap enforced during the copy,
            // so a hostile or endless body cannot exhaust memory or fill the disk
            // beyond the configured limit before validation runs.
            $out = @fopen($tempPath, 'wb');

            throw_if($out === false, InvalidArgumentException::class, 'Failed to fetch remote file.');

            $stream = $response->toPsrResponse()->getBody();
            $written = 0;

            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(8192);

                    if ($chunk === '') {
                        break;
                    }

                    $written += strlen($chunk);

                    throw_if($written > $maxBytes, InvalidArgumentException::class, 'Failed to fetch remote file.');

                    fwrite($out, $chunk);
                }
            } finally {
                fclose($out);
            }

            throw_if($written === 0, InvalidArgumentException::class, 'Failed to fetch remote file.');

            $rawPath = parse_url($url, PHP_URL_PATH);
            $path = is_string($rawPath) && $rawPath !== '' ? $rawPath : 'file';
            $filename = basename($path);

            $detected = MediaMimeType::detect($tempPath);

            throw_if($detected === null || MediaMimeType::isBlocked($detected), InvalidArgumentException::class, 'Failed to fetch remote file.');

            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

            throw_if($extension !== '' && ! MediaMimeType::extensionMatchesMime($extension, $detected), InvalidArgumentException::class, 'Failed to fetch remote file.');

            $completed = true;

            return ['path' => $tempPath, 'filename' => $filename, 'mime_type' => $detected, 'size' => $written];
        } finally {
            if (! $completed) {
                TemporaryFiles::delete($tempPath);
            }
        }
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
        $allowHttp = config()->boolean('media.downloader.class.allow_http', false);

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
