<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Morph aliases by class name.
     *
     * Kept literal on purpose: a migration must not depend on the
     * application's morph map, which can change later.
     *
     * @var array<string, string>
     */
    private const array ALIASES = [
        'Modules\\IAM\\Models\\User' => 'user',
    ];

    /**
     * Polymorphic columns per table.
     *
     * @var array<string, list<string>>
     */
    private const array COLUMNS = [
        'media'                  => ['model_type', 'uploaded_by_type'],
        'personal_access_tokens' => ['tokenable_type'],
        'model_has_roles'        => ['model_type'],
        'model_has_permissions'  => ['model_type'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->rewrite(self::ALIASES);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->rewrite(array_flip(self::ALIASES));
    }

    /**
     * Replace stored morph types using the given old to new map.
     *
     * @param array<string, string> $map Stored value to its replacement.
     */
    private function rewrite(array $map): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                foreach ($map as $from => $to) {
                    DB::table($table)->where($column, $from)->update([$column => $to]);
                }
            }
        }
    }
};
