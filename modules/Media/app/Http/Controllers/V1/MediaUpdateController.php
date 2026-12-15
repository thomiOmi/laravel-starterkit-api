<?php

declare(strict_types=1);

namespace Modules\Media\Http\Controllers\V1;

use App\Contracts\Identity;
use App\Http\Controllers\Controller;
use App\Http\Responses\SuccessResponse;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Modules\Media\Actions\MediaUpdateAction;
use Modules\Media\Http\Requests\V1\MediaUpdateRequest;
use Modules\Media\Http\Resources\MediaResource;
use Modules\Media\Models\Media;
use Symfony\Component\HttpFoundation\Response;

final readonly class MediaUpdateController extends Controller
{
    public function __construct(
        private MediaUpdateAction $updateMedia,
    ) {}

    /**
     * Partially update a media item the caller owns or uploaded.
     *
     * @return SuccessResponse<MediaResource>
     */
    public function __invoke(MediaUpdateRequest $request, #[CurrentUser] Identity $currentUser, Media $media): SuccessResponse
    {
        Gate::authorize('update', $media);

        $media = $this->updateMedia->handle($media, $request->payload());
        $media->loadMissing('model');

        return new SuccessResponse(
            data: new MediaResource($media),
            title: __('general.resource_updated', ['resource' => 'Media']),
            detail: __('general.resource_updated', ['resource' => 'Media']),
            status: Response::HTTP_OK,
        );
    }
}
