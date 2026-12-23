<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Laravel\Prompts\Prompt;
use Modules\IAM\Database\Seeders\IAMSeeder;

final class InteractiveIamSeeder extends IAMSeeder
{
    public function run(): void
    {
        // Force the console prompt fallbacks so the tests drive the prompts
        // through expectsQuestion regardless of the platform or terminal.
        Prompt::fallbackWhen(true);

        parent::run();
    }

    protected function hasTerminal(): bool
    {
        return true;
    }
}
