<?php

namespace App\Models;

use App\Media\MediaError;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ProfileSetting extends Model
{
    protected $fillable = ['page_limit', 'daily_budget', 'web', 'api', 'telegram', 'used', 'day'];

    // Never serialize legacy settings on an upgraded installation.
    protected $hidden = ['provider_key'];

    protected $casts = ['web' => 'boolean', 'api' => 'boolean', 'telegram' => 'boolean'];

    public function usedToday(): int
    {
        return $this->day === now()->toDateString() ? (int) $this->used : 0;
    }

    public static function allowed(string $channel, bool $reserve = false, bool $cached = false): self
    {
        return DB::transaction(function () use ($channel, $reserve, $cached) {
            $settings = self::lockForUpdate()->findOrFail(1);
            if (! in_array($channel, ['api', 'web', 'telegram'], true) || ! $settings->{$channel}) {
                throw new MediaError('PROFILE_DISABLED', 'Profile downloads are off on this channel. Try a single post link.', 403);
            }
            $used = $settings->usedToday();
            if ((! $cached || $reserve) && $used >= $settings->daily_budget) {
                throw new MediaError('PROFILE_BUDGET', 'The site’s daily profile page limit was reached.', 429);
            }
            if ($reserve) {
                $settings->update(['used' => $used + 1, 'day' => now()->toDateString()]);
            }

            return $settings;
        }, 3);
    }
}
