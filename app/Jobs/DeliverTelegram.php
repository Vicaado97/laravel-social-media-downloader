<?php

namespace App\Jobs;

use App\Media\Activity;
use App\Media\MediaError;
use App\Models\Download;
use App\Models\TelegramMember;
use App\Telegram\Access;
use App\Telegram\Bot;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

final class DeliverTelegram implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 160;

    public function __construct(private string $id) {}

    public function handle(Bot $bot): void
    {
        $job = Download::find($this->id);
        $member = $job?->telegram_member_id ? TelegramMember::find($job->telegram_member_id) : null;
        if (! $member) {
            return;
        }
        try {
            Access::check($bot, $member, $job->platform);
        } catch (MediaError) {
            Activity::change($this->id, ['delivery' => 'blocked']);

            return;
        }
        $chat = $member->chat_id;
        if (! $job || $job->status !== 'completed' || $job->expires_at->isPast()) {
            $bot->say($chat, $job?->error['message'] ?? 'This download is unavailable. Send the link again.');
            Activity::change($this->id, ['delivery' => 'failed']);

            return;
        }

        $path = Storage::disk('local')->path($job->directory().'/'.$job->filename);
        $notice = $job->profile_id && $job->processed < count($job->positions) ? ' · Partial ZIP ('.$job->processed.' of '.count($job->positions).' files)' : '';
        $oversize = $job->bytes > $bot->settings->uploadLimit();
        if (! $oversize && $bot->request('sendDocument', [
            'chat_id' => $chat, 'caption' => ucfirst($job->platform).' · '.$job->filename.$notice,
        ], $path)) {
            $member->increment('delivered');
            Activity::change($this->id, ['delivery' => 'uploaded']);

            return;
        }

        $origin = rtrim((string) config('app.url'), '/');
        $message = $oversize ? 'This download exceeds the bot upload limit.' : 'The file could not be uploaded to Telegram.';
        if (! $bot->settings->allow_links || ! str_starts_with($origin, 'https://') || $job->expires_at->isPast()) {
            $bot->say($chat, $message.' Try a lower quality or the web downloader.');
            Activity::change($this->id, ['delivery' => 'failed']);

            return;
        }
        $path = URL::temporarySignedRoute('media.file', min(now()->addMinutes(5), $job->expires_at), ['id' => $job->id], absolute: false);
        $sent = $bot->say($chat, $message.$notice.' Use this private link within 5 minutes. Anyone with the link can download the file.',
            [[['text' => 'Download file', 'url' => $origin.$path]]]);
        if ($sent) {
            $member->increment('delivered');
        }
        Activity::change($this->id, ['delivery' => $sent ? 'link' : 'failed']);
    }
}
