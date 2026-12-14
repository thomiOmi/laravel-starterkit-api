<?php

declare(strict_types=1);

namespace Modules\Media\Http\Requests\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Media\Payloads\V1\MediaUpdatePayload;

class MediaUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'custom_properties' => ['sometimes', 'nullable', 'array'],
            'custom_properties.*' => ['sometimes'],
            'order_column' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    public function payload(): MediaUpdatePayload
    {
        return MediaUpdatePayload::fromRequest($this);
    }
}
