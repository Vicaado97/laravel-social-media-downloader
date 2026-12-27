<?php

return [
    'cobalt_url' => rtrim((string) env('COBALT_URL', ''), '/'),
    'cobalt_key' => env('COBALT_API_KEY'),
    'facebook_version' => env('FACEBOOK_GRAPH_VERSION'),
    'facebook_token' => env('FACEBOOK_GRAPH_TOKEN'),
    'youtube' => (bool) env('MEDIA_YOUTUBE_ENABLED', false),
    'max_bytes' => max(1, (int) env('MEDIA_MAX_BYTES', 268435456)),
    'max_items' => min(100, max(1, (int) env('MEDIA_MAX_ITEMS', 35))),
    'file_minutes' => max(1, (int) env('MEDIA_FILE_MINUTES', 30)),
    'resolution_seconds' => min(600, max(15, (int) env('MEDIA_RESOLUTION_SECONDS', 300))),
    'ffprobe' => env('MEDIA_FFPROBE', 'ffprobe'),
];
