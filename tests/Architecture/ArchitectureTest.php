<?php

declare(strict_types=1);

use App\Builders\BaseQueryBuilder;
use App\Http\Requests\PaginationRequest;
use App\Models\Sanctum\PersonalAccessToken;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\ServiceProvider;
use Modules\IAM\Models\SocialAccount;
use Nwidart\Larch\Mortise\MortiseConfig;
use PHPUnit\Framework\Assert;

use function Nwidart\Larch\larch;

/*
|--------------------------------------------------------------------------
| Module list
|--------------------------------------------------------------------------
|
| Resolved at collection time from the modules directory itself:
| base_path() is not available yet, and config('modules.paths.modules') is
| overridden to tests/Fixtures by module tooling tests. Modules that are on
| disk but disabled (for example a private module) are included on purpose,
| because the kit's static tools scan them too.
|
*/

$architectureModules = array_map(
    static fn (string $path): string => basename(dirname($path)),
    glob(dirname(__DIR__, 2).'/modules/*/module.json') ?: [],
);

$architectureModuleNamespaces = array_map(
    static fn (string $module): string => "Modules\\{$module}",
    $architectureModules,
);

/*
|--------------------------------------------------------------------------
| Strictness
|--------------------------------------------------------------------------
*/

arch('app uses strict types')
    ->expect(['App', ...$architectureModuleNamespaces, 'Tests'])
    ->toUseStrictTypes();

arch('app uses strict equality')
    ->expect(['App', ...$architectureModuleNamespaces, 'Tests'])
    ->toUseStrictEquality();

/*
|--------------------------------------------------------------------------
| Coding standards
|--------------------------------------------------------------------------
*/

arch('avoid insecure functions')
    ->expect(['md5', 'uniqid', 'tempnam', 'str_shuffle', 'shuffle', 'array_rand'])
    ->not->toBeUsed();

arch('avoid sha1 and parse_str outside app')
    ->expect(['sha1', 'parse_str'])
    ->not->toBeUsedIn([...$architectureModuleNamespaces, 'Database', 'Routes', 'Bootstrap', 'Tests']);

arch('avoid insecure random functions')
    ->expect(['rand', 'mt_rand'])
    ->not->toBeUsed();

arch('avoid code execution functions')
    ->expect(['eval', 'exec', 'shell_exec', 'system', 'passthru', 'create_function', 'unserialize', 'dl', 'assert'])
    ->not->toBeUsed();

arch('avoid variable injection functions')
    ->expect(['extract', 'mb_parse_str'])
    ->not->toBeUsed();

arch('avoid deprecated PHP functions')
    ->expect(['ereg', 'eregi', 'mysql_connect', 'mysql_pconnect', 'mysql_query', 'mysql_select_db', 'mysql_fetch_array', 'mysql_fetch_assoc', 'mysql_fetch_object', 'mysql_fetch_row', 'mysql_num_rows', 'mysql_affected_rows', 'mysql_free_result', 'mysql_insert_id', 'mysql_error', 'mysql_real_escape_string'])
    ->not->toBeUsed();

arch('avoid debug tracing in production')
    ->expect(['debug_backtrace', 'debug_print_backtrace', 'debug_zval_dump', 'phpinfo'])
    ->not->toBeUsed();

arch('avoid remaining debug functions')
    ->expect(['var_dump', 'print_r'])
    ->not->toBeUsed();

arch('avoid dump and exit helpers')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'exit'])
    ->not->toBeUsed();

arch('avoid sleep in application code')
    ->expect(['sleep', 'usleep'])
    ->not->toBeUsed();

arch('env should only be used in config')
    ->expect('env')
    ->not->toBeUsedIn(['App', ...$architectureModuleNamespaces, 'Database', 'Routes', 'Bootstrap', 'Tests']);

arch('tests should not use PHPUnit assertions')
    ->expect('Tests')
    ->not->toUse(Assert::class);

/*
|--------------------------------------------------------------------------
| App shared layer
|--------------------------------------------------------------------------
*/

