<?php

declare(strict_types=1);

namespace Modules\Media\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Modules\Media\Models\Media;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams a media file to whoever holds a valid signed URL.
 *
 * The route is public: the signature is the credential. Access is granted
 * regardless of the media visibility until the link expires. The optional
 * conversion segment streams a generated conversion instead of the original.
 *
 * Previewable types (images, PDF, audio, video) are served inline; every
 * other type is served as an attachment. On local disks a single byte
 * Range is answered with 206 so audio/video playback can seek; remote
 * disks keep serving the full body (seeking is left to the CDN).
 */
final readonly class MediaFileController extends Controller
{
    /**
     * Stream the stored media file (or its named conversion).
     */
    public function __invoke(Media $media, ?string $conversion = null): Response
    {
        if ($conversion !== null && $conversion !== '') {
            $path = $media->conversionPath($conversion);
            $disk = Storage::disk($media->conversions_disk ?? $media->disk);
        } else {
            $path = $media->getPath();
            $disk = Storage::disk($media->disk);
        }

        abort_unless(is_string($path) && $disk->exists($path), 404, __('general.resource_not_found', ['resource' => 'File']));

        $fileName = str_replace(["\r", "\n", '"'], '', basename($path));
        $fileName = $fileName !== '' ? $fileName : 'download';

        $mimeType = $disk->mimeType($path) ?: $media->mime_type;
        $disposition = $this->dispositionFor($mimeType);
        $isLocalDisk = $disk->getAdapter() instanceof LocalFilesystemAdapter;

        if ($isLocalDisk) {
            $rangeResponse = $this->rangeResponse($disk, $path, $mimeType, $disposition, $fileName);

            if ($rangeResponse instanceof Response) {
                return $rangeResponse;
            }
        }

        $headers = ['Content-Type' => $mimeType];

        if ($isLocalDisk) {
            $headers['Accept-Ranges'] = 'bytes';
        }

        return $disk->response($path, $fileName, $headers, $disposition);
    }

    /**
     * Inline only types a browser can preview without executing content;
     * everything else downloads instead of rendering in the site origin.
     */
    private function dispositionFor(string $mimeType): string
    {
        $mimeType = strtolower($mimeType);

        if ($mimeType === 'image/svg+xml') {
            return 'attachment';
        }

        $isPreviewable = str_starts_with($mimeType, 'image/')
            || str_starts_with($mimeType, 'video/')
            || str_starts_with($mimeType, 'audio/')
            || $mimeType === 'application/pdf';

        return $isPreviewable ? 'inline' : 'attachment';
    }

    /**
     * Build a 206/416 response for a single-range request, or null when
     * the Range header is absent or should be ignored (multi-range,
     * malformed), in which case the caller serves the full body.
     */
    private function rangeResponse(Filesystem $disk, string $path, string $mimeType, string $disposition, string $fileName): ?Response
    {
        $rangeHeader = request()->headers->get('Range');

        if ($rangeHeader === null || preg_match('#^bytes=(\d*)-(\d*)$#', trim($rangeHeader), $matches) !== 1) {
            return null;
        }

        $size = $disk->size($path);
        $range = $this->resolveRange($matches[1], $matches[2], $size);

        if ($range === null) {
            return response('', Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, [
                'Content-Range' => 'bytes */'.$size,
                'Accept-Ranges' => 'bytes',
            ]);
        }

        [$start, $end] = $range;
        $length = $end - $start + 1;
        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            return null;
        }

        return response()->stream(function () use ($stream, $start, $length): void {
            try {
                fseek($stream, $start);

                $remaining = $length;

                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(8192, $remaining));

                    if ($chunk === '' || $chunk === false) {
                        break;
                    }

                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, Response::HTTP_PARTIAL_CONTENT, [
            'Content-Type' => $mimeType,
            'Content-Length' => (string) $length,
            'Content-Range' => "bytes {$start}-{$end}/{$size}",
            'Accept-Ranges' => 'bytes',
            // $fileName already has quotes and line breaks stripped in __invoke.
            'Content-Disposition' => $disposition.'; filename="'.$fileName.'"',
        ]);
    }

    /**
     * Resolve a single byte range to inclusive [start, end] offsets.
     * Returns null for unsatisfiable ranges (the caller answers 416).
     *
     * @return array{0: int, 1: int}|null
     */
    private function resolveRange(string $startValue, string $endValue, int $size): ?array
    {
        if ($size < 1) {
            return null;
        }

        if ($startValue === '') {
            $suffixLength = (int) $endValue;

            if ($suffixLength < 1) {
                return null;
            }

            return [max($size - $suffixLength, 0), $size - 1];
        }

        $start = (int) $startValue;
        $end = $endValue === '' ? $size - 1 : (int) $endValue;

        if ($start >= $size || $end < $start) {
            return null;
        }

        return [$start, min($end, $size - 1)];
    }
}
