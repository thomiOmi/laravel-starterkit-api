<?php

declare(strict_types=1);

namespace App\Concerns;

use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\Unique;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @param string|null $userId The user ID to ignore for unique validation.
     * @param bool        $unique Whether the email should be unique.
     *
     * @return array<string, array<int, Email|string|Unique>>
     */
    protected function profileRules(?string $userId = null, bool $unique = true): array
    {
        return [
            'name'  => $this->nameRules(),
            'email' => $this->emailRules($userId, $unique),
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @param string|null $userId The user ID to ignore for unique validation.
     * @param bool        $unique Whether the email should be unique.
     *
     * @return array<int, Email|string|Unique>
     */
    protected function emailRules(?string $userId = null, bool $unique = true): array
    {
        $rules = ['bail', 'required', 'string', 'max:255'];

        $rules[] = $unique
            ? Rule::email()->rfcCompliant()->preventSpoofing()
            : 'email';

        if ($unique) {
            $model = config()->string('auth.providers.users.model');

            $rules[] = $userId === null
                ? Rule::unique($model)
                : Rule::unique($model)->ignore($userId);
        }

        return $rules;
    }

    /**
     * Normalize the email input (trim + Unicode-aware lowercase) so the
     * unique rule compares case-insensitively across database drivers.
     *
     * Call this from `prepareForValidation()` in form requests that carry
     * an email field. Validation rules run on raw input, and the
     * framework's `lowercase` rule only rejects uppercase input - it does
     * not transform it.
     */
    protected function normalizeEmail(): void
    {
        if (is_string($email = $this->input('email'))) {
            $this->merge(['email' => Str::of($email)->trim()->lower()->value()]);
        }
    }
}
