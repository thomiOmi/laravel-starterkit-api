<?php

declare(strict_types=1);

namespace Modules\Media\Http\Requests\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use Modules\Media\Rules\AllowedFileName;
use Modules\Media\Rules\DetectedMimeType;
use Modules\Media\Rules\MaxFileSizeByType;
use Modules\Media\Rules\MaxImagePixelCount;
use Modules\Media\Support\Detection\ImageDimensions;
use Modules\Media\Support\Detection\MediaMimeType;

class MediaUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string|ValidationRule>>
     */
    public function rules(): array
    {
        $allowed = [];
        $configured = config('media.limits.allowed_extensions');

        if (is_array($configured)) {
            foreach ($configured as $extension) {
                if (is_string($extension) && $extension !== '') {
                    $allowed[] = ltrim(strtolower($extension), '.');
                }
            }
        }

        $fileRules = [
            'required',
            'file',
            new MaxFileSizeByType,
            new AllowedFileName,
            new DetectedMimeType,
        ];

        // The dimensions rule only understands images and fails on formats
        // getimagesize cannot probe (AVIF/HEIC), which this endpoint accepts
        // as raw files, so it is added only for measurable images.
        if ($this->uploadedFileIsMeasurableImage()) {
            $fileRules[] = 'dimensions:max_width='.config()->integer('media.limits.image.max_width', 8000)
                .',max_height='.config()->integer('media.limits.image.max_height', 8000);
        }

        $fileRules[] = new MaxImagePixelCount;

        if ($allowed !== []) {
            $fileRules[] = 'extensions:'.implode(',', $allowed);
        }

        return [
            /**
             * The uploaded file.
             */
            'file' => $fileRules,
            /**
             * The logical collection to place the media in.
             *
             * @example avatars
             */
            'collection_name' => ['sometimes', 'string', 'max:50', 'alpha_dash'],
        ];
    }

    public function payload(): MediaUploadPayload
    {
        return MediaUploadPayload::fromRequest($this);
    }

    /**
     * Whether the uploaded file is an image whose dimensions can be probed.
     */
    private function uploadedFileIsMeasurableImage(): bool
    {
        $file = $this->file('file');

        if (is_array($file)) {
            $file = $file[0] ?? null;
        }

        if (! $file instanceof UploadedFile) {
            return false;
        }

        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            return false;
        }

        $detected = MediaMimeType::detect($realPath);

        if ($detected === null || ! MediaMimeType::isImage($detected)) {
            return false;
        }

        return ImageDimensions::measure($realPath) !== null;
    }
}
