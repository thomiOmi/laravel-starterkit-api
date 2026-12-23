<?php

declare(strict_types=1);

namespace Modules\Media\Support;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Manager;
use InvalidArgumentException;
use Modules\Media\Support\Conversions\WidthCalculator\FixedWidthCalculator;
use Modules\Media\Support\Conversions\WidthCalculator\WidthCalculator;
use Modules\Media\Support\Downloaders\DefaultDownloader;
use Modules\Media\Support\Downloaders\MediaDownloader;
use Modules\Media\Support\FileNamer\DefaultFileNamer;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\FileRemover\DefaultFileRemover;
use Modules\Media\Support\FileRemover\MediaFileRemover;
use Modules\Media\Support\PathGenerator\DefaultPathGenerator;
use Modules\Media\Support\PathGenerator\MediaPathGenerator;
use Modules\Media\Support\Placeholders\BlurredPlaceholder;
use Modules\Media\Support\Placeholders\TinyPlaceholderGenerator;
use Modules\Media\Support\Scanners\MediaScanner;
use Modules\Media\Support\Scanners\NullScanner;
use Modules\Media\Support\UrlGenerator\DefaultUrlGenerator;
use Modules\Media\Support\UrlGenerator\MediaUrlGenerator;
use RuntimeException;

/**
 * Resolves the module's swappable strategies.
 *
 * One place reads the media config, so a typo in a configured class fails
 * loudly instead of silently swapping a security-relevant strategy for a
 * no-op. A contract bound in the container wins over config, which is how
 * tests install fakes.
 */
#[Singleton]
final class MediaManager extends Manager
{
    /**
     * Path generator for one model type.
     *
     * Per-model overrides are checked before the global strategy, matching
     * the documented media.storage.custom_path_generators precedence.
     *
     * @param string|null $modelType Morph alias or class stored in media.model_type.
     *
     * @throws InvalidArgumentException When the per-model generator is not a MediaPathGenerator.
     */
    public function pathGenerator(?string $modelType = null): MediaPathGenerator
    {
        $custom = $this->customPathGenerator($modelType);

        if ($custom instanceof MediaPathGenerator) {
            return $custom;
        }

        /** @var MediaPathGenerator $generator */
        $generator = $this->resolveStrategy(MediaPathGenerator::class, 'path_generator');

        return $generator;
    }

    public function fileNamer(): MediaFileNamer
    {
        return $this->resolveStrategy(MediaFileNamer::class, 'file_namer');
    }

    public function urlGenerator(): MediaUrlGenerator
    {
        return $this->resolveStrategy(MediaUrlGenerator::class, 'url_generator');
    }

    public function fileRemover(): MediaFileRemover
    {
        return $this->resolveStrategy(MediaFileRemover::class, 'file_remover');
    }

    public function downloader(): MediaDownloader
    {
        return $this->resolveStrategy(MediaDownloader::class, 'downloader');
    }

    /**
     * Scanner used before storing an upload.
     *
     * Only local and testing environments may run without malware scanning:
     * a disabled or no-op scanner fails the upload everywhere else instead
     * of passing as protection.
     *
     * @throws RuntimeException When a shared environment would use the no-op scanner.
     */
    public function scanner(): MediaScanner
    {
        $scanner = $this->resolveStrategy(MediaScanner::class, 'scanner');

        throw_if(! $this->isLocalOrTesting() && $scanner instanceof NullScanner, RuntimeException::class, 'Media malware scanning is disabled: NullScanner is bound. Configure media.scanner.driver with a real MediaScanner implementation; running outside local and testing without malware scanning is not supported.');

        return $scanner;
    }

    public function widthCalculator(): WidthCalculator
    {
        $configured = config()->string('media.responsive.generator', FixedWidthCalculator::class);

        throw_unless(is_a($configured, WidthCalculator::class, true), InvalidArgumentException::class, "Invalid media width calculator class [{$configured}] configured for [media.responsive.generator].");

        $calculator = $this->container->make($configured);

        throw_unless($calculator instanceof WidthCalculator, InvalidArgumentException::class, "Invalid media width calculator class [{$configured}] configured for [media.responsive.generator].");

        return $calculator;
    }

