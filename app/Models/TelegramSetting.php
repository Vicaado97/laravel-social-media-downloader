<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token', 'secret'];

    protected $casts = [
        'token' => 'encrypted', 'secret' => 'encrypted', 'denied' => 'array',
        'managed' => 'boolean', 'enabled' => 'boolean', 'approval' => 'boolean',
        'allow_links' => 'boolean', 'daily_limit' => 'integer', 'max_bytes' => 'integer',
    ];

    public static function current(): self
    {
        return self::findOrFail(1);
    }

    public function uploadLimit(): int
    {
        return $this->max_bytes ?? config('telegram.max_bytes');
    }

    public function greeting(): string
    {
        return $this->welcome ?: 'Send one public post link you have permission to download. I’ll identify the platform and ask you to confirm before downloading.'."\n\n/history · Recent downloads\n/cancel · Stop a job";
    }
}
