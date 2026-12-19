<?php

declare(strict_types=1);

namespace Modules\Media\Providers;

use Illuminate\Console\Command;
use Illuminate\Image\ImageManager;
use Modules\Media\Console\Commands\MediaCleanupCommand;
use Modules\Media\Console\Commands\MediaRegenerateCommand;
use Modules\Media\Console\Commands\MediaReprocessCommand;
use Modules\Media\Support\Downloaders\DnsHostResolver;
use Modules\Media\Support\Downloaders\HostResolver;
use Modules\Media\Support\Image\MediaImagickDriver;
use Modules\Media\Support\Prefix\DefaultMediaPrefix;
use Modules\Media\Support\Prefix\MediaPrefix;
use Nwidart\Modules\Support\ModuleServiceProvider;
use Override;

class MediaServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Media';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'media';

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
     * Artisan command classes to register (add module commands here).
     *
     * @var class-string<Command>[]
     */
    protected array $commands = [
        MediaCleanupCommand::class,
        MediaReprocessCommand::class,
        MediaRegenerateCommand::class,
    ];

    /**
     * Register the driver-specific metadata stripping used by uploads.
     */
    #[Override]
    public function boot(): void
    {
        parent::boot();

        // Register the imagick driver lazily: resolving the image manager here
        // would defeat its deferred provider on every request. extend() also
        // decorates an already-resolved manager, so boot order cannot leave an
        // unextended instance in the container for the rest of the request.
        // GD needs no override: it drops metadata while encoding by itself.
        $this->app->extend('image', static function (ImageManager $manager): ImageManager {
            $manager->extend('imagick', fn (): MediaImagickDriver => new MediaImagickDriver);

            return $manager;
        });
    }

    /**
     * Register any application services.
     */
    #[Override]
    public function register(): void
    {
        // Bound before parent::register(): module commands are resolved during
        // that call, so constructor dependencies of commands must already be
        // available in the container.
        $this->app->singleton(MediaPrefix::class, DefaultMediaPrefix::class);

        parent::register();

        $this->app->singleton(HostResolver::class, DnsHostResolver::class);
    }
}
