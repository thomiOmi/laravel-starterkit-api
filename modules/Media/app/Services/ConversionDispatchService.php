<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use InvalidArgumentException;
use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Contracts\GeneratesConversion;
use Modules\Media\Contracts\GeneratesResponsiveImages;
use Modules\Media\Jobs\GenerateConversionJob;
use Modules\Media\Jobs\GenerateResponsiveImagesJob;
use Modules\Media\Models\Media;
use RuntimeException;

/**
 * Queue mechanics for media generation work.
 *
 * Resolves each conversion's queue mode and dispatches the configured job on
 * the configured connection and queue, honoring after-commit.
 */
final readonly class ConversionDispatchService
{
    /**
     * Queue mode for a conversion, or for responsive generation when no
     * definition is given.
     *
     * @return 'queued'|'nonQueued'|'deferred'
     */
    public function resolveMode(?ConversionDefinition $definition, ?bool $forceQueued, ?string $queueName = null): string
    {
        if ($forceQueued === true) {
            return 'queued';
        }

        if ($forceQueued === false) {
            return 'nonQueued';
        }

        $mode = $definition?->queueMode;

        if ($mode !== null && $mode !== 'default') {
            return match ($mode) {
                'queued', 'nonQueued', 'deferred' => $mode,
                default                           => 'queued',
            };
        }

        // An explicit per-call queue name (FileAdder::onQueue) forces queued
        // processing for definitions without an explicit mode, matching the
        // historical per-call behaviour.
        if (is_string($queueName) && $queueName !== '') {
            return 'queued';
        }

        return config()->boolean('media.queue.conversions_by_default', true) ? 'queued' : 'nonQueued';
    }

    public function dispatchConversion(Media $media, string $name, ?string $queueName): void
    {
        $class = $this->jobClass('generate_conversion', GenerateConversionJob::class, GeneratesConversion::class);
        $job = app()->makeWith($class, ['mediaId' => $media->id, 'conversionName' => $name]);
        throw_unless($job instanceof GeneratesConversion, RuntimeException::class, 'The configured conversion job must implement GeneratesConversion.');

        $this->dispatchJob($job, $queueName);
    }

    public function dispatchResponsive(Media $media, ?string $queueName, ?string $conversionName = null): void
    {
        $class = $this->jobClass('generate_responsive_images', GenerateResponsiveImagesJob::class, GeneratesResponsiveImages::class);
        $job = app()->makeWith($class, ['mediaId' => $media->id, 'conversionName' => $conversionName]);
        throw_unless($job instanceof GeneratesResponsiveImages, RuntimeException::class, 'The configured responsive job must implement GeneratesResponsiveImages.');

        $this->dispatchJob($job, $queueName);
    }

    /**
     * Dispatch a media job on the configured connection, queue, and commit
     * timing.
     */
    private function dispatchJob(object $job, ?string $queueName): void
    {
        $pending = dispatch($job);
        $connection = config()->string('media.queue.connection', '');

        if ($connection !== '') {
            $pending->onConnection($connection);
        }

        $effectiveQueue = $queueName ?? config()->string('media.queue.name', '');

        if ($effectiveQueue !== '') {
            $pending->onQueue($effectiveQueue);
        }

        if (config()->boolean('media.queue.after_commit', true)) {
            $pending->afterCommit();
        }
    }

    /**
     * Resolve a configurable job class.
     *
     * Invalid configured classes fail loud instead of silently dispatching
     * the default job, so a typo cannot swap the configured job unnoticed.
     *
     * @param class-string $default
     * @param class-string $contract
     */
    private function jobClass(string $key, string $default, string $contract): string
    {
        $configured = config()->string('media.jobs.'.$key, $default);

        throw_unless(is_a($configured, $contract, true), InvalidArgumentException::class, "Invalid media job class [{$configured}] configured for [media.jobs.{$key}]: must implement [{$contract}].");

        return $configured;
    }
}
