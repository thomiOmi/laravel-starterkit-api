<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Uri;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Http\Controllers\V1\MediaFileController;

covers(MediaFileController::class);

describe('GET /api/v1/media/{media}/file', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
    });

    it('streams the stored file for a valid signed url of private media', function (): void {
        $media = MediaFactory::new()->createOne(['mime_type' => 'image/png']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', (string) UploadedFile::fake()->image('private.png')->getContent());

        $url = $media->signedUrl(15);

        $response = $this->get($url);

        $response->assertOk();

        expect($response->headers->get('Content-Type'))->toContain('image/png');
        Storage::disk($media->disk)->assertExists($media->getPath() ?? '');
    });

    it('marks streamed files as no-sniff and no-store', function (): void {
        $media = MediaFactory::new()->createOne(['mime_type' => 'image/png']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', (string) UploadedFile::fake()->image('private.png')->getContent());

        $response = $this->get($media->signedUrl(15));

        $response->assertOk();
        expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('streams non-image files with their stored mime type', function (): void {
        $media = MediaFactory::new()->createOne([
            'file_name' => 'document.pdf',
            'mime_type' => 'application/pdf',
        ]);
        Storage::disk($media->disk)->put($media->getPath() ?? '', '%PDF-1.4');

        $response = $this->get($media->signedUrl(15));

        $response->assertOk();
        expect($response->headers->get('Content-Type'))->toContain('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toContain('document.pdf')
            ->and(Storage::disk($media->disk)->get($media->getPath() ?? ''))->toBe('%PDF-1.4');
    });

    it('rejects tampered signatures', function (): void {
        $media = MediaFactory::new()->createOne();
        Storage::disk($media->disk)->put($media->getPath() ?? '', 'content');

        $url = $media->signedUrl(15);
        $tampered = str_replace('signature=', 'signature=x', $url);

        $this->get($tampered)->assertForbidden();
    });

    it('rejects expired signatures', function (): void {
        $media = MediaFactory::new()->createOne();
        Storage::disk($media->disk)->put($media->getPath() ?? '', 'content');

        $expired = (string) Uri::temporarySignedRoute(
            'api.v1.media.file',
            now()->subMinute(),
            ['media' => $media->id],
        );

        $this->get($expired)->assertForbidden();
    });

    it('rejects requests without a signature', function (): void {
        $media = MediaFactory::new()->createOne();

        $this->get("/api/v1/media/{$media->id}/file")->assertForbidden();
    });

    it('returns 403 for an unsigned request', function (): void {
        $owner = loginAsUser();
        $media = MediaFactory::new()->forModel($owner)->createOne();
        Storage::disk($media->disk)->put($media->getPath() ?? '', 'content');

        loginAsUser();

        $this->get("/api/v1/media/{$media->id}/file")->assertForbidden();
    });

    it('serves a valid signed url for another user media', function (): void {
        $owner = loginAsUser();
        $media = MediaFactory::new()->forModel($owner)->createOne(['mime_type' => 'image/png']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', (string) UploadedFile::fake()->image('foreign.png')->getContent());
        $url = $media->signedUrl(15);

        loginAsUser();

        $this->get($url)->assertOk();
    });

    it('serves non-previewable types as attachment', function (): void {
        $media = MediaFactory::new()->createOne([
            'file_name' => 'archive.zip',
            'mime_type' => 'application/zip',
        ]);
        Storage::disk($media->disk)->put($media->getPath() ?? '', "PK\x03\x04fake");

        $response = $this->get($media->signedUrl(15));

        $response->assertOk();
        expect($response->headers->get('Content-Disposition'))->toContain('attachment')
            ->and($response->headers->get('Content-Disposition'))->toContain('archive.zip');
    });

    it('serves previewable types inline', function (): void {
        $media = MediaFactory::new()->createOne([
            'file_name' => 'document.pdf',
            'mime_type' => 'application/pdf',
        ]);
        Storage::disk($media->disk)->put($media->getPath() ?? '', '%PDF-1.4');

        $response = $this->get($media->signedUrl(15));

        $response->assertOk();

        expect($response->headers->get('Content-Disposition'))->toContain('inline');
    });

    it('answers a single byte range with 206 and the requested slice', function (): void {
        $media = MediaFactory::new()->createOne(['mime_type' => 'video/mp4']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', '0123456789');

        $response = $this->get($media->signedUrl(15), ['Range' => 'bytes=2-5']);

        $response->assertStatus(206);
        expect($response->streamedContent())->toBe('2345')
            ->and($response->headers->get('Content-Range'))->toBe('bytes 2-5/10')
            ->and($response->headers->get('Accept-Ranges'))->toBe('bytes')
            ->and($response->headers->get('Content-Length'))->toBe('4');
    });

    it('answers suffix and open-ended byte ranges', function (): void {
        $media = MediaFactory::new()->createOne(['mime_type' => 'video/mp4']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', '0123456789');
        $url = $media->signedUrl(15);

        $suffix = $this->get($url, ['Range' => 'bytes=-3']);
        $openEnded = $this->get($url, ['Range' => 'bytes=8-']);

        $suffix->assertStatus(206);
        $openEnded->assertStatus(206);
        expect($suffix->streamedContent())->toBe('789')
            ->and($suffix->headers->get('Content-Range'))->toBe('bytes 7-9/10')
            ->and($openEnded->streamedContent())->toBe('89')
            ->and($openEnded->headers->get('Content-Range'))->toBe('bytes 8-9/10');
    });

    it('answers an unsatisfiable byte range with 416', function (): void {
        $media = MediaFactory::new()->createOne(['mime_type' => 'video/mp4']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', '0123456789');

        $response = $this->get($media->signedUrl(15), ['Range' => 'bytes=99-100']);

        $response->assertStatus(416);

        expect($response->headers->get('Content-Range'))->toBe('bytes */10');
    });

    it('returns 404 when the underlying file is missing', function (): void {
        $media = MediaFactory::new()->createOne();

        $url = $media->signedUrl(15);

        assertProblemResponse($this->get($url), 404, 'resource-not-found');
    });
});
