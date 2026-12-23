<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Testing conventions
|--------------------------------------------------------------------------
|
| Unit tests (root and per-module) isolate pure logic: no database
| traits or model persistence. Reading config and container services
| is allowed. Database-backed behaviour belongs to a Feature suite,
| where RefreshDatabase is applied automatically.
|
*/

it('unit tests do not use the database', function (): void {
    $violations = [];

    $unitDirs = array_merge(
        glob(base_path('modules/*/tests/Unit'), GLOB_ONLYDIR) ?: [],
        [base_path('tests/Unit')],
    );

    foreach ($unitDirs as $unitDir) {
        if (! is_dir($unitDir)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($unitDir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $content = (string) file_get_contents($file->getPathname());

            if (str_contains($content, 'RefreshDatabase') || str_contains($content, 'DatabaseTransactions')) {
                $path = str_replace('\\', '/', $file->getPathname());

                $violations[] = str_replace([base_path('modules/'), base_path().'/'], '', $path);
            }
        }
    }

    expect($violations)->toBeEmpty(
        sprintf(
            'The following unit tests use database traits and must move to a Feature suite: %s.',
            implode(', ', $violations),
        ),
    );
});

// phpunit.xml only runs *Test.php files, so a file that holds tests under
// another name never runs. Support files are the explicit exceptions below.
it('test files have the Test suffix', function (): void {
    $supportNames = ['Pest.php', 'Helpers.php', 'Expectations.php', 'TestCase.php'];

    $directories = [
        base_path('tests'),
        ...glob(base_path('modules/*/tests'), GLOB_ONLYDIR) ?: [],
    ];

    $root = str_replace('\\', '/', base_path()).'/';
    $violations = [];

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());
            $relative = str_replace($root, '', $path);
            $name = $file->getBasename();

            if (str_ends_with($name, 'Test.php')
                || in_array($name, $supportNames, true)
                || str_contains($path, '/Datasets/')
                || str_contains($path, '/Support/')
                || preg_match('/(Fake|Stub|Spy|Seeder)\.php$/', $name) === 1) {
                continue;
            }

            $violations[] = $relative;
        }
    }

    expect($violations)->toBeEmpty(implode(', ', $violations));
});

// Pest accepts both it() and test(), but the kit convention is it() only
// (.ai/rules/tests.md). The tokenizer ignores comments and strings, so a
// docblock that mentions test( does not count.
it('does not use bare test() calls', function (): void {
    $directories = [
        base_path('tests'),
        ...glob(base_path('modules/*/tests'), GLOB_ONLYDIR) ?: [],
    ];

    $root = str_replace('\\', '/', base_path()).'/';
    $violations = [];

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $significant = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                static fn (mixed $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));

            foreach ($significant as $index => $token) {
                if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'test') {
                    continue;
                }

                if (($significant[$index + 1] ?? null) !== '(') {
                    continue;
                }

                $previous = $significant[$index - 1] ?? null;

                if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                    continue;
                }

                $path = str_replace('\\', '/', $file->getPathname());

                $violations[] = str_replace($root, '', $path).':'.$token[2];
            }
        }
    }

    expect($violations)->toBeEmpty(implode(', ', $violations));
});
