<?php

namespace App\Media;

use App\Models\User;

final class Platforms
{
    // Match exact hostnames and post paths. A client can never submit a provider address.
    private const POSTS = [
        'tiktok' => ['tiktok.com www.tiktok.com m.tiktok.com vt.tiktok.com vm.tiktok.com', '(?:@[\w.-]+/(?:video|photo)/\d{5,21}|(?:t/)?[\w-]{4,21}|v/\d+\.html)', 'video image gallery'],
        'instagram' => ['instagram.com www.instagram.com', '(?:(?:[\w.]+/)?(?:p|reel|reels|tv)/[\w-]+|stories/[\w.]+/\d+|share/(?:(?:reel|p)/)?[\w-]+)', 'video image gallery'],
        'facebook' => ['facebook.com www.facebook.com m.facebook.com web.facebook.com fb.watch', '(?:[\w.]+/videos/(?:[\w.-]+/)?\d+|reel/\d+|share/[vr]/[\w-]+|[\w-]+)', 'video image'],
        'x' => ['x.com www.x.com twitter.com www.twitter.com mobile.twitter.com', '\w+/status/\d+(?:/(?:photo|video)/\d+)?', 'video image gallery'],
        'pinterest' => ['pinterest.com www.pinterest.com pin.it', '(?:pin/[\w-]+|[\w-]+)', 'video image gif'],
        'reddit' => ['reddit.com www.reddit.com old.reddit.com v.redd.it', '(?:(?:(?:r|user)/[\w-]+/)?comments/\w+(?:/[\w-]+)?|r/[\w-]+/s/\w+|\w+)', 'video gif image'],
        'bluesky' => ['bsky.app', 'profile/[\w.:-]+/post/[\w-]+', 'video image gallery'],
        'snapchat' => ['snapchat.com www.snapchat.com story.snapchat.com t.snapchat.com', '(?:(?:spotlight|t|o)/[\w-]+|(?:add|u)/[\w.]+/[\w-]+|[\w-]+)', 'video image gallery'],
        'vimeo' => ['vimeo.com www.vimeo.com player.vimeo.com', '(?:video/)?\d+', 'video'],
        'dailymotion' => ['dailymotion.com www.dailymotion.com dai.ly', '(?:video/)?[\w-]+', 'video'],
        'twitch' => ['twitch.tv www.twitch.tv clips.twitch.tv', '(?:\w+/clip/)?[\w-]+', 'video'],
        'tumblr' => ['tumblr.com www.tumblr.com', '(?:blog/view/)?[\w-]+/\d+(?:/[\w-]+)?', 'video'],
        'streamable' => ['streamable.com www.streamable.com', '(?:[oes]/)?[\w-]+', 'video'],
        'loom' => ['loom.com www.loom.com', '(?:share|embed)/[\w-]+', 'video'],
        'bilibili' => ['bilibili.com www.bilibili.com m.bilibili.com b23.tv', '(?:video/)?[\w-]+', 'video'],
        'vk' => ['vk.com www.vk.com vkvideo.ru vk.ru m.vk.com', '(?:video|clip)-?\d+_\d+', 'video'],
        'ok' => ['ok.ru www.ok.ru', '(?:video|videoembed)/\d+', 'video'],
        'rutube' => ['rutube.ru www.rutube.ru', '(?:video|play/embed|shorts)/[\w-]+', 'video'],
        'newgrounds' => ['www.newgrounds.com newgrounds.com', 'portal/view/\d+', 'video'],
        'youtube' => ['youtube.com www.youtube.com m.youtube.com youtu.be', '(?:(?:shorts|embed|watch|v)/)?[\w-]{11}', 'video'],
    ];

    private const DIRECT = [
        'i.redd.it' => ['reddit', '[\w-]+\.(?:jpg|jpeg|png|gif|webp)'],
        'i.pinimg.com' => ['pinterest', '(?:originals|\d+x)(?:/[a-z0-9]+){3}/[\w-]+\.(?:jpg|jpeg|png|gif|webp)'],
        'pbs.twimg.com' => ['x', 'media/[\w-]+(?:\.(?:jpg|jpeg|png|webp))?'],
        'i.imgur.com' => ['imgur', '[\w-]+\.(?:jpg|jpeg|png|gif|webp|mp4)'],
        'media.tenor.com' => ['tenor', '[\w-]+/[\w-]+\.(?:gif|webp|mp4)'],
        'media.giphy.com' => ['giphy', 'media/[\w-]+/[\w-]+\.(?:gif|webp|mp4)'],
        'upload.wikimedia.org' => ['wikimedia', 'wikipedia/commons/[a-f0-9]/[a-f0-9]{2}/[\w.(),%+-]+\.(?:jpg|jpeg|png|gif|webp|webm|mp4)'],
        'live.staticflickr.com' => ['flickr', '\d+/\d+_[a-z0-9]+(?:_[a-z0-9]+)?\.(?:jpg|jpeg|png|gif)'],
    ];

