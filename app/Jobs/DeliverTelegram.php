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

final class DeliverTelegram implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 160;

    public function __construct(private string $id, private int $index = 0, private ?string $previous = null) {}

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

        $file = $job->format === 'files' ? ($job->files[$this->index] ?? null) : [
            'filename' => $job->filename, 'bytes' => $job->bytes, 'position' => null,
        ];
        if (! $file) {
            return;
        }
        $result = $this->send($bot, $member, $job, $file);
        if ($result !== 'failed') {
            $member->increment('delivered');
        }
        if ($this->previous && $this->previous !== $result) {
            $result = in_array($this->previous, ['failed', 'partial'], true) || $result === 'failed' ? 'partial' : 'mixed';
        }
        // One upload per job keeps the timeout bounded and rechecks permissions before each document.
        if (isset($job->files[$this->index + 1])) {
            self::dispatch($this->id, $this->index + 1, $result)->delay(now()->addSecond());

            return;
        }
        Activity::change($this->id, ['delivery' => $result]);
    }

    private function send(Bot $bot, TelegramMember $member, Download $job, array $file): string
    {
        $chat = $member->chat_id;
        $path = Storage::disk('local')->path($job->directory().'/'.$file['filename']);
        $notice = $job->profile_id && $job->processed < count($job->positions) ? ' · Partial export ('.$job->processed.' of '.count($job->positions).' files)' : '';
        $oversize = $file['bytes'] > $bot->settings->uploadLimit();
        if (! $oversize && $bot->request('sendDocument', [
            'chat_id' => $chat, 'caption' => ucfirst($job->platform).' · '.$file['filename'].$notice,
        ], $path)) {
            return 'uploaded';
        }

        $origin = rtrim((string) config('app.url'), '/');
        $message = $oversize ? 'This file exceeds the bot upload limit.' : 'The file could not be uploaded to Telegram.';
        if (! $bot->settings->allow_links || ! str_starts_with($origin, 'https://') || $job->expires_at->isPast()) {
            $bot->say($chat, $file['filename'].' · '.$message.' Try a lower quality or the web downloader.');

            return 'failed';
        }
        $path = $job->signedUrl($file['position']);
        $sent = $bot->say($chat, $file['filename'].' · '.$message.$notice.' Use this private link within 5 minutes. Anyone with the link can download the file.',
            [[['text' => 'Download file', 'url' => $origin.$path]]]);

        return $sent ? 'link' : 'failed';
    }
}
