<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Adr\AdrRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Help;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;

#[Signature('adr:index {--check : Validate frontmatter and index freshness without writing} {--directory= : ADR directory (default: docs/adr)}')]
#[Description('Generate or check the ADR index from frontmatter.')]
#[Help('Regenerates the marked index section in docs/adr/README.md from every ADR frontmatter block. With --check it validates the frontmatter schema, required headings, and supersede links, and fails when the index is stale; used as the CI gate for ADR changes.')]
class AdrIndexCommand extends Command
{
    public function handle(Filesystem $files): int
    {
        $directoryOption = $this->option('directory');
        $directory = is_string($directoryOption) && $directoryOption !== '' ? $directoryOption : base_path('docs/adr');
        $repository = new AdrRepository($files, $directory);
        $records = $repository->records();
        $errors = $repository->validate();

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }
            $this->error('ADR check failed with '.count($errors).' error(s).');

            return self::FAILURE;
        }

        if ($this->option('check')) {
            if (! $repository->indexIsFresh($records)) {
                $this->error('ADR index is stale: run php artisan adr:index to regenerate it.');

                return self::FAILURE;
            }

            $this->info('ADR index is up to date ('.count($records).' records).');

            return self::SUCCESS;
        }

        try {
            $repository->writeIndex($records);
        } catch (RuntimeException $runtimeException) {
            $this->error($runtimeException->getMessage());

            return self::FAILURE;
        }

        $this->info('ADR index regenerated ('.count($records).' records).');

        return self::SUCCESS;
    }
}
