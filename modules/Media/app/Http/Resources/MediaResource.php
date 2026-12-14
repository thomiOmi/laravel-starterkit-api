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
 * API representation of one media item.
 *
 * Fields are grouped and emitted in this order: identity and placement,
 * file facts, access, original upload, payloads and derivatives, processing,
 * ownership, timestamp. Every key is documented below with its type,
 * meaning, and an example value.
 *
 * Field reference (key, type, description, @example):
 *
 * | key | type | description | @example |
 * | --- | --- | --- | --- |
 * | id | string | Media ULID primary key. | "01j9z6v8m3k4q2w7x1y0a5b6cd" |
 * | collection_name | string | Logical collection the item belongs to. | "gallery" |
 * | name | string | Display name (defaults to the stored file name without extension). | "hero" |
 * | file_name | string | Stored file name on the media disk. | "01j9z6v8m3k4q2w7x1y0a5b6cd.webp" |
 * | mime_type | string | MIME type detected from the stored bytes. | "image/webp" |
 * | type | string | Coarse classification from the MIME: image, document, video, audio, other. | "image" |
 * | size | int | Stored file size in bytes (same unit as max_file_size). | 183245 |
 * | width | int\|null | Oriented pixel width recorded in metadata at upload. | 1600 |
 * | height | int\|null | Oriented pixel height recorded in metadata at upload. | 900 |
 * | visibility | string | Access policy: public or private. | "public" |
 * | url | string\|null | Public URL, a pre-resolved signed URL, or the collection fallback; null for private media without one. | "https://cdn.example.com/media/gallery/01j9....webp" |
 * | fallback_url | string\|null | Fallback URL declared by the owning collection, if any. | "/images/default-cover.jpg" |
 * | original_name | string\|null | Client-provided file name at upload time. | "team-photo.jpg" |
 * | original_extension | string\|null | Extension derived from the original name (no column). | "jpg" |
 * | sha256 | string\|null | SHA-256 checksum of the stored bytes. | "9f86d081884c7d65..." |
 * | custom_properties | array\|null | Application metadata attached by callers. | {"alt": "Team at the office"} |
 * | generated_conversions | array<string, bool> | Per-conversion outcome: true generated, false attempted and failed. | {"thumb": true, "medium": false} |
 * | conversions | array<string, string\|null> | Conversion URLs for generated names (null when not generated). | {"thumb": "https://cdn.example.com/...-thumb.webp", "medium": null} |
 * | srcset | string\|null | Srcset of the original responsive widths. | "https://cdn.example.com/320-a.webp 320w, https://cdn.example.com/640-a.webp 640w" |
 * | responsive | array<int, string> | Responsive URLs of the original keyed by width. | {"320": "https://cdn.example.com/320-a.webp"} |
 * | placeholder | string\|null | Tiny placeholder data URI when placeholders are enabled. | "data:image/webp;base64,UklGR..." |
 * | placeholder_color | string\|null | Dominant placeholder color. | "#3b4a5a" |
 * | processing_status | string | Aggregate state: pending, processing, processed, failed. | "processed" |
 * | processed_at | string\|null | Completion time in Y-m-d H:i:s, null while unfinished or failed. | "2026-12-14 10:30:00" |
 * | order_column | int | Ordering within the collection. | 1 |
 * | model_type | string\|null | Owning model morph class (alias when a morph map is used). | "App\\Models\\Post" |
 * | model_id | string\|null | Owning model key. | "01j8x2p9c4v6b7n8m5q0w3e1rt" |
 * | uploaded_by_type | string\|null | Uploader morph class. | "Modules\\IAM\\Models\\User" |
 * | uploaded_by_id | string\|null | Uploader key. | "01j7a1b2c3d4e5f6g7h8j9k0mn" |
 * | created_at | string\|null | Creation time in Y-m-d H:i:s. | "2026-12-14 10:29:59" |
 *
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
     * as a temporary signed link. See the class docblock for the field
     * reference with examples.
     *
     * @return array{id: string, collection_name: string, name: string, file_name: string, mime_type: string, type: string, size: int, width: int|null, height: int|null, visibility: string, url: string|null, fallback_url: string|null, original_name: string|null, original_extension: string|null, sha256: string|null, custom_properties: array<string, mixed>|null, generated_conversions: array<string, bool>, conversions: array<string, string|null>, srcset: string|null, responsive: array<int, string>, placeholder: string|null, placeholder_color: string|null, processing_status: string, processed_at: ?string, order_column: int, model_type: string|null, model_id: string|null, uploaded_by_type: string|null, uploaded_by_id: string|null, created_at: ?string}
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
            // Identity and placement.
            'id' => $media->id,
            'collection_name' => $media->collection_name,

            // File facts of the stored original.
            'name' => $media->name,
            'file_name' => $media->file_name,
            'mime_type' => $media->mime_type,
            'type' => MediaType::fromMime((string) $media->mime_type)->value,
            'size' => $media->size,
            'width' => $media->width(),
            'height' => $media->height(),

            // Access.
            'visibility' => $media->visibility->value,
            'url' => $this->resolvedUrl ?? $media->url() ?? $fallbackUrl,
            'fallback_url' => $fallbackUrl,

            // Original upload.
            'original_name' => $media->original_name,
            'original_extension' => strtolower(pathinfo($media->original_name ?? $media->file_name, PATHINFO_EXTENSION)) ?: null,
            'sha256' => $media->sha256,

            // Payloads and derivatives.
            'custom_properties' => $media->custom_properties,
            'generated_conversions' => $generatedConversions,
            'conversions' => $conversions,
            'srcset' => $media->getSrcset(),
            'responsive' => $media->getResponsiveImageUrls(),
            'placeholder' => $media->getPlaceholder(),
            'placeholder_color' => $media->getPlaceholderColor(),

            // Processing.
            'processing_status' => $media->processing_status->value,
            'processed_at' => $media->processed_at?->toDateTimeString(),
            'order_column' => $media->order_column,

            // Ownership.
            'model_type' => $media->model_type,
            'model_id' => $media->model_id,
            'uploaded_by_type' => $media->uploaded_by_type,
            'uploaded_by_id' => $media->uploaded_by_id,

            // Timestamp.
            'created_at' => $this->formatDate($media->created_at),
        ];
    }
}
