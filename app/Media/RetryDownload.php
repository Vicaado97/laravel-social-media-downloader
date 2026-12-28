<?php

namespace App\Media;

use App\Jobs\DeliverTelegram;
use App\Jobs\PrepareDownload;
use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use App\Models\TelegramMember;
use App\Telegram\Access;
use App\Telegram\Progress;
use Throwable;

final class RetryDownload
{
    public function run(Download $job): Download
    {
        ServiceSetting::check($job->platform);
        Access::checkDownload($job);
        if ($job->expires_at->isPast() || ! Resolution::where('user_id', $job->user_id)->where('expires_at', '>', now())->whereKey($job->resolution_id)->exists()
            || ($job->profile_id && ! ProfileExport::whereKey($job->profile_id)->where('expires_at', '>', now())->exists())) {
            throw new MediaError('SOURCE_EXPIRED', 'The source has expired. Check the link again.', 410);
        }
        if (! Download::whereKey($job->id)->where('status', 'failed')->where('retries', '<', 3)
            ->where('retries', $job->retries)->update(['retries' => $job->retries + 1, 'processed' => 0, 'status' => 'queued', 'transfer' => null, 'error' => null])) {
            throw new MediaError('RETRY_UNAVAILABLE', 'Only failed jobs with fewer than three retries can be restarted.', 409);
        }
        Activity::change($job->id, ['failure' => null, 'status' => 'queued', 'delivery' => null]);
        $prepare = new PrepareDownload($job->id);
        if ($job->telegram_member_id) {
            $prepare->chain([new DeliverTelegram($job->id)]);
        }
        try {
            if ($job->telegram_member_id && ! $job->profile_id) {
                Progress::start($job, TelegramMember::findOrFail($job->telegram_member_id));
            }
            dispatch($prepare);
        } catch (Throwable) {
            $error = new MediaError('QUEUE_UNAVAILABLE', 'The queue is unavailable.', 503);
            $prepare->failed($error);
            throw $error;
        }

        return $job->refresh();
    }
}
