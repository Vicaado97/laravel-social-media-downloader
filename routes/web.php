<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\DownloadController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\OperationsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileSettingsController;
use App\Http\Controllers\TelegramAdminController;
use App\Http\Middleware\BrowserClient;
use App\Http\Middleware\OperatorSession;
use App\Media\Platforms;
use App\Models\ProfileSetting;
use App\Telegram\Bot;
use Illuminate\Support\Facades\Route;

Route::get('brand/{id}', [OperationsController::class, 'logo'])->whereUuid('id');

Route::get('/', function (Platforms $platforms, Bot $bot) {
    $sources = $platforms->listing();

    return response()->view('home', [
        'profilesEnabled' => ProfileSetting::where('web', true)->exists(),
        'sources' => $sources, 'botUrl' => $bot->publicLink(),
    ])->header('Cache-Control', 'private, no-store');
})->name('home');

Route::prefix('web')->middleware(['throttle:120,1', BrowserClient::class])->group(function () {
    Route::get('history', [LibraryController::class, 'history'])->middleware('throttle:60,1,media-history');
    Route::get('previews/{id}/{position}', [LibraryController::class, 'preview'])->whereUuid('id')->whereNumber('position')->middleware('throttle:30,1,media-preview');
    Route::post('profiles/browse', [LibraryController::class, 'browse'])->middleware('throttle:12,1,browse-profile');
    Route::post('profiles', [ProfileController::class, 'store'])->middleware('throttle:3,1,profile-start');
    Route::get('profiles/{id}', [ProfileController::class, 'show'])->whereUuid('id')->middleware('throttle:90,1,profile-status');
    Route::delete('profiles/{id}', [ProfileController::class, 'destroy'])->whereUuid('id')->middleware('throttle:20,1,profile-delete');
    Route::post('resolve', [MediaController::class, 'resolve'])->middleware('throttle:web-resolve');
    Route::post('downloads', [DownloadController::class, 'store'])->middleware('throttle:web-download');
    Route::post('downloads/{id}/retry', [DownloadController::class, 'retry'])->whereUuid('id')->middleware('throttle:6,1,job-retry');
    Route::get('downloads/{id}', [DownloadController::class, 'show'])->whereUuid('id');
    Route::delete('downloads/{id}', [DownloadController::class, 'destroy'])->whereUuid('id');
});

Route::prefix('admin')->name('admin.')->group(function () {
    Route::view('login', 'login')->name('login');
    Route::post('login', [AdminController::class, 'login'])->middleware('throttle:admin-login');
    Route::middleware(OperatorSession::class)->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('overview');
        Route::get('system', [OperationsController::class, 'index'])->name('system');
        Route::post('system', [OperationsController::class, 'save'])->middleware('throttle:12,1,system-settings');
        Route::get('operations', [OperationsController::class, 'metrics'])->middleware('throttle:30,1,system-metrics');
        Route::post('operations/retry/{id}', [OperationsController::class, 'retry'])->whereUuid('id')->middleware('throttle:12,1,system-retry');
        Route::post('operations/cleanup', [OperationsController::class, 'cleanup'])->middleware('throttle:2,1,system-cleanup');
        Route::get('stats', [AdminController::class, 'stats'])->middleware('throttle:30,1,admin-stats');
        Route::get('telegram/{section?}', [TelegramAdminController::class, 'index'])
            ->whereIn('section', ['settings', 'platforms', 'users'])->name('telegram');
        Route::post('telegram/connection', [TelegramAdminController::class, 'connection'])->middleware('throttle:6,1,telegram-connect');
        Route::post('telegram/settings', [TelegramAdminController::class, 'update'])->middleware('throttle:90,1,telegram-edit');
        Route::post('telegram/users/{id}', [TelegramAdminController::class, 'member'])->whereNumber('id')->middleware('throttle:90,1,telegram-edit');
        Route::get('profiles', [ProfileSettingsController::class, 'edit'])->name('profiles');
        Route::post('profiles', [ProfileSettingsController::class, 'save'])->middleware('throttle:10,1,profile-settings');
        Route::post('logout', [AdminController::class, 'logout'])->name('logout');
    });
});
