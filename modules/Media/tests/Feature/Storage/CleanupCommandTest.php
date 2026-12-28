<?php

declare(strict_types=1);

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use Modules\Media\Console\Commands\MediaCleanupCommand;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\MediaManager;
use Modules\Media\Tests\Feature\Support\CustomPrefixPathGenerator;

covers(MediaCleanupCommand::class);

describe('media:cleanup', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        Event::fake([MessageLogged::class]);
    });

    it('keeps responsive images, conversions, and the derived conversion cache', function (): void {
        $media = MediaFactory::new()->public()->createOne([
            'responsive_images'     => ['original' => [320 => ['path' => 'default/responsive-images/320-photo.webp', 'size' => 10]]],
            'generated_conversions' => ['thumbnail' => true],
        ]);
        Storage::disk('public')->put($media->getPath() ?? '', 'original');
        Storage::disk('public')->put('default/responsive-images/320-photo.webp', 'responsive');
        $conversionFile = resolve(MediaManager::class)->fileNamer()
            ->conversionFileName($media->file_name, new Conversion('thumbnail'));
        $conversionPath = $media->getConversionsDirectory().'/'.basename($conversionFile);
        Storage::disk('public')->put($conversionPath, 'conversion');
        Storage::disk('public')->put('conversions/derived/'.$media->id.'/w32-abcdef12.webp', 'variant');

        artisanCommand($this, 'media:cleanup')
            ->expectsOutputToContain('No orphan files found.')
            ->assertSuccessful();

        Storage::disk('public')->assertExists($media->getPath() ?? '');
        Storage::disk('public')->assertExists('default/responsive-images/320-photo.webp');
        Storage::disk('public')->assertExists($conversionPath);
        Storage::disk('public')->assertExists('conversions/derived/'.$media->id.'/w32-abcdef12.webp');
    });

    it('ignores foreign directories and deletes nothing by default', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('other-module/file.txt', 'foreign');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');

        artisanCommand($this, 'media:cleanup')->assertSuccessful();

        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
        Storage::disk('public')->assertExists('other-module/file.txt');
        Storage::disk('public')->assertExists('avatars/orphan.webp');
    });

    it('deletes real orphans only with force', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');
        Storage::disk('public')->put('other-module/file.txt', 'foreign');

        artisanCommand($this, 'media:cleanup', ['--force' => true])->assertSuccessful();

        Storage::disk('public')->assertMissing('avatars/orphan.webp');
        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
        Storage::disk('public')->assertExists('other-module/file.txt');
    });

    it('reports orphans that could not be deleted', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');

        $disk = Mockery::mock(Storage::disk('public'));
        $disk->shouldReceive('delete')->once()->with('avatars/orphan.webp')->andReturn(false);
        Storage::set('public', $disk);

        artisanCommand($this, 'media:cleanup', ['--force' => true])
            ->expectsOutputToContain('Failed to delete 1 orphan file(s).')
            ->assertSuccessful();

        expect(Storage::disk('public')->exists('avatars/orphan.webp'))->toBeTrue();
    });

    it('prunes empty media directories only when asked', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->makeDirectory('avatars/empty-nested/deeper');
        Storage::disk('public')->makeDirectory('conversions/01orphanid');

        artisanCommand($this, 'media:cleanup', ['--force' => true])->assertSuccessful();
        expect(Storage::disk('public')->directoryExists('avatars/empty-nested/deeper'))->toBeTrue();

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-empty-directories' => true])->assertSuccessful();
        expect(Storage::disk('public')->directoryExists('avatars/empty-nested'))->toBeFalse()
            ->and(Storage::disk('public')->directoryExists('conversions/01orphanid'))->toBeFalse();
    });

    it('prunes directories emptied by orphan and derived deletion in the same run', function (): void {
        $media = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');
        Storage::disk('public')->put('avatars/tmp/only-orphan.webp', 'orphan');

        $derivedPath = 'conversions/derived/'.$media->id.'/w32-expired0.webp';
        Storage::disk('public')->put($derivedPath, 'expired');
        touch(Storage::disk('public')->path($derivedPath), now()->subDays(40)->getTimestamp());

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-derived' => true, '--prune-empty-directories' => true])->assertSuccessful();

        expect(Storage::disk('public')->directoryExists('avatars/tmp'))->toBeFalse()
            ->and(Storage::disk('public')->directoryExists('conversions/derived/'.$media->id))->toBeFalse();
    });

    it('keeps a derived file when deletion fails and does not prune its directory', function (): void {
        $media = MediaFactory::new()->public()->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');
        $derivedPath = 'conversions/derived/'.$media->id.'/w32-expired0.webp';
        Storage::disk('public')->put($derivedPath, 'expired');
        touch(Storage::disk('public')->path($derivedPath), now()->subDays(40)->getTimestamp());

        $disk = Mockery::mock(Storage::disk('public'))->makePartial();
        $disk->shouldReceive('delete')->once()->with($derivedPath)->andReturn(false);
        Storage::set('public', $disk);

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-derived' => true, '--prune-empty-directories' => true])->assertSuccessful();

        expect(Storage::disk('public')->exists($derivedPath))->toBeTrue();
    });

    it('prunes expired derived files only with force and prune-derived', function (): void {
        $media = MediaFactory::new()->public()->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');

        $expiredPath = 'conversions/derived/'.$media->id.'/w32-expired0.webp';
        $freshPath = 'conversions/derived/'.$media->id.'/w32-fresh000.webp';
        Storage::disk('public')->put($expiredPath, 'expired');
        Storage::disk('public')->put($freshPath, 'fresh');
        touch(Storage::disk('public')->path($expiredPath), now()->subDays(40)->getTimestamp());

        artisanCommand($this, 'media:cleanup', ['--prune-derived' => true])->assertSuccessful();
        Storage::disk('public')->assertExists($expiredPath);

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-derived' => true])
            ->expectsOutputToContain('Deleted 1 expired derived file(s).')
            ->assertSuccessful();

        Storage::disk('public')->assertMissing($expiredPath);
        Storage::disk('public')->assertExists($freshPath);
        Storage::disk('public')->assertExists($media->getPath() ?? '');
    });

    it('force-prune-derived deletes expired derived files without deleting orphans', function (): void {
        $media = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');

        $expiredPath = 'conversions/derived/'.$media->id.'/w32-expired0.webp';
        Storage::disk('public')->put($expiredPath, 'expired');
        touch(Storage::disk('public')->path($expiredPath), now()->subDays(40)->getTimestamp());

        artisanCommand($this, 'media:cleanup', ['--prune-derived' => true, '--force-prune-derived' => true])
            ->expectsOutputToContain('Deleted 1 expired derived file(s).')
            ->assertSuccessful();

        Storage::disk('public')->assertMissing($expiredPath);
        Storage::disk('public')->assertExists('avatars/orphan.webp');
        Storage::disk('public')->assertExists($media->getPath() ?? '');
    });

    it('keeps derived files on a dry run even with force-prune-derived', function (): void {
        $media = MediaFactory::new()->public()->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');

        $expiredPath = 'conversions/derived/'.$media->id.'/w32-expired0.webp';
        Storage::disk('public')->put($expiredPath, 'expired');
        touch(Storage::disk('public')->path($expiredPath), now()->subDays(40)->getTimestamp());

        artisanCommand($this, 'media:cleanup', ['--dry-run' => true, '--prune-derived' => true, '--force-prune-derived' => true])
            ->expectsOutputToContain('Dry run: no derived files deleted.')
            ->assertSuccessful();

        Storage::disk('public')->assertExists($expiredPath);
    });

    it('keeps derived files younger than the configured max age', function (): void {
        $media = MediaFactory::new()->public()->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');

        $path = 'conversions/derived/'.$media->id.'/w32-kept0000.webp';
        Storage::disk('public')->put($path, 'variant');
        touch(Storage::disk('public')->path($path), now()->subDays(40)->getTimestamp());

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-derived' => true, '--derived-max-age-days' => '3650'])
            ->expectsOutputToContain('No expired derived files found.')
            ->assertSuccessful();

        Storage::disk('public')->assertExists($path);
    });

    it('rejects an invalid derived max age before deleting anything', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-derived' => true, '--derived-max-age-days' => 'abc'])
            ->assertExitCode(1);

        Storage::disk('public')->assertExists('avatars/orphan.webp');
        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
    });

    it('skips media rows referencing a disk that no longer exists', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');
        MediaFactory::new()->createOne(['disk' => 'removed-disk', 'collection_name' => 'avatars', 'file_name' => 'gone.png']);

        artisanCommand($this, 'media:cleanup', ['--force' => true])->assertSuccessful();

        Storage::disk('public')->assertMissing('avatars/orphan.webp');
        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
    });

    it('prunes expired derived files under a configured storage prefix', function (): void {
        config(['media.storage.prefix' => 'media']);

        $media = MediaFactory::new()->public()->inCollection('avatars')->createOne(['file_name' => 'photo.png']);
        Storage::disk('public')->put('media/avatars/photo.png', 'original');

        $expiredPath = 'media/conversions/derived/'.$media->id.'/w32-expired0.webp';
        Storage::disk('public')->put($expiredPath, 'expired');
        touch(Storage::disk('public')->path($expiredPath), now()->subDays(40)->getTimestamp());

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-derived' => true])
            ->expectsOutputToContain('Deleted 1 expired derived file(s).')
            ->assertSuccessful();

        Storage::disk('public')->assertMissing($expiredPath);
        Storage::disk('public')->assertExists('media/avatars/photo.png');
    });

    it('warns about database records with missing files', function (): void {
        $media = MediaFactory::new()->createOne();

        artisanCommand($this, 'media:cleanup')
            ->expectsOutputToContain('Missing file for media '.$media->id)
            ->assertSuccessful();
    });

    it('logs a structured warning when orphan files are found', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');

        artisanCommand($this, 'media:cleanup')->assertSuccessful();

        Event::assertDispatched(fn (MessageLogged $event): bool => $event->level === 'warning'
            && str_contains((string) $event->message, 'Media orphan files detected.')
            && ($event->context['count'] ?? null) === 1
            && ($event->context['destructive'] ?? null) === false
            && ($event->context['files'] ?? null) === ['avatars/orphan.webp']);
    });

    it('stays non-destructive when force is combined with dry-run', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: no files deleted. Pass --force to delete.')
            ->assertSuccessful();

        Storage::disk('public')->assertExists('avatars/orphan.webp');
        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
    });

    it('scans the media disk and the private disk', function (): void {
        config(['media.storage.disk' => 'public', 'media.storage.private_disk' => 'local']);

        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('local')->put('avatars/stray-on-private-disk.webp', 'stray');

        artisanCommand($this, 'media:cleanup', ['--force' => true])
            ->expectsOutputToContain('Found 1 orphan file(s):')
            ->expectsOutputToContain('Deleted 1 orphan file(s).')
            ->assertSuccessful();

        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
        Storage::disk('local')->assertMissing('avatars/stray-on-private-disk.webp');
    });

    it('scans the configured conversions disk for orphans', function (): void {
        Storage::fake('conversions');
        config(['media.storage.conversions_disk' => 'conversions']);

        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne(['conversions_disk' => 'conversions']);
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('conversions')->put('conversions/orphan.webp', 'orphan');

        artisanCommand($this, 'media:cleanup', ['--force' => true])
            ->expectsOutputToContain('Deleted 1 orphan file(s).')
            ->assertSuccessful();

        Storage::disk('conversions')->assertMissing('conversions/orphan.webp');
        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
    });

    it('does not treat the same path on another disk as a known file', function (): void {
        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('local')->put($keeper->getPath() ?? '', 'stray-copy');

        artisanCommand($this, 'media:cleanup', ['--force' => true])
            ->expectsOutputToContain('Deleted 1 orphan file(s).')
            ->assertSuccessful();

        Storage::disk('local')->assertMissing($keeper->getPath() ?? '');
        Storage::disk('public')->assertExists($keeper->getPath() ?? '');
    });

    it('does not scan the same disk twice when both settings match', function (): void {
        config(['media.storage.disk' => 'public', 'media.storage.private_disk' => 'public']);

        $keeper = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($keeper->getPath() ?? '', 'keeper');
        Storage::disk('public')->put('avatars/orphan.webp', 'orphan');

        artisanCommand($this, 'media:cleanup', ['--force' => true])
            ->expectsOutputToContain('Found 1 orphan file(s):')
            ->assertSuccessful();

        Storage::disk('public')->assertMissing('avatars/orphan.webp');
        Event::assertDispatched(fn (MessageLogged $event): bool => $event->level === 'warning'
            && str_contains((string) $event->message, 'Media orphan files detected.')
            && ($event->context['count'] ?? null) === 1);
    });

    it('applies the media prefix when scanning for orphans', function (): void {
        config(['media.storage.prefix' => 'media']);

        $media = MediaFactory::new()->public()->inCollection('avatars')->createOne(['file_name' => 'photo.png']);

        Storage::disk('public')->put('media/avatars/photo.png', 'original');
        Storage::disk('public')->put('media/avatars/orphan.png', 'orphan');
        Storage::disk('public')->put('media/conversions/derived/'.$media->id.'/w32-abcdef12.webp', 'variant');

        artisanCommand($this, 'media:cleanup', ['--force' => true])
            ->expectsOutputToContain('Deleted 1 orphan file(s).')
            ->assertSuccessful();

        Storage::disk('public')->assertExists('media/avatars/photo.png');
        Storage::disk('public')->assertMissing('media/avatars/orphan.png');
        Storage::disk('public')->assertExists('media/conversions/derived/'.$media->id.'/w32-abcdef12.webp');
    });

    it('deletes orphans inside custom conversion directories but keeps the custom derived cache', function (): void {
        $owner = loginAsUser();
        config(['media.storage.custom_path_generators' => [
            $owner->getMorphClass() => CustomPrefixPathGenerator::class,
        ]]);

        $media = MediaFactory::new()->forModel($owner)->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');

        $orphan = 'custom-prefix/default/conversions/'.$media->id.'/orphan.webp';
        $cached = 'custom-prefix/default/conversions/derived/'.$media->id.'/w32-abcdef12.webp';
        Storage::disk('public')->put($orphan, 'orphan');
        Storage::disk('public')->put($cached, 'variant');

        artisanCommand($this, 'media:cleanup', ['--force' => true])->assertSuccessful();

        Storage::disk('public')->assertMissing($orphan);
        Storage::disk('public')->assertExists($cached);
        Storage::disk('public')->assertExists($media->getPath() ?? '');
    });

    it('logs a structured warning when database records are missing files', function (): void {
        $media = MediaFactory::new()->createOne();

        artisanCommand($this, 'media:cleanup')->assertSuccessful();

        Event::assertDispatched(fn (MessageLogged $event): bool => $event->level === 'warning'
            && str_contains((string) $event->message, 'Media records with missing files.')
            && ($event->context['count'] ?? null) === 1
            && ($event->context['media_ids'] ?? null) === [(string) $media->id]);
    });

    it('keeps a file created after the scan when pruning empty directories', function (): void {
        MediaFactory::new()->public()->inCollection('avatars')->createOne();

        $disk = Storage::disk('public');
        $disk->makeDirectory('avatars/late');

        $adapter = $disk->getAdapter();

        $racingAdapter = Mockery::mock($adapter)->makePartial();
        $racingAdapter->shouldReceive('listContents')->andReturnUsing(
            function (string $location, bool $deep = false) use ($adapter, $disk): DirectoryListing {
                $listing = $adapter->listContents($location, $deep);

                $items = function () use ($listing, $disk): Generator {
                    yield from $listing;
                    // A writer stores a file after the scan consumed the listing.
                    $disk->put('avatars/late/uploaded-after-scan.webp', 'late');
                };

                return new DirectoryListing($items());
            },
        );

        $racingDisk = Mockery::mock($disk)->makePartial();
        $racingDisk->shouldReceive('getAdapter')->andReturn($racingAdapter);
        Storage::set('public', $racingDisk);

        artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-empty-directories' => true])->assertSuccessful();

        expect(Storage::disk('public')->exists('avatars/late/uploaded-after-scan.webp'))->toBeTrue();
    });

    it('keeps a file whose database row appears between the scan and deletion', function (): void {
        MediaFactory::new()->public()->inCollection('avatars')->createOne();

        $disk = Storage::disk('public');
        $adapter = $disk->getAdapter();
        $orphanPath = 'avatars/uploaded-after-scan.webp';

        $racingAdapter = Mockery::mock($adapter)->makePartial();
        $racingAdapter->shouldReceive('listContents')->andReturnUsing(
            function (string $location, bool $deep = false) use ($adapter, $disk, $orphanPath): DirectoryListing {
                $listing = $adapter->listContents($location, $deep);

                $items = function () use ($listing, $disk, $orphanPath): Generator {
                    yield from $listing;
                    $disk->put($orphanPath, 'late');
                    MediaFactory::new()->public()->inCollection('avatars')->createOne([
                        'file_name' => 'uploaded-after-scan.webp',
                    ]);
                    yield new FileAttributes($orphanPath, 4);
                };

                return new DirectoryListing($items());
            },
        );

        $racingDisk = Mockery::mock($disk)->makePartial();
        $racingDisk->shouldReceive('getAdapter')->andReturn($racingAdapter);
        Storage::set('public', $racingDisk);

        artisanCommand($this, 'media:cleanup', ['--force' => true])->assertSuccessful();

        expect(Storage::disk('public')->exists($orphanPath))->toBeTrue();
    });

    it('lists only known media directories instead of the disk root', function (): void {
        MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put('unrelated/keep.txt', 'unrelated');

        $disk = Storage::disk('public');
        $adapter = $disk->getAdapter();
        $locations = [];

        $recordingAdapter = Mockery::mock($adapter)->makePartial();
        $recordingAdapter->shouldReceive('listContents')->andReturnUsing(
            function (string $location, bool $deep = false) use ($adapter, &$locations): DirectoryListing {
                $locations[] = $location;

                return new DirectoryListing($adapter->listContents($location, $deep));
            },
        );

        $recordingDisk = Mockery::mock($disk)->makePartial();
        $recordingDisk->shouldReceive('getAdapter')->andReturn($recordingAdapter);
        Storage::set('public', $recordingDisk);

        artisanCommand($this, 'media:cleanup', ['--force' => true])->assertSuccessful();

        expect($locations)->not->toContain('')
            ->toContain('avatars');
        Storage::disk('public')->assertExists('unrelated/keep.txt');
    });

    it('handles a large listing through the scan dataset', function (): void {
        $media = MediaFactory::new()->public()->inCollection('avatars')->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');

        foreach (range(1, 120) as $index) {
            Storage::disk('public')->put(sprintf('avatars/bulk/file-%03d.webp', $index), 'orphan');
        }

        artisanCommand($this, 'media:cleanup')
            ->expectsOutputToContain('Found 120 orphan file(s):')
            ->assertSuccessful();

        // The scan dataset is temporary and must not survive the command.
        expect(Storage::disk('local')->allFiles('media-temp'))->toBeEmpty();
    });

    it('removes the scan dataset when cleanup fails midway', function (): void {
        $media = MediaFactory::new()->public()->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'original');
        $derivedPath = 'conversions/derived/'.$media->id.'/w32-expired1.webp';
        Storage::disk('public')->put($derivedPath, 'expired');
        touch(Storage::disk('public')->path($derivedPath), now()->subDays(40)->getTimestamp());

        $disk = Mockery::mock(Storage::disk('public'))->makePartial();
        $disk->shouldReceive('delete')->once()->with($derivedPath)->andThrow(new RuntimeException('storage unavailable'));
        Storage::set('public', $disk);

        expect(fn (): int => artisanCommand($this, 'media:cleanup', ['--force' => true, '--prune-derived' => true])->run())
            ->toThrow(RuntimeException::class, 'storage unavailable')
            ->and(Storage::disk('local')->allFiles('media-temp'))->toBeEmpty();
    });
});
