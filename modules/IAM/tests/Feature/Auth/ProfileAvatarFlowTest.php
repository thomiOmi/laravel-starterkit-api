<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Http\Controllers\V1\UpdateProfileController;
use Modules\IAM\Models\Role;
use Modules\Media\Models\Media;

covers(UpdateProfileController::class);

describe('avatar end-to-end flow', function (): void {
    it('uploads an avatar file directly through the profile update endpoint', function (): void {
        Storage::fake('public');
        Storage::fake('local');

        $user = loginAsUser();

        $update = $this->put('/api/v1/auth/me', [
            'avatar' => UploadedFile::fake()->image('me.png', 32, 32),
        ]);

        assertSuccessResponse($update, 200);

        $avatarUrl = $update->json('data.user.avatar');

        expect($avatarUrl)->toContain('avatars/')
            ->and($user->fresh()?->avatar)->toBe($avatarUrl)
            ->and(Media::query()->where('model_id', $user->id)->where('collection_name', 'avatars')->count())->toBe(1);
    });

    it('resolves the avatar url with the configured prefix', function (): void {
        config(['media.storage.prefix' => 'tenant-a']);
        Storage::fake('public');
        Storage::fake('local');

        loginAsUser();

        $update = $this->put('/api/v1/auth/me', [
            'avatar' => UploadedFile::fake()->image('me.png', 32, 32),
        ]);

        assertSuccessResponse($update, 200);
        expect($update->json('data.user.avatar'))->toContain('tenant-a/avatars/');
    });

    it('replaces the previous avatar file on re-upload', function (): void {
        Storage::fake('public');
        Storage::fake('local');

        $user = loginAsUser();

        $first = $this->put('/api/v1/auth/me', [
            'avatar' => UploadedFile::fake()->image('first.png', 32, 32),
        ]);

        assertSuccessResponse($first, 200);

        $firstUrl = $first->json('data.user.avatar');
        $firstPath = is_string($firstUrl) ? parse_url($firstUrl, PHP_URL_PATH) : null;

        expect($firstUrl)->toBeString();

        if (! is_string($firstPath)) {
            $this->fail('Avatar URL has no path part.');
        }

        $second = $this->put('/api/v1/auth/me', [
            'avatar' => UploadedFile::fake()->image('second.png', 32, 32),
        ]);

        assertSuccessResponse($second, 200);

        expect($second->json('data.user.avatar'))->not->toBe($firstUrl)
            ->and(Media::query()->where('model_id', $user->id)->where('collection_name', 'avatars')->count())->toBe(1);

        Storage::disk('public')->assertMissing(Str::after($firstPath, '/storage/'));
    });

    it('rejects non-image avatars with a validation error', function (): void {
        Storage::fake('public');
        Storage::fake('local');
        loginAsUser();

        $response = $this->put('/api/v1/auth/me', [
            'avatar' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['avatar']);
    });

    it('rejects double extensions with a validation error', function (): void {
        Storage::fake('public');
        Storage::fake('local');
        loginAsUser();

        $response = $this->put('/api/v1/auth/me', [
            'avatar' => UploadedFile::fake()->image('shell.php.png', 32, 32),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['avatar']);
    });

    it('rejects non-square avatars with a validation error', function (): void {
        Storage::fake('public');
        Storage::fake('local');
        loginAsUser();

        $response = $this->put('/api/v1/auth/me', [
            'avatar' => UploadedFile::fake()->image('wide.png', 64, 32),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['avatar']);
    });

    it('rejects the legacy media id payload', function (): void {
        Storage::fake('public');
        Storage::fake('local');
        loginAsUser();

        $response = $this->putJson('/api/v1/auth/me', ['avatar' => (string) Str::ulid()]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['avatar']);
    });
});

describe('email change together with an avatar upload', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');

        foreach (RoleEnum::cases() as $role) {
            Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
        }
    });

    it('stores the avatar when another verified super-admin remains', function (): void {
        Notification::fake();
        $actor = loginAsSuperAdmin();
        UserFactory::new()->superAdmin()->createOne();

        $response = $this->put('/api/v1/auth/me', [
            'email'  => 'new-profile@example.com',
            'avatar' => UploadedFile::fake()->image('me.png', 32, 32),
        ]);

        assertSuccessResponse($response, 200);

        $fresh = $actor->fresh();

        expect($fresh?->email)->toBe('new-profile@example.com')
            ->and($fresh?->email_verified_at)->toBeNull()
            ->and($fresh?->avatar)->not->toBeNull()
            ->and(Media::query()->where('model_id', $actor->id)->where('collection_name', 'avatars')->count())->toBe(1);
    });

    it('does not store the avatar when the guard rejects the email change', function (): void {
        $actor = loginAsSuperAdmin();

        $response = $this->put('/api/v1/auth/me', [
            'email'  => 'new-profile@example.com',
            'avatar' => UploadedFile::fake()->image('me.png', 32, 32),
        ]);

        assertProblemResponse($response, 409, 'conflict');

        expect($actor->fresh()?->email)->toBe($actor->email)
            ->and($actor->fresh()?->avatar)->toBeNull()
            ->and(Media::query()->where('model_id', $actor->id)->count())->toBe(0);

        Storage::disk('public')->assertDirectoryEmpty('avatars');
    });
});
