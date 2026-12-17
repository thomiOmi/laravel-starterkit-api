<?php

declare(strict_types=1);

namespace Modules\Media\Providers;

use Illuminate\Console\Command;
use Illuminate\Image\ImageManager;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Media\Console\Commands\MediaCleanupCommand;
use Modules\Media\Console\Commands\MediaRegenerateCommand;
use Modules\Media\Console\Commands\MediaReprocessCommand;
use Modules\Media\Support\Downloaders\DefaultDownloader;
use Modules\Media\Support\Downloaders\DnsHostResolver;
use Modules\Media\Support\Downloaders\HostResolver;
use Modules\Media\Support\Downloaders\MediaDownloader;
use Modules\Media\Support\FileNamer\DefaultFileNamer;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\FileRemover\DefaultFileRemover;
use Modules\Media\Support\FileRemover\MediaFileRemover;
use Modules\Media\Support\Image\MediaImagickDriver;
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
use RuntimeException;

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
        $this->app->singleton(fn (): MediaPrefix => new DefaultMediaPrefix);

        parent::register();

        $this->app->singleton(function (): MediaUrlGenerator {
            $strategy = $this->resolveStrategy('media.urls.generator', DefaultUrlGenerator::class, MediaUrlGenerator::class);
            throw_unless($strategy instanceof MediaUrlGenerator, InvalidArgumentException::class, 'Invalid media strategy instance configured for [media.urls.generator].');

            return $strategy;
        });
        $this->app->singleton(function (): MediaPathGenerator {
            $strategy = $this->resolveStrategy('media.storage.path_generator', DefaultPathGenerator::class, MediaPathGenerator::class);
            throw_unless($strategy instanceof MediaPathGenerator, InvalidArgumentException::class, 'Invalid media strategy instance configured for [media.storage.path_generator].');

            return $strategy;
        });
        $this->app->singleton(function (): MediaFileNamer {
            $strategy = $this->resolveStrategy('media.storage.file_namer', DefaultFileNamer::class, MediaFileNamer::class);
            throw_unless($strategy instanceof MediaFileNamer, InvalidArgumentException::class, 'Invalid media strategy instance configured for [media.storage.file_namer].');

            return $strategy;
        });
        $this->app->singleton(HostResolver::class, DnsHostResolver::class);
        $this->app->singleton(function (): MediaDownloader {
            $strategy = $this->resolveStrategy('media.downloader.driver', DefaultDownloader::class, MediaDownloader::class);
            throw_unless($strategy instanceof MediaDownloader, InvalidArgumentException::class, 'Invalid media strategy instance configured for [media.downloader.driver].');

            return $strategy;
        });
        $this->app->singleton(function (): MediaFileRemover {
            $strategy = $this->resolveStrategy('media.storage.file_remover', DefaultFileRemover::class, MediaFileRemover::class);
            throw_unless($strategy instanceof MediaFileRemover, InvalidArgumentException::class, 'Invalid media strategy instance configured for [media.storage.file_remover].');

            return $strategy;
        });
        $this->app->singleton(function (): MediaScanner {
            $enabled = config()->boolean('media.scanner.enabled', true);

            $scanner = $enabled
                ? $this->resolveStrategy('media.scanner.driver', NullScanner::class, MediaScanner::class)
                : new NullScanner;

            throw_unless($scanner instanceof MediaScanner, InvalidArgumentException::class, 'Invalid media strategy instance configured for [media.scanner.driver].');

            // The default scanner intentionally does nothing. In production,
            // "enabled" expresses intent: disabling scanning is an explicit
            // operator choice that is only warned about, while enabling it
            // with a no-op scanner is a contradiction and fails hard.
            if ($this->app->environment('production')) {
                if (! $enabled) {
                    Log::warning('Media malware scanning is disabled: media.scanner.enabled is false.');
                } elseif ($scanner instanceof NullScanner) {
                    throw new RuntimeException('Media malware scanning is disabled: NullScanner is bound while media.scanner.enabled is true. Configure media.scanner.driver with a real MediaScanner implementation or set media.scanner.enabled to false.');
                }
            }

            return $scanner;
        });
    }

    /**
     * Resolve a configured media strategy through the container.
     *
     * Invalid configured classes fail loud instead of silently falling back
     * to a default: a typo must never be able to swap a security-relevant
     * strategy (such as the scanner) for a no-op without a signal. The
     * instance is re-checked against the contract by each singleton closure
     * because the container can hold an instance binding of any type.
     *
     * @param  class-string  $defaultClass
     * @param  class-string<object>  $contract
     */
    private function resolveStrategy(string $configKey, string $defaultClass, string $contract): object
    {
        $class = config()->string($configKey, $defaultClass);

        throw_unless(is_a($class, $contract, true), InvalidArgumentException::class, "Invalid media strategy class [{$class}] configured for [{$configKey}]: must implement [{$contract}].");

        $instance = $this->app->make($class);

        throw_unless($instance instanceof $contract, InvalidArgumentException::class, "Invalid media strategy class [{$class}] configured for [{$configKey}]: must implement [{$contract}].");

        return $instance;
    }
}
