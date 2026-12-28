<?php

namespace App\Jobs;

use App\Media\Activity;
use App\Media\Client;
use App\Models\Download;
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

    public function __construct(private string $id, private string $chat) {}

    public function handle(Bot $bot): void
    {
        $job = Download::where('user_id', Client::temporary('telegram', $this->chat)->id)->find($this->id);
        if (! $job || $job->status !== 'completed' || $job->expires_at->isPast()) {
            $bot->say($this->chat, $job?->error['message'] ?? 'This download is unavailable. Send the link again.');
            Activity::change($this->id, ['delivery' => 'failed']);

            return;
        }

        $path = Storage::disk('local')->path($job->directory().'/'.$job->filename);
        $oversize = $job->bytes > config('telegram.max_bytes');
        if (! $oversize && $bot->request('sendDocument', [
            'chat_id' => $this->chat, 'caption' => ucfirst($job->platform).' · '.$job->filename,
        ], $path)) {
            Activity::change($this->id, ['delivery' => 'uploaded']);

            return;
        }

        $origin = rtrim((string) config('app.url'), '/');
        $message = $oversize ? 'This download exceeds the bot upload limit.' : 'The file could not be uploaded to Telegram.';
        if (! str_starts_with($origin, 'https://') || $job->expires_at->isPast()) {
            $bot->say($this->chat, $message.' Try a lower quality or the web downloader.');
            Activity::change($this->id, ['delivery' => 'failed']);

            return;
        }
        $path = URL::temporarySignedRoute('media.file', min(now()->addMinutes(5), $job->expires_at), ['id' => $job->id], absolute: false);
        $sent = $bot->say($this->chat, $message.' Use this private link within 5 minutes. Anyone with the link can download the file.',
            [[['text' => 'Download file', 'url' => $origin.$path]]]);
        Activity::change($this->id, ['delivery' => $sent ? 'link' : 'failed']);
    }
}
