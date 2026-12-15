<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Module Test Group
|--------------------------------------------------------------------------
|
| This file is included by the root tests/Pest.php registry, which
| discovers per-module Pest.php files automatically. It only adds the
| module:{alias} group to this module's suites; the TestCase class and
| RefreshDatabase trait come from the generic bindings in the root file,
| so do not add extend()/use() calls here. Paths in in() use __DIR__ so
| they resolve from this file regardless of which file includes it.
|
*/

pest()
    ->group('module:media')
    ->in(__DIR__.'/Feature', __DIR__.'/Unit');
