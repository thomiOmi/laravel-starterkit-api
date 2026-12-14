<?php

declare(strict_types=1);

namespace Modules\Media\Http\Resources;

use App\Concerns\FormatDate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Enums\MediaType;
use Modules\Media\Models\Media;
use Override;

/**
 * @property Media $resource
 *
 * @mixin Media
 */
class MediaResource extends JsonResource
{
    use FormatDate;

    private ?string $resolvedUrl = null;

    /**
     * Attach a pre-resolved url (e.g. a signed link) without exposing it as a
     * constructor argument: resource collections pass their item keys to the
     * constructor, which would otherwise become the url.
     */
    public function withResolvedUrl(?string $url): self
    {
        $clone = clone $this;
        $clone->resolvedUrl = $url;

        return $clone;
    }

    /**
     * Transform the resource into an array.
     *
     * The url is only resolved for publicly visible media; private media
     * yields null until a caller explicitly passes a pre-resolved url such
     * as a temporary signed link.
     *
     * The `type` field is derived from `mime_type` through `MediaType::fromMime()`.
     * Its values are `image`, `document`, `video`, `audio`, and `other`.
     *
     * @return array{id: string, name: string, file_name: string, collection_name: string, mime_type: string, type: string, size: int, width: int|null, height: int|null, visibility: string, url: string|null, original_name: string|null, original_extension: string|null, sha256: string|null, custom_properties: array<string, mixed>|null, generated_conversions: array<string, bool>, processing_status: string, processed_at: ?string, order_column: int, uploaded_by_type: string|null, uploaded_by_id: string|null, model_type: string|null, model_id: string|null, conversions: array<string, string|null>, srcset: string|null, responsive: array<int, string>, placeholder: string|null, placeholder_color: string|null, fallback_url: string|null, created_at: ?string}
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var Media $media */
        $media = $this->resource;

        /** @var array<string, string|null> $conversions */
        $conversions = [];

        $generatedConversions = is_array($media->generated_conversions) ? $media->generated_conversions : [];

        foreach ($generatedConversions as $name => $generated) {
            $conversions[(string) $name] = (bool) $generated ? $media->url((string) $name) : null;
        }

        // Fallback handling: prefer eager-loaded morph `model` to avoid N+1, fallback to query only for single-show.
        $fallbackUrl = null;

        $resourceModel = null;

        if ($media->relationLoaded('model') && $media->getAttribute('model') instanceof HasMedia) {
            $resourceModel = $media->getAttribute('model');
        } elseif ($media->model_type !== null && $media->model_id !== null) {
            $modelClass = $media->model_type;

            if ($modelClass !== '' && class_exists($modelClass) && is_a($modelClass, Model::class, true)) {
                /** @var class-string<Model> $modelClass */
                $found = $modelClass::query()->whereKey($media->model_id)->first();

                if ($found instanceof HasMedia) {
                    $resourceModel = $found;
                }
            }
        }

        if ($resourceModel instanceof HasMedia) {
            $collection = $resourceModel->getMediaCollection($media->collection_name);
            $fallbackUrl = $collection?->fallbackUrl;
        }

        return [
            'id' => $media->id,
            'name' => $media->name,
            'file_name' => $media->file_name,
            'collection_name' => $media->collection_name,
            'mime_type' => $media->mime_type,
            'type' => MediaType::fromMime((string) $media->mime_type)->value,
            'size' => $media->size,
            'width' => $media->width(),
            'height' => $media->height(),
            'visibility' => $media->visibility->value,
            'url' => $this->resolvedUrl ?? $media->url() ?? $fallbackUrl,
            'original_name' => $media->original_name,
            'original_extension' => strtolower(pathinfo($media->original_name ?? $media->file_name, PATHINFO_EXTENSION)) ?: null,
            'sha256' => $media->sha256,
            'custom_properties' => $media->custom_properties,
            'generated_conversions' => $generatedConversions,
            'processing_status' => $media->processing_status->value,
            'processed_at' => $media->processed_at?->toDateTimeString(),
            'order_column' => $media->order_column,
            'uploaded_by_type' => $media->uploaded_by_type,
            'uploaded_by_id' => $media->uploaded_by_id,
            'model_type' => $media->model_type,
            'model_id' => $media->model_id,
            'conversions' => $conversions,
            'srcset' => $media->getSrcset(),
            'responsive' => $media->getResponsiveImageUrls(),
            'placeholder' => $media->getPlaceholder(),
            'placeholder_color' => $media->getPlaceholderColor(),
            'fallback_url' => $fallbackUrl,
            'created_at' => $this->formatDate($media->created_at),
        ];
    }
}
