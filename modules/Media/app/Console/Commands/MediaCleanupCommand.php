<?php

declare(strict_types=1);

namespace Modules\Media\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use Modules\Media\Models\Media;
use Modules\Media\Support\Prefix\MediaPrefix;
use Throwable;

#[Signature('media:cleanup {--force : Actually delete orphan files (default is dry-run)} {--dry-run : Show what would be deleted without removing files} {--prune-empty-directories : After deleting orphans, remove empty media directories} {--prune-derived : Also delete expired derived on-demand conversion cache files} {--force-prune-derived : Delete expired derived files without --force (orphans stay report-only)} {--derived-max-age-days=30 : Delete derived cache files older than this many days when --prune-derived is used}')]
#[Description('Report orphan media files without DB records (deletes only with --force); optionally prune expired derived cache files')]
final class MediaCleanupCommand extends Command
{
    public function __construct(
        private readonly MediaPrefix $mediaPrefix,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $destructive = (bool) $this->option('force') && ! (bool) $this->option('dry-run');

        // Validate prune options before anything is scanned or deleted, so
        // an invalid run can never delete orphans and then report failure.
        $pruneDerived = (bool) $this->option('prune-derived');
        $derivedMaxAgeDays = $this->resolveDerivedMaxAgeDays($pruneDerived);

        if ($derivedMaxAgeDays === null) {
            return self::FAILURE;
        }

        $disks = $this->scanDisks();

        $known = $this->knownPathsAndDirectories();
        $scanDirectories = [...$this->scanDirectories(), ...$known['directories']];
        $derivedPrefix = $this->mediaPrefix->join('conversions/derived');

        $this->reportOrphans($disks, $known, $scanDirectories, $derivedPrefix, $destructive);

        if ($pruneDerived) {
            $this->pruneExpiredDerivedFiles(
                $disks,
                array_values(array_unique([...$known['derived'], $derivedPrefix])),
                $derivedMaxAgeDays,
                ($destructive || (bool) $this->option('force-prune-derived')) && ! (bool) $this->option('dry-run'),
            );
        }

        if ($destructive && (bool) $this->option('prune-empty-directories')) {
            $this->info(sprintf('Removed %d empty director(ies).', $this->pruneEmptyDirectories($disks, $scanDirectories)));
        }

        $this->reportMissingFiles($disks);

        return self::SUCCESS;
    }

    /**
     * Resolve the derived cache max age, or null when the option is invalid.
     */
    private function resolveDerivedMaxAgeDays(bool $pruneDerived): ?int
    {
        if (! $pruneDerived) {
            return 30;
        }

        $rawDerivedMaxAgeDays = $this->option('derived-max-age-days');

        if (! is_string($rawDerivedMaxAgeDays) || ! ctype_digit($rawDerivedMaxAgeDays) || (int) $rawDerivedMaxAgeDays > 3650) {
            $this->error('The --derived-max-age-days option must be an integer between 0 and 3650.');

            return null;
        }

        return (int) $rawDerivedMaxAgeDays;
    }

