<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Console\Commands\MediaRegenerateCommand;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Enums\MediaVisibility;
use Modules\Media\Http\Controllers\V1\MediaFileController;
use Modules\Media\Http\Controllers\V1\MediaUpdateController;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\MediaManager;

covers(MediaUpdateController::class);
covers(MediaFileController::class);
covers(MediaRegenerateCommand::class);

describe('media phase 6 http and commands', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.queue.conversions_by_default' => false]);
    });

    it('partially updates name custom properties and order for the owner', function (): void {
        $user = loginAsUser();
        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('avatars');

        $response = $this->patchJson("/api/v1/media/{$media->id}", [
            'name'              => 'renamed-cover',
            'custom_properties' => ['alt' => 'Cover photo'],
            'order_column'      => 7,
        ]);

        assertSuccessResponse($response, 200);
        expect($response->json('data.name'))->toBe('renamed-cover')
            ->and($response->json('data.custom_properties'))->toBe(['alt' => 'Cover photo'])
            ->and($response->json('data.order_column'))->toBe(7)
            ->and($media->fresh()?->name)->toBe('renamed-cover');
    });

    it('clears nullable custom properties when sent as null', function (): void {
        $user = loginAsUser();
        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('avatars');
        $media->forceFill(['custom_properties' => ['alt' => 'Cover']])->save();

        $response = $this->patchJson("/api/v1/media/{$media->id}", ['custom_properties' => null]);

        assertSuccessResponse($response, 200);
        expect($media->fresh()?->custom_properties)->toBeNull();
    });

    it('rejects null for non-nullable columns instead of silently ignoring it', function (): void {
        $user = loginAsUser();
        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('avatars');
        $originalName = $media->name;

        $this->patchJson("/api/v1/media/{$media->id}", ['name' => null])->assertUnprocessable();
        $this->patchJson("/api/v1/media/{$media->id}", ['order_column' => null])->assertUnprocessable();

        expect($media->fresh()?->name)->toBe($originalName);
    });

    it('rejects updates from another user and invalid payloads', function (): void {
        $owner = loginAsUser();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('avatars');

        loginAsUser();

        $this->patchJson("/api/v1/media/{$media->id}", ['name' => 'hijacked'])->assertForbidden();

        $owner->refresh();
        $this->actingAs($owner);
        $this->patchJson("/api/v1/media/{$media->id}", ['order_column' => -1])->assertUnprocessable();
    });

    it('matches signed conversion urls whose conversion name contains a dot', function (): void {
        $mediaId = (string) Str::ulid();

        $route = Route::getRoutes()->match(Request::create("/api/v1/media/{$mediaId}/file/thumb.2x", 'GET'));

        expect($route->getName())->toBe('api.v1.media.file.conversion');
    });

    it('streams a signed conversion by name', function (): void {
        $user = loginAsUser();
        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 100))->toMediaCollection('avatars');
        $media->forceFill(['visibility' => MediaVisibility::Public])->save();

        $url = $media->fresh()?->signedUrl(5, 'thumbnail');
        throw_unless(is_string($url) && str_contains($url, '/file/thumbnail'), RuntimeException::class, 'Signed conversion URL was not generated.');

        $response = $this->get($url);
        $response->assertOk();

        expect($response->headers->get('Content-Type'))->toContain('image/webp');
    });

    it('falls back to the signed conversion route for temporary urls on unsupported disks', function (): void {
        config(['filesystems.disks.unsigned' => [
            'driver' => 'local',
            'root'   => storage_path('app/private'),
            'serve'  => false,
        ]]);
        $media = MediaFactory::new()->createOne([
            'disk'                  => 'unsigned',
            'conversions_disk'      => 'unsigned',
            'generated_conversions' => ['thumbnail' => true],
        ]);
        $fileName = resolve(MediaManager::class)->fileNamer()
            ->conversionFileName($media->file_name, new Conversion('thumbnail'));
        Storage::disk('unsigned')->put($media->getConversionsDirectory().'/'.basename($fileName), 'conversion-bytes');

        $url = $media->getTemporaryUrl(now()->addMinutes(5), 'thumbnail');
        Storage::disk('unsigned')->delete($media->getConversionsDirectory().'/'.basename($fileName));

        expect($url)->toContain('/api/v1/media/'.$media->id.'/file/thumbnail')
            ->and($url)->toContain('signature=');
    });

    it('regenerates conversions and only cleans stale files with --force', function (): void {
        $user = loginAsUser();
        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 100))->toMediaCollection('avatars');
        Storage::disk($media->disk)->put($media->getConversionsDirectory().'/stale-junk.webp', 'junk');

        artisanCommand($this, 'media:regenerate')->assertSuccessful();
        Storage::disk($media->disk)->assertExists($media->getConversionsDirectory().'/stale-junk.webp');

        artisanCommand($this, 'media:regenerate', ['--force' => true])->assertSuccessful();

        Storage::disk($media->disk)->assertMissing($media->getConversionsDirectory().'/stale-junk.webp')
            ->assertExists($media->conversionPath('thumbnail') ?? '');
        expect($media->fresh()?->hasGeneratedConversion('thumbnail'))->toBeTrue();
    });
});
