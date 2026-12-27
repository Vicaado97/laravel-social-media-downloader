<?php

use App\Media\MediaError;
use App\Media\Originals;
use App\Media\Platforms;
use App\Media\Providers\Cobalt;
use App\Models\Download;
use App\Models\Resolution;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

Artisan::command('media:setup', function () {
    if (! config('app.key')) {
        if (! app()->environment('local')) {
            $this->error('Set APP_KEY before running setup outside local development.');

            return 1;
        }
        $this->call('key:generate');
    }

    return $this->call('migrate');
})->purpose('Initialize the local application without rotating an existing key');

Artisan::command('media:token {client} {--revoke : Remove all tokens for this client}', function () {
    $name = $this->argument('client');
    if (! preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $name)) {
        $this->error('Use letters, digits, dots, hyphens or underscores for the client.');

        return 1;
    }
    if ($this->option('revoke')) {
        $user = User::whereName($name)->firstOrFail();
        $this->info('Revoked '.$user->tokens()->delete().' tokens.');

        return 0;
    }
    $user = User::firstOrCreate(['name' => $name]);
    $this->line($user->createToken('media')->plainTextToken);
})->purpose('Issue a Sanctum bearer token or revoke the client’s tokens');

Schedule::command('media:prune')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('media:original {client} {url} {files?*} {--confirm-clean} {--remove}', function (
    Platforms $platforms, Originals $originals
) {
    $user = User::whereName($this->argument('client'))->firstOrFail();
    try {
        $source = $platforms->parse($this->argument('url'));
        if ($this->option('remove')) {
            $originals->remove($user, $source);
            $this->info('Removed originals. Existing exports expire separately.');
        } elseif ($this->option('confirm-clean')) {
            $originals->register($user, $source, $this->argument('files'));
            $this->info('Registered the client’s watermark-free originals.');
        } else {
            $this->error('Use --confirm-clean only for authorized files you verified are watermark-free.');

            return 1;
        }
    } catch (MediaError $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Associate authorized originals with a post, or remove them');

Artisan::command('media:prune', function () {
    $disk = Storage::disk('local');
    $count = 0;
    foreach (Download::where('expires_at', '<=', now())->lazyById(100) as $download) {
        if ($disk->exists($download->directory()) && ! $disk->deleteDirectory($download->directory())) {
            $this->warn('Could not remove a download directory.');

            continue;
        }
        $download->delete();
        $count++;
    }
    foreach ($disk->directories('downloads') as $dir) {
        if (Str::isUuid(basename($dir)) && ! Download::whereKey(basename($dir))->exists()) {
            $disk->deleteDirectory($dir);
        }
    }
    $expired = Resolution::where('expires_at', '<=', now())->delete();
    $this->info("Removed $count downloads and $expired resolutions.");
})->purpose('Remove expired and orphaned files and expired resolutions');

Artisan::command('media:doctor', function (Cobalt $cobalt) {
    $ok = true;
    $checks = [
        'APP_KEY' => (bool) config('app.key'),
        'Tables' => Schema::hasTable('downloads') && Schema::hasTable('personal_access_tokens'),
        'Storage' => is_writable(storage_path('app/private')),
        'ZIP' => class_exists(ZipArchive::class),
        'FFprobe' => (new Process([config('media.ffprobe'), '-version']))->setTimeout(8)->run() === 0,
    ];
    foreach ($checks as $label => $passes) {
        $ok = $ok && $passes;
        $this->line($label.' '.($passes ? 'OK' : 'FAILED'));
    }
    $this->line('Queue '.config('queue.default'));
    if (config('media.cobalt_url')) {
        try {
            $meta = $cobalt->check();
            $this->line('Cobalt '.$meta['version'].' — '.implode(', ', $meta['services'] ?? []));
            if (rtrim($meta['url'] ?? '', '/') !== config('media.cobalt_url')) {
                $this->error('Cobalt API_URL must match COBALT_URL.');
                $ok = false;
            }
        } catch (MediaError $e) {
            $this->error('Cobalt '.$e->reason.' — check the service and its origin.');
            $ok = false;
        }
    } else {
        $this->line('Cobalt disabled');
    }

    return $ok ? 0 : 1;
})->purpose('Check runtime, database, storage and Cobalt');
