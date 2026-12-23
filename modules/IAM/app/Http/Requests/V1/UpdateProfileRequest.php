<?php

declare(strict_types=1);

namespace Modules\IAM\Http\Requests\V1;

use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Dimensions;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\Unique;
use Modules\Media\Rules\AllowedFileName;
use Override;

/**
 * @phpstan-type UpdateProfileRules array<string, array<int, Email|ValidationRule|Unique|Dimensions|string>>
 */
class UpdateProfileRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return UpdateProfileRules
     */
    public function rules(): array
    {
        $model = config()->string('auth.providers.users.model');

        return [
            'name'   => ['sometimes', 'string', 'max:255'],
            'email'  => ['sometimes', 'bail', 'string', 'max:255', Rule::email()->rfcCompliant()->preventSpoofing(), $this->uniqueEmailRule($model)],
            'avatar' => [
                'sometimes',
                'nullable',
                'file',
                'image',
                // The media limit is stored in bytes; Laravel's max rule for files is in kilobytes.
                'max:'.intdiv(config()->integer('media.limits.max_file_size'), 1024),
                Rule::dimensions()->minWidth(32)->minHeight(32)->ratio(1),
                new AllowedFileName,
            ],
        ];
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

    private function uniqueEmailRule(string $model): Unique
    {
        $userId = $this->user()?->getAuthIdentifier();

        return is_string($userId)
            ? Rule::unique($model)->ignore($userId)
            : Rule::unique($model);
    }
}
