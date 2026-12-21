<?php

declare(strict_types=1);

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

});
