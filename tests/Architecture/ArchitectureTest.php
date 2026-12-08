<?php

declare(strict_types=1);

use App\Builders\BaseQueryBuilder;
use App\Http\Requests\PaginationRequest;
use App\Support\Modules\ModuleDependencyCheck;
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
use PHPUnit\Framework\Assert;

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

it('architecture module list is resolved', function () use ($architectureModules): void {
    expect($architectureModules)->not->toBeEmpty()
        ->toContain('IAM')
        ->toContain('Media');
});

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
| Module core structure
|--------------------------------------------------------------------------
*/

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

it('module scaffolds follow the kit folder structure', function (): void {
    $requiredFolders = [
        'app/Providers',
        'config',
        'database/factories',
        'database/migrations',
        'database/seeders',
        'routes',
        'tests/Feature',
        'tests/Unit',
    ];

    $modules = array_map(basename(...), glob(base_path('modules/*'), GLOB_ONLYDIR) ?: []);

    $missing = [];

    foreach ($modules as $module) {
        if (! is_file(base_path("modules/{$module}/module.json"))) {
            continue;
        }

        foreach ($requiredFolders as $folder) {
            if (! is_dir(base_path("modules/{$module}/{$folder}"))) {
                $missing[] = "{$module}/{$folder}";
            }
        }
    }

    expect($missing)->toBeEmpty();
});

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
}

/*
|--------------------------------------------------------------------------
| Abort helpers in actions
|--------------------------------------------------------------------------
|
| The arch() assertion did not detect an abort() call inside an action, so
| this rule is enforced with a tokenizer scan instead.
|
*/

/**
 * Find calls to the abort helpers in a PHP file.
 *
 * @return list<array{name: string, line: int}>
 */
function abortHelperCalls(string $path): array
{
    $tokens = token_get_all((string) file_get_contents($path));
    $significant = [];

    foreach ($tokens as $token) {
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $significant[] = $token;
    }

    $calls = [];

    foreach ($significant as $index => $token) {
        if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        $name = ltrim($token[1], '\\');

        if (! in_array($name, ['abort', 'abort_if', 'abort_unless'], true)) {
            continue;
        }

        if (($significant[$index + 1] ?? null) !== '(') {
            continue;
        }

        $previous = $significant[$index - 1] ?? null;

        if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
            continue;
        }

        $calls[] = ['name' => $name, 'line' => $token[2]];
    }

    return $calls;
}

it('module actions should not use abort helpers', function () use ($architectureModules): void {
    $violations = [];

    foreach ($architectureModules as $module) {
        $directory = dirname(__DIR__, 2)."/modules/{$module}/app/Actions";

        if (! is_dir($directory)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (abortHelperCalls($file->getPathname()) as $call) {
                $violations[] = sprintf(
                    '%s:%d calls %s()',
                    str_replace(dirname(__DIR__, 2).DIRECTORY_SEPARATOR, '', $file->getPathname()),
                    $call['line'],
                    $call['name']
                );
            }
        }
    }

    expect($violations)->toBeEmpty(implode(', ', $violations));
});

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
| Module isolation
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| Module isolation
|--------------------------------------------------------------------------
|
| A module may only use another module's public seams (Contracts, Models,
| Traits, Rules, see ADR-0045). The internal layers are read from the real
| directory structure so the list does not go stale.
|
*/

$moduleInternalNamespaces = [];

foreach ($architectureModules as $module) {
    foreach (glob(dirname(__DIR__, 2)."/modules/{$module}/app/*", GLOB_ONLYDIR) ?: [] as $directory) {
        $layer = basename($directory);

        if (in_array($layer, ['Contracts', 'Models', 'Traits', 'Rules'], true)) {
            continue;
        }

        $moduleInternalNamespaces[] = "Modules\\{$module}\\{$layer}";
    }
}

foreach ($architectureModules as $module) {
    $otherModuleInternals = array_values(array_filter(
        $moduleInternalNamespaces,
        static fn (string $namespace): bool => ! str_starts_with($namespace, "Modules\\{$module}\\")
    ));

    arch("modules should be isolated [{$module}]")
        ->expect("Modules\\{$module}\\*")
        ->not->toUse($otherModuleInternals);
}

arch('app should not use module internals')
    ->expect('App')
    ->not->toUse($moduleInternalNamespaces);

