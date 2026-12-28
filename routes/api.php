<?php

use App\Http\Controllers\DownloadController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TelegramController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('platforms', [MediaController::class, 'platforms'])->middleware('throttle:browse');
        Route::post('profiles', [ProfileController::class, 'store'])->middleware('throttle:3,1,profile-start');
        Route::get('profiles/{id}', [ProfileController::class, 'show'])->whereUuid('id')->middleware('throttle:90,1,profile-status');
        Route::delete('profiles/{id}', [ProfileController::class, 'destroy'])->whereUuid('id')->middleware('throttle:20,1,profile-delete');
        Route::post('resolve', [MediaController::class, 'resolve'])->middleware('throttle:resolve');
        Route::post('downloads', [DownloadController::class, 'store'])->middleware('throttle:download');
        Route::get('downloads/{id}', [DownloadController::class, 'show'])->whereUuid('id')->middleware('throttle:browse');
        Route::delete('downloads/{id}', [DownloadController::class, 'destroy'])->whereUuid('id')->middleware('throttle:browse');
    });

    Route::get('downloads/{id}/file', [DownloadController::class, 'file'])
        ->whereUuid('id')->middleware(['signed:relative', 'throttle:60,1'])->name('media.file');
});

Route::post('telegram/webhook', TelegramController::class)->name('telegram.webhook');
