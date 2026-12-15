<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Adr\AdrRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Help;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use RuntimeException;

#[Signature('adr:supersede {old : Existing ADR number to supersede (e.g. 0042)} {new : Replacement ADR number (e.g. 0052)} {--directory= : ADR directory (default: docs/adr)}')]
#[Description('Mark an ADR as superseded by another ADR.')]
#[Help('Updates only the frontmatter of both files (status/superseded_by on the old ADR, supersedes entry on the new one), then regenerates the index. Decision bodies are never modified.')]
class AdrSupersedeCommand extends Command
{
    public function handle(Filesystem $files): int
    {
        $directoryOption = $this->option('directory');
        $directory = is_string($directoryOption) && $directoryOption !== '' ? $directoryOption : base_path('docs/adr');
        $repository = new AdrRepository($files, $directory);

        try {
            $repository->supersede($this->parseId((string) $this->argument('old')), $this->parseId((string) $this->argument('new')));
            $repository->writeIndex($repository->records());
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('ADR-'.str_pad((string) $this->parseId((string) $this->argument('old')), 4, '0', STR_PAD_LEFT).' superseded by ADR-'.str_pad((string) $this->parseId((string) $this->argument('new')), 4, '0', STR_PAD_LEFT).'.');

        return self::SUCCESS;
    }

    private function parseId(string $value): int
    {
        $digits = preg_replace('/^ADR-/i', '', trim($value)) ?? '';

        throw_unless(ctype_digit($digits), InvalidArgumentException::class, "Invalid ADR number [{$value}].");

        return (int) $digits;
    }
}