/*
|--------------------------------------------------------------------------
| Module communication (public API seam)
|--------------------------------------------------------------------------
|
| The rules below are manual it() tests, not arch() assertions, because a
| single arch() assertion cannot express them:
|
| - "Not used by OTHER modules" needs per-module self-exclusion. The arch()
|   toOnlyBeUsedIn()/toBeUsedIn() wildcards match every module, including
|   the owning one (the pattern regex is unanchored, `*` = one segment),
|   and ignoring() filters both sides of the check, so a cross-module
|   internal import would pass the "modules should be isolated" test
|   above. This enforces the module communication rule: models + contracts
|   are the public API seam of a module; Actions, Services, Payloads,
|   Support, Builders, Enums are internal layers that must not be imported
|   by another module. A per-module arch() loop could express this, but
|   the file-level scan below is kept because it also catches references
|   in non-class files (Routes, config-style arrays) and is easier to
|   audit.
| - File-level checks (seeder cross-calls, ListRequest extension) iterate
|   directories because not every module has every folder, and the arch()
|   pattern "*ListRequest" crashes the Symfony Finder on missing
|   directories (e.g. Media and Organization have no Requests folder).
|
| Do not refactor these back into arch() assertions without proving the
| constraint is still enforced.
|
|--------------------------------------------------------------------------
*/

/**
 * Extract cross-module references from a PHP file.
 *
 * The PHP tokenizer ignores comments, docblocks, and string literals, so only
 * `use` imports and fully qualified class names in executable code count.
 *
 * @return list<array{target: string, layer: string, line: int, reference: string}>
 */
