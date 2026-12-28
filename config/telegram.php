<?php

return [
    'token' => env('TELEGRAM_BOT_TOKEN'),
    'username' => env('TELEGRAM_BOT_USERNAME'),
    'secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    'max_bytes' => max(1, min(50000000, (int) env('TELEGRAM_UPLOAD_BYTES', 50000000))),
];
