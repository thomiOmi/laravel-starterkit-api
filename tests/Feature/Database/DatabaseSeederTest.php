<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Seeder;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\User;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

final class RecordingSeeder extends Seeder {}

final class PreferredSeeder extends Seeder {}

final class FallbackSeeder extends Seeder {}

final class RecordingDatabaseSeeder extends DatabaseSeeder
{
    /** @var list<string> */
    public static array $calls = [];

    /**
     * @param  array<int, string>|string  $class
     * @param  array<string, mixed>  $parameters
     */
    public function call($class, $silent = false, array $parameters = []): static
    {
        foreach (is_array($class) ? $class : [$class] as $one) {
            self::$calls[] = $one;
        }

        return $this;
    }
}

/**
 * @param  class-string<Seeder>  $seeder
 */
function aliasFixtureSeeder(string $module, string $seeder, bool $fallback = false): void
{
    $suffix = $fallback ? 'DatabaseSeeder' : 'Seeder';
    $target = sprintf('Modules\\%s\\Database\\Seeders\\%s%s', $module, $module, $suffix);

    if (! class_exists($target)) {
        class_alias($seeder, $target);
    }
}

it('seeds every enabled module that ships a seeder', function (): void {
    $iam = Mockery::mock(Module::class);
    $iam->shouldReceive('getStudlyName')->andReturn('IAM');
    $iam->shouldReceive('get')->with('requires', [])->andReturn([]);

    $ghost = Mockery::mock(Module::class);
    $ghost->shouldReceive('getStudlyName')->andReturn('Ghost');
    $ghost->shouldReceive('get')->with('requires', [])->andReturn([]);

    $repository = Mockery::mock(RepositoryInterface::class);
    $repository->shouldReceive('allEnabled')->andReturn([$iam, $ghost]);
    $this->app->instance(RepositoryInterface::class, $repository);

    (new DatabaseSeeder)->run();

    expect(User::query()->where('email', 'superadmin@example.com')->exists())->toBeTrue()
        ->and(Role::query()->where('name', RoleEnum::SuperAdmin->value)->exists())->toBeTrue();
});

describe('deterministic module seeder order', function (): void {
    beforeEach(function (): void {
        bindFixtureModulePaths();
        RecordingDatabaseSeeder::$calls = [];
    });

    afterEach(function (): void {
        clearFixtureModules();
    });

    it('seeds a dependency before its dependent even when the names sort the other way', function (): void {
        writeFixtureModule('Alpha', ['Zeta']);
        writeFixtureModule('Zeta');
        aliasFixtureSeeder('Alpha', RecordingSeeder::class);
        aliasFixtureSeeder('Zeta', RecordingSeeder::class);

        (new RecordingDatabaseSeeder)->run();

        expect(RecordingDatabaseSeeder::$calls)->toBe([
            'Modules\Zeta\Database\Seeders\ZetaSeeder',
            'Modules\Alpha\Database\Seeders\AlphaSeeder',
        ]);
    });

    it('follows a three-module dependency chain', function (): void {
        writeFixtureModule('Alpha', ['Zeta']);
        writeFixtureModule('Zeta', ['Mid']);
        writeFixtureModule('Mid');
        foreach (['Alpha', 'Zeta', 'Mid'] as $name) {
            aliasFixtureSeeder($name, RecordingSeeder::class);
        }

        (new RecordingDatabaseSeeder)->run();

        expect(RecordingDatabaseSeeder::$calls)->toBe([
            'Modules\Mid\Database\Seeders\MidSeeder',
            'Modules\Zeta\Database\Seeders\ZetaSeeder',
            'Modules\Alpha\Database\Seeders\AlphaSeeder',
        ]);
    });

    it('breaks unrelated modules by studly name', function (): void {
        writeFixtureModule('Beta');
        writeFixtureModule('Alpha');
        aliasFixtureSeeder('Beta', RecordingSeeder::class);
        aliasFixtureSeeder('Alpha', RecordingSeeder::class);

        (new RecordingDatabaseSeeder)->run();

        expect(RecordingDatabaseSeeder::$calls)->toBe([
            'Modules\Alpha\Database\Seeders\AlphaSeeder',
            'Modules\Beta\Database\Seeders\BetaSeeder',
        ]);
    });

    it('skips disabled modules and ignores requires pointing to disabled or missing modules', function (): void {
        writeFixtureModule('Disabled', [], false);
        writeFixtureModule('Alpha', ['Disabled', 'Ghost']);
        aliasFixtureSeeder('Disabled', RecordingSeeder::class);
        aliasFixtureSeeder('Alpha', RecordingSeeder::class);

        (new RecordingDatabaseSeeder)->run();

        expect(RecordingDatabaseSeeder::$calls)->toBe([
            'Modules\Alpha\Database\Seeders\AlphaSeeder',
        ]);
    });

    it('matches requires names case-insensitively', function (): void {
        writeFixtureModule('Alpha', ['zeta']);
        writeFixtureModule('Zeta');
        aliasFixtureSeeder('Alpha', RecordingSeeder::class);
        aliasFixtureSeeder('Zeta', RecordingSeeder::class);

        (new RecordingDatabaseSeeder)->run();

        expect(RecordingDatabaseSeeder::$calls)->toBe([
            'Modules\Zeta\Database\Seeders\ZetaSeeder',
            'Modules\Alpha\Database\Seeders\AlphaSeeder',
        ]);
    });

    it('fails with a clear exception on a dependency cycle', function (): void {
        writeFixtureModule('Alpha', ['Zeta']);
        writeFixtureModule('Zeta', ['Alpha']);
        aliasFixtureSeeder('Alpha', RecordingSeeder::class);
        aliasFixtureSeeder('Zeta', RecordingSeeder::class);

        expect(fn () => (new RecordingDatabaseSeeder)->run())
            ->toThrow(LogicException::class, 'Circular module dependency: alpha -> zeta -> alpha');
    });

    it('prefers {Module}Seeder over {Module}DatabaseSeeder', function (): void {
        writeFixtureModule('Blog');
        aliasFixtureSeeder('Blog', PreferredSeeder::class);
        aliasFixtureSeeder('Blog', FallbackSeeder::class, true);

        (new RecordingDatabaseSeeder)->run();

        expect(RecordingDatabaseSeeder::$calls)->toBe([
            'Modules\Blog\Database\Seeders\BlogSeeder',
        ]);
    });
});

it('orders Media before IAM in the real kit', function (): void {
    restoreDefaultModulePaths();

    $method = new ReflectionMethod(DatabaseSeeder::class, 'orderedModules');
    /** @var list<Module> $modules */
    $modules = $method->invoke(new DatabaseSeeder);

    $positions = array_flip(array_map(static fn (Module $module): string => strtolower($module->getStudlyName()), $modules));

    expect($positions)->toHaveKeys(['media', 'iam'])
        ->and($positions['media'])->toBeLessThan($positions['iam']);
});
