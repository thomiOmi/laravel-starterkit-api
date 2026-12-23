<?php

declare(strict_types=1);

namespace Modules\IAM\Http\Requests\V1;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rules\Confirmed;
use Illuminate\Validation\Rules\CurrentPassword;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\Unique;
use Modules\IAM\Payloads\V1\RegisterPayload;
use Override;

final class RegisterRequest extends FormRequest
{
    use PasswordValidationRules;
    use ProfileValidationRules;

    /**
     * @return array<string, array<int, ConditionalRules|Confirmed|CurrentPassword|Email|Password|Unique|ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            ...$this->profileRules(),
            'password'    => $this->passwordRules(),
            'device_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function payload(): RegisterPayload
    {
        return RegisterPayload::fromRequest($this);
    }

    /**
     * Normalize the email before validation so the unique rule compares
     * case-insensitively across database drivers.
     */
    #[Override]
    protected function prepareForValidation(): void
    {
        $this->normalizeEmail();
    }
}
