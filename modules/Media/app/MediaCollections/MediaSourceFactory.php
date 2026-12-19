<?php

declare(strict_types=1);

namespace Modules\Media\MediaCollections;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Modules\Media\Support\Limits\FileSizeLimit;
use Modules\Media\Support\TemporaryFiles;
use Throwable;

/**
 * Materializes non-upload sources (disk, base64, stream, string) into an
 * UploadedFile and hands it to the media adder.
 *
 * The adder is injected as a closure so this class stays independent of the
 * owning model while still creating media through it.
 */
final readonly class MediaSourceFactory
{
    /**
     * @param  Closure(UploadedFile): FileAdder  $adder
     */
    public function __construct(private Closure $adder) {}

    /**
     * Copy a file from a storage disk into a temporary file.
     *
     * The source file is deleted after a successful store unless the adder
     * preserves it, which is why the disk source is remembered.
     */
    public function fromDisk(string $key, string $disk): FileAdder
    {
        $stream = Storage::disk($disk)->readStream($key);

        throw_unless(is_resource($stream), InvalidArgumentException::class, "File not found at {$key} on disk {$disk}.");

        $tempPath = $this->tempPathFromStream($stream);
        fclose($stream);

        return ($this->adder)(new UploadedFile($tempPath, basename($key), self::mimeTypeOfPath($tempPath), null, true))
            ->markOwnedTempPath($tempPath)
            ->markDiskSource($disk, $key);
    }

    /**
     * Decode base64 (data URIs accepted) into a temporary file.
     *
     * @param  string|array<int, string>  ...$allowedMimeTypes
     */
    public function fromBase64(string $data, string|array ...$allowedMimeTypes): FileAdder
    {
        $payload = $data;

        if (str_starts_with($payload, 'data:') && str_contains($payload, ',')) {
            $payload = substr($payload, strpos($payload, ',') + 1);
        }

        $decoded = base64_decode($payload, true);

        throw_unless(is_string($decoded), InvalidArgumentException::class, 'Invalid base64 data.');

        $allowed = [];

        foreach ($allowedMimeTypes as $allowedMimeType) {
            foreach (is_array($allowedMimeType) ? $allowedMimeType : [$allowedMimeType] as $mimeType) {
                if ($mimeType !== '') {
                    $allowed[] = $mimeType;
                }
            }
        }

        return $this->fromTempSource($decoded, null, array_values(array_unique($allowed)));
    }

    /**
     * Copy an open stream into a temporary file.
     */
    public function fromStream(mixed $stream, ?string $filename = null): FileAdder
    {
        throw_unless(is_resource($stream), InvalidArgumentException::class, 'addMediaFromStream expects an open stream resource.');

        return $this->fromTempSource('', $filename, [], $stream);
    }

    /**
     * Write raw string content into a temporary file.
     */
    public function fromString(string $content, ?string $filename = null): FileAdder
    {
        return $this->fromTempSource($content, $filename);
    }

    /**
     * @param  array<int, string>  $allowedMimeTypes
     * @param  resource|null  $streamSource
     */
    private function fromTempSource(string $content, ?string $filename = null, array $allowedMimeTypes = [], mixed $streamSource = null): FileAdder
    {
        $tempPath = TemporaryFiles::create('media-source');
        // Cap the materialization at the largest configured limit: the
        // per-type guard still rejects the file later, but the temporary
        // disk never receives more bytes than any accepted upload could.
        $maxBytes = FileSizeLimit::maxConfiguredBytes();
        $tooLarge = fn (): InvalidArgumentException => new InvalidArgumentException(__('validation.max.file', [
            'attribute' => 'file',
            'max' => intdiv($maxBytes, 1024),
        ]));

        try {
            if (is_resource($streamSource)) {
                throw_if(TemporaryFiles::writeStream($streamSource, $tempPath, $maxBytes) > $maxBytes, $tooLarge);
            } else {
                throw_if(strlen($content) > $maxBytes, $tooLarge);
                file_put_contents($tempPath, $content);
            }

            $detectedMime = self::mimeTypeOfPath($tempPath);

            if ($allowedMimeTypes !== []) {
                throw_unless(in_array($detectedMime, $allowedMimeTypes, true), InvalidArgumentException::class, 'The decoded file mime type is not allowed.');
            }

            return ($this->adder)(new UploadedFile($tempPath, $filename ?? 'text.txt', $detectedMime, null, true))
                ->markOwnedTempPath($tempPath);
        } catch (Throwable $throwable) {
            if (is_file($tempPath)) {
                File::delete($tempPath);
            }

            throw $throwable;
        }
    }

    public static function mimeTypeOfPath(string $path): string
    {
        $mime = @mime_content_type($path);

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    /**
     * @param  resource  $stream
     */
    private function tempPathFromStream(mixed $stream): string
    {
        return TemporaryFiles::fromStream($stream, 'media-source');
    }
}
