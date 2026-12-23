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

final class ResetPasswordRequest extends FormRequest
{
    use PasswordValidationRules;
    use ProfileValidationRules;

    /**
     * @return array<string, array<int, ConditionalRules|Confirmed|CurrentPassword|Email|Password|Unique|ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'token'    => ['required', 'string', 'max:255'],
            'email'    => $this->emailRules(unique: false),
            'password' => $this->passwordRules(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeEmail();
    }
}
