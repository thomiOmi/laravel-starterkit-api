<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Http\Controllers\V1\SocialCallbackController;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\SocialAccount;
use Modules\IAM\Models\User;
use Modules\IAM\Support\SocialState;
use Modules\Media\Support\Downloaders\HostResolver;
use Modules\Media\Tests\Feature\Support\FakeHostResolver;

covers(SocialCallbackController::class);

/**
 * Mock Socialite's driver so the callback resolves the given provider user.
 *
 * @param array<string, mixed> $raw The provider raw payload (e.g. email_verified).
 */
function mockSocialiteUserForCallback(string $provider, string $providerId, ?string $email, array $raw = []): void
{
    $socialUser = Mockery::mock(SocialiteUser::class);
    $socialUser->shouldReceive('getId')->andReturn($providerId);
    $socialUser->shouldReceive('getEmail')->andReturn($email);
    $socialUser->shouldReceive('getName')->andReturn('Social User');
    $socialUser->shouldReceive('getNickname')->andReturn(null);
    $socialUser->shouldReceive('getAvatar')->andReturn(null);
    $socialUser->shouldReceive('getRaw')->andReturn($raw);

    $driver = Mockery::mock(AbstractProvider::class);
    $driver->shouldReceive('stateless->user')->andReturn($socialUser);

    Socialite::shouldReceive('driver')->with($provider)->andReturn($driver);
}

beforeEach(function (): void {
    Role::query()->firstOrCreate(['name' => RoleEnum::User->value, 'guard_name' => 'sanctum']);
});

