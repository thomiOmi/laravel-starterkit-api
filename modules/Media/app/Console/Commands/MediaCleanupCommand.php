<?php

declare(strict_types=1);

namespace Modules\Media\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\DirectoryAttributes;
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

        // One listing per disk feeds every later step: orphan detection,
        // missing-file checks, derived pruning, and empty directory pruning.
        $scanned = $this->scanStorage($disks);
        $known = $this->knownPathsAndDirectories($scanned['files']);
        $scanDirectories = [...$this->scanDirectories(), ...$known['directories']];
        $derivedPrefix = $this->mediaPrefix->join('conversions/derived');

        $deletedPaths = $this->reportOrphans($disks, $known, $scanDirectories, $derivedPrefix, $destructive, $scanned['files']);

        if ($pruneDerived) {
            $deletedPaths = [...$deletedPaths, ...$this->pruneExpiredDerivedFiles(
                array_values(array_unique([...$known['derived'], $derivedPrefix])),
                $derivedMaxAgeDays,
                ($destructive || (bool) $this->option('force-prune-derived')) && ! (bool) $this->option('dry-run'),
                $scanned['files'],
            )];
        }

        if ($destructive && (bool) $this->option('prune-empty-directories')) {
            // Deletions from this run no longer occupy their directories, so
            // they must not keep those directories alive in the prune pass.
            $this->info(sprintf('Removed %d empty director(ies).', $this->pruneEmptyDirectories($scanDirectories, $scanned, $deletedPaths)));
        }

        $this->reportMissingFiles($known['missing']);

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
     * Report or delete files without a DB record from the scanned lists.
     *
     * @param  array<int, string>  $disks
     * @param  array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>, missing: array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>}  $known
     * @param  array<int, string>  $scanDirectories
     * @param  array<string, array<string, int|null>>  $scannedFiles  Listed files per disk with their last modified time.
     * @return array<int, array{disk: string, path: string}> Files actually deleted by this run.
     */
    private function reportOrphans(array $disks, array $known, array $scanDirectories, string $derivedPrefix, bool $destructive, array $scannedFiles): array
    {
        $dbSet = $known['paths'];

        $orphans = [];
        $ignored = [];
        // Sets keyed by path: the per-file checks below become hash lookups.
        $derivedSet = array_fill_keys($known['derived'], true);
        $scanDirectorySet = array_fill_keys($scanDirectories, true);

        // An orphan is kept with its disk so deletion never touches the
        // wrong storage. The file lists come from the single scan.
        foreach ($disks as $disk) {
            foreach (array_keys($scannedFiles[$disk] ?? []) as $file) {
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
                if (str_starts_with($file, $derivedPrefix.'/') || $this->isUnderScannedDirectories($file, $derivedSet)) {
                    continue;
                }

                if ($this->isUnderScannedDirectories($file, $scanDirectorySet)) {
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

            return [];
        }

        $this->info(sprintf('Found %d orphan file(s):', count($orphans)));

        $deletedOrphans = [];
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
                $deletedOrphans[] = $orphan;
            } else {
                $failed[] = $orphan;
            }
        }

        if ($destructive) {
            $this->info(sprintf('Deleted %d orphan file(s).', count($deletedOrphans)));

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

        return $deletedOrphans;
    }

    /**
     * Warn about media rows whose stored file is missing.
     *
     * The rows were collected during the single database cursor and checked
     * against the scanned file lists, so no storage is queried here.
     *
     * @param  array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>  $missingItems
     */
    private function reportMissingFiles(array $missingItems): void
    {
        $missingIds = [];

        foreach ($missingItems as $item) {
            if ($item['unreadable']) {
                $this->warn(sprintf('Unreadable disk [%s] for media %s: %s', $item['disk'], $item['id'], 'disk is not available'));
            }

            $missingIds[] = $item['id'];
            $this->warn(sprintf('Missing file for media %s: %s', $item['id'], $item['path'] ?? 'null'));
        }

        if ($missingIds !== []) {
            $this->warn(sprintf('Found %d DB records with missing files.', count($missingIds)));

            Log::warning('Media records with missing files.', [
                'count' => count($missingIds),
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
     * Modification times come from the single scan, not extra storage calls.
     *
     * @param  array<int, string>  $directories
     * @param  array<string, array<string, int|null>>  $scannedFiles  Listed files per disk with their last modified time.
     * @return array<int, array{disk: string, path: string}> Files actually deleted by this run.
     */
    private function pruneExpiredDerivedFiles(array $directories, int $maxAgeDays, bool $destructive, array $scannedFiles): array
    {
        $cutoff = now()->subDays($maxAgeDays)->timestamp;
        $expired = [];
        $directorySet = array_fill_keys($directories, true);

        foreach ($scannedFiles as $disk => $files) {
            foreach ($files as $file => $modifiedAt) {
                // Per-media derived directories nest inside the fixed
                // derived root, so the same file can match twice.
                if (is_int($modifiedAt) && $modifiedAt <= $cutoff && $this->isUnderScannedDirectories($file, $directorySet)) {
                    $expired[$disk.'|'.$file] = ['disk' => $disk, 'path' => $file];
                }
            }
        }

        if ($expired === []) {
            $this->info('No expired derived files found.');

            return [];
        }

        $this->info(sprintf('Found %d expired derived file(s):', count($expired)));

        $deletedExpired = [];

        foreach ($expired as $expiredFile) {
            $this->line(' - '.$expiredFile['path'].' ('.$expiredFile['disk'].')');

            if (! $destructive) {
                continue;
            }

            // Only a successful delete may keep the path out of the
            // emptiness check: a failed delete still occupies its directory.
            if (Storage::disk($expiredFile['disk'])->delete($expiredFile['path'])) {
                $deletedExpired[] = $expiredFile;
            } else {
                Log::warning('Media derived cache deletion failed.', [
                    'disk' => $expiredFile['disk'],
                    'path' => $expiredFile['path'],
                ]);
            }
        }

        $this->info($destructive
            ? sprintf('Deleted %d expired derived file(s).', count($deletedExpired))
            : 'Dry run: no derived files deleted. Pass --force-prune-derived (with --prune-derived) to delete.');

        Log::warning('Media expired derived files detected.', [
            'count' => count($expired),
            'destructive' => $destructive,
            'files' => array_column($expired, 'path'),
            'disks' => array_values(array_unique(array_column($expired, 'disk'))),
        ]);

        return $deletedExpired;
    }

    /**
     * Remove empty directories under the scanned media roots.
     *
     * Emptiness is derived from the single scan: a directory is kept when it
     * is an ancestor of any listed file. Directories are deleted deepest
     * first so a parent that only contained empty children goes too.
     *
     * @param  array<int, string>  $scanDirectories
     * @param  array{files: array<string, array<string, int|null>>, directories: array<string, array<string, true>>}  $scanned
     * @param  array<int, array{disk: string, path: string}>  $deletedPaths  Files removed earlier in this run.
     */
    private function pruneEmptyDirectories(array $scanDirectories, array $scanned, array $deletedPaths = []): int
    {
        $nonEmpty = [];
        $deletedSet = [];

        foreach ($deletedPaths as $deletedPath) {
            $deletedSet[$deletedPath['disk'].'|'.$deletedPath['path']] = true;
        }

        foreach (array_keys($scanned['files']) as $disk) {
            foreach (array_keys($scanned['files'][$disk]) as $file) {
                // A file deleted during this run no longer keeps its directory.
                if (isset($deletedSet[$disk.'|'.$file])) {
                    continue;
                }

                $directory = dirname($file);

                while (! in_array($directory, ['.', '', '/'], true) && ! isset($nonEmpty[$disk][$directory])) {
                    $nonEmpty[$disk][$directory] = true;
                    $parent = dirname($directory);

                    if ($parent === $directory) {
                        break;
                    }

                    $directory = $parent;
                }
            }
        }

        $removed = 0;
        $scanDirectorySet = array_fill_keys($scanDirectories, true);

        foreach ($scanned['directories'] as $disk => $directories) {
            $candidates = array_filter(
                array_keys($directories),
                fn (string $path): bool => ! isset($nonEmpty[$disk][$path]) && $this->isUnderScannedDirectories($path, $scanDirectorySet),
            );
            usort($candidates, static fn (string $left, string $right): int => substr_count($right, '/') <=> substr_count($left, '/'));

            $storage = Storage::disk($disk);

            foreach ($candidates as $path) {
                // A writer may store a file after the scan. deleteDirectory
                // removes the whole subtree, so the directory is re-checked
                // right before deleting instead of trusting the snapshot.
                if ($storage->allFiles($path) !== []) {
                    continue;
                }

                if ($storage->deleteDirectory($path)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * List every disk under the scan root exactly once.
     *
     * File entries keep the modification time the listing already reports,
     * so derived pruning never stats a file again. Directory entries let the
     * empty-directory pass work without listing subtrees.
     *
     * @param  array<int, string>  $disks
     * @return array{files: array<string, array<string, int|null>>, directories: array<string, array<string, true>>}
     */
    private function scanStorage(array $disks): array
    {
        $files = [];
        $directories = [];
        $scanRoot = $this->mediaPrefix->prefix();

        foreach ($disks as $disk) {
            $files[$disk] ??= [];
            $directories[$disk] ??= [];
            $adapter = Storage::disk($disk)->getAdapter();

            foreach ($adapter->listContents($scanRoot, true) as $item) {
                if ($item instanceof FileAttributes) {
                    $files[$disk][$item->path()] = $item->lastModified();
                } elseif ($item instanceof DirectoryAttributes) {
                    $directories[$disk][$item->path()] = true;
                }
            }
        }

        return ['files' => $files, 'directories' => $directories];
    }

    /**
     * Whether the path is one of the directories or sits below one.
     *
     * The directories are keyed by path so each check costs one hash lookup
     * per ancestor level instead of a scan over every directory.
     *
     * @param  array<string, true>  $scanDirectories  Directory set keyed by path.
     */
    private function isUnderScannedDirectories(string $file, array $scanDirectories): bool
    {
        $candidate = $file;

        while (true) {
            if (isset($scanDirectories[$candidate])) {
                return true;
            }

            $parent = dirname($candidate);

            if ($parent === $candidate || $parent === '.') {
                return false;
            }

            $candidate = $parent;
        }
    }

    /**
     * Storage paths the database knows about, plus every derivative
     * directory the media path generators own. Writers build all three
     * through the same seams (see Media::getConversionsDirectory()),
     * so cleanup reads and deletes exactly what they wrote.
     *
     * Known paths are keyed `disk|path`; directories and derived roots are
     * plain paths applied per scanned disk. Missing originals are collected
     * here against the scanned file lists, so the table is read once.
     *
     * @param  array<string, array<string, int|null>>  $scannedFiles  Listed files per disk with their last modified time.
     * @return array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>, missing: array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>}
     */
    private function knownPathsAndDirectories(array $scannedFiles): array
    {
        $known = [];
        $directories = [];
        $derived = [];
        $missing = [];

        // Only the columns the path generators and derivative bookkeeping
        // read are selected, keeping per-row memory low on large tables.
        foreach (Media::query()->select(['id', 'model_type', 'model_id', 'collection_name', 'file_name', 'mime_type', 'disk', 'conversions_disk', 'generated_conversions', 'responsive_images'])->cursor() as $media) {
            // Known paths are keyed by disk and path: the same path on a
            // different disk is a different file and must not be kept just
            // because another disk holds a known file at that path.
            $conversionDisk = $media->getConversionsDisk();

            $path = $media->getPath();
            $recordDisk = $media->disk;

            if (is_string($path) && $recordDisk !== '') {
                $known[$recordDisk.'|'.$path] = true;

                if (! isset($scannedFiles[$recordDisk])) {
                    $missing[] = ['id' => (string) $media->id, 'path' => $path, 'disk' => $recordDisk, 'unreadable' => true];
                } elseif (! isset($scannedFiles[$recordDisk][$path])) {
                    $missing[] = ['id' => (string) $media->id, 'path' => $path, 'disk' => $recordDisk, 'unreadable' => false];
                }
            }

            $directories[] = $media->getConversionsDirectory();
            $directories[] = $media->getResponsiveImagesDirectory();
            $derived[] = $media->getDerivedConversionsDirectory();

            $generated = is_array($media->generated_conversions) ? $media->generated_conversions : [];

            foreach ($generated as $name => $flag) {
                if (! (bool) $flag) {
                    continue;
                }

                // The definition predicts the exact path, so the scanned file
                // list answers it without a per-media directory listing. The
                // listing stays as the fallback for legacy or custom names.
                $conversionPath = $media->conversionPathCandidate((string) $name);

                if (! is_string($conversionPath) || ! isset($scannedFiles[$conversionDisk][$conversionPath])) {
                    $conversionPath = $media->conversionPath((string) $name);
                }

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
            'missing' => $missing,
        ];
    }
}
