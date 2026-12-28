<?php

namespace App\Models;

use App\Media\MediaError;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ProfileSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['provider_key'];

    protected $casts = ['provider_key' => 'encrypted', 'web' => 'boolean', 'api' => 'boolean', 'telegram' => 'boolean'];

    public function usedToday(): int
    {
        return $this->day === now()->toDateString() ? (int) $this->used : 0;
    }

    public static function allowed(string $channel, bool $charge = false): self
    {
        return DB::transaction(function () use ($channel, $charge) {
            $settings = self::lockForUpdate()->findOrFail(1);
            if (! in_array($channel, ['api', 'web', 'telegram'], true) || ! $settings->{$channel} || ! $settings->provider_key) {
                throw new MediaError('PROFILE_DISABLED', 'Profile downloads are off on this channel. Try a single post link.', 403);
            }
            $used = $settings->usedToday();
            if ($used >= $settings->daily_budget) {
                throw new MediaError('PROFILE_BUDGET', 'The site’s daily profile page limit was reached.', 429);
            }
            if ($charge) {
                $settings->update(['used' => $used + 1, 'day' => now()->toDateString()]);
            }

            return $settings;
        }, 3);
    }
}
