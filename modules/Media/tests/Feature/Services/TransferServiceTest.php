<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Models\Media;
use Modules\Media\Services\MediaTransferService;

covers(MediaTransferService::class);

describe('MediaTransferService', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
    });

    function transferOwner(bool $persist = true): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('avatars')->visibility('public');
                $this->addMediaCollection('private-files')->visibility('private');
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->setAttribute('name', 'Transfer');
        $owner->setAttribute('email', 'transfer-'.uniqid().'@example.com');
        $owner->setAttribute('password', bcrypt('password'));

        if ($persist) {
            $owner->exists = true;
            DB::table('users')->insert([
                'id'         => $owner->getKey(),
                'name'       => 'Transfer',
                'email'      => $owner->getAttribute('email'),
                'password'   => bcrypt('password'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $owner;
    }

    it('rejects an unsaved target before materializing the source', function (): void {
        $sourceOwner = transferOwner();
        $source = $sourceOwner->addMedia(UploadedFile::fake()->image('source.jpg', 20, 20))->toMediaCollection('avatars');

        $unsavedTarget = transferOwner(persist: false);

        expect(fn (): Media => resolve(MediaTransferService::class)->copy($source, $unsavedTarget))
            ->toThrow(RuntimeException::class, 'Target model must be saved before transferring media.');
    });

    it('copies a media item onto a saved target', function (): void {
        $sourceOwner = transferOwner();
        $source = $sourceOwner->addMedia(UploadedFile::fake()->image('source.jpg', 20, 20))->toMediaCollection('avatars');

        $target = transferOwner();
        $copied = resolve(MediaTransferService::class)->copy($source, $target, 'avatars');

        expect($copied->exists)->toBeTrue()
            ->and($copied->getKey())->not->toBe($source->getKey())
            ->and($target->getMedia('avatars'))->toHaveCount(1);
    });

    it('keeps the source row when a move cannot copy it', function (): void {
        $sourceOwner = transferOwner();
        $source = $sourceOwner->addMedia(UploadedFile::fake()->image('source.jpg', 20, 20))->toMediaCollection('avatars');
        Storage::disk($source->disk)->delete($source->getPath() ?? '');

        $target = transferOwner();

        expect(fn (): Media => resolve(MediaTransferService::class)->move($source, $target, 'avatars'))
            ->toThrow(RuntimeException::class, 'Media file could not be read.')
            ->and(Media::query()->whereKey($source->getKey())->exists())->toBeTrue();
    });

    it('carries the uploader and stores on the requested disk', function (): void {
        $uploader = loginAsUser();
        $sourceOwner = transferOwner();
        $source = $sourceOwner->addMedia(UploadedFile::fake()->image('source.jpg', 20, 20))->toMediaCollection('private-files');
        $source->forceFill([
            'uploaded_by_type' => $uploader->getMorphClass(),
            'uploaded_by_id'   => $uploader->getKey(),
        ])->save();

        $target = transferOwner();
        $copied = resolve(MediaTransferService::class)->copy($source, $target, 'private-files', 'local');

        expect($copied->disk)->toBe('local')
            ->and($copied->uploaded_by_id)->toBe($uploader->getKey());
        Storage::disk('local')->assertExists($copied->getPath() ?? '');
    });
});
