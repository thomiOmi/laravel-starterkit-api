<?php

declare(strict_types=1);

namespace Modules\IAM\Providers;

use App\Concerns\HasModuleMorphMap;
use Modules\IAM\Models\User;
use Nwidart\Modules\Support\ModuleServiceProvider;
use Override;

/**
 * Wires the IAM module into the framework.
 *
 * The nWidart base class handles module config merge, migrations, views,
 * and translations. This provider declares the module name, merges the
 * IAM-owned Spatie permission config under the `permission` key and registers
 * the module route provider.
 */
class IAMServiceProvider extends ModuleServiceProvider
{
    use HasModuleMorphMap;

    /** The name of the module. */
    protected string $name = 'IAM';

    /** The lowercase version of the module name. */
    protected string $nameLower = 'iam';

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * Bootstrap any application services.
     */
    #[Override]
    public function boot(): void
    {
        parent::boot();

        $this->configureMorphMap();
    }

    /**
     * Register the morph aliases stored in polymorphic columns.
     *
     * Aliases keep the stored values short and stable when a class is
     * renamed. Rows written before the map existed hold class names, and a
     * data migration normalizes them.
     */
    protected function configureMorphMap(): void
    {
        $this->registerMorphMap([
            'user' => User::class,
        ]);
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(
            module_path($this->name, 'config/permission.php'),
            'permission',
        );
    }
}
