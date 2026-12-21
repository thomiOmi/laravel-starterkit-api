<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Support\Conversions\ImageGenerators\ImageGenerator;

/**
 * Image generator that rewrites the file it receives.
 *
 * A generator is allowed to return a new path, so this double proves the
 * engine never hands two definitions the same mutable file.
 */
final class MutatingImageGeneratorFake implements ImageGenerator
{
    /** @var list<string> Contents seen per call, recorded before mutation. */
    public static array $seen = [];

    public function supports(string $mimeType): bool
    {
        return str_starts_with($mimeType, 'image/');
    }

    public function convert(string $sourcePath, ConversionDefinition $conversion): string
    {
        $contents = (string) file_get_contents($sourcePath);
        self::$seen[] = $contents;
        file_put_contents($sourcePath, 'mutated-by-'.$conversion->name);

        return $sourcePath;
    }
}
