<?php

namespace App\Telegram;

use App\Media\JobHistory;
use App\Media\MediaError;
use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\TelegramMember;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class Progress
{
    public static function start(Download|ProfileExport $task, TelegramMember $member): void
    {
        if ($task instanceof Download && $task->profile_id) {
            return;
        }
        $bot = new Bot;
        $profile = $task instanceof ProfileExport;
        $action = 'stop:'.($profile ? 'p' : 'd').':'.$task->id;
        $message = $bot->beginProgress($member->chat_id, ucfirst($task->platform).($profile ? ' · Scanning public posts…' : ' · Download queued…'), $action);
        if ($message) {
            Cache::put('tg:progress:'.$task->id, [$message, $action], 3600);
        }
    }

    public static function update(Download|ProfileExport $task, string $text, bool $finish = false, bool $force = false): void
    {
        if (! $task->telegram_member_id) {
            return;
        }
        $id = $task instanceof Download ? ($task->profile_id ?: $task->id) : $task->id;
        $key = 'tg:progress:'.$id;
        if (! ($data = Cache::get($key))) {
            return;
        }
        if (! $finish && ! $force && ! Cache::add($key.':tick', true, 4)) {
            return;
        }
        if (! $task->newQuery()->whereKey($task->id)->exists()) {
            return;
        }
        $member = TelegramMember::find($task->telegram_member_id);
        if (! $member) {
            return;
        }
        $bot = new Bot;
        try {
            Access::check($bot, $member, $task->platform);
        } catch (MediaError) {
            return;
        }
        [$msg,$action] = $data;
        $rows = $finish ? [] : [[['text' => 'Cancel download', 'callback_data' => $action]]];
        $bot->request('editMessageText', ['chat_id' => $member->chat_id, 'message_id' => $msg,
            'text' => ucfirst($task->platform).' · '.$text, 'reply_markup' => ['inline_keyboard' => $rows]]);
        if ($finish) {
            Cache::forget($key);
        }
    }

    public static function report(Download|ProfileExport $task): void
    {
        if (! $task->telegram_member_id) {
            return;
        }
        if ($task instanceof Download && ! $task->profile_id) {
            $state = DB::table('media_activity')->where('id', $task->id)->value('delivery');
            self::update($task, match ($state) {
                'uploaded' => 'Delivered to this chat.', 'link' => 'Private link sent.', 'mixed' => 'Files and links sent.',
                'partial' => 'Some files could not be delivered.', default => 'Delivery failed. Check /history.',
            }, true);

            return;
        }
        $profile = $task instanceof ProfileExport ? $task->fresh() : ProfileExport::find($task->profile_id);
        if (! $profile || $profile->status === 'scanning') {
            return;
        }
        $states = Download::where('profile_id', $profile->id)->leftJoin('media_activity', 'downloads.id', '=', 'media_activity.id')->pluck('media_activity.delivery');
        $done = $states->filter()->count();
        $failed = $states->filter(fn ($d) => in_array($d, ['failed', 'blocked', 'partial'], true))->count();
        $text = $states->count() ? "$done of ".$states->count()." batches finished. $failed with delivery issues." : 'No files ready.';
        self::update($profile, trim($text.' '.$profile->note), $states->count() === $done, true);
    }

    public static function cancel(TelegramMember $member, string $command): bool
    {
        if (! preg_match('/^stop:([dp]):([0-9a-f-]{36})$/D', $command, $m)) {
            return false;
        }
        $query = $m[1] === 'p' ? ProfileExport::query() : Download::whereNull('profile_id');
        $task = $query->where('telegram_member_id', $member->id)->find($m[2]);
        if (! $task) {
            return false;
        }
        self::update($task, 'Cancelled. Previously sent messages remain in the chat.', true);
        $task instanceof ProfileExport ? JobHistory::removeProfile($task) : JobHistory::remove($task);

        return true;
    }
}
