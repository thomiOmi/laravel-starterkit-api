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

#[Signature('adr:create {title : ADR title} {--tags= : Comma-separated tags} {--status=proposed : Initial status} {--directory= : ADR directory (default: docs/adr)}')]
#[Description('Create a new ADR file from the template.')]
#[Help('Scaffolds the next numbered ADR from docs/adr/template.md with frontmatter filled in. The decision body is yours to write; run php artisan adr:index afterwards to refresh the index.')]
class AdrCreateCommand extends Command
{
    public function handle(Filesystem $files): int
    {
        $directory = $this->directoryOption();
        $tags = array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) $this->option('tags')),
        )));

        try {
            $filename = new AdrRepository($files, $directory)->create(
                (string) $this->argument('title'),
                $tags,
                (string) $this->option('status'),
            );
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Created {$filename}.");
        $this->line('Fill in the decision body, then run: php artisan adr:index');

        return self::SUCCESS;
    }

    private function directoryOption(): string
    {
        $directory = $this->option('directory');

        return is_string($directory) && $directory !== '' ? $directory : base_path('docs/adr');
    }
}
