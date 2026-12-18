<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the stored aggregate processing state.
     *
     * The generated-conversions flags and the queue's failed_jobs table
     * already carry this information, so the columns were duplicated state.
     */
    public function up(): void
    {
        if (! Schema::hasTable('media')) {
            return;
        }

        if (Schema::hasColumn('media', 'processing_status') && Schema::hasIndex('media', 'media_processing_status_index')) {
            Schema::table('media', function (Blueprint $table): void {
                $table->dropIndex('media_processing_status_index');
            });
        }

        $columns = array_values(array_filter(
            ['processing_status', 'processing_error', 'processed_at'],
            static fn (string $column): bool => Schema::hasColumn('media', $column),
        ));

        if ($columns !== []) {
            Schema::table('media', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }

    /**
     * Recreate the columns without their previous values.
     *
     * The dropped status values cannot be restored, so a rollback only
     * restores the schema.
     */
    public function down(): void
    {
        if (! Schema::hasTable('media')) {
            return;
        }

        $missing = array_values(array_filter(
            ['processing_status', 'processing_error', 'processed_at'],
            static fn (string $column): bool => ! Schema::hasColumn('media', $column),
        ));

        if ($missing !== []) {
            Schema::table('media', function (Blueprint $table) use ($missing): void {
                if (in_array('processing_status', $missing, true)) {
                    $table->string('processing_status')->default('processed');
                }

                if (in_array('processing_error', $missing, true)) {
                    $table->text('processing_error')->nullable();
                }

                if (in_array('processed_at', $missing, true)) {
                    $table->timestamp('processed_at')->nullable();
                }
            });
        }

        if (! Schema::hasIndex('media', 'media_processing_status_index')) {
            Schema::table('media', function (Blueprint $table): void {
                $table->index('processing_status', 'media_processing_status_index');
            });
        }
    }
};
