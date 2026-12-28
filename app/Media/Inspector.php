<?php

namespace App\Media;

use finfo;
use Symfony\Component\Process\Process;

final class Inspector
{
    public function inspect(string $path, ?string $expected = null): array
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        [$type,$extension] = match ($mime) {
            'image/jpeg' => ['image', 'jpg'],'image/png' => ['image', 'png'],
            'image/webp' => ['image', 'webp'],'image/avif' => ['image', 'avif'],'image/gif' => ['gif', 'gif'],
            'video/mp4' => ['video', 'mp4'],'video/quicktime' => ['video', 'mov'],
            'video/webm' => ['video', 'webm'],'video/x-matroska' => ['video', 'mkv'],
            default => throw MediaError::invalid(),
        };
        if ($expected && $expected !== $type && ! ($expected === 'gif' && $type === 'video') && ! ($expected === 'image' && $type === 'gif')) {
            throw MediaError::invalid();
        }
        if ($type === 'video') {
            $probe = new Process([config('media.ffprobe'), '-v', 'error', '-protocol_whitelist', 'file',
                '-format_whitelist', 'mov,matroska,webm', '-select_streams', 'V:0',
                '-show_entries', 'stream=width,height', '-of', 'json', $path]);
            $probe->setTimeout(10)->run();
            $stream = json_decode($probe->getOutput(), true)['streams'][0] ?? [];
            if (! $probe->isSuccessful() || empty($stream['width']) || empty($stream['height'])) {
                throw MediaError::invalid();
            }
        } elseif (! @getimagesize($path)) {
            throw MediaError::invalid();
        }

        return compact('type', 'extension') + ($type === 'video' ? $stream : []);
    }
}
