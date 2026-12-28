<?php

namespace App\Media;

use App\Models\Resolution;
use App\Models\ServiceSetting;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

final class Preview
{
    public function __construct(private MediaFiles $files) {}

    public function jpeg(Resolution $source, int $position): string
    {
        ServiceSetting::check($source->platform);
        $entry = $source->items[$position - 1] ?? null;
        if (! $entry || $source->expires_at->isPast()) {
            throw new MediaError('PREVIEW_EXPIRED', 'Check the link again for a fresh preview.', 410);
        }

        return Cache::remember('media:preview:'.$source->id.':'.$position, min(now()->addMinutes(3), $source->expires_at), function () use ($source, $entry) {
            $path = tempnam(sys_get_temp_dir(), 'droply-');
            if (! $path) {
                throw MediaError::unavailable();
            }
            try {
                if (isset($entry['cover']) && $source->provider === 'public_page') {
                    $entry['type'] = 'image';
                    $entry['url'] = $entry['cover'];
                }
                $this->files->fetch($source->provider, $entry, $path, min(ServiceSetting::maxBytes(ServiceSetting::settings()), 16777216), 12);
                $process = new Process([config('media.ffmpeg'), '-nostdin', '-v', 'error', '-protocol_whitelist', 'file,pipe',
                    '-format_whitelist', 'mov,matroska,webm,image2,jpeg_pipe,png_pipe,gif,webp_pipe', '-threads', '1', '-i', $path,
                    '-frames:v', '1', '-an', '-vf', 'scale=480:480:force_original_aspect_ratio=decrease', '-c:v', 'mjpeg', '-threads', '1', '-f', 'image2pipe', 'pipe:1']);
                $process->setTimeout(7)->run();
                $jpeg = $process->getOutput();
                if (! $process->isSuccessful() || ! str_starts_with($jpeg, "\xff\xd8") || strlen($jpeg) > 524288) {
                    throw MediaError::invalid();
                }

                return $jpeg;
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        });
    }
}
