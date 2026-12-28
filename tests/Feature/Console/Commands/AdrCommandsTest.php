<?php

declare(strict_types=1);

use App\Console\Commands\AdrCreateCommand;
use App\Console\Commands\AdrIndexCommand;
use App\Console\Commands\AdrSupersedeCommand;
use App\Support\Adr\AdrRepository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;

covers(AdrCreateCommand::class);
covers(AdrIndexCommand::class);
covers(AdrSupersedeCommand::class);

describe('adr commands', function (): void {
    beforeEach(function (): void {
        $this->adrDirectory = sys_get_temp_dir().'/adr-test-'.uniqid();
        File::makeDirectory($this->adrDirectory, 0777, true);
        writeAdrFixture($this->adrDirectory, 1, 'First Decision', ['status' => 'accepted', 'date' => '2026-01-01', 'tags' => ['media']]);
        writeAdrFixture($this->adrDirectory, 2, 'Second Decision', ['status' => 'proposed', 'date' => '2026-01-02']);
        file_put_contents($this->adrDirectory.'/README.md', "# Architecture Decision Records\n\n<!-- adr-index:start -->\nstale\n<!-- adr-index:end -->\n\n## Process\n\nkeep me\n");
        file_put_contents($this->adrDirectory.'/template.md', "---\nstatus: {{ status }}\ndate: {{ date }}\ntags: [{{ tags }}]\n---\n\n# ADR-{{ number }}: {{ title }}\n\n## Context\n\n## Decision\n\n## Consequences\n");
    });

    afterEach(function (): void {
        File::deleteDirectory($this->adrDirectory);
    });

    it('creates the next numbered ADR from the template', function (): void {
        artisanCommand($this, 'adr:create', ['title' => 'Third Decision', '--tags' => 'testing, ci', '--directory' => $this->adrDirectory])
            ->expectsOutputToContain('0003-third-decision.md')
            ->assertSuccessful();

        $created = $this->adrDirectory.'/0003-third-decision.md';
        expect(file_exists($created))->toBeTrue()
            ->and(file_get_contents($created))->toContain('status: proposed')
            ->and(file_get_contents($created))->toContain('tags: [testing, ci]')
            ->and(file_get_contents($created))->toContain('# ADR-0003: Third Decision');
    });

    it('generates the index table and preserves the surrounding README', function (): void {
        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory])
            ->expectsOutputToContain('ADR index regenerated')
            ->assertSuccessful();

        $readme = (string) file_get_contents($this->adrDirectory.'/README.md');
        expect($readme)->toContain('[0001](0001-first-decision.md)')
            ->and($readme)->toContain('First Decision')
            ->and($readme)->toContain('## Process')
            ->and($readme)->toContain('keep me')
            ->and($readme)->not->toContain('stale');
    });

    it('passes --check when the index is fresh and fails when it is stale', function (): void {
        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory])->assertSuccessful();

        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory, '--check' => true])
            ->assertSuccessful();

        file_put_contents($this->adrDirectory.'/README.md', str_replace('First Decision', 'Tampered Title', (string) file_get_contents($this->adrDirectory.'/README.md')));

        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory, '--check' => true])
            ->expectsOutputToContain('stale')
            ->assertExitCode(1);
    });

    it('fails --check on invalid frontmatter status', function (): void {
        writeAdrFixture($this->adrDirectory, 3, 'Broken Decision', ['status' => 'bogus', 'date' => '2026-01-03']);

        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory, '--check' => true])
            ->expectsOutputToContain('invalid status')
            ->assertExitCode(1);
    });

    it('fails --check on a supersede link to a missing ADR', function (): void {
        writeAdrFixture($this->adrDirectory, 3, 'Orphaned Decision', ['status' => 'superseded', 'date' => '2026-01-03', 'superseded_by' => 'ADR-9999']);

        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory, '--check' => true])
            ->expectsOutputToContain('superseded_by')
            ->assertExitCode(1);
    });

    it('fails --check when a required section heading is missing', function (): void {
        $path = $this->adrDirectory.'/0003-broken-decision.md';
        file_put_contents($path, "---\nstatus: accepted\ndate: 2026-01-03\n---\n\n# ADR-0003: Broken Decision\n\n## Context\n\n## Decision\n");

        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory, '--check' => true])
            ->expectsOutputToContain('missing required heading')
            ->assertExitCode(1);
    });

    it('fails --check on unknown frontmatter keys', function (): void {
        writeAdrFixture($this->adrDirectory, 3, 'Broken Decision', ['status' => 'accepted', 'date' => '2026-01-03', 'bogus_key' => 'x']);

        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory, '--check' => true])
            ->expectsOutputToContain('unknown frontmatter key')
            ->assertExitCode(1);
    });

    it('supersede updates frontmatter in both files and regenerates the index', function (): void {
        artisanCommand($this, 'adr:index', ['--directory' => $this->adrDirectory])->assertSuccessful();

        artisanCommand($this, 'adr:supersede', ['old' => '0001', 'new' => '0002', '--directory' => $this->adrDirectory])
            ->assertSuccessful();

        $first = (string) file_get_contents($this->adrDirectory.'/0001-first-decision.md');
        $second = (string) file_get_contents($this->adrDirectory.'/0002-second-decision.md');
        expect($first)->toContain('status: superseded')
            ->and($first)->toContain('superseded_by: ADR-0002')
            ->and($first)->toContain('body marker')
            ->and($second)->toContain('supersedes: [ADR-0001]')
            ->and((string) file_get_contents($this->adrDirectory.'/README.md'))->toContain('Superseded by ADR-0002');
    });

    it('quotes frontmatter scalars containing YAML delimiters', function (): void {
        $repository = new AdrRepository(new Filesystem, $this->adrDirectory);
        $renderValue = new ReflectionMethod($repository, 'renderValue');

        expect($renderValue->invoke($repository, 'a, b: c'))->toBe("'a, b: c'");
    });

    it('restores the old ADR when the second supersede write fails', function (): void {
        $original = (string) file_get_contents($this->adrDirectory.'/0001-first-decision.md');
        $files = new class extends Filesystem
        {
            public int $replaceCalls = 0;

            public function replace($path, $content, $mode = null): void
            {
                $this->replaceCalls++;
                throw_if($this->replaceCalls === 2, RuntimeException::class, 'disk unavailable');

                parent::replace($path, $content, $mode);
            }
        };

        $repository = new AdrRepository($files, $this->adrDirectory);

        expect(function () use ($repository): void {
            $repository->supersede(1, 2);
        })
            ->toThrow(RuntimeException::class, 'disk unavailable')
            ->and((string) file_get_contents($this->adrDirectory.'/0001-first-decision.md'))->toBe($original);
    });
});

/**
 * Write one ADR fixture file with YAML frontmatter and a recognizable body.
 *
 * @param array<string, mixed> $frontmatter
 */
function writeAdrFixture(string $directory, int $number, string $title, array $frontmatter): void
{
    $slug = strtolower(str_replace(' ', '-', $title));
    $padded = str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    $lines = ['---'];
    foreach ($frontmatter as $key => $value) {
        $rendered = is_array($value)
            ? '['.implode(', ', array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value)).']'
            : (is_scalar($value) ? (string) $value : '');
        $lines[] = $key.': '.$rendered;
    }
    $lines[] = '---';
    $lines[] = '';
    $lines[] = "# ADR-{$padded}: {$title}";
    $lines[] = '';
    $lines[] = '## Context';
    $lines[] = '';
    $lines[] = 'body marker';
    $lines[] = '';
    $lines[] = '## Decision';
    $lines[] = '';
    $lines[] = '## Consequences';
    file_put_contents($directory.'/'.$padded.'-'.$slug.'.md', implode("\n", $lines)."\n");
}
