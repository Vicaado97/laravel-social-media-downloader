<?php

return [
    'cobalt_url' => rtrim((string) env('COBALT_URL', ''), '/'),
    'youtube' => (bool) env('MEDIA_YOUTUBE_ENABLED', false),
    'max_bytes' => max(1, (int) env('MEDIA_MAX_BYTES', 268435456)),
    'max_items' => min(100, max(1, (int) env('MEDIA_MAX_ITEMS', 35))),
    'file_minutes' => max(1, (int) env('MEDIA_FILE_MINUTES', 30)),
    'resolution_seconds' => min(600, max(15, (int) env('MEDIA_RESOLUTION_SECONDS', 300))),
    'ffmpeg' => env('MEDIA_FFMPEG', 'ffmpeg'),
    'ffprobe' => env('MEDIA_FFPROBE', 'ffprobe'),
];