    /**
     * Scan the media roots, then report or delete files without a DB record.
     *
     * @param  array<int, string>  $disks
     * @param  array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>}  $known
     * @param  array<int, string>  $scanDirectories
     */
    private function reportOrphans(array $disks, array $known, array $scanDirectories, string $derivedPrefix, bool $destructive): void
    {
        $dbSet = $known['paths'];

        $orphans = [];
        $ignored = [];
        $scanRoot = $this->mediaPrefix->prefix();

        // Scan both configured disks once; an orphan is kept with its disk so
        // deletion never touches the wrong storage.
        foreach ($disks as $disk) {
            foreach ($this->iterateDiskFiles($disk, $scanRoot) as $file) {
                // Skip .gitignore and hidden files.
                if (basename($file) === '.gitignore' || str_starts_with(basename($file), '.')) {
                    continue;
                }

                if (isset($dbSet[$disk.'|'.$file])) {
                    continue;
                }

                // Derived on-demand conversions are regenerable cache, so they are excluded from orphan detection.
                // The fixed root covers the default layout (including stray
                // files without an id level); per-media directories cover
                // custom path generators.
                if (str_starts_with($file, $derivedPrefix.'/') || $this->isUnderScannedDirectories($file, $known['derived'])) {
                    continue;
                }

                if ($this->isUnderScannedDirectories($file, $scanDirectories)) {
                    $orphans[] = ['disk' => $disk, 'path' => $file];
                } else {
                    $ignored[] = $file;
                }
            }
        }

        if ($ignored !== []) {
            $this->warn(sprintf('Ignored %d file(s) outside known media paths.', count($ignored)));
        }

        if ($orphans === []) {
            $this->info('No orphan files found.');

            return;
        }

        $this->info(sprintf('Found %d orphan file(s):', count($orphans)));

        $deleted = 0;
        $failed = [];

        foreach ($orphans as $orphan) {
            $this->line(' - '.$orphan['path'].' ('.$orphan['disk'].')');

            if (! $destructive) {
                continue;
            }

            try {
                $removed = Storage::disk($orphan['disk'])->delete($orphan['path']);
            } catch (Throwable) {
                $removed = false;
            }

            if ($removed) {
                $deleted++;
            } else {
                $failed[] = $orphan;
            }
        }

        if ($destructive) {
            $this->info(sprintf('Deleted %d orphan file(s).', $deleted));

            if ($failed !== []) {
                $this->warn(sprintf('Failed to delete %d orphan file(s).', count($failed)));

                Log::warning('Media orphan deletion failed.', [
                    'count' => count($failed),
                    'files' => array_column($failed, 'path'),
                    'disks' => array_values(array_unique(array_column($failed, 'disk'))),
                ]);
            }
        } else {
            $this->info('Dry run: no files deleted. Pass --force to delete.');
        }

        Log::warning('Media orphan files detected.', [
            'count' => count($orphans),
            'destructive' => $destructive,
            'files' => array_column($orphans, 'path'),
            'disks' => array_values(array_unique(array_column($orphans, 'disk'))),
        ]);
    }

    /**
     * Warn about media rows whose stored file is missing.
     *
     * @param  array<int, string>  $disks
     */
    private function reportMissingFiles(array $disks): void
    {
        $missing = 0;
        $missingIds = [];

        foreach (Media::query()->select(['id', 'model_type', 'model_id', 'collection_name', 'file_name', 'disk'])->cursor() as $media) {
            $path = $media->getPath();
            $recordDisk = $media->disk !== '' ? $media->disk : ($disks[0] ?? 'public');

            try {
                $fileExists = is_string($path) && Storage::disk($recordDisk)->exists($path);
            } catch (Throwable $throwable) {
                $fileExists = false;
                $this->warn(sprintf('Unreadable disk [%s] for media %s: %s', $recordDisk, $media->id, $throwable->getMessage()));
            }

            if (! $fileExists) {
                $missing++;
                $missingIds[] = (string) $media->id;
                $this->warn(sprintf('Missing file for media %s: %s', $media->id, $path ?? 'null'));
            }
        }

        if ($missing > 0) {
            $this->warn(sprintf('Found %d DB records with missing files.', $missing));

            Log::warning('Media records with missing files.', [
                'count' => $missing,
                'media_ids' => $missingIds,
            ]);
        }
    }