arch('app contracts should be interfaces')
    ->expect('App\Contracts')
    ->toBeInterfaces();

arch('app concerns should be traits')
    ->expect('App\Concerns')
    ->toBeTraits();

arch('app enums should be enums')
    ->expect('App\Enums')
    ->toBeEnums();

/*
|--------------------------------------------------------------------------
| App future components (Pest Laravel preset compatibility)
|--------------------------------------------------------------------------
|
| These rules mirror the Pest "Laravel" preset (pestphp/pest
| ArchPresets\Laravel). Every preset rule is included, even for folders
| that do not exist yet: arch() treats an empty namespace as a no-op, so
| the rules pass trivially until a folder is introduced, then enforce the
| convention from day one.
|
| Deviations from the preset are limited to:
| - App\Http toOnlyBeUsedIn is widened to include Modules (the public
|   seam), App\Providers, and Tests.
| - App\Providers not->toBeUsed ignores Modules (providers bootstrap
|   module features through service providers).
|
*/

arch('app policies should have Policy suffix')
    ->expect('App\Policies')
    ->classes()
    ->toHaveSuffix('Policy');

arch('app traits should be traits')
    ->expect('App\Traits')
    ->toBeTraits();

arch('app mail should be queued mailables')
    ->expect('App\Mail')
    ->classes()
    ->toExtend(Mailable::class)
    ->toImplement(ShouldQueue::class);

arch('app jobs should be queued with handle')
    ->expect('App\Jobs')
    ->classes()
    ->toImplement(ShouldQueue::class)
    ->toHaveMethod('handle');

arch('app listeners should have handle method')
    ->expect('App\Listeners')
    ->toHaveMethod('handle');

arch('app attributes should be contextual attributes')
    ->expect('App\Attributes')
    ->classes()
    ->toImplement(ContextualAttribute::class)
    ->toHaveAttribute(Attribute::class)
    ->toHaveMethod('resolve');

/*
|--------------------------------------------------------------------------
| App http layer
|--------------------------------------------------------------------------
*/

arch('app http should only be used in allowed layers')
    ->expect('App\Http')
    ->toOnlyBeUsedIn(['App\Http', 'App\Providers', ...$architectureModuleNamespaces, 'Tests']);

arch('app http controllers should have Controller suffix')
    ->expect('App\Http\Controllers')
    ->classes()
    ->toHaveSuffix('Controller');

arch('app http controllers should only have standard methods')
    ->expect('App\Http\Controllers')
    ->not->toHavePublicMethodsBesides(['__construct', '__invoke', 'index', 'show', 'create', 'store', 'edit', 'update', 'destroy', 'middleware']);

arch('app http middleware should have handle method')
    ->expect('App\Http\Middleware')
    ->classes()
    ->toHaveMethod('handle');

arch('app http middleware should not have Middleware suffix')
    ->expect('App\Http\Middleware')
    ->classes()
    ->not->toHaveSuffix('Middleware');

arch('app http requests should extend FormRequest and have rules')
    ->expect('App\Http\Requests')
    ->classes()
    ->toExtend(FormRequest::class)
    ->toHaveMethod('rules');

arch('app http requests should have Request suffix')
    ->expect('App\Http\Requests')
    ->toHaveSuffix('Request');

arch('app http responses should implement Responsable')
    ->expect('App\Http\Responses')
    ->classes()
    ->toImplement(Responsable::class);

/*
|--------------------------------------------------------------------------
| App models, notifications, commands and providers
|--------------------------------------------------------------------------
*/

arch('app models should extend Eloquent Model')
    ->expect('App\Models')
    ->classes()
    ->toExtend(Model::class);

arch('app models should not have Model suffix')
    ->expect('App\Models')
    ->classes()
    ->not->toHaveSuffix('Model');

arch('app notifications should extend Notification')
    ->expect('App\Notifications')
    ->classes()
    ->toExtend(Notification::class);

arch('app commands should extend Command and have handle')
    ->expect('App\Console\Commands')
    ->classes()
    ->toExtend(Command::class)
    ->toHaveMethod('handle');

