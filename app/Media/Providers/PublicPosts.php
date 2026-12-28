<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\ProviderHttp;
use App\Media\Source;

final class PublicPosts
{
    public const PLATFORMS = ['reddit', 'snapchat', 'bilibili', 'ok', 'vk', 'newgrounds'];

    public function __construct(private ProviderHttp $http) {}

    public function resolve(Source $source, string $quality): array
    {
        $url = $source->url;
        $path = parse_url($url, PHP_URL_PATH);
        $items = match ($source->platform) {
            'reddit' => $this->reddit($path),
            'snapchat' => $this->snapchat($path),
            'ok' => $this->ok($path, $quality),
            'bilibili' => $this->bilibili($path, $quality),
            'vk','newgrounds' => $this->publicVideo($source),
            default => [],
        };
        if (! $items) {
            throw new MediaError('POST_UNAVAILABLE', 'No unrestricted media was available at this post link.');
        }

        return array_map(fn ($item) => [
            'platform' => $source->platform, 'type' => $item[0], 'url' => self::validate($item[1], $source->platform), 'watermark' => 'unknown',
        ], $items);
    }

    public static function validate(mixed $url, string $platform): string
    {
        $domain = match ($platform) {
            'reddit' => '(?:i|v|preview)\.redd\.it',
            'snapchat' => '(?:[a-z0-9-]+\.)+sc-cdn\.net',
            'ok' => '(?:[a-z0-9-]+\.)+(?:okcdn\.ru|vkuser\.net|mycdn\.me)',
            'vk' => '(?:[a-z0-9-]+\.)+(?:vkuser(video)?\.(?:net|ru|com)|vk-cdn\.net|userapi\.com)',
            'newgrounds' => '(?:[a-z0-9-]+\.)+ngfiles\.com',
            'bilibili' => '(?:(?:[a-z0-9-]+\.)+bilivideo\.(?:com|cn)|upos-[a-z0-9-]+\.akamaized\.net)',
            default => throw MediaError::invalid(),
        };
        if (! is_string($url) || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || ! preg_match('~^https://'.$domain.'/~iD', $url)) {
            throw MediaError::invalid();
        }

        return $url;
    }

    private function reddit(string $path): array
    {
        if (! preg_match('~/(?:comments|gallery)/([a-z0-9]+)(?:/|$)~i', $path, $m)) {
            return [];
        }
        $data = $this->http->json('https://www.reddit.com/comments/'.$m[1].'.json?raw_json=1');
        $post = $data[0]['data']['children'][0]['data'] ?? [];
        if (($post['id'] ?? null) !== $m[1] || ($post['over_18'] ?? true) || ! empty($post['removed_by_category']) || ! empty($post['quarantine']) || ($post['subreddit_type'] ?? '') !== 'public') {
            return [];
        }
        $items = [];
        foreach ($post['gallery_data']['items'] ?? [] as $entry) {
            $image = $post['media_metadata'][$entry['media_id'] ?? ''] ?? [];
            if (($image['status'] ?? '') !== 'valid') {
                continue;
            }
            $link = $image['s']['gif'] ?? $image['s']['u'] ?? null;
            if ($link) {
                $items[] = [isset($image['s']['gif']) ? 'gif' : 'image', html_entity_decode($link, ENT_QUOTES | ENT_HTML5)];
            }
        }
        if ($items) {
            return $items;
        }
        $video = $post['secure_media']['reddit_video'] ?? $post['media']['reddit_video'] ?? [];
        if (isset($video['fallback_url']) && empty($video['has_audio'])) {
            return [['video', $video['fallback_url']]];
        }
        $link = $post['url_overridden_by_dest'] ?? $post['url'] ?? '';

        return preg_match('~^https://i\.redd\.it/[\w-]+\.(png|webp|jpe?g|gif)$~iD', $link, $m) ? [[strtolower($m[1]) === 'gif' ? 'gif' : 'image', $link]] : [];
    }

