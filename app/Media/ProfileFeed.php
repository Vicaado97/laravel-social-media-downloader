<?php

namespace App\Media;

use App\Media\Providers\ScrapeCreators;

final class ProfileFeed
{
    public function __construct(private ProviderHttp $http, private ScrapeCreators $cdn) {}

    public static function parse(string $url): ?Source
    {
        if (strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\')) {
            return null;
        }
        if (preg_match('~^https://(?:www\.)?instagram\.com/([a-z0-9_][a-z0-9_.]{0,29})/?(?:[?#].*)?$~iD', $url, $m)
            && ! in_array(strtolower($m[1]), ['p', 'reel', 'reels', 'stories', 'explore', 'accounts', 'direct', 'tv', 'share', 'about', 'graphql', 'developer', 'legal'], true)
            && ! str_contains($m[1], '..') && ! str_ends_with($m[1], '.')) {
            return new Source('instagram', 'https://www.instagram.com/'.$m[1].'/', 'profile', $m[1]);
        }
        if (preg_match('~^https://(?:(?:www|m)\.)?tiktok\.com/@([a-z0-9_.]{2,24})/?(?:[?#].*)?$~iD', $url, $m)
            && ! str_contains($m[1], '..') && ! str_ends_with($m[1], '.')) {
            return new Source('tiktok', 'https://www.tiktok.com/@'.$m[1], 'profile', $m[1]);
        }

        return null;
    }

    public function page(string $platform, string $handle, ?string $cursor, string $key): array
    {
        $ig = $platform === 'instagram';
        $endpoint = $ig ? '/v2/instagram/user/posts' : '/v3/tiktok/profile/videos';
        $query = ['handle' => $handle];
        if ($cursor !== null) {
            $query[$ig ? 'next_max_id' : 'max_cursor'] = $cursor;
        }
        $response = $this->http->json('https://api.scrapecreators.com'.$endpoint.'?'.http_build_query($query),
            headers: ['x-api-key' => $key], limit: 12582912);
        $posts = $response[$ig ? 'items' : 'aweme_list'] ?? null;
        if (($response['success'] ?? null) !== true || ! is_array($posts) || ! array_is_list($posts)
            || ! empty($response['user']['is_private']) || ! empty($response['is_private'])
            || ! empty($response['status_code'])) {
            throw new MediaError('PROFILE_UNAVAILABLE', 'This profile is private, missing or unavailable.');
        }
        $next = $response[$ig ? 'next_max_id' : 'max_cursor'] ?? null;
        $more = $response[$ig ? 'more_available' : 'has_more'] ?? ($next !== null);
        $next = $more && (is_string($next) || is_int($next)) ? (string) $next : null;

        return [$posts, $next, (bool) $more];
    }

    public function extract(array $post, string $platform, string $selection, string $watermark): array
    {
        $ig = $platform === 'instagram';
        if (! empty($post['is_ad']) || ! empty($post['user']['is_private']) || ! empty($post['author']['private_account'])
            || ! empty($post['status']['is_private']) || ! empty($post['status']['is_delete']) || ! empty($post['prevent_download'])
            || ! empty($post['author']['prevent_download']) || ! ($post['is_downloadable'] ?? true)
            || ! ($post['aweme_control']['can_download'] ?? true) || ! empty($post['is_unavailable'])) {
            throw new MediaError('POST_RESTRICTED', 'Restricted post.');
        }
        $slides = $ig ? ($post['carousel_media'] ?? []) : ($post['image_post_info']['images'] ?? []);
        $result = [];
        foreach ($slides ?: [$post] as $part) {
            if (! is_array($part) || ! ($part['is_downloadable'] ?? true) || ! empty($part['prevent_download'])) {
                throw MediaError::invalid();
            }
            $video = $ig ? (($part['media_type'] ?? 0) == 2 || ! empty($part['video_versions'])) : ! $slides;
            if (($video && $selection === 'photos') || (! $video && $selection === 'videos')) {
                continue;
            }
            $clean = false;
            if ($ig) {
                $url = $video ? ($part['video_versions'][0]['url'] ?? null) : ($part['image_versions2']['candidates'][0]['url'] ?? null);
            } elseif ($video) {
                $variant = $part['video'] ?? [];
                $original = $variant['download_no_watermark_addr']['url_list'][0] ?? null;
                $useOriginal = $watermark !== 'source' && $original;
                $url = $useOriginal ? $original : ($variant['play_addr']['url_list'][0] ?? null);
                $clean = $useOriginal || ($variant['has_watermark'] ?? null) === false;
            } else {
                $url = $part['display_image']['url_list'][0] ?? $part['thumbnail']['url_list'][0] ?? null;
            }
            if ($watermark === 'clean_only' && ! $clean) {
                throw new MediaError('CLEAN_COPY_UNAVAILABLE', 'An unverified post was skipped.');
            }
            $this->cdn->validate($url, $platform);
            $result[] = ['platform' => $platform, 'url' => $url, 'type' => $video ? 'video' : 'image', 'watermark' => $clean ? 'clean' : 'unknown'];
        }

        return $result;
    }
}
