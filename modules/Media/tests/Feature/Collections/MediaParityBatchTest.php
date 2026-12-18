<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Actions\DeleteMediaAction;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Support\FileRemover\DefaultFileRemover;
use Modules\Media\Support\MediaManager;
use Modules\Media\Tests\Feature\Support\RecordingFileRemoverSpy;

covers(DefaultFileRemover::class);

describe('Media parity batch', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        // The recording stub is static, so it has to be cleared between tests.
        RecordingFileRemoverSpy::$removed = [];
    });

    it('removes every related file through the file remover', function (): void {
        $media = MediaFactory::new()->public()->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');
        Storage::disk('public')->put('conversions/derived/'.$media->id.'/thumb.webp', 'variant');

        resolve(MediaManager::class)->fileRemover()->removeAllFiles($media);

        Storage::disk('public')->assertMissing($media->getPath() ?? '');
        Storage::disk('public')->assertMissing('conversions/derived/'.$media->id.'/thumb.webp');
    });

    it('removes derived conversions from the conversion disk', function (): void {
        Storage::fake('attachments');
        $media = MediaFactory::new()->createOne(['conversions_disk' => 'attachments']);
        Storage::disk('attachments')->put('conversions/derived/'.$media->id.'/thumb.webp', 'variant');

        resolve(MediaManager::class)->fileRemover()->removeAllFiles($media);

        Storage::disk('attachments')->assertMissing('conversions/derived/'.$media->id.'/thumb.webp');
    });

    it('uses a custom file remover from config on delete', function (): void {
        config(['media.storage.file_remover' => RecordingFileRemoverSpy::class]);

        $media = MediaFactory::new()->forModel(loginAsUser())->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');

        resolve(DeleteMediaAction::class)->handle($media);

        expect(RecordingFileRemoverSpy::$removed)->toBe([(string) $media->id]);
    });

    it('resolves the first media path with and without conversion', function (): void {
        $user = loginAsUser();

        expect($user->getFirstMediaPath('avatars'))->toBeNull();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 50, 50))->toMediaCollection('avatars');

        expect($user->getFirstMediaPath('avatars'))->toBe($media->getPath());
    });

    it('attaches every uploaded file key via addAllMediaFromRequest', function (): void {
        $user = loginAsUser();

        app()->instance(
            'request',
            Request::create('/media', 'POST', [], [], [
                'one' => UploadedFile::fake()->image('one.jpg', 20, 20),
                'two' => UploadedFile::fake()->image('two.jpg', 20, 20),
            ])
        );

        $pending = $user->addAllMediaFromRequest();

        expect($pending)->toHaveCount(2);

        foreach ($pending as $item) {
            $item->toMediaCollection('default');
        }

        expect($user->getMedia('default'))->toHaveCount(2);
    });

    it('exposes registered collections under the Spatie name', function (): void {
        $user = loginAsUser();

        expect($user->getRegisteredMediaCollections())->toHaveKey('avatars');
    });

    it('generates responsive images per call without a collection flag', function (): void {
        config(['media.responsive.widths' => [32]]);
        $user = loginAsUser();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->withResponsiveImages()
            ->toMediaCollection('default');

        expect($media->fresh()?->responsive_images)->not->toBe([]);
    });

    it('stores conversions on the per-call disk', function (): void {
        Storage::fake('attachments');
        config(['media.queue.conversions_by_default' => false]);
        $user = loginAsUser();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->storingConversionsOnDisk('attachments')
            ->toMediaCollection('default');

        expect($media->conversions_disk)->toBe('attachments');
    });

    it('honours an explicit order on create', function (): void {
        $user = loginAsUser();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))
            ->setOrder(5)
            ->toMediaCollection('default');

        expect($media->order_column)->toBe(5);
    });

    it('has no shared collection enum anymore', function (): void {
        expect(class_exists('App\Enums\MediaCollection'))->toBeFalse();
    });

    it('filters media by custom properties or callback', function (): void {
        $user = loginAsUser();

        $tagged = $user->addMedia(UploadedFile::fake()->image('tagged.jpg', 20, 20))
            ->withCustomProperties(['tag' => 'hero'])
            ->toMediaCollection('gallery');
        $other = $user->addMedia(UploadedFile::fake()->image('other.jpg', 20, 20))
            ->withCustomProperties(['tag' => 'thumb'])
            ->toMediaCollection('gallery');

        expect($user->getMedia('gallery', ['tag' => 'hero'])->pluck('id')->all())->toBe([$tagged->id])
            ->and($user->getMedia('gallery', fn ($media): bool => $media->id === $other->id)->pluck('id')->all())->toBe([$other->id])
            ->and($user->hasMedia('gallery', ['tag' => 'hero']))->toBeTrue()
            ->and($user->hasMedia('gallery', ['tag' => 'missing']))->toBeFalse()
            ->and($user->getFirstMedia('gallery', ['tag' => 'thumb'])?->id)->toBe($other->id);
    });
});
