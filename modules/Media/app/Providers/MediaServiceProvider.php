<?php

declare(strict_types=1);

namespace Modules\Media\Providers;

use Illuminate\Console\Command;
use Modules\Media\Console\Commands\MediaCleanupCommand;
use Modules\Media\Console\Commands\MediaRegenerateCommand;
use Modules\Media\Console\Commands\MediaReprocessCommand;
use Modules\Media\Support\Downloaders\DefaultDownloader;
use Modules\Media\Support\Downloaders\MediaDownloader;
use Modules\Media\Support\FileNamer\DefaultFileNamer;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\FileRemover\DefaultFileRemover;
use Modules\Media\Support\FileRemover\MediaFileRemover;
use Modules\Media\Support\PathGenerator\DefaultPathGenerator;
use Modules\Media\Support\PathGenerator\MediaPathGenerator;
use Modules\Media\Support\Prefix\DefaultMediaPrefix;
use Modules\Media\Support\Prefix\MediaPrefix;
use Modules\Media\Support\Scanners\MediaScanner;
use Modules\Media\Support\Scanners\NullScanner;
use Modules\Media\Support\UrlGenerator\DefaultUrlGenerator;
use Modules\Media\Support\UrlGenerator\MediaUrlGenerator;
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
     * Register any application services.
     */
    #[Override]
    public function register(): void
    {
        // Bound before parent::register(): module commands are resolved during
        // that call, so constructor dependencies of commands must already be
        // available in the container.
        $this->app->singleton(fn (): MediaPrefix => new DefaultMediaPrefix);

        parent::register();

        $this->app->singleton(function (): MediaUrlGenerator {
            $class = config()->string('media.urls.generator', DefaultUrlGenerator::class);

            if (! is_a($class, MediaUrlGenerator::class, true)) {
                $class = DefaultUrlGenerator::class;
            }

            return new $class;
        });
        $this->app->singleton(function (): MediaPathGenerator {
            $class = config()->string('media.storage.path_generator', DefaultPathGenerator::class);

            if (! is_a($class, MediaPathGenerator::class, true)) {
                $class = DefaultPathGenerator::class;
            }

            // Resolved through the container so each generator receives its
            // own constructor dependencies (e.g. the media prefix strategy).
            $generator = $this->app->make($class);

            return $generator instanceof MediaPathGenerator
                ? $generator
                : $this->app->make(DefaultPathGenerator::class);
        });
        $this->app->singleton(function (): MediaFileNamer {
            $class = config()->string('media.storage.file_namer', DefaultFileNamer::class);

            if (! is_a($class, MediaFileNamer::class, true)) {
                $class = DefaultFileNamer::class;
            }

            return new $class;
        });
        $this->app->singleton(function (): MediaDownloader {
            $class = config()->string('media.downloader.class', DefaultDownloader::class);

            if (! is_a($class, MediaDownloader::class, true)) {
                $class = DefaultDownloader::class;
            }

            return new $class;
        });
        $this->app->singleton(function (): MediaFileRemover {
            $class = config()->string('media.storage.file_remover', DefaultFileRemover::class);

            if (! is_a($class, MediaFileRemover::class, true)) {
                $class = DefaultFileRemover::class;
            }

            return new $class;
        });
        $this->app->singleton(function (): MediaScanner {
            $class = config()->string('media.scanner', NullScanner::class);

            if (! is_a($class, MediaScanner::class, true)) {
                $class = NullScanner::class;
            }

            return new $class;
        });
    }
}
