<?php

namespace App\Models;

use App\Jobs\ScanProfile;
use App\Media\Client;
use App\Media\MediaError;
use App\Media\Source;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProfileExport extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['handle', 'user_id', 'telegram_member_id'];

    protected $casts = ['handle' => 'encrypted', 'expires_at' => 'datetime'];

    public static function begin(User $client, Source $source, string $selection, string $quality = 'max', string $watermark = 'prefer_clean', ?TelegramMember $member = null, string $format = 'zip'): self
    {
        $channel = Client::channel($client);
        ProfileSetting::allowed($channel);
        $export = self::create([
            'user_id' => $client->id, 'channel' => $channel, 'telegram_member_id' => $member?->id, 'platform' => $source->platform,
            'handle' => $source->objectId, 'quality' => $quality, 'watermark' => $watermark, 'selection' => $selection, 'format' => $format,
            'expires_at' => now()->addMinutes(30),
        ]);
        try {
            ScanProfile::dispatch($export->id);
        } catch (\Throwable) {
            $export->delete();
            throw new MediaError('QUEUE_UNAVAILABLE', 'Could not queue the profile export.', 503);
        }

        return $export;
    }
}
