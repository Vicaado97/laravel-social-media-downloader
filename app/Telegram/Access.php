<?php

namespace App\Telegram;

use App\Media\MediaError;
use App\Models\Download;
use App\Models\TelegramMember;
use Illuminate\Support\Facades\DB;

final class Access
{
    public static function check(Bot $bot, TelegramMember $member, ?string $platform = null): void
    {
        if (! $bot->active() || $bot->id() !== $member->bot_id) {
            throw new MediaError('BOT_PAUSED', 'This bot is paused.', 403);
        }
        if ($member->status !== 'active') {
            throw new MediaError('MEMBER_RESTRICTED', $member->status === 'pending'
                ? 'Your account is waiting for administrator approval.'
                : 'Downloads are disabled for your account.', 403);
        }
        if ($platform !== null && (in_array($platform, $bot->settings->denied ?? [], true)
            || in_array($platform, $member->denied ?? [], true))) {
            throw new MediaError('PLATFORM_DISABLED', 'Downloads from this platform are disabled for your Telegram account.', 403);
        }
    }

    // Reserve a single confirmed attempt before provider I/O, including failed lookups.
    public static function reserve(int $id, string $platform): void
    {
        DB::transaction(function () use ($id, $platform) {
            $member = TelegramMember::lockForUpdate()->findOrFail($id);
            $bot = new Bot;
            self::check($bot, $member, $platform);
            $limit = $member->daily_limit ?? $bot->settings->daily_limit;
            $used = $member->usedToday();
            if ($limit > 0 && $used >= $limit) {
                throw new MediaError('DAILY_LIMIT', 'You have reached your daily limit. It resets at 00:00 UTC.', 429);
            }
            $member->update(['request_day' => now()->toDateString(), 'used' => $used + 1, 'requests' => $member->requests + 1]);
        }, 3);
    }

    public static function checkDownload(Download $job, bool $link = false): void
    {
        if ($job->telegram_member_id === null) {
            return;
        }
        $bot = new Bot;
        $member = TelegramMember::findOrFail($job->telegram_member_id);
        self::check($bot, $member, $job->platform);
        if ($link && ! $bot->settings->allow_links) {
            throw new MediaError('LINKS_DISABLED', 'File links are disabled.', 403);
        }
    }
}
