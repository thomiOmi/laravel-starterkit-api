<?php

declare(strict_types=1);

use Modules\Media\Enums\MediaVisibility;
use Pest\Expectation;

covers(MediaVisibility::class);

describe('MediaVisibility', function (): void {
    it('has the public visibility', fn (): Expectation => expect(MediaVisibility::Public->value)->toBe('public'));
    it('has the private visibility', fn (): Expectation => expect(MediaVisibility::Private->value)->toBe('private'));

    describe('label', function (): void {
        it('returns the English label by default', function (): void {
            expect(MediaVisibility::Public->label())->toBe('Public')
                ->and(MediaVisibility::Private->label())->toBe('Private');
        });

        it('returns the Indonesian label in the id locale', function (): void {
            app()->setLocale('id');

            expect(MediaVisibility::Public->label())->toBe('Publik')
                ->and(MediaVisibility::Private->label())->toBe('Pribadi');
        });
    });
});
