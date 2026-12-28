<?php

namespace App\Jobs;

use App\Media\Activity;
use App\Media\MediaError;
use App\Models\Download;
use App\Models\ServiceSetting;
use App\Models\TelegramMember;
use App\Telegram\Access;
use App\Telegram\Bot;
use App\Telegram\Progress;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

final class DeliverTelegram implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 160;

    public function __construct(private string $id, private int $index = 0, private ?string $previous = null, private bool $documents = false) {}

    public function handle(Bot $bot): void
    {
        $job = Download::find($this->id);
        $member = $job?->telegram_member_id ? TelegramMember::find($job->telegram_member_id) : null;
        if (! $member) {
            return;
        }
        try {
            Access::check($bot, $member, $job->platform);
            $policy = ServiceSetting::settings();
            if (in_array($job->platform, $policy['disabled'], true)) {
                throw new MediaError('PLATFORM_DISABLED', 'Platform paused.', 403);
            }
        } catch (MediaError) {
            Activity::change($this->id, ['delivery' => 'blocked']);

            return;
        }
        $chat = $member->chat_id;
        if (! $job || $job->status !== 'completed' || $job->expires_at->isPast()) {
            $bot->say($chat, $job?->error['message'] ?? 'This download is unavailable. Send the link again.');
            Activity::change($this->id, ['delivery' => 'failed']);
            Progress::report($job);

            return;
        }

        $files = $job->files ?? [];
        Progress::update($job, 'Uploading '.($job->part ? 'batch '.$job->part : 'your selection').'…', force: $this->index === 0 && ! $job->profile_id);
        $album = [];
        $total = 0;
        if ($job->format === 'album' && ! $this->documents) {
            foreach (array_slice($files, $this->index, 10) as $entry) {
                if (! preg_match('/\.(jpg|png|mp4)$/D', $entry['filename']) || (! str_ends_with($entry['filename'], '.mp4') && $entry['bytes'] > 10000000)
                    || $bot->settings->uploadLimit() < $entry['bytes'] + $total) {
                    break;
                }
                $album[] = $entry;
                $total += $entry['bytes'];
            }
        }
        $file = in_array($job->format, ['files', 'album'], true) ? ($job->files[$this->index] ?? null) : [
            'filename' => $job->filename, 'bytes' => $job->bytes, 'position' => null,
        ];
        if (! $file) {
            return;
        }
        $sent = 1;
        try {
            if (count($album) > 1) {
                ServiceSetting::charge($total);
                if (! $bot->album($chat, Storage::disk('local')->path($job->directory()), $album)) {
                    // Keep each HTTP upload within its own worker deadline.
                    $bot->say($chat, 'Album upload failed. Sending separate documents instead.');
                    self::dispatch($this->id, $this->index, $this->previous, true);

                    return;
                }
                $sent = count($album);
                $result = 'uploaded';
            } else {
                $result = $this->send($bot, $member, $job, $file);
            }
        } catch (MediaError $e) {
            $bot->say($chat, $e->getMessage());
            Activity::change($this->id, ['delivery' => 'failed']);
            Progress::report($job);

            return;
        }
        if ($result !== 'failed') {
            $member->increment('delivered', $sent);
        }
        if ($this->previous && $this->previous !== $result) {
            $result = in_array($this->previous, ['failed', 'partial'], true) || $result === 'failed' ? 'partial' : 'mixed';
        }
        // One upload per job keeps the timeout bounded and rechecks permissions before each document.
        if (isset($files[$this->index + $sent])) {
            Progress::update($job, ($this->index + $sent).' of '.count($files).' uploads processed.');
            self::dispatch($this->id, $this->index + $sent, $result, $this->documents)->delay(now()->addSecond());

            return;
        }
        Activity::change($this->id, ['delivery' => $result]);
        Progress::report($job);
    }

    private function send(Bot $bot, TelegramMember $member, Download $job, array $file): string
    {
        $chat = $member->chat_id;
        $path = Storage::disk('local')->path($job->directory().'/'.$file['filename']);
        $notice = $job->profile_id && $job->processed < count($job->positions) ? ' · Partial export ('.$job->processed.' of '.count($job->positions).' files)' : '';
        $oversize = $file['bytes'] > $bot->settings->uploadLimit();
        if (! $oversize) {
            ServiceSetting::charge($file['bytes']);
        }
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
