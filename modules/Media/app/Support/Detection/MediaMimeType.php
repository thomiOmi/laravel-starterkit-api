<?php

declare(strict_types=1);

namespace Modules\Media\Support\Detection;

use Modules\Media\Exceptions\MediaUploadRejected;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Content-based MIME sniffing for uploads.
 *
 * Uses finfo on the real file bytes, never the client-supplied mime.
 * Extension-to-mime consistency is checked via symfony/mime so a PHP
 * payload renamed to .png is rejected even though the extension looks
 * harmless.
 */
final class MediaMimeType
{
    public static function detect(string $realPath): ?string
    {
        try {
            $info = finfo_open(FILEINFO_MIME_TYPE);

            if ($info === false) {
                return null;
            }

            try {
                $mime = finfo_file($info, $realPath);
            } finally {
                finfo_close($info);
            }

            return is_string($mime) && $mime !== '' ? strtolower($mime) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function detectFromContent(string $content): ?string
    {
        try {
            $info = finfo_open(FILEINFO_MIME_TYPE);

            if ($info === false) {
                return null;
            }

            try {
                $mime = finfo_buffer($info, $content);
            } finally {
                finfo_close($info);
            }

            return is_string($mime) && $mime !== '' ? strtolower($mime) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Detect the content MIME type and reject blocked or extension-mismatched files.
     *
     * Single policy shared by the HTTP validation rule and the programmatic
     * upload guard, so both reject the same files with the same messages.
     *
     * @throws MediaUploadRejected When the file cannot be accepted.
     */
    public static function detectOrFail(string $realPath, string $clientFileName): string
    {
        $detected = self::detect($realPath);

        throw_if($detected === null, MediaUploadRejected::class, __('validation.media_mime_mismatch'));

        throw_if(self::isBlocked($detected), MediaUploadRejected::class, __('validation.media_disallowed_extension'));

        $extension = strtolower(pathinfo($clientFileName, PATHINFO_EXTENSION));

        throw_if(
            $extension !== '' && ! self::extensionMatchesMime($extension, $detected),
            MediaUploadRejected::class,
            __('validation.media_mime_mismatch'),
        );

        return $detected;
    }

    public static function isBlocked(string $mime): bool
    {
        return in_array(strtolower($mime), FileTypeRegistry::BLOCKED_MIMES, true);
    }

    public static function isImage(string $mime): bool
    {
        return str_starts_with(strtolower($mime), 'image/');
    }

    /**
     * Check that the file extension is consistent with the sniffed mime.
     *
     * Unknown extensions or mimes fail open (defer to the allowlist and
     * collection rules); only a positive mismatch is rejected.
     */
    public static function extensionMatchesMime(string $extension, string $mime): bool
    {
        $extension = ltrim(strtolower($extension), '.');
        $mime = strtolower($mime);

        if ($extension === '' || $mime === '') {
            return false;
        }

        if (in_array($mime, FileTypeRegistry::EXTENSION_MIME_ALIASES[$extension] ?? [], true)) {
            return true;
        }

        try {
            $mimes = MimeTypes::getDefault()->getMimeTypes($extension);
        } catch (Throwable) {
            return true;
        }

        if ($mimes === []) {
            return true;
        }

        if (in_array($mime, array_map(strtolower(...), $mimes), true)) {
            return true;
        }

        try {
            $extensions = MimeTypes::getDefault()->getExtensions($mime);
        } catch (Throwable) {
            return true;
        }

        if ($extensions === []) {
            return true;
        }

        return in_array($extension, array_map(fn ($ext): string => ltrim(strtolower((string) $ext), '.'), $extensions), true);
    }
}
