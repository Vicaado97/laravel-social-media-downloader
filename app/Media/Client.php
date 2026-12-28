<?php

namespace App\Media;

use App\Models\User;

final class Client
{
    // Reserved names cannot be issued by media:token. Each browser or chat owns its own jobs.
    public static function temporary(string $channel, string $identity): User
    {
        $name = $channel.':'.hash_hmac('sha256', $identity, config('app.key'));
        $user = User::firstOrCreate(['name' => $name]);
        if ($user->updated_at->lt(now()->subHour())) {
            $user->touch();
        }

        return $user;
    }

    public static function channel(User $user): string
    {
        return match (strstr($user->name, ':', true)) {
            'web' => 'web',
            'telegram' => 'telegram',
            default => 'api',
        };
    }
}