    public function placeholderGenerator(): TinyPlaceholderGenerator
    {
        $configured = config()->string('media.placeholder.generator', BlurredPlaceholder::class);

        throw_unless(is_a($configured, TinyPlaceholderGenerator::class, true), InvalidArgumentException::class, "Invalid media placeholder generator class [{$configured}] configured for [media.placeholder.generator].");

        $generator = $this->container->make($configured);

        throw_unless($generator instanceof TinyPlaceholderGenerator, InvalidArgumentException::class, "Invalid media placeholder generator class [{$configured}] configured for [media.placeholder.generator].");

        return $generator;
    }

    public function getDefaultDriver(): string
    {
        return 'path_generator';
    }

    protected function createPathGeneratorDriver(): MediaPathGenerator
    {
        return $this->fromConfig('media.storage.path_generator', DefaultPathGenerator::class, MediaPathGenerator::class);
    }

    protected function createFileNamerDriver(): MediaFileNamer
    {
        return $this->fromConfig('media.storage.file_namer', DefaultFileNamer::class, MediaFileNamer::class);
    }

    protected function createUrlGeneratorDriver(): MediaUrlGenerator
    {
        return $this->fromConfig('media.urls.generator', DefaultUrlGenerator::class, MediaUrlGenerator::class);
    }

    protected function createFileRemoverDriver(): MediaFileRemover
    {
        return $this->fromConfig('media.storage.file_remover', DefaultFileRemover::class, MediaFileRemover::class);
    }

    protected function createDownloaderDriver(): MediaDownloader
    {
        return $this->fromConfig('media.downloader.driver', DefaultDownloader::class, MediaDownloader::class);
    }

    protected function createScannerDriver(): MediaScanner
    {
        if (! config()->boolean('media.scanner.enabled', true)) {
            return new NullScanner;
        }

        return $this->fromConfig('media.scanner.driver', NullScanner::class, MediaScanner::class);
    }

    /**
     * Resolve a strategy from the container override or from its config.
     *
     * @template T of object
     *
     * @param class-string<T> $contract
     *
     * @return T
     */
    private function resolveStrategy(string $contract, string $driver): object
    {
        if ($this->container->bound($contract)) {
            $bound = $this->container->make($contract);

            throw_unless($bound instanceof $contract, InvalidArgumentException::class, "Container binding for [{$contract}] must implement it.");

            return $bound;
        }

        $strategy = $this->driver($driver);

        throw_unless($strategy instanceof $contract, InvalidArgumentException::class, "Driver [{$driver}] must implement [{$contract}].");

        return $strategy;
    }

    /**
     * Build a strategy from config, rejecting classes that do not implement it.
     *
     * @template T of object
     *
     * @param class-string<T> $contract
     * @param class-string    $defaultClass
     *
     * @return T
     */
    private function fromConfig(string $configKey, string $defaultClass, string $contract): object
    {
        $class = config()->string($configKey, $defaultClass);

        throw_unless(is_a($class, $contract, true), InvalidArgumentException::class, "Invalid media strategy class [{$class}] configured for [{$configKey}]: must implement [{$contract}].");

        $instance = $this->container->make($class);

        throw_unless($instance instanceof $contract, InvalidArgumentException::class, "Invalid media strategy class [{$class}] configured for [{$configKey}]: must implement [{$contract}].");

        return $instance;
    }

    /**
     * Per-model path generator override, if one is configured for the type.
     *
     * @throws InvalidArgumentException When the configured class is not a MediaPathGenerator.
     */
    private function customPathGenerator(?string $modelType): ?MediaPathGenerator
    {
        $overrides = config()->array('media.storage.custom_path_generators', []);

        if ($modelType === null || $modelType === '' || ! array_key_exists($modelType, $overrides)) {
            return null;
        }

        $class = $overrides[$modelType];

        throw_unless(is_string($class) && is_a($class, MediaPathGenerator::class, true), InvalidArgumentException::class, 'Invalid media path generator class configured for model type ['.$modelType.'].');

        $custom = $this->container->make($class);

        throw_unless($custom instanceof MediaPathGenerator, InvalidArgumentException::class, 'Invalid media path generator class configured for model type ['.$modelType.'].');

        return $custom;
    }

    /**
     * Whether the environment is one where the no-op scanner is allowed.
     *
     * An unbound environment counts as shared: the guard fails closed.
     */
    private function isLocalOrTesting(): bool
    {
        return $this->container->bound('env')
            && in_array($this->container->make('env'), ['local', 'testing'], true);
    }
}