describe('GET /api/v1/auth/social/{provider}/callback', function (): void {
    it('returns user and token on valid callback', function (): void {
        $state = SocialState::create('login');
        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('google-123');
        $socialUser->shouldReceive('getEmail')->andReturn('social@example.com');
        $socialUser->shouldReceive('getName')->andReturn('Social User');
        $socialUser->shouldReceive('getNickname')->andReturn(null);
        $socialUser->shouldReceive('getAvatar')->andReturn(null);
        $socialUser->shouldReceive('getRaw')->andReturn(['email_verified' => true]);

        $provider = Mockery::mock(AbstractProvider::class);
        $provider->shouldReceive('stateless->user')->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertSuccessResponse($response, 200);
        expect($response->json('data.user.email'))->toBe('social@example.com')
            ->and($response->json('data.user.status'))->toBe(UserStatusEnum::Active->value)
            ->and($response->json('data.access_token'))->not->toBeEmpty();
    });

    it('rejects a blocked user with an existing social account', function (UserStatusEnum $status): void {
        $user = UserFactory::new()->social('google')->createOne([
            'email'    => "{$status->value}-social@example.com",
            'password' => 'password123',
            'status'   => $status,
        ]);

        mockSocialiteUserForCallback(
            'google',
            $user->socialAccounts()->firstOrFail()->provider_id,
            $user->email,
        );

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email'    => $user->email,
            'password' => 'password123',
        ]);
        assertProblemResponse($loginResponse, 422, 'validation');

        $oauthState = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $oauthState)
            ->getJson("/api/v1/auth/social/google/callback?state={$oauthState}");

        assertProblemResponse($response, 422, 'validation');
        expect($response->json('detail'))->toBe($loginResponse->json('detail'))
            ->and($response->json('errors.email'))->toBe($loginResponse->json('errors.email'))
            ->and($user->tokens()->count())->toBe(0);
    })->with([
        'banned'    => UserStatusEnum::Banned,
        'suspended' => UserStatusEnum::Suspended,
        'inactive'  => UserStatusEnum::Inactive,
    ]);

    it('rejects an unverified email match for a banned user without side effects', function (): void {
        $user = UserFactory::new()->banned()->createOne([
            'email'             => 'banned-email-match@example.com',
            'email_verified_at' => null,
        ]);

        mockSocialiteUserForCallback('google', 'google-banned-email-match', $user->email);

        $oauthState = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $oauthState)
            ->getJson("/api/v1/auth/social/google/callback?state={$oauthState}");

        assertProblemResponse($response, 422, 'validation');

        $user->refresh();

        expect($response->json('detail'))->toBe(__($user->status->blockedMessageKey()))
            ->and($user->email_verified_at)->toBeNull()
            ->and($user->status)->toBe(UserStatusEnum::Banned)
            ->and($user->socialAccounts()->count())->toBe(0)
            ->and($user->tokens()->count())->toBe(0);
    });

    it('rejects a link callback for a user whose status was blocked mid-flow', function (): void {
        $user = UserFactory::new()->banned()->createOne([
            'email' => 'banned-link@example.com',
        ]);

        mockSocialiteUserForCallback('google', 'google-banned-link', 'banned-link@example.com');

        $oauthState = SocialState::create('link', ['user_id' => $user->id]);
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $oauthState)
            ->getJson("/api/v1/auth/social/google/callback?state={$oauthState}");

        assertProblemResponse($response, 422, 'validation');

        $user->refresh();

        expect($response->json('detail'))->toBe(__($user->status->blockedMessageKey()))
            ->and($user->socialAccounts()->count())->toBe(0)
            ->and($user->tokens()->count())->toBe(0);
    });

    it('activates a pending unverified user matched by email', function (): void {
        $user = UserFactory::new()->pending()->createOne([
            'email' => 'pending-email-match@example.com',
        ]);

        mockSocialiteUserForCallback('google', 'google-pending-email-match', $user->email, ['email_verified' => true]);

        $oauthState = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $oauthState)
            ->getJson("/api/v1/auth/social/google/callback?state={$oauthState}");

        assertSuccessResponse($response, 200);

        $user->refresh();

        expect($response->json('data.user.status'))->toBe(UserStatusEnum::Active->value)
            ->and($user->email_verified_at)->not->toBeNull()
            ->and($user->status)->toBe(UserStatusEnum::Active)
            ->and($user->socialAccounts()->count())->toBe(1);
    });

    it('rejects an email match owned by a soft-deleted user', function (): void {
        $user = UserFactory::new()->createOne(['email' => 'deleted-email@example.com']);
        $user->delete();

        mockSocialiteUserForCallback('google', 'google-deleted-email', 'deleted-email@example.com');

        $state = SocialState::create('login');

        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertProblemResponse($response, 422, 'validation');
        expect(User::withTrashed()->where('email', 'deleted-email@example.com')->count())->toBe(1)
            ->and(SocialAccount::query()->count())->toBe(0);
    });

    it('rejects a social account owned by a soft-deleted user', function (): void {
        $user = UserFactory::new()->social('google')->createOne();
        $providerId = $user->socialAccounts()->firstOrFail()->provider_id;
        $user->delete();

        mockSocialiteUserForCallback('google', $providerId, $user->email);

        $state = SocialState::create('login');

        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertProblemResponse($response, 422, 'validation');
        expect($response->json('data.access_token'))->toBeNull();
    });

    it('rejects an email match when the provider does not verify the email', function (): void {
        $user = UserFactory::new()->pending()->createOne(['email' => 'unverified-provider@example.com']);

        mockSocialiteUserForCallback('google', 'google-unverified-email', $user->email, ['email_verified' => false]);

        $state = SocialState::create('login');

        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertProblemResponse($response, 422, 'validation');

        $user->refresh();

        expect($user->email_verified_at)->toBeNull()
            ->and($user->socialAccounts()->count())->toBe(0)
            ->and($user->tokens()->count())->toBe(0);
    });

    it('links an email match from github because it only returns verified emails', function (): void {
        $user = UserFactory::new()->createOne(['email' => 'github-verified@example.com']);

        mockSocialiteUserForCallback('github', 'github-verified-id', $user->email);

        $state = SocialState::create('login');

        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/github/callback?state={$state}");

        assertSuccessResponse($response, 200);
        expect($user->socialAccounts()->count())->toBe(1);
    });

    it('stores a provider avatar locally for a new account', function (): void {
        Http::fake([
            'https://lh3.googleusercontent.com/a/avatar*' => Http::response((string) UploadedFile::fake()->image('a.jpg', 20, 20)->getContent(), 200),
        ]);
        $this->app->instance(HostResolver::class, new FakeHostResolver(['lh3.googleusercontent.com' => ['93.184.216.34']]));

        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('google-avatar');
        $socialUser->shouldReceive('getEmail')->andReturn('avatar-new@example.com');
        $socialUser->shouldReceive('getName')->andReturn('Avatar User');
        $socialUser->shouldReceive('getNickname')->andReturn(null);
        $socialUser->shouldReceive('getAvatar')->andReturn('https://lh3.googleusercontent.com/a/avatar?s=96-c');
        $socialUser->shouldReceive('getRaw')->andReturn(['email_verified' => true]);
        $driver = Mockery::mock(AbstractProvider::class);
        $driver->shouldReceive('stateless->user')->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $state = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertSuccessResponse($response, 200);

        $created = User::query()->where('email', 'avatar-new@example.com')->firstOrFail();

        expect($created->avatar)->toContain('/storage/')
            ->and($created->getMedia('avatars')->count())->toBe(1);
    });

    it('keeps login working with a provider avatar fallback when the download fails', function (): void {
        Http::fake(['https://lh3.googleusercontent.com/a/avatar*' => Http::response('', 404)]);
        $this->app->instance(HostResolver::class, new FakeHostResolver(['lh3.googleusercontent.com' => ['93.184.216.34']]));

        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('google-avatar-fail');
        $socialUser->shouldReceive('getEmail')->andReturn('avatar-fail@example.com');
        $socialUser->shouldReceive('getName')->andReturn('Avatar Fail');
        $socialUser->shouldReceive('getNickname')->andReturn(null);
        $socialUser->shouldReceive('getAvatar')->andReturn('https://lh3.googleusercontent.com/a/avatar?s=96-c');
        $socialUser->shouldReceive('getRaw')->andReturn(['email_verified' => true]);
        $driver = Mockery::mock(AbstractProvider::class);
        $driver->shouldReceive('stateless->user')->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $state = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertSuccessResponse($response, 200);

        $created = User::query()->where('email', 'avatar-fail@example.com')->firstOrFail();

        expect($created->avatar)->toBe('https://lh3.googleusercontent.com/a/avatar?s=96-c')
            ->and($created->getMedia('avatars')->count())->toBe(0);
    });

    it('creates an unverified new account when the provider does not prove the email', function (): void {
        mockSocialiteUserForCallback('google', 'google-new-unverified', 'new-unverified@example.com', ['email_verified' => false]);

        $state = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertSuccessResponse($response, 200);

        $created = User::query()->where('email', 'new-unverified@example.com')->firstOrFail();

        expect($created->email_verified_at)->toBeNull()
            ->and(SocialAccount::query()->count())->toBe(1);
    });

    it('normalizes provider email before matching an existing account', function (): void {
        $user = UserFactory::new()->createOne([
            'email'             => 'normalized@example.com',
            'email_verified_at' => null,
        ]);

        mockSocialiteUserForCallback('google', 'google-normalized', ' Normalized@Example.Com ', ['email_verified' => true]);

        $state = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertSuccessResponse($response, 200);
        expect($response->json('data.user.id'))->toBe($user->id)
            ->and($user->fresh()?->email_verified_at)->not->toBeNull()
            ->and($user->socialAccounts()->count())->toBe(1);
    });

    it('retries login or create when a concurrent social account insert conflicts', function (): void {
        $conflicted = false;
        SocialAccount::creating(function () use (&$conflicted): void {
            if (! $conflicted) {
                $conflicted = true;

                throw new UniqueConstraintViolationException('sqlite', 'insert into social_accounts', [], new PDOException('UNIQUE constraint failed'));
            }
        });

        mockSocialiteUserForCallback('google', 'google-race', 'race@example.com', ['email_verified' => true]);

        $state = SocialState::create('login');
        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $state)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertSuccessResponse($response, 200);
        expect($conflicted)->toBeTrue()
            ->and(User::query()->where('email', 'race@example.com')->count())->toBe(1)
            ->and(SocialAccount::query()->count())->toBe(1);
    });

    it('rejects a callback without the browser state cookie', function (): void {
        $state = SocialState::create('login');

        $response = $this->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertProblemResponse($response, 400);
    });

    it('rejects a callback whose state belongs to another browser', function (): void {
        $state = SocialState::create('login');
        $otherBrowserState = SocialState::create('login');

        $response = $this->withCredentials()->withUnencryptedCookie(SocialState::COOKIE_NAME, $otherBrowserState)
            ->getJson("/api/v1/auth/social/google/callback?state={$state}");

        assertProblemResponse($response, 400);
    });

    it('rejects invalid state', function (): void {
        $response = $this->getJson('/api/v1/auth/social/google/callback?state=bad');

        assertProblemResponse($response, 400);
    });
});