    /**
     * Disks to scan: the configured public, private, and conversions disks
     * plus every disk actually referenced by media rows, so orphans on a
     * per-media custom disk are found instead of silently skipped.
     *
     * @return array<int, string>
     */
    private function scanDisks(): array
    {
        $configuredDisks = [
            config()->string('media.storage.disk', 'public'),
            config()->string('media.storage.private_disk', 'local'),
        ];

        $configuredConversionsDisk = config('media.storage.conversions_disk');

        if (is_string($configuredConversionsDisk) && $configuredConversionsDisk !== '') {
            $configuredDisks[] = $configuredConversionsDisk;
        }

        $databaseDisks = Media::query()->distinct()->pluck('disk')
            ->merge(Media::query()->distinct()->pluck('conversions_disk'))
            ->filter(static fn (mixed $disk): bool => is_string($disk) && $disk !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $candidateDisks = array_values(array_unique([...$configuredDisks, ...$databaseDisks]));

        // A row (or config value) referencing a removed disk must not abort
        // the whole cleanup: skip unresolvable disks with a warning so the
        // remaining disks are still scanned and reported.
        $disks = [];

        foreach ($candidateDisks as $disk) {
            try {
                Storage::disk($disk);
                $disks[] = $disk;
            } catch (Throwable $throwable) {
                $this->warn(sprintf('Skipped disk [%s]: %s', $disk, $throwable->getMessage()));
            }
        }

        return $disks;
    }

    /**
     * Directories this command is allowed to scan: known collection
     * directories plus the conversions root, all under the optional
     * prefix. Anything else on the disk is ignored. The derived
     * conversions cache (conversions/derived/) is deliberately
     * excluded: derived files are regenerable and their names cannot
     * be enumerated from the database.
     *
     * @return array<int, string>
     */
    private function scanDirectories(): array
    {
        $directories = [];

        foreach (Media::query()->distinct()->pluck('collection_name')->all() as $collection) {
            if (is_string($collection) && $collection !== '') {
                $directories[] = $this->mediaPrefix->directory($collection);
            }
        }

        $directories[] = $this->mediaPrefix->join('conversions');

        return array_values(array_unique($directories));
    }

    /**
     * Delete derived on-demand conversion cache files older than the cutoff.
     *
     * Derived files are regenerable cache, so expiring them is safe: the
     * next request for the same modifiers simply regenerates the file.
     * Deletion follows the same dry-run/--force contract as orphan cleanup.
     *
     * @param  array<int, string>  $disks
     * @param  array<int, string>  $directories
     */
    private function pruneExpiredDerivedFiles(array $disks, array $directories, int $maxAgeDays, bool $destructive): int
    {
        $cutoff = now()->subDays($maxAgeDays)->timestamp;
        $expired = [];

        foreach ($disks as $disk) {
            $storage = Storage::disk($disk);

            foreach ($directories as $directory) {
                if ($directory === '' || ! $storage->directoryExists($directory)) {
                    continue;
                }

                foreach ($storage->allFiles($directory) as $file) {
                    $modifiedAt = $storage->lastModified($file);

                    // Per-media derived directories nest inside the fixed
                    // derived root, so the same file can be listed twice.
                    if ($modifiedAt <= $cutoff) {
                        $expired[$disk.'|'.$file] = ['disk' => $disk, 'path' => $file];
                    }
                }
            }
        }

        if ($expired === []) {
            $this->info('No expired derived files found.');

            return 0;
        }

        $this->info(sprintf('Found %d expired derived file(s):', count($expired)));

        foreach ($expired as $expiredFile) {
            $this->line(' - '.$expiredFile['path'].' ('.$expiredFile['disk'].')');

            if ($destructive) {
                Storage::disk($expiredFile['disk'])->delete($expiredFile['path']);
            }
        }

        $this->info($destructive
            ? sprintf('Deleted %d expired derived file(s).', count($expired))
            : 'Dry run: no derived files deleted. Pass --force-prune-derived (with --prune-derived) to delete.');

        Log::warning('Media expired derived files detected.', [
            'count' => count($expired),
            'destructive' => $destructive,
            'files' => array_column($expired, 'path'),
            'disks' => array_values(array_unique(array_column($expired, 'disk'))),
        ]);

        return count($expired);
    }

    /**
     * Remove empty directories under the scanned media roots.
     *
     * Directories are visited deepest first so a parent that only contained
     * empty children is removed in the same pass.
     *
     * @param  array<int, string>  $disks
     * @param  array<int, string>  $scanDirectories
     */
    private function pruneEmptyDirectories(array $disks, array $scanDirectories): int
    {
        $removed = 0;

        foreach ($disks as $disk) {
            $storage = Storage::disk($disk);

            foreach ($scanDirectories as $directory) {
                $directories = collect($storage->allDirectories($directory))
                    ->sortByDesc(static fn (string $path): int => substr_count($path, '/'))
                    ->values();

                foreach ($directories as $path) {
                    if ($storage->allFiles($path) !== [] || $storage->allDirectories($path) !== []) {
                        continue;
                    }

                    if ($storage->deleteDirectory($path)) {
                        $removed++;
                    }
                }
            }
        }

        return $removed;
    }

    /**
     * Stream every file path under the scan root through the Flysystem
     * adapter listing instead of materializing allFiles() into one array,
     * so cleanup memory stays bounded on large disks.
     *
     * @return iterable<int, string>
     */
    private function iterateDiskFiles(string $disk, string $root): iterable
    {
        $adapter = Storage::disk($disk)->getAdapter();

        foreach ($adapter->listContents($root, true) as $item) {
            if ($item instanceof FileAttributes) {
                yield $item->path();
            }
        }
    }

    /**
     * @param  array<int, string>  $scanDirectories
     */
    private function isUnderScannedDirectories(string $file, array $scanDirectories): bool
    {
        return array_any($scanDirectories, fn (string $directory): bool => $file === $directory || str_starts_with($file, $directory.'/'));
    }

    /**
     * Storage paths the database knows about, plus every derivative
     * directory the media path generators own. Writers build all three
     * through the same seams (see Media::getConversionsDirectory()),
     * so cleanup reads and deletes exactly what they wrote.
     *
     * Known paths are keyed `disk|path`; directories and derived roots are
     * plain paths applied per scanned disk.
     *
     * @return array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>}
     */
    private function knownPathsAndDirectories(): array
    {
        $known = [];
        $directories = [];
        $derived = [];

        // Only the columns the path generators and derivative bookkeeping
        // read are selected, keeping per-row memory low on large tables.
        foreach (Media::query()->select(['id', 'model_type', 'model_id', 'collection_name', 'file_name', 'disk', 'conversions_disk', 'generated_conversions', 'responsive_images'])->cursor() as $media) {
            // Known paths are keyed by disk and path: the same path on a
            // different disk is a different file and must not be kept just
            // because another disk holds a known file at that path.
            $conversionDisk = is_string($media->conversions_disk) && $media->conversions_disk !== ''
                ? $media->conversions_disk
                : $media->disk;

            $path = $media->getPath();

            if (is_string($path) && $media->disk !== '') {
                $known[$media->disk.'|'.$path] = true;
            }

            $directories[] = $media->getConversionsDirectory();
            $directories[] = $media->getResponsiveImagesDirectory();
            $derived[] = $media->getDerivedConversionsDirectory();

            $generated = is_array($media->generated_conversions) ? $media->generated_conversions : [];

            foreach ($generated as $name => $flag) {
                if (! (bool) $flag) {
                    continue;
                }

                $conversionPath = $media->conversionPath((string) $name);

                if (is_string($conversionPath) && $conversionPath !== '' && $conversionDisk !== '') {
                    $known[$conversionDisk.'|'.$conversionPath] = true;
                }
            }

            $responsive = $media->responsive_images;

            if (! is_array($responsive)) {
                continue;
            }

            foreach ($responsive as $entries) {
                foreach ($entries as $info) {
                    if ($info['path'] !== '' && $conversionDisk !== '') {
                        $known[$conversionDisk.'|'.$info['path']] = true;
                    }
                }
            }
        }

        return [
            'paths' => $known,
            'directories' => array_values(array_unique($directories)),
            'derived' => array_values(array_unique($derived)),
        ];
    }
}
