<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Date;
use Modules\IAM\Support\SocialState;

covers(SocialState::class);

describe('SocialState', function (): void {
    it('round-trips a login state', function (): void {
        $state = SocialState::create('login');

        $payload = SocialState::verify($state, $state);

        expect($payload['action'])->toBe('login');
    });

    it('round-trips a link state with the target user id', function (): void {
        $state = SocialState::create('link', ['user_id' => '01USER']);

        $payload = SocialState::verify($state, $state);

        expect($payload)->toHaveKey('user_id', '01USER')
            ->and($payload['action'])->toBe('link');
    });

    it('rejects a state presented by another browser', function (): void {
        $state = SocialState::create('login');

        expect(fn (): array => SocialState::verify($state, 'another-browser-state'))
            ->toThrow(InvalidArgumentException::class, __('validation.social_state_invalid'));
    });

    it('rejects a state without a browser cookie', function (): void {
        $state = SocialState::create('login');

        expect(fn (): array => SocialState::verify($state, null))
            ->toThrow(InvalidArgumentException::class, __('validation.social_state_invalid'));
    });

    it('keeps the action and expiry authoritative over the payload', function (): void {
        $state = SocialState::create('login', ['action' => 'link', 'exp' => '1']);

        $payload = SocialState::verify($state, $state);

        expect($payload['action'])->toBe('login')
            ->and($payload['exp'])->toBeGreaterThan(now()->getTimestamp());
    });

    it('rejects an expired state', function (): void {
        Date::setTestNow(Date::parse('2026-01-01 12:00:00'));
        $state = SocialState::create('login');
        Date::setTestNow(Date::parse('2026-01-01 12:10:01'));

        expect(fn (): array => SocialState::verify($state, $state))
            ->toThrow(InvalidArgumentException::class, __('validation.social_state_expired'));

        Date::setTestNow();
    });

    it('rejects tampered or garbage tokens', function (string $bad): void {
        expect(fn (): array => SocialState::verify($bad, $bad))
            ->toThrow(InvalidArgumentException::class, __('validation.social_state_invalid'));
    })->with([
        'random text' => 'not-a-token',
        'empty'       => '',
    ]);
});