arch('app commands should have Command suffix')
    ->expect('App\Console\Commands')
    ->classes()
    ->toHaveSuffix('Command');

arch('app providers should extend ServiceProvider')
    ->expect('App\Providers')
    ->classes()
    ->toExtend(ServiceProvider::class);

arch('app providers should have ServiceProvider suffix')
    ->expect('App\Providers')
    ->toHaveSuffix('ServiceProvider');

arch('app providers should not be used')
    ->expect('App\Providers')
    ->classes()
    ->not->toBeUsed()
    ->ignoring($architectureModuleNamespaces);

/*
|--------------------------------------------------------------------------
| App namespace boundaries
|--------------------------------------------------------------------------
*/

arch('app classes should not be enums outside App\Enums')
    ->expect('App')
    ->not->toBeEnums()
    ->ignoring('App\Enums');

arch('app classes should not implement Throwable outside App\Exceptions')
    ->expect('App')
    ->not->toImplement(Throwable::class)
    ->ignoring('App\Exceptions');

arch('app exceptions should implement Throwable')
    ->expect('App\Exceptions')
    ->classes()
    ->toImplement(Throwable::class)
    ->ignoring('App\Exceptions\Handler');

arch('app classes should not extend Model outside App\Models')
    ->expect('App')
    ->not->toExtend(Model::class)
    ->ignoring('App\Models');

arch('app classes should not extend FormRequest outside App\Http\Requests')
    ->expect('App')
    ->not->toExtend(FormRequest::class)
    ->ignoring('App\Http\Requests');

arch('app classes should not extend Command outside App\Console\Commands')
    ->expect('App')
    ->not->toExtend(Command::class)
    ->ignoring('App\Console\Commands');

arch('app classes should not extend Notification outside App\Notifications')
    ->expect('App')
    ->not->toExtend(Notification::class)
    ->ignoring('App\Notifications');

arch('app classes should not extend ServiceProvider outside App\Providers')
    ->expect('App')
    ->not->toExtend(ServiceProvider::class)
    ->ignoring('App\Providers');

arch('app Controller suffix should only be used in App\Http\Controllers')
    ->expect('App')
    ->not->toHaveSuffix('Controller')
    ->ignoring('App\Http\Controllers');

arch('app ServiceProvider suffix should only be used in App\Providers')
    ->expect('App')
    ->not->toHaveSuffix('ServiceProvider')
    ->ignoring('App\Providers');

/*
|--------------------------------------------------------------------------
| Module rules run per module
|--------------------------------------------------------------------------
|
| Every rule below uses a concrete module namespace. `Modules\*` resolves to
| no file: Pest matches namespace prefixes against Composer's PSR-4 map, and
| the kit registers one prefix per module (Modules\IAM\, Modules\Media\, ...),
| never a bare Modules\.
|
*/

foreach ($architectureModules as $module) {
    $namespace = "Modules\\{$module}";

    arch("module actions are final and readonly [{$module}]")
        ->expect("{$namespace}\\Actions")
        ->classes()
        ->toBeFinal()
        ->toBeReadonly();

    arch("module controllers are final and readonly [{$module}]")
        ->expect("{$namespace}\\Http\\Controllers")
        ->classes()
        ->toBeFinal()
        ->toBeReadonly();

    arch("module payloads are final and readonly [{$module}]")
        ->expect("{$namespace}\\Payloads")
        ->classes()
        ->toBeFinal()
        ->toBeReadonly();

    arch("module services are final and readonly [{$module}]")
        ->expect("{$namespace}\\Services")
        ->classes()
        ->toBeFinal()
        ->toBeReadonly();

    arch("module policies should have Policy suffix [{$module}]")
        ->expect("{$namespace}\\Policies")
        ->toHaveSuffix('Policy');

    arch("module policies should be final [{$module}]")
        ->expect("{$namespace}\\Policies")
        ->classes()
        ->toBeFinal();
}

