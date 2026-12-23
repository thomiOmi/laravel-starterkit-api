<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use InvalidArgumentException;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Enums\Fit;
use Modules\Media\Enums\ImageFormat;
use Modules\Media\Enums\MediaProcessingStatus;
use Modules\Media\Events\ConversionHasBeenCompleted;
use Modules\Media\Events\ConversionWillStart;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Exceptions\MediaConversionDefinitionRejected;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Conversions\ImageGenerators\ImageGenerator;
use Modules\Media\Support\Conversions\ImageGenerators\RasterImageGenerator;
use Modules\Media\Support\Conversions\Manipulations;
use Modules\Media\Support\Detection\AnimatedImage;
use Modules\Media\Support\Image\MediaImageFactory;
use Modules\Media\Support\MediaManager;
use Modules\Media\Support\StorageOptions;
use Modules\Media\Support\TemporaryFiles;
use RuntimeException;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Generates configured image conversions for a media item.
 *
 * One engine serves named conversions, responsive derivatives, and
 * on-demand modifiers: callers differ only in where the definition comes
 * from and where the generated file is written.
 */
final readonly class ConversionService
{
    public function __construct(
        private ConversionDispatchService $dispatcher,
        private ProcessingReportService $status,
    ) {}

    /**
     * Effective conversion definitions eligible for this media.
     *
     * Eligibility includes the performOnCollections filter, image-generator
     * support for the mime type, and the animated-source gate.
     *
     * @return array<string, Conversion>
     */
    public function definitionsFor(Media $media): array
    {
        if (! str_starts_with($media->mime_type, 'image/')) {
            return [];
        }

        if (! $this->supportsType($media->mime_type)) {
            return [];
        }

        $definitions = $this->resolveDefinitions($media);
        $result = [];
        $animated = null;

        foreach ($definitions as $name => $definition) {
            if ($definition->performOnCollections !== [] && ! in_array($media->collection_name, $definition->performOnCollections, true)) {
                continue;
            }

            $animated ??= $this->isAnimatedSource($media);

            if ($animated && ! $definition->allowAnimated) {
                continue;
            }

            $result[$name] = $definition;
        }

        return $result;
    }

    /**
     * Whether a configured image generator can decode the given mime type.
     *
     * Used by the upload guards: a type the driver can decode will reach the
     * image pipeline, so its dimensions must be verifiable first.
     */
    public function supportsType(string $mimeType): bool
    {
        return $this->resolveGenerator($mimeType) instanceof ImageGenerator;
    }

    /**
     * Names of the conversions configured for this media, including those
     * that subsequently fail to generate.
     *
     * @param array<string, Conversion>|null $definitions Reuse an already resolved set.
     *
     * @return list<string>
     */
    public function configuredNames(Media $media, ?array $definitions = null): array
    {
        return array_keys($definitions ?? $this->definitionsFor($media));
    }

    /**
     * Generate all eligible conversions for the given media.
     *
     * @return array<string, bool> Map of conversion name to true for conversions generated in this run.
     */
    public function generate(Media $media): array
    {
        $results = [];
        $definitions = $this->definitionsFor($media);

        if ($definitions === []) {
            return $results;
        }

        // One source read and one animation probe for the whole batch: every
        // conversion would otherwise repeat both on the same bytes.
        $sharedSource = $this->copySourceToTemp($media);
        $animated = $this->isAnimatedSource($media);

        try {
            foreach ($definitions as $name => $definition) {
                if ($this->generateOne($media, $definition, sharedSource: $sharedSource, animated: $animated)) {
                    $results[$name] = true;
                }
            }
        } finally {
            if (is_file($sharedSource)) {
                File::delete($sharedSource);
            }
        }

        return $results;
    }

    /**
     * Generate a single named conversion using the model definitions.
     *
     * Returns null when the conversion is not defined or not eligible for
     * this media, and false when generation was attempted but failed.
     */
    public function generateNamed(Media $media, string $name, ?string $expectedFileName = null): ?bool
    {
        $definitions = $this->definitionsFor($media);

        if (! array_key_exists($name, $definitions)) {
            return null;
        }

        return $this->generateOne($media, $definitions[$name], $expectedFileName);
    }

    /**
     * Generate one conversion definition into its conventional storage path.
     */
    public function generateOne(Media $media, Conversion $conversion, ?string $expectedFileName = null, ?string $sharedSource = null, ?bool $animated = null): bool
    {
        $disk = $media->getConversionsDisk();
        $stem = pathinfo(resolve(MediaManager::class)->fileNamer()->conversionFileName($media->file_name, $conversion), PATHINFO_FILENAME);
        $targetPath = $media->getConversionsDirectory().'/'.$stem.'.'.$this->outputExtension($media, $conversion);

        return $this->generateToPath($media, $conversion, $targetPath, $disk, $expectedFileName, $sharedSource, $animated);
    }

    /**
     * Generate one conversion definition into an explicit target path.
     *
     * Used by the on-demand modifier endpoint, which writes into the derived
     * cache directory instead of the named conversions directory.
     */
    public function generateToPath(Media $media, Conversion $conversion, string $targetPath, string $disk, ?string $expectedFileName = null, ?string $sharedSource = null, ?bool $animated = null): bool
    {
        $this->initializeFlags($media);
        $tempPath = $sharedSource;
        $ownsSourceTemp = $tempPath === null;
        $sourceCopy = null;
        $decodedPath = null;
        $started = false;

        try {
            $tempPath ??= $this->copySourceToTemp($media);
            event(new ConversionWillStart($media, $conversion, $tempPath));
            $started = true;

            $generator = $this->resolveGenerator($media->mime_type);
            throw_unless($generator instanceof ImageGenerator, RuntimeException::class, 'No image generator supports this media type.');

            // The shared batch source belongs to every definition, so each
            // generator gets its own copy: a generator that rewrites its
            // input must not corrupt the definitions that follow.
            if (! $ownsSourceTemp) {
                $sourceCopy = TemporaryFiles::create('media-conversion');
                throw_unless(File::copy($tempPath, $sourceCopy), RuntimeException::class, 'The conversion source could not be copied.');
            }

            $decodedPath = $generator->convert($sourceCopy ?? $tempPath, $conversion);
            $animated ??= $this->isAnimatedSource($media);

            // Only pay the extra resources of decoding every animation frame
            // when the definition actually allows animated output.
            $image = $this->imageManager($animated && $conversion->allowAnimated)->decodePath($decodedPath);

            if ($animated && ! $conversion->allowAnimated) {
                // Deterministic first frame for static derivatives.
                $image = $image->removeAnimation(0);
            }

            if (! $animated) {
                $image = $image->orient();
            }

            $image = Manipulations::applyPipeline(
                $image,
                Manipulations::legacyToPipeline(is_array($media->manipulations) ? $media->manipulations : []),
            );
            $image = Manipulations::applyPipeline($image, $conversion->manipulationPipeline);

            $image = $this->applySizing($image, $conversion);

            $encoded = $image->encodeUsingFormat($this->outputImageFormat($media, $conversion)->interventionFormat(), quality: $conversion->quality);

            $stored = Storage::disk($disk)->put($targetPath, $encoded->toString(), StorageOptions::forVisibility($media->visibility->value));
            throw_if($stored === false, RuntimeException::class, __('validation.media_store_failed'));

            if ($conversion->cacheOnly) {
                $this->pruneDerivedCache($media, $disk, $targetPath);
            }

            if ($this->setFlag($media, $conversion, true, $expectedFileName)) {
                event(new ConversionHasBeenCompleted($media, $conversion, true));

                return true;
            }

            return false;
        } catch (Throwable $throwable) {
            // Failures before ConversionWillStart (unreadable/missing source)
            // are infrastructure failures: let the caller (queue job) retry
            // them instead of recording a deterministic conversion failure.
            throw_unless($started, $throwable);

            Log::warning('Media conversion failed.', [
                'media_id'   => $media->id,
                'conversion' => $conversion->name,
                'error'      => $throwable->getMessage(),
            ]);

            if ($this->setFlag($media, $conversion, false, $expectedFileName)) {
                event(new ConversionHasBeenCompleted($media, $conversion, false));
            }

            return false;
        } finally {
            if ($ownsSourceTemp && is_string($tempPath) && is_file($tempPath)) {
                File::delete($tempPath);
            }

            if (is_string($sourceCopy) && $sourceCopy !== $decodedPath && is_file($sourceCopy)) {
                File::delete($sourceCopy);
            }

            if (is_string($decodedPath) && $decodedPath !== $tempPath && is_file($decodedPath)) {
                File::delete($decodedPath);
            }
        }
    }

    /**
     * Ensure the generated-conversions column holds a JSON object.
     *
     * Atomic JSON path updates require a non-null object to add keys to;
     * the keys themselves are only created when a conversion is attempted,
     * so key presence means "attempted" for status aggregation. An empty
     * PHP array is stored as a JSON array, which JSON path updates cannot
     * extend, so it is rewritten as an object.
     */
    public function initializeFlags(Media $media): void
    {
        if (! is_array($media->generated_conversions) || $media->generated_conversions === []) {
            DB::table($media->getTable())
                ->where('id', $media->getKey())
                ->update(['generated_conversions' => '{}']);
            $media->refresh();
        }
    }

    /**
     * Plan and dispatch generation work for a media item.
     *
     * Each planned conversion honors its own queue mode (queued, nonQueued,
     * or deferred; the config default applies when none is set), with an
     * optional force override for callers such as the reprocess command.
     * Responsive generation follows the queued default unless forced inline.
     */
    public function dispatch(Media $media, ?string $queueName = null, ?bool $forceQueued = null): void
    {
        $definitions = $this->definitionsFor($media);
        $responsiveTargets = $this->responsiveTargetNames($media, $definitions);
        $responsivePlanned = $responsiveTargets !== [];

        if ($definitions === [] && ! $responsivePlanned) {
            return;
        }

        $names = array_keys($definitions);
        $this->initializeFlags($media);

        $modes = [];

        foreach ($definitions as $name => $definition) {
            $modes[$name] = $this->dispatcher->resolveMode($definition, $forceQueued, $queueName);
        }

        $responsiveMode = $this->dispatcher->resolveMode(null, $forceQueued, $queueName);

        foreach ($definitions as $name => $definition) {
            if ($modes[$name] === 'nonQueued') {
                $this->generateOne($media, $definition);
            } elseif ($modes[$name] === 'deferred') {
                $mediaId = $media->id;
                defer(function () use ($definition, $mediaId, $names): void {
                    $fresh = Media::query()->find($mediaId);

                    if ($fresh === null) {
                        return;
                    }

                    $this->generateOne($fresh, $definition);
                    $this->reportProcessingFailure($fresh, $names);
                });
            } else {
                $this->dispatcher->dispatchConversion($media, $name, $queueName);
            }
        }

        if ($responsivePlanned) {
            if ($responsiveMode === 'nonQueued') {
                foreach ($responsiveTargets as $target) {
                    resolve(GenerateResponsiveImagesAction::class)
                        ->handle($media, $target === 'original' ? null : ($definitions[$target] ?? null));
                }
            } else {
                foreach ($responsiveTargets as $target) {
                    $this->dispatcher->dispatchResponsive($media, $queueName, $target === 'original' ? null : $target);
                }
            }
        }

        $this->reportProcessingFailure($media, $names);
    }

    /**
     * Responsive targets that should be generated for this media.
     *
     * The 'original' target is present when the owning collection opted in;
     * named conversions appear when their definition opted in.
     *
     * @param array<string, Conversion>|null $definitions Reuse an already resolved set.
     *
     * @return list<string>
     */
    public function responsiveTargetNames(Media $media, ?array $definitions = null): array
    {
        $targets = [];

        if ($media->wantsResponsiveImages()) {
            $targets[] = 'original';
        }

        foreach ($definitions ?? $this->definitionsFor($media) as $name => $definition) {
            if ($definition->generateResponsiveImages) {
                $targets[] = $name;
            }
        }

        return $targets;
    }

    /**
     * Announce a failure once every planned conversion has a flag.
     *
     * Responsive failures alone never fail the media, so only conversion
     * callers report here. Concurrent jobs can both observe completion and
     * dispatch the event twice, which the previous stored status could not
     * prevent either without a lock.
     *
     * @param array<int, string> $plannedNames
     */
    public function reportProcessingFailure(Media $media, array $plannedNames): void
    {
        $current = $media->fresh() ?? $media;
        $report = $this->status->report($current, $plannedNames);

        if ($report['status'] !== MediaProcessingStatus::Failed) {
            return;
        }

        event(new MediaProcessingFailed($current, 'Conversion failed: '.implode(', ', $report['failed'])));
    }

    /**
     * Whether the media source carries animation, re-detected from its bytes.
     */
    public function isAnimatedSource(Media $media): bool
    {
        $path = $media->getPath();

        if (! is_string($path) || $path === '') {
            return false;
        }

        $stream = Storage::disk($media->disk)->readStream($path);

        if ($stream === null) {
            return false;
        }

        try {
            return AnimatedImage::fromStream($stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @return array<string, Conversion>
     */
    private function resolveDefinitions(Media $media): array
    {
        $owner = $media->resolvedOwner();

        $modelClass = $owner instanceof Model
            ? $owner::class
            : $media->model_type;

        if (! is_string($modelClass) || $modelClass === '') {
            return [];
        }

        $modelClass = Relation::getMorphedModel($modelClass) ?? $modelClass;

        if (! class_exists($modelClass) || ! is_a($modelClass, Model::class, true)) {
            return [];
        }

        $probe = $owner ?? new $modelClass;

        if (! $probe instanceof HasMedia) {
            return [];
        }

        $definitionsOwner = $probe->usesModelInstanceForMediaConversions()
            ? $owner
            : new $modelClass;

        $definitions = $definitionsOwner instanceof HasMedia ? $definitionsOwner->getMediaConversions($media) : [];
        $resolved = [];

        // The engine works on the concrete definition: a custom implementation
        // of the contract is not something it can generate, and silently
        // dropping it would lose the conversion without any signal.
        foreach ($definitions as $name => $definition) {
            throw_unless($definition instanceof Conversion, MediaConversionDefinitionRejected::class, "The conversion definition [{$name}] must be an instance of ".Conversion::class.'.');

            $resolved[$name] = $definition;
        }

        return $resolved;
    }

    private function resolveGenerator(string $mimeType): ?ImageGenerator
    {
        foreach ($this->generators() as $generator) {
            if ($generator->supports($mimeType)) {
                return $generator;
            }
        }

        return null;
    }

    /**
     * @return list<ImageGenerator>
     */
    private function generators(): array
    {
        $configured = config()->array('media.image_generators', []);
        $generators = [];

        foreach ($configured as $class) {
            throw_unless(is_string($class) && is_a($class, ImageGenerator::class, true), InvalidArgumentException::class, 'Invalid media image generator class configured for [media.image_generators].');

            $instance = resolve($class);

            throw_unless($instance instanceof ImageGenerator, InvalidArgumentException::class, 'Invalid media image generator class configured for [media.image_generators].');

            $generators[] = $instance;
        }

        return $generators !== [] ? $generators : [new RasterImageGenerator];
    }

    private function imageManager(bool $decodeAnimation = false): ImageManager
    {
        return MediaImageFactory::make($decodeAnimation);
    }

    private function applySizing(ImageInterface $image, Conversion $conversion): ImageInterface
    {
        $width = $conversion->width;
        $height = $conversion->height;

        if ($width === null && $height === null) {
            return $image;
        }

        // Without an explicit fit, sizing preserves aspect ratio without
        // padding to a containing box (the historical modifier behaviour).
        if (! $conversion->fitExplicit) {
            return $image->scaleDown($width, $height);
        }

        if ($width === null || $height === null) {
            return $image->scaleDown($width, $height);
        }

        return match ($conversion->fit) {
            Fit::Cover   => $image->coverDown($width, $height, $conversion->position),
            Fit::Contain => $image->containDown($width, $height, $conversion->background, $conversion->position),
            Fit::Fill    => $image->resize($width, $height),
        };
    }

    private function outputExtension(Media $media, ConversionDefinition $conversion): string
    {
        return $conversion->outputExtension($media->mime_type);
    }

    private function outputImageFormat(Media $media, Conversion $conversion): ImageFormat
    {
        return $conversion->outputFormat($media->mime_type);
    }

    /**
     * Keep the on-demand derived cache bounded per media.
     *
     * On-demand conversions are regenerable, so the oldest files beyond the
     * configured limit are removed after a new one is written. The file just
     * written is never evicted. Expired entries are pruned separately by the
     * scheduled media:cleanup --prune-derived run.
     */
    private function pruneDerivedCache(Media $media, string $disk, string $keepPath): void
    {
        $maxFiles = max(1, config()->integer('media.derived.max_files_per_media', 20));
        $storage = Storage::disk($disk);
        $files = $storage->files($media->getDerivedConversionsDirectory());
        $excess = count($files) - $maxFiles;

        if ($excess < 1) {
            return;
        }

        $entries = [];

        foreach ($files as $file) {
            if ($file === $keepPath) {
                continue;
            }

            $entries[] = ['path' => $file, 'modified' => $storage->lastModified($file)];
        }

        usort($entries, static fn (array $left, array $right): int => [$left['modified'], $left['path']] <=> [$right['modified'], $right['path']]);

        foreach (array_slice($entries, 0, $excess) as $entry) {
            $storage->delete($entry['path']);
        }
    }

    private function copySourceToTemp(Media $media): string
    {
        $path = $media->getPath();
        throw_unless(is_string($path) && $path !== '', RuntimeException::class, 'Media path is missing.');

        $disk = Storage::disk($media->disk);
        $stream = $disk->readStream($path);
        throw_unless(is_resource($stream), RuntimeException::class, 'Media file could not be read.');

        $tempPath = TemporaryFiles::create('media-conversion');

        try {
            $copied = TemporaryFiles::writeStream($stream, $tempPath);
            $expected = $disk->size($path);

            // A short copy means the source failed midway: retrying the job is
            // the right response, so this is an infrastructure failure.
            throw_if($copied !== (int) $expected, RuntimeException::class, 'Media file could not be read completely.');

            return $tempPath;
        } catch (Throwable $throwable) {
            // The partial copy is useless for a retry and would leak.
            TemporaryFiles::delete($tempPath);

            throw $throwable;
        } finally {
            fclose($stream);
        }
    }

    private function setFlag(Media $media, ConversionDefinition $conversion, bool $generated, ?string $expectedFileName = null): bool
    {
        if ($conversion->cacheOnly) {
            return true;
        }

        $query = DB::table($media->getTable())->where('id', $media->getKey());

        if ($expectedFileName !== null) {
            $query->where('file_name', $expectedFileName);
        }

        $query->update(['generated_conversions->'.$conversion->name => $generated]);

        // MySQL reports 0 affected rows when the value did not change, so the
        // row is re-read instead of trusting the update count.
        $fresh = Media::query()->find($media->getKey());

        if (! $fresh instanceof Media) {
            return false;
        }

        if ($expectedFileName !== null && $fresh->file_name !== $expectedFileName) {
            return false;
        }

        $media->refresh();

        return true;
    }
}
