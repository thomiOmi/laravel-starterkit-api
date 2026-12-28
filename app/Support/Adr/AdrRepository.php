<?php

declare(strict_types=1);

namespace App\Support\Adr;

use DateTimeInterface;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Reads, validates, creates, and indexes Architecture Decision Records.
 *
 * The on-disk format is a YAML frontmatter block (status, date, optional
 * revised, supersedes, superseded_by, tags) followed by a Markdown body
 * whose required section spine is Context, Decision, Consequences.
 * Validation collects every problem instead of stopping at the first one,
 * so `adr:index --check` reports the full repair list in a single run.
 *
 * @phpstan-type AdrRecord array{id: int, number: string, file: string, title: string, status: string, date: string, revised: string|null, supersedes: list<string>, superseded_by: string|null, tags: list<string>, parse_error: string|null}
 */
final readonly class AdrRepository
{
    /** @var list<string> */
    public const array STATUSES = ['proposed', 'accepted', 'rejected', 'deprecated', 'superseded'];

    /** @var list<string> Canonical frontmatter key order. */
    private const array FRONTMATTER_KEYS = ['status', 'date', 'revised', 'supersedes', 'superseded_by', 'tags'];

    /** @var list<string> Required body headings, in order. */
    private const array REQUIRED_HEADINGS = ['Context', 'Decision', 'Consequences'];

    private const string INDEX_START = '<!-- adr-index:start -->';

    private const string INDEX_END = '<!-- adr-index:end -->';

    public function __construct(
        private Filesystem $files,
        private string $directory,
    ) {}

    /**
     * All ADR records in the directory, sorted by number.
     *
     * @return array<int, AdrRecord>
     */
    public function records(): array
    {
        $records = [];

        foreach ($this->files->glob($this->directory.'/*.md') as $path) {
            if (! is_string($path)) {
                continue;
            }

            // basename(), not Filesystem::name(): the latter strips the
            // extension, which would never match the filename pattern.
            $name = basename($path);

            if (preg_match('/^(\d{4})-(.+)\.md$/', $name, $matches) !== 1) {
                continue;
            }

            $records[] = $this->parseFile($path, (int) $matches[1]);
        }

        usort($records, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return $records;
    }

    /**
     * Validate every ADR plus cross-record supersede links.
     *
     * @return list<string> Human-readable problems, empty when valid.
     */
    public function validate(): array
    {
        $records = $this->records();
        $errors = [];
        $byReference = [];

        foreach ($records as $record) {
            if (isset($byReference[$record['number']])) {
                $errors[] = $record['file'].': duplicate ADR number '.$record['number'];
            }
            $byReference[$record['number']] = $record;
        }

        foreach ($records as $record) {
            $errors = [...$errors, ...$this->validateRecord($record, $byReference)];
        }

        return $errors;
    }

    /**
     * Render the index table section (including its markers).
     *
     * @param array<int, AdrRecord> $records
     */
    public function renderIndex(array $records): string
    {
        $lines = [
            self::INDEX_START,
            '| ID | Decision | Status | Date | Tags |',
            '| --- | --- | --- | --- | --- |',
        ];

        foreach ($records as $record) {
            $status = $record['status'] === 'superseded' && $record['superseded_by'] !== null
                ? 'Superseded by '.$record['superseded_by']
                : ucfirst((string) $record['status']);
            $tags = $record['tags'] === [] ? '-' : implode(', ', $record['tags']);
            $title = str_replace('|', '\|', (string) $record['title']);
            $lines[] = '| ['.$record['number'].']('.$record['file'].') | '.$title.' | '.$status.' | '.$record['date'].' | '.$tags.' |';
        }

        $lines[] = self::INDEX_END;

        return implode("\n", $lines);
    }

    /**
     * Whether the on-disk index section matches the generated one.
     *
     * @param array<int, AdrRecord> $records
     */
    public function indexIsFresh(array $records): bool
    {
        $current = $this->currentIndexSection();

        return $current !== null && $this->normalize($current) === $this->normalize($this->renderIndex($records));
    }

    /**
     * Replace the marked index section in the directory README.
     *
     * @param array<int, AdrRecord> $records
     */
    public function writeIndex(array $records): void
    {
        $readmePath = $this->directory.'/README.md';
        $content = $this->files->get($readmePath);
        $current = $this->currentIndexSection();

        throw_if($current === null, RuntimeException::class, "ADR index markers not found in {$readmePath}.");

        $updated = str_replace($this->normalize($current), $this->renderIndex($records), $this->normalize($content));
        $this->files->put($readmePath, $updated);
    }

    /**
     * Scaffold the next ADR from the directory template.
     *
     * @param list<string> $tags
     *
     * @return string Basename of the created file.
     */
    public function create(string $title, array $tags, string $status): string
    {
        throw_unless(trim($title) !== '', InvalidArgumentException::class, 'The ADR title must not be empty.');
        throw_unless(in_array($status, self::STATUSES, true) && $status !== 'superseded', InvalidArgumentException::class, "Invalid initial ADR status [{$status}].");
        foreach ($tags as $tag) {
            throw_unless(preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $tag) === 1, InvalidArgumentException::class, "Invalid ADR tag [{$tag}]: tags must be lowercase kebab-case.");
        }

        $templatePath = $this->directory.'/template.md';
        throw_unless($this->files->exists($templatePath), RuntimeException::class, "ADR template not found at {$templatePath}.");

        $ids = [];
        foreach ($this->files->glob($this->directory.'/*.md') as $path) {
            if (is_string($path) && preg_match('/^(\d{4})-/', basename($path), $idMatches) === 1) {
                $ids[] = (int) $idMatches[1];
            }
        }
        $number = str_pad((string) (($ids === [] ? 0 : max($ids)) + 1), 4, '0', STR_PAD_LEFT);
        $filename = $number.'-'.Str::slug($title).'.md';
        $path = $this->directory.'/'.$filename;

        throw_unless(! $this->files->exists($path), RuntimeException::class, "ADR file already exists: {$filename}.");

        $content = str_replace(
            ['{{ number }}', '{{ title }}', '{{ status }}', '{{ date }}', '{{ tags }}'],
            [$number, $title, $status, now()->format('Y-m-d'), implode(', ', $tags)],
            $this->files->get($templatePath),
        );
        $this->files->put($path, $content);

        return $filename;
    }

    /**
     * Mark one ADR as superseded by another, updating only frontmatter.
     *
     * Bodies are preserved byte-for-byte apart from line-ending
     * normalization: an accepted decision's text is history and must
     * never be rewritten by tooling.
     */
    public function supersede(int $oldId, int $newId): void
    {
        throw_unless($oldId !== $newId, InvalidArgumentException::class, 'An ADR cannot supersede itself.');

        $records = $this->records();
        $old = $this->findRecord($records, $oldId);
        $new = $this->findRecord($records, $newId);

        throw_unless($old['superseded_by'] === null, InvalidArgumentException::class, "ADR-{$old['number']} is already superseded by {$old['superseded_by']}.");

        $oldFrontmatter = $this->frontmatterForUpdate($old);
        $oldFrontmatter['status'] = 'superseded';
        $oldFrontmatter['superseded_by'] = 'ADR-'.$new['number'];
        $oldContent = $this->renderUpdatedFile($old, $oldFrontmatter);

        $newFrontmatter = $this->frontmatterForUpdate($new);
        $supersedes = $this->normalizeReferenceList($newFrontmatter['supersedes'] ?? []);
        $reference = 'ADR-'.$old['number'];
        $supersedes[] = $reference;
        $newFrontmatter['supersedes'] = array_values(array_unique($supersedes));
        $newContent = $this->renderUpdatedFile($new, $newFrontmatter);

        $oldPath = $this->directory.'/'.$old['file'];
        $originalOldContent = $this->normalize($this->files->get($oldPath));
        $oldWritten = false;

        try {
            $this->files->replace($oldPath, $oldContent);
            $oldWritten = true;
            $this->files->replace($this->directory.'/'.$new['file'], $newContent);
        } catch (Throwable $throwable) {
            if ($oldWritten) {
                $this->files->replace($oldPath, $originalOldContent);
            }

            throw $throwable;
        }
    }

    /**
     * Parse one ADR file into a record.
     *
     * @return AdrRecord
     */
    private function parseFile(string $path, int $id): array
    {
        $name = basename($path);
        $content = $this->normalize($this->files->get($path));
        [$frontmatter, $body, $parseError] = $this->splitFrontmatter($content);

        $title = '';
        if (preg_match('/^#\s+(.+)$/m', $body, $headingMatches) === 1) {
            $title = trim((string) preg_replace('/^ADR-\d{4}:\s*/', '', trim($headingMatches[1])));
        }

        return [
            'id'            => $id,
            'number'        => str_pad((string) $id, 4, '0', STR_PAD_LEFT),
            'file'          => $name,
            'title'         => $title,
            'status'        => is_string($frontmatter['status'] ?? null) ? strtolower(trim($frontmatter['status'])) : '',
            'date'          => $this->normalizeDate($frontmatter['date'] ?? null),
            'revised'       => ($frontmatter['revised'] ?? null) === null ? null : $this->normalizeDate($frontmatter['revised']),
            'supersedes'    => $this->normalizeReferenceList($frontmatter['supersedes'] ?? []),
            'superseded_by' => $this->normalizeReference($frontmatter['superseded_by'] ?? null),
            'tags'          => $this->normalizeStringList($frontmatter['tags'] ?? []),
            'parse_error'   => $parseError,
        ];
    }

    /**
     * Validate one parsed record against the schema and its peers.
     *
     * @param AdrRecord                $record
     * @param array<string, AdrRecord> $byReference
     *
     * @return list<string>
     */
    private function validateRecord(array $record, array $byReference): array
    {
        $file = $record['file'];
        $errors = [];

        if ($record['parse_error'] !== null) {
            return [$file.': '.$record['parse_error']];
        }

        [$frontmatter] = $this->splitFrontmatter($this->normalize($this->files->get($this->directory.'/'.$file)));

        foreach (array_keys($frontmatter) as $key) {
            if (! in_array($key, self::FRONTMATTER_KEYS, true)) {
                $errors[] = "{$file}: unknown frontmatter key [{$key}]";
            }
        }

        if (! in_array($record['status'], self::STATUSES, true)) {
            $errors[] = $file.": invalid status [{$record['status']}]";
        }

        if (! $this->isValidDate($record['date'])) {
            $errors[] = $file.": invalid date [{$record['date']}]";
        }

        if ($record['revised'] !== null && ! $this->isValidDate($record['revised'])) {
            $errors[] = $file.": invalid revised date [{$record['revised']}]";
        }

        foreach ($record['tags'] as $tag) {
            if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $tag) !== 1) {
                $errors[] = $file.": invalid tag [{$tag}]";
            }
        }

        $content = $this->normalize($this->files->get($this->directory.'/'.$file));
        $expectedPrefix = '# ADR-'.$record['number'].':';
        if (! str_contains($content, "\n".$expectedPrefix.' ') && ! str_starts_with($content, $expectedPrefix.' ')) {
            $errors[] = $file.": title heading must start with [{$expectedPrefix}]";
        }

        $errors = [...$errors, ...$this->validateHeadings($file, $content)];

        if ($record['status'] === 'superseded' && $record['superseded_by'] === null) {
            $errors[] = $file.': status superseded requires superseded_by';
        }

        if ($record['status'] !== 'superseded' && $record['superseded_by'] !== null) {
            $errors[] = $file.': superseded_by set but status is not superseded';
        }

        if ($record['superseded_by'] !== null) {
            $target = $byReference[str_replace('ADR-', '', $record['superseded_by'])] ?? null;
            if ($target === null) {
                $errors[] = $file.": superseded_by [{$record['superseded_by']}] does not exist";
            } elseif (! in_array('ADR-'.$record['number'], $target['supersedes'], true)) {
                $errors[] = $file.": {$record['superseded_by']} does not list this ADR in its supersedes";
            }
        }

        foreach ($record['supersedes'] as $reference) {
            $target = $byReference[str_replace('ADR-', '', $reference)] ?? null;
            if ($target === null) {
                $errors[] = $file.": supersedes [{$reference}] does not exist";
            } elseif ($target['superseded_by'] !== 'ADR-'.$record['number']) {
                $errors[] = $file.": {$reference} does not point back via superseded_by";
            }
        }

        return $errors;
    }

    /**
     * Require the Context/Decision/Consequences spine, in order.
     *
     * Legacy headings with suffixes (for example "Decision (original)")
     * satisfy the requirement so historical bodies never need rewriting;
     * additional headings are allowed anywhere.
     *
     * @return list<string>
     */
    private function validateHeadings(string $file, string $content): array
    {
        $positions = [];

        foreach (self::REQUIRED_HEADINGS as $heading) {
            if (preg_match('/^## '.$heading.'\b/m', $content, $matches, PREG_OFFSET_CAPTURE) === 1) {
                $positions[] = $matches[0][1];
            } else {
                return ["{$file}: missing required heading ## {$heading}"];
            }
        }

        $sorted = $positions;
        sort($sorted);

        return $positions === $sorted ? [] : ["{$file}: required headings must appear in order (Context, Decision, Consequences)"];
    }

    /**
     * Split frontmatter from body.
     *
     * @return array{0: array<string, mixed>, 1: string, 2: string|null}
     */
    private function splitFrontmatter(string $content): array
    {
        $lines = explode("\n", $content);

        if ($lines[0] !== '---') {
            return [[], $content, 'missing frontmatter block'];
        }

        foreach ($lines as $index => $line) {
            if ($index === 0) {
                continue;
            }

            if ($line === '---') {
                $yaml = implode("\n", array_slice($lines, 1, $index - 1));
                $body = implode("\n", array_slice($lines, $index + 1));

                try {
                    $parsed = Yaml::parse($yaml);
                } catch (Throwable) {
                    return [[], $body, 'invalid frontmatter YAML'];
                }

                if (! is_array($parsed)) {
                    return [[], $body, 'frontmatter must be a mapping'];
                }

                $normalized = [];
                foreach ($parsed as $key => $value) {
                    if (! is_string($key)) {
                        return [[], $body, 'frontmatter keys must be strings'];
                    }
                    $normalized[$key] = $value;
                }

                return [$normalized, $body, null];
            }
        }

        return [[], $content, 'unterminated frontmatter block'];
    }

    /**
     * Current index section from the directory README, or null if absent.
     */
    private function currentIndexSection(): ?string
    {
        $readmePath = $this->directory.'/README.md';

        if (! $this->files->exists($readmePath)) {
            return null;
        }

        $content = $this->normalize($this->files->get($readmePath));

        return preg_match('/<!-- adr-index:start -->.*?<!-- adr-index:end -->/s', $content, $matches) === 1
            ? $matches[0]
            : null;
    }

    /**
     * Parsed frontmatter of a record, for supersede rewrites.
     *
     * @param AdrRecord $record
     *
     * @return array<string, mixed>
     */
    private function frontmatterForUpdate(array $record): array
    {
        [$frontmatter, , $parseError] = $this->splitFrontmatter($this->normalize($this->files->get($this->directory.'/'.$record['file'])));
        throw_unless($parseError === null, RuntimeException::class, "{$record['file']}: {$parseError}");

        // Normalize date-like values to plain strings before rewriting so
        // the rendered YAML stays a stable YYYY-MM-DD text form.
        foreach (['date', 'revised'] as $dateKey) {
            if (isset($frontmatter[$dateKey])) {
                $frontmatter[$dateKey] = $this->normalizeDate($frontmatter[$dateKey]);
            }
        }

        return $frontmatter;
    }

    /**
     * Render a record file with only its frontmatter block replaced.
     *
     * @param AdrRecord            $record
     * @param array<string, mixed> $frontmatter
     */
    private function renderUpdatedFile(array $record, array $frontmatter): string
    {
        $path = $this->directory.'/'.$record['file'];
        [, $body] = $this->splitFrontmatter($this->normalize($this->files->get($path)));

        return "---\n".$this->renderFrontmatter($frontmatter)."\n---\n".$body;
    }

    /**
     * Render frontmatter in canonical key order.
     *
     * @param array<string, mixed> $frontmatter
     */
    private function renderFrontmatter(array $frontmatter): string
    {
        $ordered = [];

        foreach (self::FRONTMATTER_KEYS as $key) {
            if (array_key_exists($key, $frontmatter)) {
                $ordered[$key] = $frontmatter[$key];
                unset($frontmatter[$key]);
            }
        }

        $lines = [];
        foreach ([...$ordered, ...$frontmatter] as $key => $value) {
            $lines[] = $key.': '.$this->renderValue($value);
        }

        return implode("\n", $lines);
    }

    private function renderValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_array($value)) {
            return '['.implode(', ', array_map($this->renderValue(...), $value)).']';
        }

        return is_scalar($value) ? trim(Yaml::dump($value)) : '';
    }

    /**
     * @param array<int, AdrRecord> $records
     *
     * @return AdrRecord
     */
    private function findRecord(array $records, int $id): array
    {
        foreach ($records as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }

        throw new InvalidArgumentException('ADR-'.str_pad((string) $id, 4, '0', STR_PAD_LEFT).' not found.');
    }

    private function normalizeDate(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // Symfony YAML parses unquoted dates into Unix timestamps.
        if (is_int($value)) {
            return gmdate('Y-m-d', $value);
        }

        return is_string($value) ? trim($value) : '';
    }

    private function isValidDate(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function normalizeReference(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return 'ADR-'.str_pad((string) $value, 4, '0', STR_PAD_LEFT);
        }

        if (is_string($value) && preg_match('/^(?:ADR-)?(\d{1,4})$/i', trim($value), $matches) === 1) {
            return 'ADR-'.str_pad($matches[1], 4, '0', STR_PAD_LEFT);
        }

        return is_string($value) ? trim($value) : null;
    }

    /**
     * @return list<string>
     */
    private function normalizeReferenceList(mixed $value): array
    {
        return array_values(array_filter(array_map(
            $this->normalizeReference(...),
            $this->normalizeList($value),
        )));
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $value): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '',
            $this->normalizeList($value),
        ), static fn (string $item): bool => $item !== ''));
    }

    /**
     * @return list<mixed>
     */
    private function normalizeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        return $value === null || $value === '' ? [] : [$value];
    }

    private function normalize(string $content): string
    {
        return str_replace("\r\n", "\n", $content);
    }
}
