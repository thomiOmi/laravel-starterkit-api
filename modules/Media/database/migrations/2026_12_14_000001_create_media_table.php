<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table): void {
            // Identity and owning model.
            $table->ulid('id')->primary();
            $table->nullableUlidMorphs('model');
            $table->nullableUlidMorphs('uploaded_by');

            // File descriptors of the stored original.
            $table->string('collection_name')->default('default');
            $table->string('name');
            $table->string('file_name');
            $table->string('disk');
            $table->string('conversions_disk')->nullable();
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->string('sha256', 64)->nullable();

            // Access policy and audit information.
            $table->string('visibility')->default('private');
            $table->string('original_name')->nullable();

            // Application and engine payloads.
            $table->json('manipulations')->nullable();
            $table->json('custom_properties')->nullable();
            $table->json('generated_conversions')->nullable();
            $table->json('responsive_images')->nullable();
            $table->json('metadata')->nullable();

            // Processing state.
            $table->string('processing_status')->default('processed');
            $table->text('processing_error')->nullable();
            $table->timestamp('processed_at')->nullable();

            // Ordering within the owning collection.
            $table->unsignedInteger('order_column')->default(0);

            $table->timestamps();

            $table->index(['model_type', 'model_id', 'collection_name'], 'media_model_collection_index');
            $table->index('processing_status', 'media_processing_status_index');
            $table->index('order_column', 'media_order_column_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media');
    }
};
