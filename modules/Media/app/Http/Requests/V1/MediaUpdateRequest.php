<?php

declare(strict_types=1);

namespace Modules\Media\Http\Requests\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Media\Payloads\V1\MediaUpdatePayload;

class MediaUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $media = $this->route('media');

        return $media instanceof Model && ($this->user()?->can('update', $media) ?? false);
    }

    /**
     * @return array<string, array<int, string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name'                => ['sometimes', 'string', 'max:255'],
            'custom_properties'   => ['sometimes', 'nullable', 'array'],
            'custom_properties.*' => ['sometimes'],
            'order_column'        => ['sometimes', 'integer', 'min:0'],
        ];
    }

    public function payload(): MediaUpdatePayload
    {
        return MediaUpdatePayload::fromRequest($this);
    }
}