/*
|--------------------------------------------------------------------------
| Module models
|--------------------------------------------------------------------------
*/

foreach ($architectureModules as $module) {
    arch("module models should extend Eloquent Model [{$module}]")
        ->expect("Modules\\{$module}\\Models")
        ->classes()
        ->toExtend(Model::class);
}

$moduleModelNamespaces = array_map(
    static fn (string $module): string => "Modules\\{$module}\\Models",
    $architectureModules,
);

arch('models should not be final')
    ->expect(['App\Models', ...$moduleModelNamespaces])
    ->classes()
    ->not->toBeFinal();

foreach ($architectureModules as $consumer) {
    foreach ($architectureModules as $producer) {
        arch("module models should not be used in form requests [{$producer} -> {$consumer}]")
            ->expect("Modules\\{$producer}\\Models")
            ->not->toBeUsedIn("Modules\\{$consumer}\\Http\\Requests");

        arch("module models should not be used in payloads [{$producer} -> {$consumer}]")
            ->expect("Modules\\{$producer}\\Models")
            ->not->toBeUsedIn("Modules\\{$consumer}\\Payloads");
    }
}

/*
|--------------------------------------------------------------------------
| Module controllers
|--------------------------------------------------------------------------
|
| Controllers may be invokable (IAM style) or resource controllers
| (generated by the module:make scaffold apiResource routes). Both are
| valid, so only the shared constraints are enforced below.
|
*/

foreach ($architectureModules as $module) {
    arch("module controllers should not use Model [{$module}]")
        ->expect("Modules\\{$module}\\Http\\Controllers")
        ->classes()
        ->not->toUse(Model::class)
        // These controllers use instanceof Model as a guard for the authenticated user.
        ->ignoring('Modules\Media\Http\Controllers\V1\MediaUploadController')
        ->ignoring('Modules\Media\Http\Controllers\V1\MediaListController');

    arch("module controllers should have Controller suffix [{$module}]")
        ->expect("Modules\\{$module}\\Http\\Controllers")
        ->toHaveSuffix('Controller');
}

/*
|--------------------------------------------------------------------------
| Module actions
|--------------------------------------------------------------------------
*/

foreach ($architectureModules as $module) {
    arch("module actions should have handle method [{$module}]")
        ->expect("Modules\\{$module}\\Actions")
        ->classes()
        ->toHaveMethod('handle');

    arch("module actions should have Action suffix [{$module}]")
        ->expect("Modules\\{$module}\\Actions")
        ->toHaveSuffix('Action');

    arch("module actions should only have construct and handle [{$module}]")
        ->expect("Modules\\{$module}\\Actions")
        ->classes()
        ->not->toHavePublicMethodsBesides(['__construct', 'handle']);

    arch("module actions should not use HTTP Request [{$module}]")
        ->expect(Request::class)
        ->not->toBeUsedIn("Modules\\{$module}\\Actions");

    arch("module actions should not use abort helpers [{$module}]")
        ->expect(['abort', 'abort_if', 'abort_unless'])
        ->not->toBeUsedIn("Modules\\{$module}\\Actions");
}

/*
|--------------------------------------------------------------------------
| Module requests
|--------------------------------------------------------------------------
*/

it('module list requests extend PaginationRequest', function (): void {
    $listRequests = glob(base_path('modules/*/app/Http/Requests/V1/*ListRequest.php')) ?: [];

    expect($listRequests)->not->toBeEmpty();

    foreach ($listRequests as $file) {
        $module = basename(dirname($file, 5));
        $request = basename($file, '.php');
        $class = "Modules\\{$module}\\Http\\Requests\\V1\\{$request}";

        expect($class)->toExtend(PaginationRequest::class);
    }
});

/*
|--------------------------------------------------------------------------
| Module services
|--------------------------------------------------------------------------
*/

foreach ($architectureModules as $module) {
    arch("module services should have Service suffix [{$module}]")
        ->expect("Modules\\{$module}\\Services")
        ->toHaveSuffix('Service');

    arch("module services should not use HTTP Request [{$module}]")
        ->expect(Request::class)
        ->not->toBeUsedIn("Modules\\{$module}\\Services");
}

