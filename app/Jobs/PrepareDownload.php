<?php

namespace App\Jobs;

use App\Media\Activity;
use App\Media\MediaError;
use App\Media\MediaFiles;
use App\Media\VideoQuality;
use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use App\Telegram\Access;
use App\Telegram\Progress;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

final class PrepareDownload implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 240;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $id) {}

    public function handle(MediaFiles $files): void
    {
        $claimed = Download::whereKey($this->id)->where('status', 'queued')->where('expires_at', '>', now())
            ->update(['status' => 'processing', 'expires_at' => now()->addMinutes(15)]);
        if (! $claimed || ! ($download = Download::find($this->id))) {
            return;
        }
        Activity::change($this->id, ['status' => 'processing']);
        $disk = Storage::disk('local');
        $saved = false;
        try {
            Access::checkDownload($download);
            if ($download->profile_id && ! ProfileExport::whereKey($download->profile_id)->where('expires_at', '>', now())->exists()) {
                throw new MediaError('EXPORT_CANCELLED', 'This profile export ended.');
            }
            $source = Resolution::where('user_id', $download->user_id)->find($download->resolution_id);
            if (! $source || $source->expires_at->isPast()) {
                throw new MediaError('SOURCE_EXPIRED', 'Resolve the post again before downloading.', 410);
            }
            $items = $source->items;
            $directory = $download->directory();
            $disk->makeDirectory($directory);
            $root = $disk->path($directory).DIRECTORY_SEPARATOR;
            $limit = $budget = ServiceSetting::reserve($download);
            $deadline = time() + 195;
            Progress::update($download, 'Preparing '.count($download->positions).' selected item(s)…');
            $parts = [];
            $manifest = [];
            foreach ($download->positions as $position) {
                if (! Download::whereKey($this->id)->where('status', 'processing')->exists()) {
                    return;
                }
                $path = $root.$position.'.part';
                try {
                    $timeLeft = $deadline - time();
                    if ($timeLeft <= 0) {
                        throw new MediaError('TIME_LIMIT', 'Try fewer items or a lower quality.');
                    }
                    $start = microtime(true);
                    $last = $start;
                    $progress = function (int $received, int $total) use ($position, $start, &$last) {
                        $now = microtime(true);
                        if ($now - $last < 1) {
                            return;
                        }
                        $last = $now;
                        $rate = (int) round($received / ($now - $start));
                        $data = ['position' => $position, 'received' => $received, 'total' => $total ?: null, 'bytes_per_second' => $rate,
                            'seconds_left' => $total > $received && $rate > 0 ? (int) ceil(($total - $received) / $rate) : null];
                        Download::whereKey($this->id)->where('status', 'processing')->update(['transfer' => json_encode($data)]);
                        if (! Download::whereKey($this->id)->where('status', 'processing')->exists()) {
                            throw new MediaError('CANCELLED', 'Download cancelled.');
                        }
                    };
                    $ext = $files->fetch($source->provider, $items[$position - 1], $path, $budget, min(120, $timeLeft), $progress);
                    if ($download->quality !== 'max' && in_array($ext, ['mp4', 'mov', 'mkv', 'webm'], true)) {
                        $ext = app(VideoQuality::class)->limit($path, $download->quality, $budget, $deadline);
                    }
                } catch (MediaError $error) {
                    // A single stale CDN link must not discard the rest of a profile batch.
                    if (! $download->profile_id) {
                        throw $error;
                    }
                    if (is_file($path)) {
                        unlink($path);
                    }
                    $lastError = $error;
                    if (time() >= $deadline || $budget <= 0) {
                        break;
                    }

                    continue;
                }
                $bytes = filesize($path);
                $budget -= $bytes;
                $name = sprintf('%s-%03d.%s', $download->platform, $position, $ext);
                if (in_array($download->format, ['files', 'album'], true)) {
                    if ($download->profile_id) {
                        $name = sprintf('%s-%03d-%03d.%s', $download->platform, $download->part, $position, $ext);
                    }
                    $manifest[] = ['position' => $position, 'filename' => $name, 'bytes' => $bytes];
                }
                $parts[$name] = $path;
                Download::whereKey($this->id)->update(['processed' => count($parts), 'transfer' => null]);
                if (time() + 4 < $deadline) {
                    Progress::update($download, ($download->part ? 'Batch '.$download->part.' · ' : '').count($parts).' of '.count($download->positions).' files prepared.');
                }
            }
            if (! $parts) {
                throw $lastError ?? MediaError::invalid();
            }
            if ($download->format === 'zip') {
                $filename = $download->profile_id ? sprintf('%s-part-%03d.zip', $download->platform, $download->part) : $download->platform.'-media.zip';
                $this->archive($parts, $root.$filename);
            } else {
                $filename = $manifest ? null : array_key_first($parts);
                foreach ($parts as $name => $path) {
                    if (! rename($path, $root.$name)) {
                        throw new MediaError('STORAGE_FAILURE', 'Could not save this file.');
                    }
                }
            }
            $size = $manifest ? array_sum(array_column($manifest, 'bytes')) : filesize($root.$filename);
            if ($size > $limit) {
                throw MediaError::tooLarge();
            }

            // A concurrent DELETE cancels publication even if the transfer just finished.
            $expires = now()->addMinutes(ServiceSetting::settings()['minutes']);
            $saved = (bool) Download::whereKey($this->id)->where('status', 'processing')->update([
                'status' => 'completed', 'transfer' => null, 'reserved' => 0, 'filename' => $filename, 'bytes' => $size, 'files' => $manifest ? json_encode($manifest, JSON_THROW_ON_ERROR) : null,
                'error' => isset($lastError) ? json_encode(['code' => 'INCOMPLETE_PART', 'message' => 'Some files in this part were unavailable.']) : null,
                'expires_at' => $expires,
            ]);
            if ($saved) {
                if ($download->profile_id) {
                    ProfileExport::whereKey($download->profile_id)->where('expires_at', '<', $expires)->update(['expires_at' => $expires]);
                }
                Activity::change($this->id, ['status' => 'completed', 'bytes' => $size]);
            }
        } catch (Throwable $e) {
            $this->failed($e);
        } finally {
            if (! $saved) {
                $disk->deleteDirectory($download->directory());
            }
        }
    }

    private function archive(array $parts, string $destination): void
    {
        $zip = new ZipArchive;
        if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new MediaError('ARCHIVE_FAILED', 'Cannot open the ZIP file.');
        }
        foreach ($parts as $name => $path) {
            if (! $zip->addFile($path, $name) || ! $zip->setCompressionName($name, ZipArchive::CM_STORE)) {
                throw new MediaError('ARCHIVE_FAILED', 'Cannot add an item to the ZIP file.');
            }
        }
        if (! $zip->close()) {
            throw new MediaError('ARCHIVE_FAILED', 'Cannot finish the ZIP file.');
        }
        foreach ($parts as $path) {
            unlink($path);
        }
    }

    public function failed(?Throwable $error): void
    {
        $job = Download::whereKey($this->id)->whereIn('status', ['queued', 'processing'])->first();
        if (! $job) {
            return;
        }
        if (! $error instanceof MediaError) {
            Log::warning('Media job failed', ['job' => $this->id, 'exception' => $error ? get_class($error) : 'unknown']);
            $error = new MediaError('DOWNLOAD_FAILED', 'Could not prepare the download. Try resolving the post again.', 500);
        }
        Activity::change($this->id, ['status' => 'failed', 'failure' => $error->reason]);
        $job->forceFill(['status' => 'failed', 'transfer' => null, 'reserved' => 0,  'error' => $error->details()])->save();
        Storage::disk('local')->deleteDirectory($job->directory());
    }
}
