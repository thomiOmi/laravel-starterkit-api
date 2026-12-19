<?php

declare(strict_types=1);

use Modules\Media\Enums\MediaType;
use Modules\Media\Support\Detection\FileTypeRegistry;

covers(FileTypeRegistry::class);

it('keeps the blocked mime list unique and non-empty', function (): void {
    expect(FileTypeRegistry::BLOCKED_MIMES)->not->toBeEmpty()
        ->and(FileTypeRegistry::BLOCKED_MIMES)->toBe(array_values(array_unique(FileTypeRegistry::BLOCKED_MIMES)))
        ->and(FileTypeRegistry::BLOCKED_MIMES)->toContain('image/svg+xml')
        ->and(FileTypeRegistry::BLOCKED_MIMES)->toContain('text/html')
        ->and(FileTypeRegistry::BLOCKED_MIMES)->toContain('application/xml')
        ->and(FileTypeRegistry::BLOCKED_MIMES)->toContain('text/xml');
});

it('never classifies a blocked mime as a document', function (): void {
    expect(array_intersect(FileTypeRegistry::BLOCKED_MIMES, FileTypeRegistry::DOCUMENT_MIMES))->toBeEmpty();
});

it('classifies every document mime as Document', function (): void {
    expect(FileTypeRegistry::DOCUMENT_MIMES)->not->toBeEmpty();

    foreach (FileTypeRegistry::DOCUMENT_MIMES as $mime) {
        expect(MediaType::fromMime($mime))->toBe(MediaType::Document);
    }
});

it('keeps extension aliases normalized and never pointing at blocked mimes', function (): void {
    foreach (FileTypeRegistry::EXTENSION_MIME_ALIASES as $extension => $mimes) {
        expect($extension)->toBe(strtolower(ltrim($extension, '.')))
            ->and($mimes)->not->toBeEmpty();

        foreach ($mimes as $mime) {
            expect($mime)->toBe(strtolower($mime))
                ->and(FileTypeRegistry::BLOCKED_MIMES)->not->toContain($mime);
        }
    }
});

it('keeps disallowed extensions normalized and unique', function (): void {
    $extensions = FileTypeRegistry::DEFAULT_DISALLOWED_EXTENSIONS;

    expect($extensions)->not->toBeEmpty()
        ->and($extensions)->toBe(array_values(array_unique($extensions)));

    foreach ($extensions as $extension) {
        expect($extension)->toBe(strtolower(ltrim($extension, '.')));
    }
});
