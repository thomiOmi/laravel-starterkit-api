<?php

declare(strict_types=1);

namespace Modules\Media\Console\Commands;

use Generator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use Modules\Media\Models\Media;
use Modules\Media\Support\Prefix\MediaPrefix;
use Modules\Media\Support\TemporaryFiles;
use RuntimeException;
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

        $known = $this->knownPathsAndDirectories($disks);
        $scanDirectories = [...$this->scanDirectories(), ...$known['directories'], ...$known['derived']];
        $derivedPrefix = $this->mediaPrefix->join('conversions/derived');
        $scanRoots = $this->topLevelDirectories([...$scanDirectories, $derivedPrefix]);

        // Listing only known media directories avoids scanning unrelated files on shared disks.
        // The listing is spooled to disk so memory stays flat on large disks.
        $scan = $this->scanStorage($disks, $scanRoots);

        try {
            $known = $this->resolveScannedPaths($known, $scan['files']);

            $deletedPaths = $this->reportOrphans($known, $scanDirectories, $derivedPrefix, $destructive, $scan['files']);

            if ($pruneDerived) {
                $deletedPaths = [...$deletedPaths, ...$this->pruneExpiredDerivedFiles(
                    array_values(array_unique([...$known['derived'], $derivedPrefix])),
                    $derivedMaxAgeDays,
                    ($destructive || (bool) $this->option('force-prune-derived')) && ! (bool) $this->option('dry-run'),
                    $scan['files'],
                )];
            }

            if ($destructive && (bool) $this->option('prune-empty-directories')) {
                // Deletions from this run no longer occupy their directories,
                // so they must not keep those directories alive in the prune pass.
                $this->info(sprintf('Removed %d empty director(ies).', $this->pruneEmptyDirectories($scanDirectories, $scan, $deletedPaths)));
            }

            $this->reportMissingFiles($known['missing']);
        } finally {
            // The dataset is temporary: a failed run must not leave it behind.
            TemporaryFiles::delete($scan['files']);
            TemporaryFiles::delete($scan['directories']);
        }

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
     * Report or delete files without a DB record from the scanned dataset.
     *
     * @param array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>, missing: array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>} $known
     * @param array<int, string>                                                                                                                                                                         $scanDirectories
     * @param string                                                                                                                                                                                     $filesSpool      Dataset with every listed file.
     *
     * @return array<int, array{disk: string, path: string}> Files actually deleted by this run.
     */
    private function reportOrphans(array $known, array $scanDirectories, string $derivedPrefix, bool $destructive, string $filesSpool): array
    {
        $dbSet = $known['paths'];

        $orphans = [];
        $ignored = [];
        // Sets keyed by path: the per-file checks below become hash lookups.
        $derivedSet = array_fill_keys($known['derived'], true);
        $scanDirectorySet = array_fill_keys($scanDirectories, true);

        // An orphan is kept with its disk so deletion never touches the
        // wrong storage. The file list comes from the single scan.
        foreach ($this->readScanSpool($filesSpool) as $entry) {
            $disk = $entry['disk'];
            $file = $entry['path'];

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

            // A row may have been committed after the scan. Skip files that became known since then.
            if ($this->pathBecameKnown($orphan['disk'], $orphan['path'])) {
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
            'count'       => count($orphans),
            'destructive' => $destructive,
            'files'       => array_column($orphans, 'path'),
            'disks'       => array_values(array_unique(array_column($orphans, 'disk'))),
        ]);

        return $deletedOrphans;
    }

    /**
     * Whether a database row committed after the scan now owns this path.
     */
    private function pathBecameKnown(string $disk, string $path): bool
    {
        $candidates = Media::query()
            ->where('file_name', basename($path))
            ->where(fn (Builder $query) => $query->where('disk', $disk)->orWhere('conversions_disk', $disk))
            ->get();

        foreach ($candidates as $media) {
            if ($media->getPath() === $path) {
                return true;
            }

            $generated = is_array($media->generated_conversions) ? $media->generated_conversions : [];

            foreach (array_keys($generated) as $name) {
                if ($media->conversionPathCandidate((string) $name) === $path) {
                    return true;
                }
            }

            $responsive = is_array($media->responsive_images) ? $media->responsive_images : [];

            foreach ($responsive as $entries) {
                foreach ($entries as $entry) {
                    if ($entry['path'] === $path) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Warn about media rows whose stored file is missing.
     *
     * The rows were collected during the single database cursor and checked
     * against the scanned file lists, so no storage is queried here.
     *
     * @param array<int, array{id: string, path: string|null, disk: string, unreadable: bool}> $missingItems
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
                'count'     => count($missingIds),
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
     * @param array<int, string> $directories
     * @param string             $filesSpool  Dataset with every listed file.
     *
     * @return array<int, array{disk: string, path: string}> Files actually deleted by this run.
     */
    private function pruneExpiredDerivedFiles(array $directories, int $maxAgeDays, bool $destructive, string $filesSpool): array
    {
        $cutoff = now()->subDays($maxAgeDays)->timestamp;
        $expired = [];
        $directorySet = array_fill_keys($directories, true);

        foreach ($this->readScanSpool($filesSpool) as $entry) {
            $disk = $entry['disk'];
            $file = $entry['path'];
            $modifiedAt = $entry['modifiedAt'];

            // Per-media derived directories nest inside the fixed
            // derived root, so the same file can match twice.
            if (is_int($modifiedAt) && $modifiedAt <= $cutoff && $this->isUnderScannedDirectories($file, $directorySet)) {
                $expired[$disk.'|'.$file] = ['disk' => $disk, 'path' => $file];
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
            'count'       => count($expired),
            'destructive' => $destructive,
            'files'       => array_column($expired, 'path'),
            'disks'       => array_values(array_unique(array_column($expired, 'disk'))),
        ]);

        return $deletedExpired;
    }

    /**
     * Remove empty directories under the scanned media roots.
     *
     * Emptiness is derived from the single scan: a directory is kept when it
     * is an ancestor of any listed file. Directors are streamed from the
     * dataset, so deleting a parent removes its empty children in the same
     * pass and the deletion count may be lower than the number of directories.
     *
     * @param array<int, string>                            $scanDirectories
     * @param array{files: string, directories: string}     $scan
     * @param array<int, array{disk: string, path: string}> $deletedPaths    Files removed earlier in this run.
     */
    private function pruneEmptyDirectories(array $scanDirectories, array $scan, array $deletedPaths = []): int
    {
        $nonEmpty = [];
        $deletedSet = [];

        foreach ($deletedPaths as $deletedPath) {
            $deletedSet[$deletedPath['disk'].'|'.$deletedPath['path']] = true;
        }

        foreach ($this->readScanSpool($scan['files']) as $entry) {
            $disk = $entry['disk'];
            $file = $entry['path'];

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

        $removed = 0;
        $scanDirectorySet = array_fill_keys($scanDirectories, true);

        foreach ($this->readScanSpool($scan['directories']) as $entry) {
            $disk = $entry['disk'];
            $path = $entry['path'];

            if (isset($nonEmpty[$disk][$path]) || ! $this->isUnderScannedDirectories($path, $scanDirectorySet)) {
                continue;
            }

            $storage = Storage::disk($disk);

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

        return $removed;
    }

    /**
     * List every known media directory on every scanned disk into a temporary dataset.
     *
     * Entries are spooled to files on the local disk instead of being kept in
     * memory, so cleanup memory does not grow with the number of stored files.
     * File entries keep the modification time the listing already reports, so
     * derived pruning never stats a file again. Directory entries let the
     * empty-directory pass work without listing subtrees.
     *
     * @param array<int, string> $disks
     * @param array<int, string> $scanRoots
     *
     * @return array{files: string, directories: string} Spool file paths.
     */
    private function scanStorage(array $disks, array $scanRoots): array
    {
        $filesPath = TemporaryFiles::create('media-cleanup-files');
        $directoriesPath = TemporaryFiles::create('media-cleanup-directories');

        try {
            $filesHandle = fopen($filesPath, 'wb');
            $directoriesHandle = fopen($directoriesPath, 'wb');

            try {
                throw_unless(is_resource($filesHandle) && is_resource($directoriesHandle), RuntimeException::class, 'The media scan dataset could not be created.');

                foreach ($disks as $disk) {
                    $adapter = Storage::disk($disk)->getAdapter();

                    foreach ($scanRoots as $scanRoot) {
                        foreach ($adapter->listContents($scanRoot, true) as $item) {
                            if ($item instanceof FileAttributes) {
                                $this->appendScanEntry($filesHandle, $disk, $item->path(), $item->lastModified());
                            } elseif ($item instanceof DirectoryAttributes) {
                                $this->appendScanEntry($directoriesHandle, $disk, $item->path(), null);
                            }
                        }
                    }
                }
            } finally {
                if (is_resource($filesHandle)) {
                    fclose($filesHandle);
                }

                if (is_resource($directoriesHandle)) {
                    fclose($directoriesHandle);
                }
            }
        } catch (Throwable $throwable) {
            TemporaryFiles::delete($filesPath);
            TemporaryFiles::delete($directoriesPath);

            throw $throwable;
        }

        return ['files' => $filesPath, 'directories' => $directoriesPath];
    }

    /**
     * Append one listing entry to the scan dataset.
     *
     * The path is base64 encoded so separators, tabs, and binary names
     * survive the round trip.
     */
    /**
     * Drop directories covered by a broader root to avoid duplicate listings.
     *
     * @param array<int, string> $directories
     *
     * @return array<int, string>
     */
    private function topLevelDirectories(array $directories): array
    {
        $roots = [];

        foreach (array_values(array_unique(array_filter($directories, fn (string $directory): bool => $directory !== ''))) as $directory) {
            $covered = array_any($roots, fn (string $root): bool => str_starts_with($directory, $root.'/'));
            if (! $covered) {
                $roots[] = $directory;
            }
        }

        return $roots;
    }

    /**
     * @param resource $handle
     */
    private function appendScanEntry(mixed $handle, string $disk, string $path, ?int $modifiedAt): void
    {
        $written = fwrite($handle, $disk."\t".base64_encode($path)."\t".($modifiedAt === null ? '' : (string) $modifiedAt)."\n");

        throw_unless(is_int($written), RuntimeException::class, 'The media scan dataset could not be written.');
    }

    /**
     * Stream the entries of a scan dataset file.
     *
     * @param string $spoolPath Spool file written by scanStorage.
     *
     * @return Generator<int, array{disk: string, path: string, modifiedAt: int|null}>
     */
    private function readScanSpool(string $spoolPath): Generator
    {
        $handle = fopen($spoolPath, 'rb');

        throw_unless(is_resource($handle), RuntimeException::class, 'The media scan dataset could not be read.');

        try {
            while (($line = fgets($handle)) !== false) {
                $fields = explode("\t", rtrim($line, "\n"));
                $path = count($fields) === 3 ? base64_decode($fields[1], true) : false;

                throw_unless(is_string($path), RuntimeException::class, 'The media scan dataset is corrupted.');

                yield ['disk' => $fields[0], 'path' => $path, 'modifiedAt' => $fields[2] === '' ? null : (int) $fields[2]];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Whether the path is one of the directories or sits below one.
     *
     * The directories are keyed by path so each check costs one hash lookup
     * per ancestor level instead of a scan over every directory.
     *
     * @param array<string, true> $scanDirectories Directory set keyed by path.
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
     * plain paths applied per scanned disk. Original paths and conversion
     * candidates are collected here and resolved against the scan dataset
     * by resolveScannedPaths, so the table is read once.
     *
     * @param array<int, string> $disks Disks that were scanned successfully.
     *
     * @return array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>, unreadable: array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>, missingOriginals: array<string, array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>>, conversionCandidates: array<string, array<int, array{media: Media, name: string, disk: string}>>}
     */
    private function knownPathsAndDirectories(array $disks): array
    {
        $known = [];
        $directories = [];
        $derived = [];
        $unreadable = [];
        $missingOriginals = [];
        $conversionCandidates = [];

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
                $key = $recordDisk.'|'.$path;
                $known[$key] = true;

                if (! in_array($recordDisk, $disks, true)) {
                    $unreadable[] = ['id' => (string) $media->id, 'path' => $path, 'disk' => $recordDisk, 'unreadable' => true];
                } else {
                    // Existence is decided against the scan dataset later.
                    $missingOriginals[$key][] = ['id' => (string) $media->id, 'path' => $path, 'disk' => $recordDisk, 'unreadable' => false];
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

                // The definition predicts the exact path, so the scan dataset
                // answers it without a per-media directory listing. The
                // listing stays as the fallback for legacy or custom names.
                $conversionPath = $media->conversionPathCandidate((string) $name);

                if (! is_string($conversionPath) || $conversionPath === '' || $conversionDisk === '') {
                    $conversionPath = $media->conversionPath((string) $name);

                    if (is_string($conversionPath) && $conversionPath !== '' && $conversionDisk !== '') {
                        $known[$conversionDisk.'|'.$conversionPath] = true;
                    }

                    continue;
                }

                $conversionCandidates[$conversionDisk.'|'.$conversionPath][] = ['media' => $media, 'name' => (string) $name, 'disk' => $conversionDisk];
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
            'paths'                => $known,
            'directories'          => array_values(array_unique($directories)),
            'derived'              => array_values(array_unique($derived)),
            'unreadable'           => $unreadable,
            'missingOriginals'     => $missingOriginals,
            'conversionCandidates' => $conversionCandidates,
        ];
    }

    /**
     * Resolve originals and conversion candidates against the scan dataset.
     *
     * A single streaming pass over the dataset unsets found originals and
     * marks listed conversion candidates as known. Candidates the scan did
     * not list fall back to the per-media listing, which also covers legacy
     * names and custom file namers.
     *
     * @param array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>, unreadable: array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>, missingOriginals: array<string, array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>>, conversionCandidates: array<string, array<int, array{media: Media, name: string, disk: string}>>} $known
     * @param string                                                                                                                                                                                                                                                                                                                                                                                                             $filesSpool Dataset with every listed file.
     *
     * @return array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>, missing: array<int, array{id: string, path: string|null, disk: string, unreadable: bool}>}
     */
    private function resolveScannedPaths(array $known, string $filesSpool): array
    {
        $missingOriginals = $known['missingOriginals'];
        $conversionCandidates = $known['conversionCandidates'];

        foreach ($this->readScanSpool($filesSpool) as $entry) {
            $key = $entry['disk'].'|'.$entry['path'];

            unset($missingOriginals[$key]);

            if (isset($conversionCandidates[$key])) {
                $known['paths'][$key] = true;
                unset($conversionCandidates[$key]);
            }
        }

        foreach ($conversionCandidates as $entries) {
            foreach ($entries as $entry) {
                $conversionPath = $entry['media']->conversionPath($entry['name']);

                if (is_string($conversionPath) && $conversionPath !== '') {
                    $known['paths'][$entry['disk'].'|'.$conversionPath] = true;
                }
            }
        }

        $missing = $known['unreadable'];

        foreach ($missingOriginals as $items) {
            foreach ($items as $item) {
                $missing[] = $item;
            }
        }

        return [
            'paths'       => $known['paths'],
            'directories' => $known['directories'],
            'derived'     => $known['derived'],
            'missing'     => $missing,
        ];
    }
}
