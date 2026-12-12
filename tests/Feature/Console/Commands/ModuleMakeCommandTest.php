<?php

declare(strict_types=1);

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Process;
use Nwidart\Modules\Commands\Make\ModuleMakeCommand;

covers(ModuleMakeCommand::class);

beforeEach(function (): void {
    $root = base_path('tests/Fixtures/module-make');
    $files = resolve(Filesystem::class);

    $files->makeDirectory($root, 0755, true);
    $files->put($root.'/statuses.json', '{}');

    bindFixtureModulePaths('tests/Fixtures/module-make');
});

afterEach(function (): void {
    clearFixtureModules('tests/Fixtures/module-make');
});

describe('module:make command', function (): void {
    it('scaffolds a backend-only module following the kit structure', function (): void {
        Process::fake();

        artisanCommand($this, 'module:make', ['name' => ['Blog'], '--disabled' => true])
            ->expectsOutputToContain('Module [Blog] created successfully.')
            ->assertSuccessful();

        Process::assertRan('composer dump-autoload');

        $modulePath = base_path('tests/Fixtures/module-make/modules/Blog');

        foreach ([
            'module.json',
            'composer.json',
            'config/config.php',
            'routes/V1.php',
            'app/Providers/BlogServiceProvider.php',
            'app/Providers/RouteServiceProvider.php',
            'app/Providers/EventServiceProvider.php',
            'app/Http/Controllers/BlogController.php',
            'database/factories/.gitkeep',
            'database/migrations/.gitkeep',
            'database/seeders/BlogDatabaseSeeder.php',
            'tests/Feature/.gitkeep',
            'tests/Unit/.gitkeep',
        ] as $file) {
            expect($modulePath.'/'.$file)->toBeFile();
        }

        foreach (['package.json', 'vite.config.js', 'resources', 'routes/web.php'] as $file) {
            expect(file_exists($modulePath.'/'.$file))->toBeFalse();
        }

        foreach (['vite.stub', 'package.stub', 'views/index.stub', 'views/master.stub'] as $stub) {
            expect(base_path('stubs/module-generator/'.$stub))->not->toBeFile();
        }

        $provider = file_get_contents($modulePath.'/app/Providers/BlogServiceProvider.php');
        expect($provider)->toContain('declare(strict_types=1)')
            ->toContain('use Illuminate\Console\Command;')
            ->toContain('extends ModuleServiceProvider')
            ->toContain("protected string \$name = 'Blog'")
            ->toContain('EventServiceProvider::class')
            ->toContain('RouteServiceProvider::class')
            ->toContain('@var class-string<Command>[]')
            ->toContain('protected array $commands = [];');

        $routeProvider = file_get_contents($modulePath.'/app/Providers/RouteServiceProvider.php');
        expect($routeProvider)->toContain('mapApiRoutes')
            ->toContain('mapWebRoutes')
            ->toContain('file_exists')
            ->toContain('apiroute.supported_versions')
            ->toContain("->name('api.'.strtolower(\$version).'.'.\$this->nameLower.'.')");

        $routes = file_get_contents($modulePath.'/routes/V1.php');
        expect($routes)->toContain("'auth:sanctum'")
            ->toContain('function (): void')
            ->toContain('Route::get')
            ->toContain('BlogController::class')
            ->not->toContain('apiResource')
            ->not->toContain("->prefix('v1')")
            ->not->toContain("->names('blog')");

        $config = file_get_contents($modulePath.'/config/config.php');
        expect($config)->toContain("'name' => 'Blog'");

        $controller = file_get_contents($modulePath.'/app/Http/Controllers/BlogController.php');
        expect($controller)->toContain('final readonly class BlogController extends Controller')
            ->toContain('use App\Http\Responses\SuccessResponse;')
            ->toContain('@return SuccessResponse<array<int, mixed>>')
            ->toContain('return new SuccessResponse(data: []);')
            ->toContain('public function __invoke')
            ->not->toContain('public function index')
            ->not->toContain('public function store')
            ->not->toContain('public function create')
            ->not->toContain('JsonResponse')
            ->not->toContain('response()->json');

        $seeder = file_get_contents($modulePath.'/database/seeders/BlogDatabaseSeeder.php');
        expect($seeder)->toContain('declare(strict_types=1)')
            ->toContain('class BlogDatabaseSeeder extends Seeder');

        $eventProvider = file_get_contents($modulePath.'/app/Providers/EventServiceProvider.php');
        expect($eventProvider)->toContain('declare(strict_types=1)')
            ->toContain('extends ServiceProvider');

        $json = file_get_contents($modulePath.'/module.json');
        expect($json)->toContain('"alias": "blog"')
            ->toContain('"requires": []')
            ->toContain('Providers\\\\BlogServiceProvider');

        $composer = decodeModuleJson($modulePath.'/composer.json');

        expect($composer['name'])->toBe('thomiomi/blog')
            ->and(Arr::get($composer, 'autoload.psr-4.Modules\\Blog\\'))->toBe('app/')
            ->and(Arr::get($composer, 'autoload.psr-4.Modules\\Blog\\Database\\Factories\\'))->toBe('database/factories/');
    });

    it('creates a plain module without providers, routes and controllers', function (): void {
        Process::fake();

        artisanCommand($this, 'module:make', ['name' => ['Gadget'], '--plain' => true, '--disabled' => true])
            ->expectsOutputToContain('Module [Gadget] created successfully.')
            ->assertSuccessful();

        $modulePath = base_path('tests/Fixtures/module-make/modules/Gadget');

        expect($modulePath.'/module.json')->toBeFile();

        foreach ([
            'composer.json',
            'config/config.php',
            'routes/V1.php',
            'app/Providers/GadgetServiceProvider.php',
            'app/Providers/RouteServiceProvider.php',
            'app/Providers/EventServiceProvider.php',
            'app/Http/Controllers/GadgetController.php',
            'database/seeders/GadgetDatabaseSeeder.php',
        ] as $file) {
            expect(file_exists($modulePath.'/'.$file))->toBeFalse();
        }

        $json = decodeModuleJson($modulePath.'/module.json');
        expect($json['providers'])->toBeEmpty()
            ->and($json['requires'])->toBe([]);
    });

    it('can delete a generated module', function (): void {
        Process::fake();

        artisanCommand($this, 'module:make', ['name' => ['Shop'], '--disabled' => true])
            ->assertSuccessful();

        expect(base_path('tests/Fixtures/module-make/modules/Shop'))->toBeDirectory();

        forgetModuleSingletons();

        artisanCommand($this, 'module:delete', ['module' => ['Shop'], '--force' => true])
            ->assertSuccessful();

        expect(base_path('tests/Fixtures/module-make/modules/Shop'))->not->toBeDirectory();

        $statuses = decodeModuleJson(base_path('tests/Fixtures/module-make/statuses.json'));
        expect($statuses)->not->toHaveKey('Shop');
    });

    it('generates a trait into the public Traits seam', function (): void {
        Process::fake();

        artisanCommand($this, 'module:make', ['name' => ['Widget'], '--disabled' => true])
            ->assertSuccessful();

        forgetModuleSingletons();

        artisanCommand($this, 'module:make-trait', ['name' => 'HasSlug', 'module' => 'Widget'])
            ->assertSuccessful();

        $traitPath = base_path('tests/Fixtures/module-make/modules/Widget/app/Traits/HasSlug.php');
        expect($traitPath)->toBeFile();

        $trait = file_get_contents($traitPath);
        expect($trait)->toContain('namespace Modules\Widget\Traits;')
            ->toContain('trait HasSlug {}');
    });

    it('generates a controller that meets the controller conventions', function (): void {
        Process::fake();

        artisanCommand($this, 'module:make', ['name' => ['Probe'], '--disabled' => true])
            ->assertSuccessful();

        $path = base_path('tests/Fixtures/module-make/modules/Probe/app/Http/Controllers/ProbeController.php');

        expect($path)->toBeFile();

        require_once $path;

        $class = 'Modules\Probe\Http\Controllers\ProbeController';

        expect(class_exists($class))->toBeTrue();

        $ownMethods = array_values(array_diff(
            get_class_methods($class),
            get_class_methods(Controller::class),
        ));

        $source = file_get_contents($path);

        expect(is_subclass_of($class, Controller::class))->toBeTrue()
            ->and($ownMethods)->toBe(['__invoke'])
            ->and($source)->toContain('final readonly class ProbeController extends Controller')
            ->toContain('declare(strict_types=1)')
            ->not->toContain(Model::class);
    });
});