/*
|--------------------------------------------------------------------------
| Module payloads
|--------------------------------------------------------------------------
*/

foreach ($architectureModules as $module) {
    arch("module payloads should have Payload suffix [{$module}]")
        ->expect("Modules\\{$module}\\Payloads")
        ->toHaveSuffix('Payload');

    arch("module payloads should have toArray method [{$module}]")
        ->expect("Modules\\{$module}\\Payloads")
        ->classes()
        ->toHaveMethod('toArray')
        // MediaUploadPayload is consumed field by field, not mass-assigned.
        ->ignoring('Modules\Media\Payloads\V1\MediaUploadPayload');
}

/*
|--------------------------------------------------------------------------
| Module requests
|--------------------------------------------------------------------------
*/

foreach ($architectureModules as $module) {
    arch("module requests should extend FormRequest and have rules [{$module}]")
        ->expect("Modules\\{$module}\\Http\\Requests")
        ->classes()
        ->toExtend(FormRequest::class)
        ->toHaveMethod('rules');

    arch("module requests should have Request suffix [{$module}]")
        ->expect("Modules\\{$module}\\Http\\Requests")
        ->toHaveSuffix('Request');
}

/*
|--------------------------------------------------------------------------
| Module resources, filters, providers and seeders
|--------------------------------------------------------------------------
*/

foreach ($architectureModules as $module) {
    arch("module resources should extend JsonResource [{$module}]")
        ->expect("Modules\\{$module}\\Http\\Resources")
        ->classes()
        ->toExtend(JsonResource::class);

    arch("module builders should extend BaseQueryBuilder [{$module}]")
        ->expect("Modules\\{$module}\\Builders")
        ->classes()
        ->toExtend(BaseQueryBuilder::class);

    arch("module providers should extend ServiceProvider [{$module}]")
        ->expect("Modules\\{$module}\\Providers")
        ->classes()
        ->toExtend(ServiceProvider::class);

    arch("module seeders should have run method [{$module}]")
        ->expect("Modules\\{$module}\\Database\\Seeders")
        ->classes()
        ->toHaveMethod('run');
}

/*
|--------------------------------------------------------------------------
| Module factories
|--------------------------------------------------------------------------
*/

foreach ($architectureModules as $module) {
    arch("module factories should extend Factory [{$module}]")
        ->expect("Modules\\{$module}\\Database\\Factories")
        ->classes()
        ->toExtend(Factory::class);
}

/*
|--------------------------------------------------------------------------
| Factory definition method
|--------------------------------------------------------------------------
|
| toHaveMethod() is satisfied by Factory's abstract definition(), so the
| check asserts that each factory declares the method itself.
|
*/

it('module factories should have definition method', function () use ($architectureModules): void {
    $violations = [];

    foreach ($architectureModules as $module) {
        $directory = dirname(__DIR__, 2)."/modules/{$module}/database/factories";

        if (! is_dir($directory)) {
            continue;
        }

        foreach (glob($directory.'/*.php') ?: [] as $file) {
            $class = "Modules\\{$module}\\Database\\Factories\\".basename($file, '.php');

            if (! class_exists($class)) {
                continue;
            }

            $declaringClass = (new ReflectionMethod($class, 'definition'))->getDeclaringClass()->getName();

            if ($declaringClass !== $class) {
                $violations[] = "{$class} does not declare definition()";
            }
        }
    }

    expect($violations)->toBeEmpty();
});

/*
|--------------------------------------------------------------------------
| Database
|--------------------------------------------------------------------------
*/

arch('seeders should have run method')
    ->expect('Database\Seeders')
    ->classes()
    ->toHaveMethod('run');

/*
|--------------------------------------------------------------------------
| Mortise preset
|--------------------------------------------------------------------------
|
| Boundary, public surface, allowed use, and cycles follow mortise.json.
| That file is the single source of the module boundary rules.
|
*/

