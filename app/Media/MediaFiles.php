<?php

namespace App\Media;

use App\Media\Providers\Cobalt;
use App\Media\Providers\NativeMedia;
use App\Media\Providers\SocialMedia;
use Illuminate\Support\Facades\Storage;

final class MediaFiles
{
    public function __construct(private ProviderHttp $http, private Cobalt $cobalt, private NativeMedia $native,
        private SocialMedia $social, private Inspector $inspector) {}

    public function fetch(string $provider, array $item, string $path, int $budget, int $seconds, ?callable $progress = null): string
    {
        if ($provider === 'original') {
            $file = Storage::disk('local')->path($item['path']);
            if (! is_file($file)) {
                throw new MediaError('SOURCE_EXPIRED', 'The original is no longer available.', 410);
            }
            if (filesize($file) > $budget) {
                throw MediaError::tooLarge();
            }
            if (! copy($file, $path)) {
                throw new MediaError('STORAGE_FAILURE', 'Could not prepare the original.', 500);
            }
        } else {
            $url = match ($provider) {
                'cobalt' => $this->cobalt->tunnel($item['url']),
                'public_page' => $this->social->validate($item['url'], $item['platform']),
                default => $this->native->validate($provider, $item['url']),
            };
            $this->http->save($url, $path, $budget, $seconds, $progress);
        }

        return $this->inspector->inspect($path, $item['type'])['extension'];
    }
}
