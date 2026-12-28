<?php

namespace App\Models;

use App\Media\MediaError;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class ServiceSetting extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['options' => 'array'];

    public static function settings(): array
    {
        $settings = (self::findOrFail(1)->options ?? []) + [
            'name' => 'Droply', 'accent' => '#1768ff', 'logo' => null,
            'title' => 'Social Media Downloader', 'description' => 'Save public videos, photos, GIFs and full carousels you have permission to download. Choose video quality and save individual files or a ZIP with Droply.',
            'indexable' => true, 'maintenance' => false, 'notice' => 'Downloads are paused for maintenance. Please try again soon.',
            'max_mb' => null, 'max_items' => config('media.max_items'), 'minutes' => config('media.file_minutes'),
            'storage_mb' => 0, 'bandwidth_mb' => 0, 'disabled' => [],
        ];
        $settings['max_items'] = min((int) $settings['max_items'], config('media.max_items'));

        return $settings;
    }

    public static function check(?string $platform = null): array
    {
        $s = self::settings();
        if ($s['maintenance']) {
            throw new MediaError('MAINTENANCE', $s['notice'], 503);
        }
        if ($platform && in_array($platform, $s['disabled'], true)) {
            throw new MediaError('PLATFORM_DISABLED', 'This platform is paused by the administrator.', 403);
        }

        return $s;
    }

    public static function maxBytes(array $s): int
    {
        return min(config('media.max_bytes'), $s['max_mb'] ? $s['max_mb'] * 1048576 : PHP_INT_MAX);
    }

    public static function stored(): int
    {
        return (int) Download::where('status', 'completed')->sum('bytes');
    }

    // Serialize reservations so parallel workers cannot all claim the same free space.
    public static function reserve(Download $job): int
    {
        return DB::transaction(function () use ($job) {
            self::lockForUpdate()->findOrFail(1);
            $s = self::check($job->platform);
            if (count($job->positions) > $s['max_items']) {
                throw new MediaError('ITEM_LIMIT', 'Choose fewer items.');
            }
            $limit = self::maxBytes($s);
            if ($s['storage_mb']) {
                $free = $s['storage_mb'] * 1048576 - self::stored() - Download::where('status', 'processing')->whereKeyNot($job->id)->sum('reserved');
                $limit = min($limit, $free);
            }
            if ($limit <= 0) {
                throw new MediaError('STORAGE_LIMIT', 'The download store is full. Try again later.', 503);
            }
            Download::whereKey($job->id)->where('status', 'processing')->update(['reserved' => $limit]);

            return $limit;
        }, 3);
    }

    public function usedToday(): int
    {
        return $this->day === now()->toDateString() ? (int) $this->bandwidth : 0;
    }

    // Charge authorized outgoing bytes, including byte ranges, before sending.
    public static function charge(int $bytes): void
    {
        if ($bytes < 1) {
            return;
        }
        DB::transaction(function () use ($bytes) {
            $row = self::lockForUpdate()->findOrFail(1);
            $total = $row->usedToday() + $bytes;
            $limit = ($row->options['bandwidth_mb'] ?? 0) * 1048576;
            if ($limit && $total > $limit) {
                throw new MediaError('BANDWIDTH_LIMIT', 'The daily transfer limit has been reached. It resets at 00:00 UTC.', 429);
            }
            $row->update(['day' => now()->toDateString(), 'bandwidth' => $total]);
        }, 3);
    }
}
