<?php

declare(strict_types=1);

namespace Modules\Media\Http\Controllers\V1;

use App\Contracts\Identity;
use App\Http\Controllers\Controller;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Media\Actions\GenerateModifierConversionAction;
use Modules\Media\Enums\ImageFormat;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Conversions\ConversionModifierParser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class MediaModifierController extends Controller
{
    private const int MAX_AGE = 31536000;

    public function __construct(
        private GenerateModifierConversionAction $conversionAction,
    ) {}

    public function __invoke(#[CurrentUser] Identity $currentUser, Media $media, string $modifiers): HttpResponse|StreamedResponse
    {
        Gate::authorize('view', $media);

        if (! str_starts_with($media->mime_type, 'image/')) {
            throw ValidationException::withMessages(['media' => __('validation.media_not_image')]);
        }

        try {
            $parsed = ConversionModifierParser::parse($modifiers);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw ValidationException::withMessages(['modifiers' => $invalidArgumentException->getMessage()]);
        }

        $format = ImageFormat::fromName($parsed['f'] ?? 'webp')->extension();

        $version = $media->sha256 ?? (string) ($media->updated_at?->format('U.u') ?? '0');
        $cacheKey = Conversion::toCacheKey($parsed, $version);
        $etag = '"'.hash('xxh128', $version.'|'.$media->id.'|'.$cacheKey.'|'.$format).'"';

        if (request()->headers->get('If-None-Match') === $etag) {
            /** @var HttpResponse $notModified */
            $notModified = response('', Response::HTTP_NOT_MODIFIED, ['ETag' => $etag]);

            return $notModified;
        }

        $conversionPath = $media->getDerivedConversionsDirectory().'/'.Conversion::derivedFileName($parsed, $cacheKey, $format);
        $disk = Storage::disk($media->conversions_disk ?? $media->disk);
        $isPublic = $media->isPublic();

        if ($this->conversionExists($media, $conversionPath)) {
            /** @var StreamedResponse $cached */
            $cached = $disk->response($conversionPath);
            $cached->setEtag($etag);

            if ($isPublic) {
                return $cached->setMaxAge(self::MAX_AGE)->setPublic();
            }

            $cached->setPrivate();
            $cached->headers->set('Cache-Control', 'private, no-store');

            return $cached;
        }

        $lock = Cache::lock('media:derived:'.$media->id.':'.$cacheKey, 60);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            abort(Response::HTTP_SERVICE_UNAVAILABLE, __('validation.media_unavailable'));
        }

        try {
            if (! $this->conversionExists($media, $conversionPath)) {
                $generated = $this->conversionAction->handle($media, Conversion::fromParsed($parsed), $conversionPath);

                if (! $generated) {
                    throw ValidationException::withMessages(['media' => __('validation.media_not_transformable')]);
                }
            }
        } finally {
            $lock->release();
        }

        $response = Image::fromStorage($conversionPath, $media->conversions_disk ?? $media->disk)->toResponse(request())->setEtag($etag);

        if ($isPublic) {
            return $response->setMaxAge(self::MAX_AGE)->setPublic();
        }

        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** @phpstan-impure */
    private function conversionExists(Media $media, string $path): bool
    {
        return Storage::disk($media->conversions_disk ?? $media->disk)->exists($path);
    }
}
