<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Support\MorphMapRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * Registers a module provider's morph aliases.
 *
 * Providers call registerMorphMap() from boot(): Laravel has no boot{Trait}
 * convention for service providers, unlike Eloquent models.
 */
trait HasModuleMorphMap
{
    /**
     * Register morph aliases for this module's models.
     *
     * @param array<string, class-string<Model>> $map Alias to model class.
     */
    protected function registerMorphMap(array $map): void
    {
        MorphMapRegistry::register($map);
    }
}
