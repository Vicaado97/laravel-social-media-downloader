<?php

use App\Http\Controllers\MediaController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('platforms', [MediaController::class, 'platforms'])->middleware('throttle:browse');
        Route::post('resolve', [MediaController::class, 'resolve'])->middleware('throttle:resolve');
    });
});
