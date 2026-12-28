<?php

use App\Http\Controllers\DownloadController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TelegramController;
use App\Http\Middleware\CountTransfer;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('platforms', [MediaController::class, 'platforms'])->middleware('throttle:browse');
        Route::get('history', [LibraryController::class, 'history'])->middleware('throttle:60,1,media-history');
        Route::get('previews/{id}/{position}', [LibraryController::class, 'preview'])->whereUuid('id')->whereNumber('position')->middleware('throttle:30,1,media-preview');
        Route::post('profiles/browse', [LibraryController::class, 'browse'])->middleware('throttle:12,1,browse-profile');
        Route::post('profiles', [ProfileController::class, 'store'])->middleware('throttle:3,1,profile-start');
        Route::get('profiles/{id}', [ProfileController::class, 'show'])->whereUuid('id')->middleware('throttle:90,1,profile-status');
        Route::delete('profiles/{id}', [ProfileController::class, 'destroy'])->whereUuid('id')->middleware('throttle:20,1,profile-delete');
        Route::post('resolve', [MediaController::class, 'resolve'])->middleware('throttle:resolve');
        Route::post('downloads', [DownloadController::class, 'store'])->middleware('throttle:download');
        Route::post('downloads/{id}/retry', [DownloadController::class, 'retry'])->whereUuid('id')->middleware('throttle:6,1,job-retry');
        Route::get('downloads/{id}', [DownloadController::class, 'show'])->whereUuid('id')->middleware('throttle:browse');
        Route::delete('downloads/{id}', [DownloadController::class, 'destroy'])->whereUuid('id')->middleware('throttle:browse');
    });

    Route::get('downloads/{id}/file', [DownloadController::class, 'file'])
        ->whereUuid('id')->middleware(['signed:relative', 'throttle:120,1', CountTransfer::class])->name('media.file');
});

Route::post('telegram/webhook', TelegramController::class)->name('telegram.webhook');
