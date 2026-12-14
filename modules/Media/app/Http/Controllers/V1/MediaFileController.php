<?php

declare(strict_types=1);

namespace Modules\Media\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams a media file to whoever holds a valid signed URL.
 *
 * The route is public: the signature is the credential. Access is granted
 * regardless of the media visibility until the link expires. The optional
 * conversion segment streams a generated conversion instead of the original.
 */
final readonly class MediaFileController extends Controller
{
    /**
     * Stream the stored media file (or its named conversion).
     */
    public function __invoke(Media $media, ?string $conversion = null): Response
    {
        if ($conversion !== null && $conversion !== '') {
            $path = $media->conversionPath($conversion);
            $disk = Storage::disk($media->conversions_disk ?? $media->disk);
        } else {
            $path = $media->getPath();
            $disk = Storage::disk($media->disk);
        }

        abort_unless(is_string($path) && $disk->exists($path), 404, __('general.resource_not_found', ['resource' => 'File']));

        $fileName = str_replace(["\r", "\n", '"'], '', basename($path));
        $fileName = $fileName !== '' ? $fileName : 'download';

        $mimeType = $disk->mimeType($path) ?: $media->mime_type;

        return $disk->response($path, $fileName, ['Content-Type' => $mimeType], 'inline');
    }
}
