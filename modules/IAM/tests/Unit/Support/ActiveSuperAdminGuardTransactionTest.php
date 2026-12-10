<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\IAM\Support\ActiveSuperAdminGuard;

it('requires a database transaction', function (): void {
    expect(DB::transactionLevel())->toBe(0)
        ->and(fn () => ActiveSuperAdminGuard::assertRemaining(['01j0000000000000000000000']))->toThrow(LogicException::class, 'ActiveSuperAdminGuard must be called inside a database transaction.');
});