function moduleCrossReferences(string $path, string $source): array
{
    $code = (string) file_get_contents($path);
    $tokens = token_get_all($code);
    $references = [];
    $expectNamespace = false;
    $expectUse = false;
    $useBuffer = '';
    $useLine = 0;

    foreach ($tokens as $index => $token) {
        if (is_string($token)) {
            if ($expectNamespace && in_array($token, [';', '{'], true)) {
                $expectNamespace = false;

                continue;
            }

            if ($expectUse) {
                $useBuffer .= $token;

                if ($token === ';') {
                    $expectUse = false;
                    $references = array_merge($references, moduleReferencesFromText(trim($useBuffer, "; \t\n\r\0\x0B"), $source, $useLine));
                }
            }

            continue;
        }

        [$id, $text, $line] = $token;

        if ($id === T_NAMESPACE) {
            $expectNamespace = true;

            continue;
        }

        if ($id === T_USE) {
            $next = $index + 1;

            while (isset($tokens[$next]) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $next++;
            }

            // A closure `use (...)` clause is not an import and must not
            // swallow the tokens that follow it.
            if (($tokens[$next] ?? null) === '(') {
                continue;
            }

            $expectUse = true;
            $useBuffer = '';
            $useLine = $line;

            continue;
        }

        if ($expectNamespace) {
            if ($text === ';') {
                $expectNamespace = false;
            }

            continue;
        }

        if ($expectUse) {
            if (in_array($id, [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $useBuffer .= $text;

            if ($text === ';') {
                $expectUse = false;
                $references = array_merge($references, moduleReferencesFromText(trim($useBuffer, "; \t\n\r\0\x0B"), $source, $useLine));
            }

            continue;
        }

        if (in_array($id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && str_contains($text, 'Modules\\')) {
            $references = array_merge($references, moduleReferencesFromText($text, $source, $line));
        }
    }

    return $references;
}

/**
 * Parse a single reference into a target module and layer.
 *
 * @return list<array{target: string, layer: string, line: int, reference: string}>
 */
function moduleReferencesFromText(string $text, string $source, int $line): array
{
    $text = preg_replace('/^(?:function|const)\s+/i', '', $text) ?? $text;
    $text = ltrim($text, '\\');

    if (preg_match('/^Modules\\\\([A-Za-z0-9_]+)\\\\/', $text, $matches) !== 1) {
        return [];
    }

    $target = $matches[1];

    if ($target === $source) {
        return [];
    }

    $rest = substr($text, strlen('Modules\\'.$target.'\\'));
    $layer = explode('\\', $rest)[0];

    return [['target' => $target, 'layer' => $layer, 'line' => $line, 'reference' => $text]];
}

it('modules only reference other modules through public layers', function (): void {
    $publicLayers = ['Contracts', 'Models', 'Traits', 'Rules'];

    $modules = array_map(basename(...), glob(base_path('modules/*'), GLOB_ONLYDIR) ?: []);

    $violations = [];

    foreach ($modules as $source) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(base_path("modules/{$source}"), FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (moduleCrossReferences($file->getPathname(), $source) as $reference) {
                if (in_array($reference['layer'], $publicLayers, true)) {
                    continue;
                }

                $violations[] = sprintf(
                    '%s:%d references Modules\%s\%s (allowed layers: %s)',
                    str_replace(base_path('modules/'), '', $file->getPathname()),
                    $reference['line'],
                    $reference['target'],
                    $reference['layer'],
                    implode(', ', $publicLayers)
                );
            }
        }
    }

    expect($violations)->toBeEmpty();
});

it('module seeders do not call seeders from other modules', function (): void {
    $modules = array_map(basename(...), glob(base_path('modules/*'), GLOB_ONLYDIR) ?: []);

    $violations = [];

    foreach ($modules as $source) {
        $seederDirectory = base_path("modules/{$source}/database/seeders");

        if (! is_dir($seederDirectory)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($seederDirectory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $content = (string) file_get_contents($file->getPathname());

            foreach ($modules as $target) {
                if ($source === $target) {
                    continue;
                }

                if (str_contains($content, "Modules\\{$target}\\Database\\Seeders\\")) {
                    $violations[] = sprintf(
                        '%s references %s seeder',
                        $file->getBasename(),
                        $target
                    );
                }
            }
        }
    }

    expect($violations)->toBeEmpty();
});

/*
|--------------------------------------------------------------------------
| Module dependencies
|--------------------------------------------------------------------------
|
| Modules declare their cross-module dependencies in the "requires" field
| of module.json. The rules below are manual it() tests, not arch()
| assertions, because they read manifest files and scan directories: the
| dependency graph lives in JSON, not in class references the arch()
| runner can see.
|
*/

/**
 * Read the "requires" field of a module.json manifest.
 *
 * @return list<string>
 */
function moduleRequires(string $path): array
{
    $json = is_file($path) ? file_get_contents($path) : false;

    if ($json === false) {
        return [];
    }

    $manifest = json_decode($json, true);

    if (! is_array($manifest) || ! isset($manifest['requires']) || ! is_array($manifest['requires'])) {
        return [];
    }

    return array_values(array_filter($manifest['requires'], is_string(...)));
}

it('module dependencies are declared in module.json', function (): void {
    $modules = array_map(basename(...), glob(base_path('modules/*'), GLOB_ONLYDIR) ?: []);
    $violations = [];

    foreach ($modules as $source) {
        $manifestPath = base_path("modules/{$source}/module.json");
        $declared = moduleRequires($manifestPath);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(base_path("modules/{$source}"), FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (moduleCrossReferences($file->getPathname(), $source) as $reference) {
                if (in_array($reference['target'], $declared, true)) {
                    continue;
                }

                $violations[] = sprintf(
                    '%s:%d uses Modules\%s but %s/module.json does not declare it in "requires"',
                    str_replace(base_path('modules/'), '', $file->getPathname()),
                    $reference['line'],
                    $reference['target'],
                    $source
                );
            }
        }
    }

    expect($violations)->toBeEmpty();
});

it('module dependencies pass validation (installed, enabled, acyclic)', function (): void {
    $result = app(ModuleDependencyCheck::class)();
    $failures = array_filter($result, fn (array $r): bool => $r['status'] === 'fail');

    expect($failures)->toBeEmpty(
        implode("\n", array_map(fn (array $f): string => $f['detail'], $failures))
    );
});

it('modules.core config key is explicitly defined', function (): void {
    expect(config()->has('modules.core'))->toBeTrue(
        'config/modules.php must define the "core" key — do not rely on test fallback defaults.'
    )->and(config()->array('modules.core'))->not->toBeEmpty();
});

it('core modules do not depend on business modules', function (): void {
    $coreModules = array_values(array_filter(
        config()->array('modules.core', ['IAM', 'Media']),
        is_string(...)
    ));
    $violations = [];

    foreach ($coreModules as $core) {
        $manifestPath = base_path("modules/{$core}/module.json");
        $declared = moduleRequires($manifestPath);

        $nonCoreDeps = array_diff($declared, $coreModules);

        if ($nonCoreDeps !== []) {
            $violations[] = sprintf('%s depends on business module(s): %s', $core, implode(', ', $nonCoreDeps));
        }
    }

    expect($violations)->toBeEmpty();
});

it('module folder name matches module.json name field exactly', function (): void {
    $modules = array_map(basename(...), glob(base_path('modules/*'), GLOB_ONLYDIR) ?: []);
    $violations = [];

    foreach ($modules as $folderName) {
        $manifestPath = base_path("modules/{$folderName}/module.json");

        if (! is_file($manifestPath)) {
            continue;
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $declaredName = null;

        if (is_array($manifest) && isset($manifest['name']) && is_string($manifest['name'])) {
            $declaredName = $manifest['name'];
        }

        if ($declaredName !== $folderName) {
            $violations[] = sprintf(
                'Folder "%s" has module.json name "%s" — must match exactly.',
                $folderName,
                $declaredName ?? ''
            );
        }
    }

    expect($violations)->toBeEmpty();
});

/*
|--------------------------------------------------------------------------
| Testing conventions
|--------------------------------------------------------------------------
|
| Unit tests (root and per-module) isolate pure logic: no database
| traits or model persistence — reading config and container services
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
