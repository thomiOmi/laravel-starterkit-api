<?php

declare(strict_types=1);

namespace Modules\Media\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Modules\Media\Support\Prefix\MediaPrefix;

#[Signature('media:cleanup {--force : Actually delete orphan files (default is dry-run)} {--dry-run : Show what would be deleted without removing files} {--prune-empty-directories : After deleting orphans, remove empty media directories}')]
#[Description('Report orphan media files without DB records (deletes only with --force)')]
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
        $disks = array_values(array_unique(array_filter([
            config()->string('media.storage.disk', 'public'),
            config()->string('media.storage.private_disk', 'local'),
        ], static fn (string $disk): bool => $disk !== '')));

        $known = $this->knownPathsAndDirectories();
        $dbSet = $known['paths'];

        $orphans = [];
        $ignored = [];
        $scanDirectories = [...$this->scanDirectories(), ...$known['directories']];
        $scanRoot = $this->mediaPrefix->prefix();
        $derivedPrefix = $this->mediaPrefix->join('conversions/derived');

        // Scan both configured disks once; an orphan is kept with its disk so
        // deletion never touches the wrong storage.
        foreach ($disks as $disk) {
            foreach (Storage::disk($disk)->allFiles($scanRoot === '' ? '/' : $scanRoot) as $file) {
                // Skip .gitignore and hidden files.
                if (basename($file) === '.gitignore' || str_starts_with(basename($file), '.')) {
                    continue;
                }

                if (isset($dbSet[$file])) {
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
        } else {
            $this->info(sprintf('Found %d orphan file(s):', count($orphans)));

            foreach ($orphans as $orphan) {
                $this->line(' - '.$orphan['path'].' ('.$orphan['disk'].')');

                if ($destructive) {
                    Storage::disk($orphan['disk'])->delete($orphan['path']);
                }
            }

            if ($destructive) {
                $this->info(sprintf('Deleted %d orphan file(s).', count($orphans)));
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

        if ($destructive && (bool) $this->option('prune-empty-directories')) {
            $this->info(sprintf('Removed %d empty director(ies).', $this->pruneEmptyDirectories($disks, $scanDirectories)));
        }

        // Also check for DB records with missing files.
        $missing = 0;
        $missingIds = [];

        foreach (Media::query()->cursor() as $media) {
            $path = $media->getPath();
            $recordDisk = $media->disk !== '' ? $media->disk : ($disks[0] ?? 'public');

            if (! is_string($path) || ! Storage::disk($recordDisk)->exists($path)) {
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

        return self::SUCCESS;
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
     * @return array{paths: array<string, true>, directories: array<int, string>, derived: array<int, string>}
     */
    private function knownPathsAndDirectories(): array
    {
        $known = [];
        $directories = [];
        $derived = [];

        foreach (Media::query()->cursor() as $media) {
            $path = $media->getPath();

            if (is_string($path)) {
                $known[$path] = true;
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

                if (is_string($conversionPath) && $conversionPath !== '') {
                    $known[$conversionPath] = true;
                }
            }

            $responsive = $media->responsive_images;

            if (! is_array($responsive)) {
                continue;
            }

            foreach ($responsive as $entries) {
                foreach ($entries as $info) {
                    if ($info['path'] !== '') {
                        $known[$info['path']] = true;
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
