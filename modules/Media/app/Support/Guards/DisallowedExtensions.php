<?php

declare(strict_types=1);

namespace Modules\Media\Support\Guards;

use Modules\Media\Support\Detection\FileTypeRegistry;

/**
 * Guards file names against executable or scriptable extensions and ASCII
 * control characters.
 *
 * Every dot-separated segment is inspected, so shell.php.jpg is rejected
 * even though its final extension looks harmless. The default list lives in
 * FileTypeRegistry so config and the in-code fallback cannot drift.
 */
final class DisallowedExtensions
{
    public static function contains(string $filename): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $filename) === 1) {
            return true;
        }

        // Only directional formatting marks are unsafe in file names; ZWJ,
        // ZWNJ and LRM/RLM are legitimate in emoji and RTL text.
        if (preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $filename) === 1) {
            return true;
        }

        $denied = self::deniedExtensions();

        if ($denied === []) {
            return false;
        }

        $segments = explode('.', strtolower(basename($filename)));
        array_shift($segments);

        return array_any($segments, fn (string $segment): bool => $segment !== '' && in_array($segment, $denied, true));
    }

    /**
     * @return array<int, string>
     */
    private static function deniedExtensions(): array
    {
        $configured = config('media.limits.disallowed_extensions');

        $extensions = is_array($configured) ? $configured : FileTypeRegistry::DEFAULT_DISALLOWED_EXTENSIONS;

        $denied = [];

        foreach ($extensions as $extension) {
            if (is_string($extension) && $extension !== '') {
                $denied[] = ltrim(strtolower($extension), '.');
            }
        }

        return $denied;
    }
}
