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
use Modules\Media\Conversions\ConversionGenerator;

describe('Media conversion flag persistence', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
    });

    function flagPersistenceOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery');
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        return $owner;
    }

    function rawGeneratedFlags(string $id): string
    {
        $value = DB::table('media')->where('id', $id)->value('generated_conversions');

        return is_string($value) ? $value : '';
    }

    it('stores generated_conversions as a JSON object so flag updates can add keys', function (): void {
        $media = flagPersistenceOwner()
            ->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))
            ->toMediaCollection('gallery');

        expect(rawGeneratedFlags($media->id))->toStartWith('{');
    });

    it('normalizes a legacy JSON array before updating a conversion flag', function (): void {
        $media = flagPersistenceOwner()
            ->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))
            ->toMediaCollection('gallery');

        DB::table('media')->where('id', $media->id)->update(['generated_conversions' => '[]']);
        $media->refresh();

        resolve(ConversionGenerator::class)->initializeFlags($media);

        expect(rawGeneratedFlags($media->id))->toStartWith('{');
    });
});
