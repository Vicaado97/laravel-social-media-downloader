<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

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
