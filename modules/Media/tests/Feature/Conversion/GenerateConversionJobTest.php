<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Conversions\ConversionGenerator;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Events\ConversionHasBeenCompleted;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Jobs\GenerateConversionJob;
use Modules\Media\Jobs\GenerateResponsiveImagesJob;
use Modules\Media\Models\Media;

covers(GenerateConversionJob::class);
covers(GenerateResponsiveImagesJob::class);

describe('generation jobs', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.responsive.widths' => [32, 64]]);
        Event::fake([MessageLogged::class, ConversionHasBeenCompleted::class, MediaProcessingFailed::class]);
    });

    function generationJobOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery')->withResponsiveImages();
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')->width(32);
            }
        });

        $ownerId = (string) Str::ulid();

        DB::table('users')->insert([
            'id' => $ownerId,
            'name' => 'Job',
            'email' => 'job-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        return $owner;
    }

    function seededGalleryMedia(Model&HasMedia $owner): Media
    {
        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne(['mime_type' => 'image/jpeg']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', (string) UploadedFile::fake()->image('seed.jpg', 100, 80)->getContent());

        return $media;
    }

    it('configures a retry policy below the queue retry_after window on both jobs', function (): void {
        foreach ([GenerateConversionJob::class, GenerateResponsiveImagesJob::class] as $jobClass) {
            $reflection = new ReflectionClass($jobClass);
            $tries = $reflection->getAttributes(Tries::class)[0]->newInstance()->tries;
            $timeout = $reflection->getAttributes(Timeout::class)[0]->newInstance()->timeout;
            $backoff = $reflection->getAttributes(Backoff::class)[0]->newInstance()->backoff;

            expect($tries)->toBe(3)
                ->and($timeout)->toBe(60)
                ->and($backoff)->toBe([10, 30])
                ->and($timeout)->toBeLessThan((int) config('queue.connections.database.retry_after', 90));
        }
    });

    it('logs and returns when the media row no longer exists', function (): void {
        new GenerateConversionJob('01MISSING', 'thumb')->handle(resolve(ConversionGenerator::class));

        Event::assertDispatched(fn (MessageLogged $event): bool => $event->level === 'info'
            && str_contains((string) $event->message, 'Media conversion skipped: media not found.')
            && ($event->context['media_id'] ?? null) === '01MISSING');
    });

    it('generates the conversion and dispatches completion', function (): void {
        $owner = generationJobOwner();
        $media = seededGalleryMedia($owner);

        new GenerateConversionJob((string) $media->id, 'thumb')->handle(resolve(ConversionGenerator::class));

        expect($media->fresh()?->hasGeneratedConversion('thumb'))->toBeTrue();
        Event::assertDispatched(fn (ConversionHasBeenCompleted $event): bool => $event->conversion->name === 'thumb'
            && $event->completed
            && $event->media->is($media));
    });

    it('marks the media failed and throws when the source file is missing', function (): void {
        $owner = generationJobOwner();
        $seeded = seededGalleryMedia($owner);
        Storage::disk($seeded->disk)->delete($seeded->getPath() ?? '');

        expect(function () use ($seeded): void {
            new GenerateConversionJob((string) $seeded->id, 'thumb')->handle(resolve(ConversionGenerator::class));
        })->toThrow(RuntimeException::class);

        $failed = $seeded->fresh();
        expect($failed?->processing_status->value)->toBe('failed')
            ->and($failed?->processing_error)->toBe('Media file could not be read.');

        Event::assertDispatched(fn (MediaProcessingFailed $event): bool => $event->media->is($seeded)
            && $event->reason === 'Media file could not be read.');
    });

    it('stays idempotent when both jobs run twice', function (): void {
        $owner = generationJobOwner();
        $media = seededGalleryMedia($owner);

        new GenerateConversionJob((string) $media->id, 'thumb')
            ->handle(resolve(ConversionGenerator::class));
        new GenerateResponsiveImagesJob((string) $media->id)
            ->handle(resolve(GenerateResponsiveImagesAction::class), resolve(ConversionGenerator::class));

        $first = $media->fresh();
        throw_unless($first instanceof Media, RuntimeException::class, 'Processed media was not found.');
        throw_unless(is_array($first->responsive_images), RuntimeException::class, 'Responsive images were not generated.');
        $afterFirstRun = array_keys($first->responsive_images);

        new GenerateConversionJob((string) $media->id, 'thumb')
            ->handle(resolve(ConversionGenerator::class));
        new GenerateResponsiveImagesJob((string) $media->id)
            ->handle(resolve(GenerateResponsiveImagesAction::class), resolve(ConversionGenerator::class));

        $second = $media->fresh();
        throw_unless($second instanceof Media, RuntimeException::class, 'Reprocessed media was not found.');
        throw_unless(is_array($second->responsive_images), RuntimeException::class, 'Responsive images were not generated on the second run.');

        expect($afterFirstRun)->not->toBeEmpty()
            ->and(array_keys($second->responsive_images))->toEqual($afterFirstRun)
            ->and($second->processing_status->value)->toBe('processed')
            ->and($second->hasGeneratedConversion('thumb'))->toBeTrue();
    });

    it('processes queued jobs end to end through a real worker', function (): void {
        config(['queue.default' => 'database']);

        $owner = generationJobOwner();
        $media = seededGalleryMedia($owner);

        dispatch(new GenerateConversionJob((string) $media->id, 'thumb'));
        dispatch(new GenerateResponsiveImagesJob((string) $media->id));

        $record = DB::table('jobs')->first();
        throw_unless($record !== null, RuntimeException::class, 'No queued job was recorded.');
        $payloadRaw = $record->payload;
        throw_unless(is_string($payloadRaw), RuntimeException::class, 'Queued job payload was not a string.');
        $payload = json_decode($payloadRaw, true);
        throw_unless(is_array($payload), RuntimeException::class, 'Queued job payload was not an array.');
        $data = $payload['data'] ?? null;
        throw_unless(is_array($data), RuntimeException::class, 'Queued job payload data was not an array.');
        $commandRaw = $data['command'] ?? null;
        throw_unless(is_string($commandRaw), RuntimeException::class, 'Queued command was not a string.');
        $command = unserialize($commandRaw);
        throw_unless($command instanceof GenerateConversionJob, RuntimeException::class, 'Queued command was not a GenerateConversionJob.');

        expect($command->mediaId)->toBe((string) $media->id)
            ->and($command->conversionName)->toBe('thumb');

        artisanCommand($this, 'queue:work', ['--once' => true])->assertSuccessful();
        artisanCommand($this, 'queue:work', ['--once' => true])->assertSuccessful();

        $processed = $media->fresh();
        throw_unless($processed instanceof Media, RuntimeException::class, 'Processed media was not found.');

        expect(DB::table('jobs')->count())->toBe(0)
            ->and($processed->processing_status->value)->toBe('processed')
            ->and($processed->responsive_images)->not->toBe([])
            ->and($processed->hasGeneratedConversion('thumb'))->toBeTrue();
    });

    it('releases a failing job with backoff until the attribute tries run out', function (): void {
        config(['queue.default' => 'database']);

        $owner = generationJobOwner();
        $media = seededGalleryMedia($owner);
        Storage::disk($media->disk)->delete($media->getPath() ?? '');

        dispatch(new GenerateConversionJob((string) $media->id, 'thumb'));

        artisanCommand($this, 'queue:work', ['--once' => true])->assertSuccessful();
        $firstAttempts = DB::table('jobs')->value('attempts');
        throw_unless(is_numeric($firstAttempts), RuntimeException::class, 'Job attempts was not numeric.');
        expect((int) $firstAttempts)->toBe(1)
            ->and(DB::table('failed_jobs')->count())->toBe(0);

        $this->travel(11)->seconds();
        artisanCommand($this, 'queue:work', ['--once' => true])->assertSuccessful();
        $secondAttempts = DB::table('jobs')->value('attempts');
        throw_unless(is_numeric($secondAttempts), RuntimeException::class, 'Job attempts was not numeric.');
        expect((int) $secondAttempts)->toBe(2)
            ->and(DB::table('failed_jobs')->count())->toBe(0);

        $this->travel(31)->seconds();
        artisanCommand($this, 'queue:work', ['--once' => true])->assertSuccessful();
        expect(DB::table('jobs')->count())->toBe(0)
            ->and(DB::table('failed_jobs')->count())->toBe(1);

        $failed = $media->fresh();
        throw_unless($failed instanceof Media, RuntimeException::class, 'Failed media was not found.');

        expect($failed->processing_status->value)->toBe('failed')
            ->and($failed->processing_error)->toBe('Media file could not be read.');

        Event::assertDispatched(fn (MediaProcessingFailed $event): bool => $event->media->is($media)
            && $event->reason === 'Media file could not be read.');
    });
});
