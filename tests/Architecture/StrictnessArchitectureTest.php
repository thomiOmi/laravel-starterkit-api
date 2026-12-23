<?php

declare(strict_types=1);

$architectureModuleNamespaces = architectureModuleNamespaces();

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
