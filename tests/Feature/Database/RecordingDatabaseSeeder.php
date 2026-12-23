<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Database\Seeders\DatabaseSeeder;

final class RecordingDatabaseSeeder extends DatabaseSeeder
{
    /** @var list<string> */
    public static array $calls = [];

    /**
     * @param array<int, string>|string $class
     * @param array<string, mixed>      $parameters
     */
    public function call($class, $silent = false, array $parameters = []): static
    {
        foreach (is_array($class) ? $class : [$class] as $one) {
            self::$calls[] = $one;
        }

        return $this;
    }
}