    public function external(User $client, string $id): bool
    {
        return in_array($id, ['tiktok', 'instagram', 'facebook'], true)
            && config('media.sc_client') === $client->name && config('media.sc_key')
            && in_array($id, config('media.sc_platforms'), true);
    }

    public function graph(User $client): bool
    {
        return config('media.facebook_client') === $client->name && config('media.facebook_token')
            && preg_match('/^v\d+\.\d+$/D', (string) config('media.facebook_version'));
    }

    public function listing(User $client): array
    {
        $rows = [];
        foreach (self::POSTS as $id => [$hosts,,$media]) {
            $external = $this->external($client, $id);
            $routes = ['cobalt' => ! $external && config('media.cobalt_url') && ($id !== 'youtube' || config('media.youtube'))];
            if (in_array($id, ['tiktok', 'instagram', 'facebook'], true)) {
                $routes['scrapecreators'] = $external;
            }
            $rows[$id] = ['id' => $id, 'media' => explode(' ', $media), 'routes' => $routes];
        }
        foreach (self::DIRECT as $host => [$id]) {
            $rows[$id] ??= ['id' => $id, 'media' => $id === 'flickr' ? ['image', 'gif'] : ['image', 'gif', 'video'], 'routes' => []];
            $rows[$id]['routes']['direct'] = true;
        }
        $rows['facebook']['routes']['graph_photo'] = ! $this->external($client, 'facebook') && $this->graph($client);
        $rows['mastodon'] = ['id' => 'mastodon', 'media' => ['image', 'video', 'gallery'], 'routes' => ['mastodon' => true]];

        return array_values($rows);
    }

    public function parse(string $url): Source
    {
        $p = parse_url($url);
        if (! $p || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL) || ($p['scheme'] ?? null) !== 'https'
            || ! isset($p['host'],$p['path']) || array_intersect(['port', 'user', 'pass'], array_keys($p))
            || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new MediaError('INVALID_URL', 'Use an HTTPS post link without credentials or a port.');
        }
        $host = strtolower($p['host']);
        $path = rtrim($p['path'], '/');
        if (str_contains($path, '..') || str_contains($path, '//') || preg_match('/%(?:2e|2f|25|5c|0a|0d|00)/i', $path)) {
            throw new MediaError('INVALID_URL', 'This path cannot be used.');
        }
        $base = 'https://'.$host.$path;
        parse_str($p['query'] ?? '', $q);
        if (isset(self::DIRECT[$host])) {
            [$id,$pattern] = self::DIRECT[$host];
            if (preg_match('~^/'.$pattern.'$~iD', $path)) {
                if ($host === 'pbs.twimg.com' && in_array($q['format'] ?? null, ['jpg', 'png', 'webp'], true)) {
                    $base .= '?format='.$q['format'].'&name=orig';
                }

                return new Source($id, $base, 'direct');
            }
        }
        if ($host === 'mastodon.social' && preg_match('~^/@[\w.-]+/(\d+)$~D', $path, $m)) {
            return new Source('mastodon', $base, 'mastodon', $m[1]);
        }
        foreach (self::POSTS as $id => [$hosts,$pattern]) {
            if (! in_array($host, explode(' ', $hosts), true)) {
                continue;
            }
            if ($id === 'facebook' && $host !== 'fb.watch') {
                if (in_array($path, ['/photo', '/photo.php'], true) && is_string($q['fbid'] ?? null) && ctype_digit($q['fbid'])) {
                    return new Source($id, 'https://www.facebook.com/photo/?fbid='.$q['fbid'], 'graph_photo', $q['fbid']);
                }
                if (preg_match('~^/[\w.]+/photos/(?:[\w.]+/)?(\d+)$~D', $path, $m)) {
                    return new Source($id, 'https://www.facebook.com/photo/?fbid='.$m[1], 'graph_photo', $m[1]);
                }
                if (in_array($path, ['/watch', '/video.php', ''], true) && is_string($q['v'] ?? null) && ctype_digit($q['v'])) {
                    return new Source($id, 'https://www.facebook.com/watch/?v='.$q['v'], 'cobalt');
                }
                if (substr_count($path, '/') < 2) {
                    break;
                }
            }
            if ($id === 'youtube' && $path === '/watch' && is_string($q['v'] ?? null) && preg_match('/^[\w-]{11}$/D', $q['v'])) {
                return new Source($id, 'https://www.youtube.com/watch?v='.$q['v'], 'cobalt');
            }
            if (preg_match('~^/'.$pattern.'$~D', $path)) {
                return new Source($id, $base, 'cobalt');
            }
            break;
        }
        throw new MediaError('UNSUPPORTED_URL', 'Use a single supported post, video or direct media link.');
    }
}
