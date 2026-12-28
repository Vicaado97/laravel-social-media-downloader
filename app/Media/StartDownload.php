<?php

namespace App\Media;

use App\Jobs\DeliverTelegram;
use App\Jobs\PrepareDownload;
use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use App\Models\TelegramMember;
use App\Models\User;
use App\Telegram\Progress;
use Throwable;

final class StartDownload
{
    public function create(User $client, Resolution $source, array $positions, string $format, ?string $key = null, ?TelegramMember $member = null, string $quality = 'max', ?ProfileExport $export = null, ?int $part = null): Download
    {
        if ($source->user_id !== $client->id || $source->expires_at->isPast()) {
            throw new MediaError('RESOLUTION_EXPIRED', 'Resolve the post again.', 410);
        }
        $policy = ServiceSetting::check($source->platform);
        if (count($positions) > $policy['max_items']) {
            throw new MediaError('ITEM_LIMIT', 'Choose fewer items.');
        }
        if (! in_array($format, $member ? ['album', 'file', 'files', 'zip'] : ['file', 'files', 'zip'], true) || ! $positions || min($positions) < 1 || max($positions) > count($source->items) || ($format === 'file' && count($positions) !== 1)) {
            throw new MediaError('INVALID_SELECTION', 'Choose valid positions and select individual files or ZIP for multiple items.');
        }

        $identity = ['user_id' => $client->id, 'idempotency_key' => $key];
        $attributes = [
            'profile_id' => $export?->id, 'part' => $part, 'telegram_member_id' => $member?->id, 'quality' => $quality, 'resolution_id' => $source->id, 'platform' => $source->platform, 'format' => $format,
            'positions' => $positions, 'status' => 'queued', 'expires_at' => now()->addMinutes(15),
        ];
        $download = $key ? Download::firstOrCreate($identity, $attributes) : Download::create($identity + $attributes);
        if ($download->wasRecentlyCreated) {
            Activity::start($client, $source->platform, $download);
            try {
                if ($member) {
                    Progress::start($download, $member);
                }
                $job = new PrepareDownload($download->id);
                if ($member !== null) {
                    $job->chain([new DeliverTelegram($download->id)]);
                }
                dispatch($job);
            } catch (Throwable) {
                Activity::change($download->id, ['status' => 'failed', 'failure' => 'QUEUE_UNAVAILABLE']);
                $download->delete();
                throw new MediaError('QUEUE_UNAVAILABLE', 'The download queue is unavailable.', 503);
            }
        }

        return $download;
    }
}
