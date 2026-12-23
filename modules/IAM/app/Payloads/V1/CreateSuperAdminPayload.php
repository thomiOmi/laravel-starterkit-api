<?php

declare(strict_types=1);

namespace Modules\IAM\Payloads\V1;

/**
 * Payload for creating the first super-admin from the console.
 */
final readonly class CreateSuperAdminPayload
{
    /**
     * @param string $name     The super-admin's name.
     * @param string $email    The super-admin's email address.
     * @param string $password The super-admin's password.
     */
    public function __construct(
        public string $name,
        public string $email,
        public string $password,
    ) {}

    /**
     * @return array{name: string, email: string, password: string}
     */
    public function toArray(): array
    {
        return [
            'name'     => $this->name,
            'email'    => $this->email,
            'password' => $this->password,
        ];
    }
}
