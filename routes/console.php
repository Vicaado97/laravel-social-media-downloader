<?php

use App\Media\Activity;
use App\Media\MediaError;
use App\Media\Originals;
use App\Media\Platforms;
use App\Media\Providers\Cobalt;
use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\Resolution;
use App\Models\User;
use App\Telegram\Bot;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
    Cache::put('monitor:schedule', now()->timestamp, 720);
    DB::table('telegram_changes')->where('created_at', '<', now()->subDays(90))->delete();
    DB::table('media_activity')->where('created_at', '<', now()->subDays(30))->delete();
    User::where(fn ($q) => $q->where('name', 'like', 'web:%')->orWhere('name', 'like', 'telegram:%'))
        ->where('updated_at', '<', now()->subDay())
        ->whereNotIn('id', ProfileExport::select('user_id'))->whereNotIn('id', Download::select('user_id'))->whereNotIn('id', Resolution::select('user_id'))->delete();
    ProfileExport::where('expires_at', '<=', now())->delete();
    $count = 0;
    foreach (Download::where('expires_at', '<=', now())->lazyById(100) as $download) {
        if ($disk->exists($download->directory()) && ! $disk->deleteDirectory($download->directory())) {
            $this->warn('Could not remove a download directory.');

            continue;
        }
        if (in_array($download->status, ['queued', 'processing'], true)) {
            Activity::change($download->id, ['status' => 'expired']);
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
        'Tables' => Schema::hasTable('downloads') && Schema::hasTable('personal_access_tokens')
            && Schema::hasTable('operators') && Schema::hasTable('media_activity') && Schema::hasTable('service_settings') && Schema::hasColumn('downloads', 'reserved'),
        'Persistent web sessions' => ! in_array(config('session.driver'), [null, 'array'], true),
        'Storage' => is_writable(storage_path('app/private')),
        'HTML parsing' => class_exists(DOMDocument::class),
        'ZIP' => class_exists(ZipArchive::class),
        'FFmpeg' => (new Process([config('media.ffmpeg'), '-version']))->setTimeout(8)->run() === 0,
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

Artisan::command('admin:create {email} {--reset : Replace the password for an existing operator}', function () {
    $email = strtolower(trim($this->argument('email')));
    if (strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Enter a valid email address.');

        return 1;
    }
    $operators = DB::table('operators')->where('email', $email);
    $exists = $operators->exists();
    if ($exists && ! $this->option('reset')) {
        $this->error('This operator exists. Use --reset to rotate its password.');

        return 1;
    }
    $password = (string) $this->secret('Password (12–72 bytes)');
    if (strlen($password) < 12 || strlen($password) > 72 || ! hash_equals($password, (string) $this->secret('Confirm password'))) {
        $this->error('Passwords must match and contain 12–72 bytes.');

        return 1;
    }
    $attributes = ['password' => Hash::make($password), 'updated_at' => now()];
    if ($exists) {
        $operators->update($attributes);
    } else {
        $operators->insert(['email' => $email, 'created_at' => now()] + $attributes);
    }
    $this->info('Operator saved. Sign in at /admin.');
})->purpose('Create a dashboard operator or rotate their password');

Artisan::command('telegram:webhook {--remove : Stop receiving updates}', function (Bot $bot) {
    $origin = rtrim((string) config('app.url'), '/');
    if (! $bot->configured() || (! $this->option('remove') && ! str_starts_with($origin, 'https://'))) {
        $this->error('Set a public HTTPS APP_URL, TELEGRAM_BOT_TOKEN and a 32–256 character TELEGRAM_WEBHOOK_SECRET.');

        return 1;
    }
    $ok = $this->option('remove') ? $bot->request('deleteWebhook', []) : $bot->register();
    if (! $ok) {
        $this->error('Telegram rejected the request or is unreachable. Check the bot configuration and HTTPS endpoint.');

        return 1;
    }
    $this->info($this->option('remove') ? 'Webhook removed.' : 'Webhook registered.');
})->purpose('Register this deployment with Telegram or remove the webhook');

Artisan::command('telegram:check', function (Bot $bot) {
    $checks = $bot->diagnostics();
    foreach ($checks as $label => $ok) {
        $this->line($label.' '.($ok ? 'OK' : 'FAILED'));
    }

    return in_array(false, $checks, true) ? 1 : 0;
})->purpose('Verify bot credentials, public username and registered webhook with Telegram');
