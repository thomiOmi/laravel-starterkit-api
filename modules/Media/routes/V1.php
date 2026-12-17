<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Support\Facades\Route;
use Modules\Media\Http\Controllers\V1\MediaDeleteController;
use Modules\Media\Http\Controllers\V1\MediaFileController;
use Modules\Media\Http\Controllers\V1\MediaListController;
use Modules\Media\Http\Controllers\V1\MediaModifierController;
use Modules\Media\Http\Controllers\V1\MediaShowController;
use Modules\Media\Http\Controllers\V1\MediaUpdateController;
use Modules\Media\Http\Controllers\V1\MediaUploadController;

// Public streaming endpoint: the signature is the credential. Signed URLs
// are minted via Media::signedUrl() (also via show ?expires=).
Route::prefix('media')->middleware(['signed', 'throttle:api'])->group(function (): void {
    Route::get('/{media}/file', MediaFileController::class)->name('file');
    Route::get('/{media}/file/{conversion}', MediaFileController::class)->name('file.conversion')->where('conversion', '[A-Za-z0-9_.-]+');
})->whereUlid(['media']);

// Intentionally no 'verified' middleware: users may manage their own
// uploads (e.g. avatars) before confirming their email address.
Route::prefix('media')->middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function (): void {
    Route::post('/', MediaUploadController::class)
        ->middleware(['permission:'.PermissionEnum::MediaCreate->value, 'throttle:media-upload'])
        ->name('upload');

    Route::get('/', MediaListController::class)->name('index');

    Route::get('/{media}', MediaShowController::class)->name('show');
    Route::get('/{media}/s/{modifiers}', MediaModifierController::class)
        ->middleware('throttle:media-modifier')
        ->name('modifier')->where('modifiers', '.*');
    Route::patch('/{media}', MediaUpdateController::class)->name('update');
    Route::delete('/{media}', MediaDeleteController::class)->name('delete');
})->whereUlid(['media']);
