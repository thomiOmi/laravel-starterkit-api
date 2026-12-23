<?php

declare(strict_types=1);

use Pest\Rector\Set\PestSetList;
use Rector\Config\RectorConfig;
use RectorLaravel\Rector\FuncCall\RemoveDumpDataDeadCodeRector;
use RectorLaravel\Set\LaravelSetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/app',
        __DIR__.'/bootstrap/app.php',
        __DIR__.'/bootstrap/providers.php',
        __DIR__.'/routes',
        __DIR__.'/config',
        __DIR__.'/tests',
        __DIR__.'/database',
        __DIR__.'/lang',
        __DIR__.'/modules/*/app',
        __DIR__.'/modules/*/routes',
        __DIR__.'/modules/*/config',
        __DIR__.'/modules/*/tests',
        __DIR__.'/modules/*/database',
        __DIR__.'/modules/*/lang',
    ])
    ->withPhpSets()
    ->withComposerBased(laravel: true, phpunit: true, pest: true)
    // phpstan.neon is auto-loaded; extensions are ignored on purpose.
    // Do not pass it to withPHPStanConfigs(): Larastan's extension parameters
    // are not registered in Rector's PHPStan container and abort the run.
    ->withImportNames(removeUnusedImports: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        privatization: true,
        codingStyle: true,
        laravelCodeQuality: true,
        laravelCollection: true,
        laravelTypeDeclarations: true,
        laravelTesting: true,
        typeDeclarationDocblocks: true,
    )
    ->withConfiguredRule(RemoveDumpDataDeadCodeRector::class, ['dd', 'dump', 'ray'])
    ->withSets([
        PestSetList::CODING_STYLE,
        LaravelSetList::LARAVEL_ARRAYACCESS_TO_METHOD_CALL,
        LaravelSetList::LARAVEL_ARRAY_STR_FUNCTION_TO_STATIC_CALL,
        LaravelSetList::LARAVEL_CONTAINER_STRING_TO_FULLY_QUALIFIED_NAME,
        LaravelSetList::LARAVEL_ELOQUENT_MAGIC_METHOD_TO_QUERY_BUILDER,
        LaravelSetList::LARAVEL_FACADE_ALIASES_TO_FULL_NAMES,
        LaravelSetList::LARAVEL_IF_HELPERS,
    ])
    ->withParallel(maxNumberOfProcess: 4)
    ->withSkip([
        // Carbon::parse with its InvalidFormatException catch is intentional here.
        __DIR__.'/app/Concerns/FormatDate.php',
        // The morph migration keeps literal class names: a renamed class
        // must not change which stored values it normalizes.
        __DIR__.'/database/migrations/2026_12_24_000001_normalize_morph_types_to_aliases.php',
    ]);