    private function snapchat(string $path): array
    {
        if (! preg_match('~^/(?:@[\w.-]+/)?spotlight/([\w-]+)$~D', $path, $m)) {
            return [];
        }
        $id = $m[1];
        $html = $this->http->page('https://www.snapchat.com'.$path, 12, spotlight: $id);
        $doc = PublicPage::xpath($html);
        $url = $doc->evaluate('string(//link[@rel="preload" and @as="video"]/@href | //meta[@property="og:video"]/@content)');
        $data = json_decode($doc->evaluate('string(//script[@id="__NEXT_DATA__"])'), true);
        $snap = $data['props']['pageProps']['spotlight']['snap'] ?? [];
        if (! empty($snap['isPrivate']) || ! ($snap['canDownload'] ?? true) || ($snap['snapId']['value'] ?? $id) !== $id) {
            return [];
        }
        if (! $url) {
            if (($snap['snapId']['value'] ?? null) === $id && empty($snap['isPrivate']) && ($snap['canDownload'] ?? true)) {
                $url = $snap['snapUrls']['mediaUrl'] ?? null;
            }
        }

        return $url ? [['video', $url]] : [];
    }

    private function ok(string $path, string $quality): array
    {
        if (! preg_match('~^/(?:video|videoembed)/(\d+)$~D', $path, $m)) {
            return [];
        }
        $doc = PublicPage::xpath($this->http->page('https://ok.ru/videoembed/'.$m[1]));
        $options = json_decode($doc->evaluate('string(//*[@data-movie-id="'.$m[1].'"]/@data-options)'), true);
        $meta = $options['flashvars']['metadata'] ?? [];
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }
        $movie = $meta['movie'] ?? [];
        if ((string) ($movie['id'] ?? '') !== $m[1] || ! empty($movie['isPrivate']) || ! empty($movie['paid']) || ! empty($meta['drm']) || ! ($movie['canDownload'] ?? true)) {
            return [];
        }
        $res = ['mobile' => 144, 'lowest' => 240, 'low' => 360, 'sd' => 480, 'hd' => 720, 'full' => 1080, 'quad' => 1440, 'ultra' => 2160];
        $choices = [];
        foreach ($meta['videos'] ?? [] as $v) {
            $height = $res[$v['name'] ?? ''] ?? 0;
            if ($height && isset($v['url'])) {
                $choices[$height] = $v['url'];
            }
        }
        if (! $choices) {
            return [];
        }
        krsort($choices);
        foreach ($choices as $height => $url) {
            if ($quality === 'max' || $height <= (int) $quality) {
                return [['video', $url]];
            }
        }

        return [['video', end($choices)]];
    }

    private function bilibili(string $path, string $quality): array
    {
        if (! preg_match('~^/video/(BV[a-zA-Z0-9]{10})$~D', $path, $m)) {
            return [];
        }
        $api = 'https://api.bilibili.com/x/';
        $video = $this->http->json($api.'web-interface/view?bvid='.$m[1]);
        $d = $video['data'] ?? [];
        $rights = $d['rights'] ?? [];
        $cid = $d['cid'] ?? 0;
        if (($video['code'] ?? -1) !== 0 || ($d['bvid'] ?? null) !== $m[1] || ! is_int($cid) || $cid <= 0 || empty($rights['download']) || ! empty($rights['pay']) || ! empty($rights['ugc_pay']) || ! empty($d['state'])) {
            return [];
        }
        $q = match ($quality) {
            '360' => 16,'480' => 32,default => 64
        };
        $response = $this->http->json($api.'player/playurl?bvid='.$m[1].'&cid='.$cid.'&qn='.$q.'&fnval=0');
        $stream = $response['data'] ?? [];
        if (($response['code'] ?? -1) !== 0 || ! empty($stream['is_drm']) || ! empty($stream['is_preview']) || count($stream['durl'] ?? []) !== 1) {
            return [];
        }
        $url = $stream['durl'][0]['url'] ?? null;

        return $url ? [['video', $url]] : [];
    }

    private function publicVideo(Source $source): array
    {
        $doc = PublicPage::xpath($this->http->page($source->url));
        $canonical = $doc->evaluate('string(//meta[@property="og:url"]/@content | //link[@rel="canonical"]/@href)');
        if (rtrim($canonical, '/') !== $source->url) {
            return [];
        }
        foreach ($doc->query('//video/@src | //video/source/@src | //meta[@property="og:video" or @property="og:video:secure_url"]/@content') as $attr) {
            if (preg_match('~\.(?:mp4|webm)(?:\?|$)~i', $attr->value)) {
                return [['video', $attr->value]];
            }
        }

        return [];
    }
}
