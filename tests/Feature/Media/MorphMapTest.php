<?php

declare(strict_types=1);

use Modules\IAM\Models\User;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Http\Resources\MediaResource;

it('stores the user morph alias on media', function (): void {
    $user = loginAsUser();

    $media = MediaFactory::new()->forModel($user)->createOne();

    expect($media->model_type)->toBe('user')
        ->and($media->belongsToModel($user))->toBeTrue();
});

it('matches media rows that still hold the class name', function (): void {
    $user = loginAsUser();

    $media = MediaFactory::new()->forModel($user)->createOne();
    $media->forceFill(['model_type' => User::class])->save();

    expect($media->fresh()?->belongsToModel($user))->toBeTrue();
});

it('keeps the class name in the media resource output', function (): void {
    $user = loginAsUser();

    $media = MediaFactory::new()->forModel($user)->createOne();

    $resolved = MediaResource::make($media)->resolve();

    expect($resolved['model_type'])->toBe(User::class);
});
