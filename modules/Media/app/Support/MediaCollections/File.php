<?php

declare(strict_types=1);

namespace Modules\Media\Support\MediaCollections;

/**
 * Describes a candidate file handed to a collection acceptsFile callback.
 */
final readonly class File
{
    /**
     * @param  string  $name  The client-provided file name.
     * @param  int  $size  The file size in bytes.
     * @param  string  $mimeType  The MIME type detected from the file contents.
     */
    public function __construct(
        public string $name,
        public int $size,
        public string $mimeType,
    ) {}
}
