<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\ProviderHttp;
use App\Media\Source;

// Opt-in paid route. Never send a post to another provider automatically on failure.
final class ScrapeCreators
{
    public function __construct(private ProviderHttp $http) {}

    public function resolve(Source $source, string $quality, string $watermark): array
    {
        $endpoint = match ($source->platform) {
            'tiktok' => '/v2/tiktok/video','facebook' => '/v1/facebook/post','instagram' => '/v1/instagram/post',
        };
        $data = $this->http->json('https://api.scrapecreators.com'.$endpoint.'?'.http_build_query(['url' => $source->url]),
            headers: ['x-api-key' => config('media.sc_key')]);
        if (($data['success'] ?? false) !== true) {
            throw MediaError::invalid();
        }

        return match ($source->platform) {
            'tiktok' => $this->tiktok($data['aweme_detail'] ?? [], $watermark),
            'instagram' => $this->instagram($data['data']['xdt_shortcode_media'] ?? []),
            'facebook' => $this->facebook($data, $quality),
        };
    }

    private function tiktok(array $post, string $watermark): array
    {
        if (($post['status']['is_private'] ?? false) || ($post['status']['is_delete'] ?? false)
            || ($post['aweme_control']['can_download'] ?? true) === false || ($post['prevent_download'] ?? false)) {
            throw new MediaError('DOWNLOAD_RESTRICTED', 'This post is unavailable for download.', 403);
        }
        $images = $post['image_post_info']['images'] ?? [];
        if ($images) {
            $items = [];
            foreach ($images as $image) {
                $url = $image['display_image']['url_list'][0] ?? $image['thumbnail']['url_list'][0] ?? null;
                $items[] = $this->item('image', $url, 'tiktok');
            }

            return $items;
        }
        $video = $post['video'] ?? [];
        $clean = $video['download_no_watermark_addr']['url_list'][0] ?? null;
        if ($clean && $watermark !== 'source') {
            return [$this->item('video', $clean, 'tiktok', 'clean')];
        }
        $status = match ($video['has_watermark'] ?? null) {
            false => 'clean',true => 'present',default => 'unknown'
        };

        return [$this->item('video', $video['play_addr']['url_list'][0] ?? null, 'tiktok', $status)];
    }

    private function instagram(array $post): array
    {
        if (($post['owner']['is_private'] ?? false) || ($post['is_downloadable'] ?? true) === false) {
            throw new MediaError('DOWNLOAD_RESTRICTED', 'This post is unavailable for download.', 403);
        }
        $nodes = $post['edge_sidecar_to_children']['edges'] ?? [['node' => $post]];
        $items = [];
        foreach ($nodes as $edge) {
            $node = $edge['node'] ?? [];
            $video = $node['is_video'] ?? isset($node['video_url']);
            $items[] = $this->item($video ? 'video' : 'image', $node[$video ? 'video_url' : 'display_url'] ?? null, 'instagram');
        }

        return $items;
    }

    private function facebook(array $data, string $quality): array
    {
        if (! empty($data['video'])) {
            $sd = $data['video']['sd_url'] ?? null;
            $hd = $data['video']['hd_url'] ?? null;

            return [$this->item('video', in_array($quality, ['480', '360'], true) ? ($sd ?: $hd) : ($hd ?: $sd), 'facebook')];
        }

        return [$this->item('image', $data['image_url'] ?? null, 'facebook')];
    }

    private function item(string $type, mixed $url, string $platform, string $watermark = 'unknown'): array
    {
        $this->validate($url, $platform);

        return compact('type', 'url', 'platform', 'watermark');
    }

    public function validate(mixed $url, string $platform): string
    {
        $domain = match ($platform) {
            'tiktok' => '(?:tiktokcdn(?:-eu|-us)?\.com|tiktokv\.com|tiktok\.com|muscdn\.com)',
            'instagram' => '(?:cdninstagram\.com|fbcdn\.net)',
            'facebook' => 'fbcdn\.net',default => throw MediaError::invalid(),
        };
        if (! is_string($url) || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || ! preg_match('~^https://(?:[a-z0-9-]+\.)+'.$domain.'/~iD', $url)) {
            throw MediaError::invalid();
        }

        return $url;
    }
}
