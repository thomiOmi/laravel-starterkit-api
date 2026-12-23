<?php

declare(strict_types=1);

namespace Modules\Media\Enums;

use Intervention\Image\Format;
use InvalidArgumentException;

/**
 * Single source for the image format vocabulary.
 *
 * Maps the accepted format names (including the "jpg" alias) to the output
 * extension, the Intervention encoder format, and the MIME type. Parser,
 * generator, responsive action, and URL controller all read this enum
 * instead of keeping parallel tables.
 */
enum ImageFormat: string
{
    case Webp = 'webp';
    case Jpeg = 'jpeg';
    case Png = 'png';
    case Avif = 'avif';
    case Gif = 'gif';

    /**
     * Resolve a format name or alias, throwing for unsupported values.
     */
    public static function fromName(string $name): self
    {
        return self::tryFromName($name) ?? throw new InvalidArgumentException('Format must be one of: '.implode(', ', self::names()).'.');
    }

    /**
     * Resolve a format name or alias, returning null for unsupported values.
     */
    public static function tryFromName(string $name): ?self
    {
        return match (strtolower(ltrim(trim($name), '.'))) {
            'webp'        => self::Webp,
            'jpg', 'jpeg' => self::Jpeg,
            'png'         => self::Png,
            'avif'        => self::Avif,
            'gif'         => self::Gif,
            default       => null,
        };
    }

    /**
     * Resolve from a file extension (same vocabulary as names).
     */
    public static function fromExtension(string $extension): ?self
    {
        return self::tryFromName($extension);
    }

    /**
     * Resolve from a stored MIME type, if it is an image format we support.
     */
    public static function fromMime(string $mime): ?self
    {
        return match (strtolower($mime)) {
            'image/webp' => self::Webp,
            'image/jpeg' => self::Jpeg,
            'image/png'  => self::Png,
            'image/avif' => self::Avif,
            'image/gif'  => self::Gif,
            default      => null,
        };
    }

    /**
     * Output file extension (jpeg is stored as .jpg).
     */
    public function extension(): string
    {
        return $this === self::Jpeg ? 'jpg' : $this->value;
    }

    /**
     * Name accepted by the image encoder (same as the extension).
     */
    public function encoderName(): string
    {
        return $this->extension();
    }

    public function interventionFormat(): Format
    {
        return match ($this) {
            self::Webp => Format::WEBP,
            self::Jpeg => Format::JPEG,
            self::Png  => Format::PNG,
            self::Avif => Format::AVIF,
            self::Gif  => Format::GIF,
        };
    }

    public function mimeType(): string
    {
        return match ($this) {
            self::Webp => 'image/webp',
            self::Jpeg => 'image/jpeg',
            self::Png  => 'image/png',
            self::Avif => 'image/avif',
            self::Gif  => 'image/gif',
        };
    }

    /**
     * Accepted names for configuration and error messages.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return ['webp', 'jpg', 'jpeg', 'png', 'avif', 'gif'];
    }
}
