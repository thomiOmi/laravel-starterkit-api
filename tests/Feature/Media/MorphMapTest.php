<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\Role;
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

it('normalizes legacy morph types in every polymorphic table', function (): void {
    // The real file is already included by the test database migration run,
    // so a byte-identical copy is required to get its migration instance.
    $source = database_path('migrations/2026_12_24_000001_normalize_morph_types_to_aliases.php');
    $copy = sys_get_temp_dir().DIRECTORY_SEPARATOR.'morph-migration-'.getmypid().'.php';

    copy($source, $copy);

    try {
        $migration = require $copy;
    } finally {
        unlink($copy);
    }

    throw_unless($migration instanceof Migration, RuntimeException::class, 'The morph migration must return a Migration.');

    // Migration declares no up() or down(), the anonymous class defines them.
    $up = new ReflectionMethod($migration, 'up');
    $down = new ReflectionMethod($migration, 'down');

    $user = loginAsUser();
    $media = MediaFactory::new()->forModel($user)->createOne();
    $token = $user->createToken('probe')->accessToken;
    $role = Role::create(['name' => 'probe', 'guard_name' => 'sanctum']);
    $user->assignRole($role);

    DB::table('media')->where('id', $media->id)->update(['model_type' => User::class]);
    DB::table('personal_access_tokens')->where('id', $token->id)->update(['tokenable_type' => User::class]);
    DB::table('model_has_roles')->where('role_id', $role->id)->update(['model_type' => User::class]);

    $up->invoke($migration);

    expect(DB::table('media')->where('id', $media->id)->value('model_type'))->toBe('user')
        ->and(DB::table('personal_access_tokens')->where('id', $token->id)->value('tokenable_type'))->toBe('user')
        ->and(DB::table('model_has_roles')->where('role_id', $role->id)->value('model_type'))->toBe('user');

    $down->invoke($migration);

    expect(DB::table('media')->where('id', $media->id)->value('model_type'))->toBe(User::class);
});
