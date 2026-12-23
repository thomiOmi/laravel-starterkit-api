<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Support\Placeholders\TinyPlaceholderGenerator;

final class AlwaysPlaceholderGeneratorFake implements TinyPlaceholderGenerator
{
    public function generate(string $sourcePath, string $sourceDisk): array
    {
        return [
            'placeholder' => 'data:image/png;base64,ZmFrZQ==',
            'color'       => '#112233',
        ];
    }
}
