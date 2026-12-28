<?php

namespace App\Media;

use App\Media\Providers\Cobalt;
use App\Media\Providers\NativeMedia;
use App\Media\Providers\SocialMedia;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use App\Models\User;

final class Resolver
{
    public function __construct(
        private Platforms $platforms,
        private Originals $originals,
        private Cobalt $cobalt,
        private NativeMedia $native,
        private SocialMedia $social
    ) {}

    public function resolve(User $user, string $url, string $quality, string $watermark): Resolution
    {
        $source = $this->platforms->parse($url);
        try {
            return $this->fetch($user, $source, $quality, $watermark);
        } catch (MediaError $error) {
            Activity::start($user, $source->platform, error: $error->reason);
            throw $error;
        }
    }

    private function fetch(User $user, Source $source, string $quality, string $watermark): Resolution
    {
        $settings = ServiceSetting::check($source->platform);
        $provider = $source->provider;
        $items = $watermark === 'source' ? null : $this->originals->find($user, $source);
        if ($items) {
            $provider = 'original';
        } elseif ($this->social->supports($source) && ($watermark !== 'clean_only' || in_array($source->platform, ['tiktok', 'instagram'], true))) {
            if ($provider === 'cobalt' && Cobalt::configured() && $watermark !== 'clean_only') {
                try {
                    $items = $this->cobalt->resolve($source, $quality);
                } catch (MediaError $error) {
                    if (! in_array($error->reason, ['PROVIDER_UNAVAILABLE', 'POST_UNAVAILABLE'], true)) {
                        throw $error;
                    }
                }
            }
            if (! $items) {
                $provider = 'public_page';
                $items = $this->social->resolve($source, $watermark, $quality);
            }
        } elseif ($watermark !== 'clean_only') {
            $items = $provider === 'cobalt' ? $this->cobalt->resolve($source, $quality) : $this->native->resolve($source);
        }
        if ($watermark === 'clean_only' && (! $items || collect($items)->contains(fn ($item) => $item['watermark'] !== 'clean'))) {
            throw new MediaError('CLEAN_COPY_UNAVAILABLE', 'No confirmed watermark-free version is available for this post.');
        }
        if (! $items) {
            throw new MediaError('NO_MEDIA', 'This post has no downloadable images or videos.');
        }
        if (count($items) > $settings['max_items']) {
            throw new MediaError('ITEM_LIMIT', 'This post has too many items.');
        }
        if (in_array($source->platform, ['instagram', 'facebook'], true)
            && preg_match('~/reels?/~', parse_url($source->url, PHP_URL_PATH))
            && ! in_array('video', array_column($items, 'type'), true)) {
            throw new MediaError('VIDEO_UNAVAILABLE', 'The provider returned only a cover image for this Reel.');
        }
        $expires = now()->addSeconds(config('media.resolution_seconds'));
        if ($provider === 'cobalt') {
            foreach ($items as $item) {
                parse_str(parse_url($item['url'], PHP_URL_QUERY), $query);
                if (isset($query['exp']) && is_string($query['exp']) && ctype_digit($query['exp'])) {
                    $deadline = intdiv((int) $query['exp'], 1000) - 5;
                    if ($deadline <= now()->timestamp) {
                        throw new MediaError('SOURCE_EXPIRED', 'The provider returned an expired link.', 410);
                    }
                    if ($deadline < $expires->timestamp) {
                        $expires->setTimestamp($deadline);
                    }
                }
            }
        }

        return Resolution::create(['user_id' => $user->id, 'platform' => $source->platform, 'provider' => $provider,
            'items' => $items, 'expires_at' => $expires]);
    }
}
