<?php

namespace App\Media;

use App\Models\Download;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class Activity
{
    // Retain only operational data. A failed metrics write must never break delivery.
    public static function start(User $client, string $platform, ?Download $job = null, ?string $error = null): void
    {
        try {
            DB::table('media_activity')->insert([
                'id' => $job?->id ?? (string) Str::uuid(),
                'channel' => Client::channel($client), 'platform' => $platform,
                'status' => $job ? 'queued' : 'failed', 'failure' => $error,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable) {
            Log::warning('Could not record media activity.');
        }
    }

    public static function change(string $id, array $fields): void
    {
        try {
            DB::table('media_activity')->where('id', $id)->update($fields + ['updated_at' => now()]);
        } catch (Throwable) {
            Log::warning('Could not update media activity.');
        }
    }
}
