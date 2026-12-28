<?php

declare(strict_types=1);

namespace Modules\Media\Http\Resources;

use App\Concerns\FormatDate;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Enums\MediaType;
use Modules\Media\Models\Media;
use Modules\Media\Services\MediaPresentationService;
use Override;

/**
 * API representation of one media item.
 *
 * Every emitted key is documented above it with a description and an
 * example value.
 *
 * @property-read Media $resource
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
     * @return array{id: string, collection_name: string, name: string, file_name: string, mime_type: string, type: string, size: int, width: int|null, height: int|null, visibility: string, url: string|null, fallback_url: string|null, original_name: string|null, original_extension: string|null, sha256: string|null, custom_properties: array<string, mixed>|null, generated_conversions: array<string, bool>, conversions: array<string, string|null>, srcset: string|null, responsive: array<int, string>, placeholder: string|null, placeholder_color: string|null, order_column: int, model_type: string|null, model_id: string|null, uploaded_by_type: string|null, uploaded_by_id: string|null, created_at: ?string}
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
            $conversions[(string) $name] = (bool) $generated ? $media->getUrl((string) $name, trustGenerated: true) : null;
        }

        // Prefer the eager-loaded morph owner to avoid N+1; resolvedOwner()
        // handles a morph map and caches the lookup for single-show.
        $fallbackUrl = null;
        $resourceModel = $media->resolvedOwner();

        if ($resourceModel instanceof HasMedia) {
            $collection = $resourceModel->getMediaCollection($media->collection_name);
            $fallbackUrl = $collection?->fallbackUrl;
        }

        // Responsive presentation values are only derivable when responsive
        // entries were generated; without them the presenter can only
        // return the empty defaults, so skip the computation entirely.
        $hasResponsiveImages = is_array($media->responsive_images) && $media->responsive_images !== [];

        return [
            /**
             * Media ULID primary key.
             *
             * @example 01j9z6v8m3k4q2w7x1y0a5b6cd
             */
            'id' => $media->id,
            /**
             * Logical collection the item belongs to.
             *
             * @example gallery
             */
            'collection_name' => $media->collection_name,
            /**
             * Display name (defaults to the stored file name without extension).
             *
             * @example hero
             */
            'name' => $media->name,
            /**
             * Stored file name on the media disk.
             *
             * @example 01j9z6v8m3k4q2w7x1y0a5b6cd.webp
             */
            'file_name' => $media->file_name,
            /**
             * MIME type detected from the stored bytes.
             *
             * @example image/webp
             */
            'mime_type' => $media->mime_type,
            /**
             * Coarse classification from the MIME: image, document, video, audio, other.
             *
             * @example image
             */
            'type' => MediaType::fromMime((string) $media->mime_type)->value,
            /**
             * Stored file size in bytes (same unit as max_file_size).
             *
             * @example 183245
             */
            'size' => $media->size,
            /**
             * Oriented pixel width recorded in metadata at upload.
             *
             * @example 1600
             */
            'width' => $media->width(),
            /**
             * Oriented pixel height recorded in metadata at upload.
             *
             * @example 900
             */
            'height' => $media->height(),
            /**
             * Access policy: public or private.
             *
             * @example public
             */
            'visibility' => $media->visibility->value,
            /**
             * Public URL, a pre-resolved signed URL, or the collection fallback;
             * null for private media without one.
             *
             * @example https://cdn.example.com/media/gallery/01j9z6v8m3k4q2w7x1y0a5b6cd.webp
             */
            'url' => $this->resolvedUrl ?? $media->getUrl() ?? $fallbackUrl,
            /**
             * Fallback URL declared by the owning collection, if any.
             *
             * @example /images/default-cover.jpg
             */
            'fallback_url' => $fallbackUrl,
            /**
             * Client-provided file name at upload time.
             *
             * @example team-photo.jpg
             */
            'original_name' => $media->original_name,
            /**
             * Extension derived from the original name (there is no column for it).
             *
             * @example jpg
             */
            'original_extension' => strtolower(pathinfo($media->original_name ?? $media->file_name, PATHINFO_EXTENSION)) ?: null,
            /**
             * SHA-256 checksum of the stored bytes.
             *
             * @example 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08
             */
            'sha256' => $media->sha256,
            /**
             * Application metadata attached by callers.
             *
             * @example {"alt": "Team at the office"}
             */
            'custom_properties' => $media->custom_properties,
            /**
             * Per-conversion outcome: true generated, false attempted and failed.
             *
             * @example {"thumb": true, "medium": false}
             */
            'generated_conversions' => $generatedConversions,
            /**
             * Conversion URLs keyed by conversion name; null when not generated.
             *
             * @example {"thumb": "https://cdn.example.com/media/conversions/01j9.../01j9...-thumb.webp", "medium": null}
             */
            'conversions' => $conversions,
            /**
             * Srcset of the original responsive widths.
             *
             * @example "https://cdn.example.com/media/gallery/responsive-images/320-01j9....webp 320w, https://cdn.example.com/media/gallery/responsive-images/640-01j9....webp 640w"
             */
            'srcset' => $hasResponsiveImages ? $this->presentation()->srcset($media) : null,
            /**
             * Responsive URLs of the original keyed by width.
             *
             * @example {"320": "https://cdn.example.com/media/gallery/responsive-images/320-01j9....webp", "640": "https://cdn.example.com/media/gallery/responsive-images/640-01j9....webp"}
             */
            'responsive' => $hasResponsiveImages ? $this->presentation()->responsiveUrls($media) : [],
            /**
             * Tiny placeholder data URI when placeholders are enabled.
             *
             * @example data:image/webp;base64,UklGRiQAAABXRUJQVlA4...
             */
            'placeholder' => $hasResponsiveImages ? $this->presentation()->placeholder($media) : null,
            /**
             * Dominant placeholder color.
             *
             * @example #3b4a5a
             */
            'placeholder_color' => $hasResponsiveImages ? $this->presentation()->placeholderColor($media) : null,
            /**
             * Ordering within the collection.
             *
             * @example 1
             */
            'order_column' => $media->order_column,
            /**
             * Owning model class.
             *
             * @example App\Models\Post
             */
            'model_type' => $this->morphClassName($media->model_type),
            /**
             * Owning model key.
             *
             * @example 01j8x2p9c4v6b7n8m5q0w3e1rt
             */
            'model_id' => $media->model_id,
            /**
             * Uploader model class.
             *
             * @example Modules\IAM\Models\User
             */
            'uploaded_by_type' => $this->morphClassName($media->uploaded_by_type),
            /**
             * Uploader key.
             *
             * @example 01j7a1b2c3d4e5f6g7h8j9k0mn
             */
            'uploaded_by_id' => $media->uploaded_by_id,
            /**
             * Creation time in Y-m-d H:i:s.
             *
             * @example 2026-12-14 10:29:59
             */
            'created_at' => $this->formatDate($media->created_at),
        ];
    }

    /**
     * Presentation service for responsive values.
     *
     * Resources are constructed directly, not through the container, so the
     * dependency is resolved here instead of injected.
     */
    /**
     * Resolve a stored morph alias back to its class name.
     *
     * The database stores the short alias, while the API contract keeps
     * exposing class names for its consumers.
     *
     * @param string|null $type Stored morph type.
     *
     * @return string|null Class name, the stored value when it is not an alias, or null.
     */
    private function morphClassName(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }

        return Relation::getMorphedModel($type) ?? $type;
    }

    private function presentation(): MediaPresentationService
    {
        return resolve(MediaPresentationService::class);
    }
}
