<?php

declare(strict_types=1);

use App\Models\Sanctum\PersonalAccessToken;
use Modules\IAM\Models\SocialAccount;
use Nwidart\Larch\Mortise\MortiseConfig;

use function Nwidart\Larch\larch;

$architectureModules = architectureModules();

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
            ),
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

// Listeners of our own events must be queued. Framework listeners are out of
// scope: the email verification listener is not queued and is not ours.
arch('listeners are queued')
    ->expect(larch()->listenersOf('App\Events\*', 'Modules\*\Events\*'))
    // @phpstan-ignore method.notFound
    ->toBeQueued();
