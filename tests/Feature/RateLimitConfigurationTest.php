<?php

declare(strict_types=1);

use App\Support\RateLimit;
use Modules\IAM\Database\Factories\UserFactory;

describe('invalid rate limit configuration', function (): void {
    it('falls back to the default api limit', function (): void {
        config()->set('rate-limiting.api.limit', 'sixty');

        $response = $this->getJson('/api/v1/auth/social/google/redirect');

        $response->assertSuccessful()
            ->assertHeader('X-RateLimit-Limit', (string) RateLimit::API);
    });

    it('falls back to the default auth limits', function (): void {
        config()->set([
            'rate-limiting.auth.limit_per_email' => '',
            'rate-limiting.auth.limit_per_ip'    => '0',
        ]);

        UserFactory::new()->createOne([
            'email'    => 'user@example.com',
            'password' => 'password123',
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/v1/auth/login', [
                'email'    => 'user@example.com',
                'password' => 'password123',
            ]);

        assertSuccessResponse($response, 200);
        $response->assertHeader('X-RateLimit-Limit', (string) RateLimit::AUTH_PER_EMAIL);
    });

    it('falls back to the default authenticated limit', function (): void {
        loginAsUser();
        config()->set('rate-limiting.authenticated.limit', '-1');

        $response = $this->getJson('/api/v1/auth/me');

        assertSuccessResponse($response, 200);
        $response->assertHeader('X-RateLimit-Limit', (string) RateLimit::AUTHENTICATED);
    });
});
