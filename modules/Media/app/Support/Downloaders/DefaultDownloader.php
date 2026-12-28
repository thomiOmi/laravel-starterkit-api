<?php

declare(strict_types=1);

namespace Modules\Media\Support\Downloaders;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\Limits\FileSizeLimit;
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
    public function __construct(
        private HostResolver $hostResolver,
    ) {}

    #[Override]
    public function download(string $url, array $headers = []): array
    {
        $pinnedHost = $this->resolvePinnedHost($url);

        $maxBytes = FileSizeLimit::maxConfiguredBytes();
        $tempPath = TemporaryFiles::create('media-download');
        $completed = false;

        try {
            try {
                $options = [
                    'verify' => config()->boolean('media.downloader.ssl', true),
                    // Redirects are disabled so every destination remains subject to SSRF validation.
                    'allow_redirects' => false,
                    'stream'          => true,
                    // An explicit null proxy keeps the pinned address below
                    // effective; a proxy would resolve the host itself.
                    'proxy' => ['http' => null, 'https' => null],
                ];

                if ($pinnedHost instanceof PinnedHost) {
                    $options['curl'] = [CURLOPT_RESOLVE => $pinnedHost->curlResolveEntries()];
                }

                $response = Http::withHeaders($headers)
                    ->withOptions($options)
                    ->timeout(config()->integer('media.downloader.timeout', 10))
                    ->get($url);
            } catch (Throwable $throwable) {
                Log::warning('Media download failed.', ['url' => $this->safeUrlForLog($url), 'error' => $throwable->getMessage()]);

                throw new InvalidArgumentException('Failed to fetch remote file.', $throwable->getCode(), $throwable);
            }

            if (! $response->successful()) {
                Log::warning('Media download failed.', ['url' => $this->safeUrlForLog($url), 'status' => $response->status()]);

                throw new InvalidArgumentException('Failed to fetch remote file.');
            }

            $contentLength = $response->header('Content-Length');
            $declaredLength = ctype_digit($contentLength) ? (int) $contentLength : null;

            throw_if($declaredLength !== null && $declaredLength > $maxBytes, InvalidArgumentException::class, 'Failed to fetch remote file.');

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

                    throw_if($chunk === '', InvalidArgumentException::class, 'Failed to fetch remote file.');

                    $written += strlen($chunk);

                    throw_if($written > $maxBytes, InvalidArgumentException::class, 'Failed to fetch remote file.');

                    $bytesWritten = fwrite($out, $chunk);
                    throw_if($bytesWritten !== strlen($chunk), InvalidArgumentException::class, 'Failed to fetch remote file.');
                }
            } finally {
                fclose($out);
            }

            throw_if($written === 0 || ($declaredLength !== null && $written !== $declaredLength), InvalidArgumentException::class, 'Failed to fetch remote file.');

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
     * Strip credentials, query, and fragment before a URL reaches the logs.
     *
     * Signed URLs and URLs with userinfo can carry secrets; only the origin
     * and path are useful for diagnosis.
     */
    private function safeUrlForLog(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return '';
        }

        $host = (string) ($parts['host'] ?? '');

        if ($host === '') {
            return '';
        }

        $scheme = (string) ($parts['scheme'] ?? '');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '';

        return ($scheme !== '' ? $scheme.'://' : '').$host.$port.$path;
    }

    /**
     * Validate the URL target and pin host names to the resolved addresses.
     *
     * Returns null for IP literals, which curl connects to directly. Every
     * answer is checked, and the very same list is pinned through
     * CURLOPT_RESOLVE so the connection cannot be re-resolved to another
     * address (DNS rebinding).
     */
    private function resolvePinnedHost(string $url): ?PinnedHost
    {
        $parts = parse_url($url);

        throw_unless(is_array($parts), InvalidArgumentException::class, 'Failed to fetch remote file.');

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowHttp = config()->boolean('media.downloader.allow_http', false);

        throw_if($scheme !== 'https' && (! $allowHttp || $scheme !== 'http'), InvalidArgumentException::class, 'Failed to fetch remote file.');

        $host = (string) ($parts['host'] ?? '');
        $lower = strtolower($host);

        throw_if($host === '' || $lower === 'localhost' || str_ends_with($lower, '.localhost') || str_ends_with($lower, '.local'), InvalidArgumentException::class, 'Failed to fetch remote file.');

        // parse_url keeps the brackets around IPv6 literals, which
        // FILTER_VALIDATE_IP does not accept.
        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            throw_if($this->isNonPublicIp($literal), InvalidArgumentException::class, 'Failed to fetch remote file.');

            return null;
        }

        // Pinning matches the host string curl uses; curl would IDN-encode a
        // non-ASCII host and silently escape the pin.
        throw_if(preg_match('/[^\x20-\x7E]/', $host) === 1, InvalidArgumentException::class, 'Failed to fetch remote file.');

        throw_unless(defined('CURLOPT_RESOLVE'), InvalidArgumentException::class, 'Failed to fetch remote file.');

        $addresses = $this->hostResolver->resolve($host);

        // Fail closed: an unresolvable host cannot be checked, and the
        // platform resolver may still reach it through the hosts file or a
        // numeric shorthand such as 2130706433.
        throw_if($addresses === [], InvalidArgumentException::class, 'Failed to fetch remote file.');

        throw_if(array_any($addresses, fn (string $address): bool => $this->isNonPublicIp($address)), InvalidArgumentException::class, 'Failed to fetch remote file.');

        return new PinnedHost(
            host: $lower,
            port: isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80),
            addresses: $addresses,
        );
    }

    /**
     * Whether the address is loopback, private, link-local, or reserved.
     */
    private function isNonPublicIp(string $ip): bool
    {
        // FILTER_FLAG_NO_PRIV_RANGE does not cover IPv4-mapped IPv6, so unwrap
        // ::ffff:127.0.0.1 before applying the IPv4 range flags.
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $mapped = substr($ip, 7);

            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $mapped;
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        // The deprecated IPv4-compatible form (::127.0.0.1, also written
        // ::7f00:1) passes the IPv6 range flags on this PHP build, so its
        // IPv4 tail is checked with the same flags as well.
        $packed = @inet_pton($ip);

        if (is_string($packed) && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 12))) {
            $ipv4 = inet_ntop(substr($packed, 12));

            return is_string($ipv4) && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        // The well-known NAT64 prefix (64:ff9b::/96) embeds an IPv4 address
        // the same way, and the IPv6 range flags do not inspect it either.
        $nat64Prefix = @inet_pton('64:ff9b::');

        if (is_string($packed) && is_string($nat64Prefix) && strlen($packed) === 16 && str_starts_with($packed, substr($nat64Prefix, 0, 12))) {
            $ipv4 = inet_ntop(substr($packed, 12));

            return is_string($ipv4) && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return false;
    }
}
