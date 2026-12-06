<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use LogicException;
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
     * Order enabled modules by their declared requires graph, then by name.
     *
     * Dependencies that are not enabled are ignored; cycle validation belongs
     * to module:check-dependencies, so a cycle fails here rather than seeding
     * in an undefined order.
     *
     * @return list<Module>
     */
    private function orderedModules(): array
    {
        /** @var array<string, Module> $modules */
        $modules = [];
        foreach (resolve(RepositoryInterface::class)->allEnabled() as $module) {
            $modules[strtolower($module->getStudlyName())] = $module;
        }

        $names = array_keys($modules);
        sort($names);

        $visited = [];
        $visiting = [];
        /** @var list<Module> $ordered */
        $ordered = [];

        $visit = function (string $name) use (&$visit, &$visited, &$visiting, &$ordered, $modules): void {
            if (isset($visited[$name])) {
                return;
            }

            if (isset($visiting[$name])) {
                throw new LogicException('Circular module dependency: '.implode(' -> ', [...array_keys($visiting), $name]));
            }

            $visiting[$name] = true;
            $requires = $modules[$name]->get('requires', []);

            foreach (is_array($requires) ? $requires : [] as $dependency) {
                if (is_string($dependency) && isset($modules[strtolower($dependency)])) {
                    $visit(strtolower($dependency));
                }
            }

            unset($visiting[$name]);
            $visited[$name] = true;
            $ordered[] = $modules[$name];
        };

        foreach ($names as $name) {
            $visit($name);
        }

        return $ordered;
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
