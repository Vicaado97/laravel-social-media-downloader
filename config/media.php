<?php

return [
    'cobalt_url' => rtrim((string) env('COBALT_URL', ''), '/'),
    'cobalt_key' => env('COBALT_API_KEY'),
    'facebook_version' => env('FACEBOOK_GRAPH_VERSION'),
    'facebook_token' => env('FACEBOOK_GRAPH_TOKEN'),
    'facebook_client' => env('FACEBOOK_GRAPH_CLIENT'),
    'sc_key' => env('SCRAPECREATORS_API_KEY'),
    'sc_client' => env('SCRAPECREATORS_CLIENT'),
    'sc_platforms' => array_filter(array_map('trim', explode(',', (string) env('SCRAPECREATORS_PLATFORMS', '')))),
    'youtube' => (bool) env('MEDIA_YOUTUBE_ENABLED', false),
    'max_bytes' => max(1, (int) env('MEDIA_MAX_BYTES', 268435456)),
    'max_items' => min(100, max(1, (int) env('MEDIA_MAX_ITEMS', 35))),
    'file_minutes' => max(1, (int) env('MEDIA_FILE_MINUTES', 30)),
    'resolution_seconds' => min(600, max(15, (int) env('MEDIA_RESOLUTION_SECONDS', 300))),
    'ffmpeg' => env('MEDIA_FFMPEG', 'ffmpeg'),
    'ffprobe' => env('MEDIA_FFPROBE', 'ffprobe'),
];
