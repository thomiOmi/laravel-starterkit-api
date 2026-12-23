<?php

declare(strict_types=1);

namespace Modules\Media\Enums;

use InvalidArgumentException;

/**
 * Supported resize fits for a conversion.
 *
 * The aliases "inside" and "outside" (IPX/Sharp vocabulary) map onto the
 * contain and cover semantics.
 */
enum Fit: string
{
    case Contain = 'contain';
    case Cover = 'cover';
    case Fill = 'fill';

    /**
     * Resolve a fit name, including the inside/outside aliases.
     */
    public static function fromName(string $name): self
    {
        $normalized = strtolower(trim($name));

        return match ($normalized) {
            'inside'  => self::Contain,
            'outside' => self::Cover,
            default   => self::tryFrom($normalized) ?? throw new InvalidArgumentException('Fit must be one of: '.implode(', ', self::names()).'.'),
        };
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(static fn (self $fit): string => $fit->value, self::cases());
    }
}
