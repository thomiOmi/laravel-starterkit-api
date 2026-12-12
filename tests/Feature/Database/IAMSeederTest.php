<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Prompts\Prompt;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Database\Seeders\IAMSeeder;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\User;

final class InteractiveIamSeeder extends IAMSeeder
{
    protected function hasTerminal(): bool
    {
        return true;
    }

    public function run(): void
    {
        // Force the console prompt fallbacks so the tests drive the prompts
        // through expectsQuestion regardless of the platform or terminal.
        Prompt::fallbackWhen(true);

        parent::run();
    }
}

it('creates the demo accounts with the factory default password without a terminal', function (): void {
    artisanCommand($this, 'db:seed')->assertSuccessful();

    $superAdmin = User::query()->where('email', 'superadmin@example.com')->firstOrFail();

    expect(Hash::check(UserFactory::DEFAULT_PASSWORD, $superAdmin->password ?? ''))->toBeTrue()
        ->and($superAdmin->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();

    $this->postJson('/api/v1/auth/login', [
        'email' => 'superadmin@example.com',
        'password' => UserFactory::DEFAULT_PASSWORD,
    ])->assertOk();
});

it('creates no users in production without a terminal', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    artisanCommand($this, 'db:seed', ['--force' => true])
        ->expectsOutputToContain('No users were created')
        ->assertSuccessful();

    expect(User::query()->count())->toBe(0)
        ->and(Role::query()->where('name', RoleEnum::SuperAdmin->value)->exists())->toBeTrue();
});

it('runs twice without error outside production', function (): void {
    artisanCommand($this, 'db:seed')->assertSuccessful();

    $count = User::query()->count();

    artisanCommand($this, 'db:seed')->assertSuccessful();

    expect(User::query()->count())->toBe($count);
});

it('creates the demo accounts with the typed password when interactive', function (): void {
    $this->app->bind(DatabaseSeeder::class, InteractiveIamSeeder::class);

    artisanCommand($this, 'db:seed')
        ->expectsQuestion('Password for the demo accounts', 'typed-password')
        ->assertSuccessful();

    $superAdmin = User::query()->where('email', 'superadmin@example.com')->firstOrFail();

    expect(Hash::check('typed-password', $superAdmin->password ?? ''))->toBeTrue();
});

describe('interactive production seeding', function (): void {
    beforeEach(function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        $this->app->bind(DatabaseSeeder::class, InteractiveIamSeeder::class);
    });

    it('creates the first super-admin from prompt answers', function (): void {
        artisanCommand($this, 'db:seed', ['--force' => true])
            ->expectsConfirmation('Create the first super-admin now?', 'yes')
            ->expectsQuestion('Name', 'Root User')
            ->expectsQuestion('Email', 'root@example.com')
            ->expectsQuestion('Password', 'Secret-pass1!')
            ->expectsQuestion('Confirm password', 'Secret-pass1!')
            ->assertSuccessful();

        $user = User::query()->where('email', 'root@example.com')->firstOrFail();

        expect($user->status)->toBe(UserStatusEnum::Active)
            ->and($user->email_verified_at)->not->toBeNull()
            ->and($user->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
    });

    it('rejects a duplicate email at the email prompt and accepts a retry', function (): void {
        UserFactory::new()->createOne(['email' => 'taken@example.com']);

        artisanCommand($this, 'db:seed', ['--force' => true])
            ->expectsConfirmation('Create the first super-admin now?', 'yes')
            ->expectsQuestion('Name', 'Root User')
            ->expectsQuestion('Email', 'taken@example.com')
            ->expectsQuestion('Email', 'fresh-root@example.com')
            ->expectsQuestion('Password', 'Secret-pass1!')
            ->expectsQuestion('Confirm password', 'Secret-pass1!')
            ->doesntExpectOutputToContain('Secret-pass1!')
            ->assertSuccessful();

        expect(User::query()->where('email', 'fresh-root@example.com')->exists())->toBeTrue();
    });

    it('rejects the email of a soft-deleted user at the email prompt', function (): void {
        UserFactory::new()->createOne(['email' => 'gone@example.com'])->delete();

        artisanCommand($this, 'db:seed', ['--force' => true])
            ->expectsConfirmation('Create the first super-admin now?', 'yes')
            ->expectsQuestion('Name', 'Root User')
            ->expectsQuestion('Email', 'gone@example.com')
            ->expectsQuestion('Email', 'fresh-root@example.com')
            ->expectsQuestion('Password', 'Secret-pass1!')
            ->expectsQuestion('Confirm password', 'Secret-pass1!')
            ->doesntExpectOutputToContain('Secret-pass1!')
            ->assertSuccessful();

        expect(User::query()->where('email', 'fresh-root@example.com')->exists())->toBeTrue();
    });

    it('rejects a weak password at the password prompt and accepts a retry', function (): void {
        artisanCommand($this, 'db:seed', ['--force' => true])
            ->expectsConfirmation('Create the first super-admin now?', 'yes')
            ->expectsQuestion('Name', 'Root User')
            ->expectsQuestion('Email', 'root@example.com')
            ->expectsQuestion('Password', 'short')
            ->expectsQuestion('Password', 'Secret-pass1!')
            ->expectsQuestion('Confirm password', 'Secret-pass1!')
            ->assertSuccessful();

        expect(User::query()->where('email', 'root@example.com')->exists())->toBeTrue();
    });

    it('rejects a password mismatch at the confirmation prompt and accepts a retry', function (): void {
        artisanCommand($this, 'db:seed', ['--force' => true])
            ->expectsConfirmation('Create the first super-admin now?', 'yes')
            ->expectsQuestion('Name', 'Root User')
            ->expectsQuestion('Email', 'root@example.com')
            ->expectsQuestion('Password', 'Secret-pass1!')
            ->expectsQuestion('Confirm password', 'different-pass1!')
            ->expectsQuestion('Confirm password', 'Secret-pass1!')
            ->doesntExpectOutputToContain('Secret-pass1!')
            ->doesntExpectOutputToContain('different-pass1!')
            ->assertSuccessful();
    });
});
