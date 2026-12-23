<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        foreach ($this->activeModuleSeeders() as $seeder) {
            $this->call($seeder);
        }
    }

    /**
     * Enabled modules ordered by priority, then by name.
     *
     * Priority follows the nwidart convention for database commands: a lower
     * value runs first, so a module that others build on gets the lower
     * value. The name keeps the order deterministic when priorities match.
     *
     * @return list<Module>
     */
    private function orderedModules(): array
    {
        $modules = array_values(resolve(RepositoryInterface::class)->allEnabled());

        usort($modules, static fn (Module $left, Module $right): int => [(int) $left->getPriority(), $left->getStudlyName()]
            <=> [(int) $right->getPriority(), $right->getStudlyName()]);

        return $modules;
    }

    /**
     * Resolve the seeder class for every enabled module that ships one.
     *
     * The module seeder follows the {Module}Seeder convention (see ADR-0020),
     * with {Module}DatabaseSeeder accepted as a fallback for modules scaffolded
     * with make:module.
     *
     * @return list<class-string<Seeder>>
     */
    private function activeModuleSeeders(): array
    {
        $seeders = [];

        foreach ($this->orderedModules() as $module) {
            $studly = $module->getStudlyName();
            $prefix = sprintf('Modules\\%s\\Database\\Seeders\\%s', $studly, $studly);

            foreach (['Seeder', 'DatabaseSeeder'] as $suffix) {
                $seeder = $prefix.$suffix;

                if (class_exists($seeder) && is_subclass_of($seeder, Seeder::class)) {
                    /** @var class-string<Seeder> $seeder */
                    $seeders[] = $seeder;

                    break;
                }
            }
        }

        return $seeders;
    }
}
