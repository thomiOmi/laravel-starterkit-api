<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\Downloaders\DefaultDownloader;
use Modules\Media\Support\Downloaders\HostResolver;
use Modules\Media\Tests\Feature\Support\FakeHostResolver;
use Modules\Media\Tests\Feature\Support\FixedContentDownloaderFake;

covers(DefaultDownloader::class);

describe('Media downloader', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        app()->instance(HostResolver::class, new FakeHostResolver(['example.com' => ['93.184.216.34']]));
    });

    it('downloads a remote file and attaches it with the url basename', function (): void {
        $jpeg = (string) UploadedFile::fake()->image('seed.jpg', 20, 20)->getContent();

        Http::fake([
            'https://example.com/image.jpg' => Http::response($jpeg, 200),
        ]);

        $owner = loginAsUser();

        $media = $owner->addMediaFromUrl('https://example.com/image.jpg')->toMediaCollection('default');

        expect($media->original_name)->toBe('image.jpg');
        Storage::disk($media->disk)->assertExists($media->getPath() ?? '');
        // The upload pipeline transcodes the fetched image, so only the decoded
        // mime is stable; the raw remote bytes are deliberately not preserved.
        $stored = Storage::disk($media->disk)->get($media->getPath() ?? '');
        throw_unless(is_string($stored), RuntimeException::class, 'Stored file was not readable.');

        expect(MediaMimeType::detectFromContent($stored))->toStartWith('image/');
    });

    it('caps downloads at the largest configured per-type limit', function (): void {
        config()->set([
            'media.limits.max_file_size'         => 128,
            'media.limits.max_file_size_by_type' => ['video' => 1024 * 1024],
        ]);
        $jpeg = (string) UploadedFile::fake()->image('seed.jpg', 20, 20)->getContent();

        Http::fake([
            'https://example.com/image.jpg' => Http::response($jpeg, 200, ['Content-Length' => (string) strlen($jpeg)]),
        ]);

        $result = resolve(DefaultDownloader::class)->download('https://example.com/image.jpg');

        expect($result['size'])->toBe(strlen($jpeg));
    });

    it('rejects a body shorter than its declared Content-Length', function (): void {
        $jpeg = (string) UploadedFile::fake()->image('seed.jpg', 20, 20)->getContent();

        Http::fake([
            'https://example.com/image.jpg' => Http::response($jpeg, 200, ['Content-Length' => (string) (strlen($jpeg) + 100)]),
        ]);

        expect(fn (): array => resolve(DefaultDownloader::class)->download('https://example.com/image.jpg'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('pins the resolved address in the outbound request', function (): void {
        $jpeg = (string) UploadedFile::fake()->image('seed.jpg', 20, 20)->getContent();
        $captured = [];

        Http::fake(function (Request $request, array $options) use (&$captured, $jpeg) {
            $captured = $options;

            return Http::response($jpeg, 200);
        });

        $owner = loginAsUser();

        $owner->addMediaFromUrl('https://example.com/image.jpg')->toMediaCollection('default');

        $curlOptions = $captured['curl'] ?? null;

        expect($curlOptions)->toBeArray()
            ->and(is_array($curlOptions) ? ($curlOptions[CURLOPT_RESOLVE] ?? null) : null)
            ->toBe(['example.com:443:93.184.216.34']);
    });

    it('rejects a hostname resolving to loopback before any connection', function (): void {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        throw_unless(is_resource($server), RuntimeException::class, "Could not start the local server: {$errorMessage}");
        $address = (string) stream_socket_get_name($server, false);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        app()->instance(HostResolver::class, new FakeHostResolver(['example.com' => ['127.0.0.1']]));

        try {
            $owner = loginAsUser();

            expect(fn (): mixed => $owner->addMediaFromUrl("https://example.com:{$port}/image.jpg")->toMediaCollection('default'))
                ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');

            // The guard must reject before curl connects: a pending connection
            // in the server backlog would prove the address was dialed.
            $connection = @stream_socket_accept($server, 0);
            expect($connection)->toBeFalse();

            if (is_resource($connection)) {
                fclose($connection);
            }
        } finally {
            fclose($server);
        }
    });

    it('rejects remote bodies that sniff as blocked content', function (string $body): void {
        Http::fake(['example.com/*' => Http::response($body, 200)]);

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/payload.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.')
            ->and(Media::query()->count())->toBe(0);
    })->with([
        'php payload named .jpg' => ['<?php echo "pwned"; ?>'],
        'svg payload'            => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
        'html payload'           => ['<html><body><p>hi</p></body></html>'],
    ]);

    it('rejects an oversized download declared by content length', function (): void {
        config(['media.limits.max_file_size' => 1]);
        $body = str_repeat('a', 2048);

        Http::fake(['example.com/*' => Http::response($body, 200, ['Content-Length' => (string) strlen($body)])]);

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/large.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.')
            ->and(Media::query()->count())->toBe(0);
    });

    it('rejects an oversized download caught while streaming', function (): void {
        config(['media.limits.max_file_size' => 1]);
        $body = str_repeat('a', 2048);

        Http::fake(['example.com/*' => Http::response($body, 200)]);

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/large.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.')
            ->and(Media::query()->count())->toBe(0);
    });

    it('forwards custom headers to the remote request', function (): void {
        $jpeg = (string) UploadedFile::fake()->image('seed.jpg', 20, 20)->getContent();

        Http::fake([
            'https://example.com/private.jpg' => Http::response($jpeg, 200),
        ]);

        $owner = loginAsUser();

        $owner->addMediaFromUrl('https://example.com/private.jpg', null, ['Authorization' => 'Bearer secret'])->toMediaCollection('default');

        Http::assertSent(fn (mixed $request): bool => $request instanceof Request && $request->hasHeader('Authorization', 'Bearer secret'));
    });

    it('throws for non-successful responses', function (): void {
        Http::fake([
            'https://example.com/missing.jpg' => Http::response('nope', 404),
        ]);

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/missing.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('throws for connection failures', function (): void {
        Http::fake([
            'https://example.com/*' => Http::failedConnection(),
        ]);

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/down.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('throws for empty bodies', function (): void {
        Http::fake([
            'https://example.com/empty.jpg' => Http::response('', 200),
        ]);

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/empty.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('rejects redirects instead of following an unvalidated destination', function (): void {
        Http::fake([
            'https://example.com/redirect.jpg' => Http::response('', 302, ['Location' => 'https://127.0.0.1/private.jpg']),
        ]);

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/redirect.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('rejects plain http urls by default', function (): void {
        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('http://example.com/image.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('allows plain http urls when the downloader config allows them', function (): void {
        config(['media.downloader.allow_http' => true]);

        $jpeg = (string) UploadedFile::fake()->image('seed.jpg', 20, 20)->getContent();

        Http::fake([
            'http://example.com/image.jpg' => Http::response($jpeg, 200),
        ]);

        $owner = loginAsUser();

        $media = $owner->addMediaFromUrl('http://example.com/image.jpg')->toMediaCollection('default');

        expect($media->exists)->toBeTrue();
        Storage::disk($media->disk)->assertExists($media->getPath() ?? '');
    });

    it('rejects private IP literals without network access', function (): void {
        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://127.0.0.1/image.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('rejects localhost hostnames', function (): void {
        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://localhost/image.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');
    });

    it('rejects obfuscated private hosts without network access', function (string $url): void {
        Http::fake();

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl($url)->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');

        Http::assertNothingSent();
    })->with([
        'ipv6 loopback'                   => ['https://[::1]/image.jpg'],
        'ipv4 mapped ipv6'                => ['https://[::ffff:127.0.0.1]/image.jpg'],
        'ipv4 compatible ipv6 loopback'   => ['https://[::7f00:1]/image.jpg'],
        'ipv4 compatible ipv6 link local' => ['https://[::a9fe:a9fe]/image.jpg'],
        'ipv4 nat64 ipv6 loopback'        => ['https://[64:ff9b::7f00:1]/image.jpg'],
        'ipv4 nat64 ipv6 link local'      => ['https://[64:ff9b::a9fe:a9fe]/image.jpg'],
        'integer ipv4'                    => ['https://2130706433/image.jpg'],
        'hex ipv4'                        => ['https://0x7f000001/image.jpg'],
        'short ipv4'                      => ['https://127.1/image.jpg'],
    ]);

    it('rejects hostnames that resolve to private addresses', function (string $addresses): void {
        $resolved = explode(',', $addresses);
        app()->instance(HostResolver::class, new FakeHostResolver(['internal.example' => $resolved]));
        Http::fake();

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://internal.example/image.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');

        Http::assertNothingSent();
    })->with([
        'private only'             => ['10.0.0.5'],
        'mixed public and private' => ['93.184.216.34,10.0.0.5'],
    ]);

    it('rejects hostnames that cannot be resolved', function (): void {
        Http::fake();

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://does-not-exist.invalid/image.jpg')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');

        Http::assertNothingSent();
    });

    it('redacts query strings from download failure logs', function (): void {
        Http::fake(['example.com/*' => Http::response('nope', 404)]);

        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });

        $owner = loginAsUser();

        expect(fn (): mixed => $owner->addMediaFromUrl('https://example.com/file.jpg?token=abc')->toMediaCollection('default'))
            ->toThrow(InvalidArgumentException::class, 'Failed to fetch remote file.');

        $warning = collect($logged)->first(fn (MessageLogged $event): bool => $event->message === 'Media download failed.');

        expect($warning?->context['url'] ?? null)->toBe('https://example.com/file.jpg');
    });

    it('uses a custom downloader from config', function (): void {
        config(['media.downloader.driver' => FixedContentDownloaderFake::class]);

        $owner = loginAsUser();

        $media = $owner->addMediaFromUrl('https://example.com/ignored.jpg', 'custom-name.jpg')->toMediaCollection('default');

        expect($media->original_name)->toBe('custom-name.jpg');
    });
});
