<?php

declare(strict_types=1);

namespace Modules\Media\Http\Requests\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

class MediaShowRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $media = $this->route('media');

        return $media instanceof Model && ($this->user()?->can('view', $media) ?? false);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            /**
             * When present, the returned url is a temporary signed link
             * valid for this many minutes (1..1440).
             *
             * @example 15
             */
            'expires' => ['sometimes', 'integer', 'between:1,1440'],
        ];
    }

    /**
     * The requested signed-url lifetime in minutes, or null when the
     * caller did not ask for one.
     */
    public function expiresMinutes(): ?int
    {
        if (! $this->filled('expires')) {
            return null;
        }

        return $this->integer('expires');
    }
}
