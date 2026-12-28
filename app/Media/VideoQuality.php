<?php

namespace App\Media;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class VideoQuality
{
    public const OPTIONS = ['max', '2160', '1440', '1080', '720', '480', '360'];

    public function __construct(private Inspector $inspector) {}

    /**
     * Cap the short edge for landscape and portrait video. Never enlarge the input.
     * The existing input stays intact until the replacement passes inspection.
     */
    public function limit(string $path, string $quality, int $budget, int $deadline): string
    {
        $info = $this->inspector->inspect($path, 'video');
        $edge = (int) $quality;
        if ($edge <= 0 || min($info['width'], $info['height']) <= $edge) {
            return $info['extension'];
        }
        $scale = "scale='if(gt(iw,ih),-2,$edge)':'if(gt(iw,ih),$edge,-2)'";
        $output = $path.'.mp4';
        $failed = new MediaError('CONVERSION_FAILED', 'Could not resize this video. Try Best quality.');
        $process = new Process([
            config('media.ffmpeg'), '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file',
            '-format_whitelist', 'mov,matroska,webm', '-threads', '2', '-i', $path, '-map', '0:V:0', '-map', '0:a:0?',
            '-map_metadata', '-1', '-vf', $scale, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '22',
            '-threads', '2', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $output,
        ]);
        try {
            $process->setTimeout(max(1, $deadline - time()))->disableOutput()->start();
            while ($process->isRunning()) {
                $process->checkTimeout();
                clearstatcache(true, $output);
                if (is_file($output) && filesize($output) > $budget) {
                    throw MediaError::tooLarge();
                }
                usleep(100000);
            }
            clearstatcache(true, $output);
            if (! $process->isSuccessful() || ! is_file($output)) {
                throw $failed;
            }
            if (filesize($output) > $budget) {
                throw MediaError::tooLarge();
            }
            $this->inspector->inspect($output, 'video');
            if (! unlink($path) || ! rename($output, $path)) {
                throw $failed;
            }

            return 'mp4';
        } catch (ProcessTimedOutException) {
            throw new MediaError('TIME_LIMIT', 'This video took too long to resize. Try Best quality.');
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
            if (is_file($output)) {
                unlink($output);
            }
        }
    }
}
