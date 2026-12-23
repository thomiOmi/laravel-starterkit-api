<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use LogicException;

/**
 * Registers morph aliases with validation and collision detection.
 *
 * The morph map is global and static, so a silent overwrite would change how
 * stored polymorphic types resolve everywhere. Registration therefore fails
 * fast when an alias already points at another class.
 */
final class MorphMapRegistry
{
    /**
     * Register morph aliases.
     *
     * @param array<string, class-string> $map Alias to model class.
     *
     * @throws InvalidArgumentException When a class does not exist or is not a model.
     * @throws LogicException           When an alias already points at another class.
     */
    public static function register(array $map): void
    {
        foreach ($map as $alias => $class) {
            throw_unless(
                class_exists($class) && is_subclass_of($class, Model::class),
                InvalidArgumentException::class,
                "Morph alias {$alias} must point to an Eloquent model class.",
            );

            $registered = Relation::morphMap()[$alias] ?? null;

            throw_if(
                $registered !== null && $registered !== $class,
                LogicException::class,
                "Morph alias {$alias} already points to {$registered}. Register {$class} under another alias.",
            );
        }

        Relation::morphMap($map, true);
    }
}