// Larch registers its expectations as Pest macros at runtime, which the Pest
// PHPStan extension cannot see. These scoped ignores are the documented
// exception to the no-ignore convention until Larch ships PHPStan support.
// @phpstan-ignore method.notFound
arch()->preset()->mortise();

// The preset skips modules that are off and modules missing from
// allowed-use, so this guard keeps the boundary rules from passing vacuously.
// It requires every module to be listed, not to be active: a module that is
// off on purpose (a private module) must not turn the suite red.
it('every module is listed in mortise allowed-use', function (): void {
    $allowed = array_keys(MortiseConfig::read(base_path())->allowedUse ?? []);

    $modules = array_keys(larch()->moduleMap());

    expect($modules)->toEqualCanonicalizing($allowed);
});

// The preset checks only links between modules. App must not reach into a
// module's internals either: the internal layers are read from the real
// folders, the public surface from mortise.json.
$mortisePublicFolders = MortiseConfig::read(dirname(__DIR__, 2))->folders;

$moduleInternalNamespaces = [];

foreach ($architectureModules as $module) {
    foreach (glob(dirname(__DIR__, 2)."/modules/{$module}/app/*", GLOB_ONLYDIR) ?: [] as $directory) {
        if (in_array(basename($directory), $mortisePublicFolders, true)) {
            continue;
        }

        $moduleInternalNamespaces[] = "Modules\\{$module}\\".basename($directory);
    }
}

arch('app should not use module internals')
    ->expect('App')
    ->not->toUse($moduleInternalNamespaces);

/*
|--------------------------------------------------------------------------
| Larch app rules
|--------------------------------------------------------------------------
|
| These read the booted app: routes, models, and jobs. Existing violations
| are accepted through the Larch baseline, new ones fail the test.
|
*/

arch('api routes use auth middleware')
    ->expect(
        larch()->routes()
            ->prefixed('api')
            ->except(
                'api/v1/auth/forgot-password',
                'api/v1/auth/login',
                'api/v1/auth/register',
                'api/v1/auth/reset-password',
                'api/v1/auth/social/*/callback',
                'api/v1/auth/social/*/redirect',
                'api/v1/media/*/file',
                'api/v1/media/*/file/*',
            )
    )
    // @phpstan-ignore method.notFound
    ->toUseMiddleware('auth:sanctum');

// Both models are reached only through the authenticated user's own relations:
// devices are checked for ownership and social accounts come from the user
// relation, so no policy applies to them.
arch('every model has a policy')
    ->expect(larch()->models()->except(PersonalAccessToken::class, SocialAccount::class))
    // @phpstan-ignore method.notFound
    ->toHavePolicy();

arch('queued jobs define tries and timeout')
    ->expect(larch()->jobs()->queued())
    // @phpstan-ignore method.notFound
    ->toDefine('tries', 'timeout');

/*
|--------------------------------------------------------------------------
| Testing conventions
|--------------------------------------------------------------------------
|
| Unit tests (root and per-module) isolate pure logic: no database
| traits or model persistence. Reading config and container services
| is allowed. Database-backed behaviour belongs to a Feature suite,
| where RefreshDatabase is applied automatically.
|
*/

it('unit tests do not use the database', function (): void {
    $violations = [];

    $unitDirs = array_merge(
        glob(base_path('modules/*/tests/Unit'), GLOB_ONLYDIR) ?: [],
        [base_path('tests/Unit')]
    );

    foreach ($unitDirs as $unitDir) {
        if (! is_dir($unitDir)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($unitDir, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $content = (string) file_get_contents($file->getPathname());

            if (str_contains($content, 'RefreshDatabase') || str_contains($content, 'DatabaseTransactions')) {
                $path = str_replace('\\', '/', $file->getPathname());

                $violations[] = str_replace([base_path('modules/'), base_path().'/'], '', $path);
            }
        }
    }

    expect($violations)->toBeEmpty(
        sprintf(
            'The following unit tests use database traits and must move to a Feature suite: %s.',
            implode(', ', $violations)
        )
    );
});
