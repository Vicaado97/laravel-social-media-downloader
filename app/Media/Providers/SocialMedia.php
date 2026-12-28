<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\ProviderHttp;
use App\Media\Source;

/** Shared first-party media parsing for individual posts and queued profiles. */
final class SocialMedia
{
    public function __construct(private Instagram $instagram, private TikTok $tiktok, private ProviderHttp $http) {}

    public function supports(Source $source): bool
    {
        if ($source->provider === 'cobalt' && in_array($source->platform, PublicPosts::PLATFORMS, true)) {
            return true;
        }

        return match ($source->platform) {
            'facebook' => $source->provider === 'public_page',
            'instagram' => (bool) preg_match('~/(?:p|reels?|tv)/([\w-]+)$~D', $source->url),
            'tiktok' => (bool) preg_match('~/@([\w.-]+)/(video|photo)/(\d+)$~D', $source->url),
            default => false,
        };
    }

    public function resolve(Source $source, string $watermark, string $quality = 'max'): array
    {
        if (in_array($source->platform, PublicPosts::PLATFORMS, true)) {
            return app(PublicPosts::class)->resolve($source, $quality);
        }
        if ($source->platform === 'facebook' && $source->provider === 'public_page') {
            $doc = PublicPage::xpath($this->http->page($source->url));
            $canonical = $doc->evaluate('string(//meta[@property="og:url"]/@content)');
            $image = $doc->evaluate('string(//meta[@property="og:image"]/@content)');
            if (! preg_match('~^https://(?:www\.)?facebook\.com/(?:photo(?:\.php)?/?\?fbid=|[\w.]+/photos/(?:[\w.]+/)?)'.preg_quote($source->objectId, '~').'(?:[/?&#]|$)~D', $canonical)) {
                throw new MediaError('POST_UNAVAILABLE', 'Facebook did not return a public photo for this link.');
            }

            return [$this->item('facebook', 'image', $image)];
        }
        if ($source->platform === 'instagram' && preg_match('~/(?:p|reels?|tv)/([\w-]+)$~D', $source->url, $match)) {
            $post = $this->instagram->post($match[1]);
        } elseif ($source->platform === 'tiktok' && preg_match('~/@([\w.-]+)/(video|photo)/(\d+)$~D', $source->url, $match)) {
            $post = $this->tiktok->post($match[1], $match[2], $match[3]);
        } else {
            throw new MediaError('POST_UNAVAILABLE', 'Paste the full public post link.');
        }

        return $this->items($post, $source->platform, 'both', $watermark);
    }

    private function permitted(array $post): void
    {
        foreach (['is_ad', 'isAd', 'is_private', 'privateItem', 'secret', 'isProhibited', 'forFriend', 'takeDown',
            'copyright_blocked', 'is_unavailable', 'prevent_download', 'is_unpublished'] as $flag) {
            if (! empty($post[$flag])) {
                throw new MediaError('DOWNLOAD_RESTRICTED', 'This post is restricted or unavailable.', 403);
            }
        }
        if (! empty($post['user']['is_private']) || ! empty($post['owner']['is_private']) || ! empty($post['owner']['is_unpublished'])
            || ! empty($post['author']['privateAccount']) || ! empty($post['author']['prevent_download'])
            || ! ($post['is_downloadable'] ?? true) || ! ($post['downloadEnabled'] ?? true)
            || ! ($post['item_control']['can_download'] ?? true) || ! ($post['aweme_control']['can_download'] ?? true)) {
            throw new MediaError('DOWNLOAD_RESTRICTED', 'This post cannot be downloaded.', 403);
        }
    }

    private function assertOwner(array $post, ?string $handle): void
    {
        $owner = $post['owner']['username'] ?? $post['user']['username'] ?? $post['author']['uniqueId'] ?? null;
        if ($handle !== null && $owner !== null && (! is_string($owner) || strcasecmp($owner, $handle))) {
            throw MediaError::invalid();
        }
    }

    public function items(array $post, string $platform, string $selection, string $watermark, ?string $handle = null): array
    {
        $this->permitted($post);
        $this->assertOwner($post, $handle);

        if ($platform === 'tiktok') {
            return $this->tiktokItems($post, $selection, $watermark);
        }
        $items = [];
        $wantsVideo = $selection !== 'photos';
        // The profile grid may expose only a cover for a video or carousel.
        if ($handle !== null && isset($post['shortcode']) && (
            (! empty($post['is_video']) && $wantsVideo && empty($post['video_url']))
            || (($post['__typename'] ?? '') === 'GraphSidecar' && empty($post['edge_sidecar_to_children']['edges']))
        )) {
            if (! is_string($post['shortcode'])) {
                throw MediaError::invalid();
            }
            $post = $this->instagram->post($post['shortcode']);
            $this->permitted($post);
            $this->assertOwner($post, $handle);
        }
        $children = $post['edge_sidecar_to_children']['edges'] ?? $post['carousel_media'] ?? null;
        if (($post['__typename'] ?? '') === 'GraphSidecar' && ! $children) {
            throw MediaError::invalid();
        }
        if ($children !== null && (! is_array($children) || ! array_is_list($children) || ! $children || count($children) > 35)) {
            throw MediaError::invalid();
        }
        foreach ($children ?? [$post] as $child) {
            $node = $child['node'] ?? $child;
            if (! is_array($node)) {
                throw MediaError::invalid();
            }
            $this->permitted($node);
            $video = ! empty($node['is_video']) || ($node['__typename'] ?? '') === 'GraphVideo' ||
                ($node['media_type'] ?? 0) == 2 || ! empty($node['video_url']) || ! empty($node['video_versions']);
            if (($video && ! $wantsVideo) || (! $video && $selection === 'videos')) {
                continue;
            }
            $url = $video ? ($node['video_url'] ?? $node['video_versions'][0]['url'] ?? null)
                : ($node['display_url'] ?? $node['image_versions2']['candidates'][0]['url'] ?? null);
            $status = $this->watermark($node);
            if ($watermark === 'clean_only' && $status !== 'clean') {
                throw new MediaError('CLEAN_COPY_UNAVAILABLE', 'Instagram did not verify a clean copy.');
            }
            $item = $this->item('instagram', $video ? 'video' : 'image', $url, $status);
            if ($video && isset($node['display_url'])) {
                $item['cover'] = $node['display_url'];
            }
            $items[] = $item;
        }

        return $items;
    }

    private function tiktokItems(array $post, string $selection, string $watermark): array
    {
        if (isset($post['imagePost'])) {
            if ($selection === 'videos') {
                return [];
            }
            $images = $post['imagePost']['images'] ?? null;
            if (! is_array($images) || ! $images || ! array_is_list($images) || count($images) > 35) {
                throw MediaError::invalid();
            }
            $items = [];
            foreach ($images as $image) {
                if (! is_array($image)) {
                    throw MediaError::invalid();
                }
                $this->permitted($image);
                $status = $this->watermark($image);
                if ($watermark === 'clean_only' && $status !== 'clean') {
                    throw new MediaError('CLEAN_COPY_UNAVAILABLE', 'TikTok did not verify a clean copy.');
                }
                $items[] = $this->item('tiktok', 'image', $image['imageURL']['urlList'][0] ?? null, $status);
            }

            return $items;
        }
        if ($selection === 'photos') {
            return [];
        }
        $video = $post['video'] ?? [];
        $url = $video['playAddr'] ?? $video['downloadAddr'] ?? null;
        $status = $this->watermark($video);
        if ($watermark !== 'source' && $status !== 'clean') {
            foreach ($video['bitrateInfo'] ?? [] as $variant) {
                if (! is_array($variant) || $this->watermark($variant) !== 'clean') {
                    continue;
                }
                $candidate = $variant['PlayAddr']['UrlList'][0] ?? null;
                if (is_string($candidate)) {
                    $url = $candidate;
                    $status = 'clean';
                    break;
                }
            }
        }
        if ($watermark === 'clean_only' && $status !== 'clean') {
            throw new MediaError('CLEAN_COPY_UNAVAILABLE', 'TikTok did not verify a clean copy.');
        }

        $item = $this->item('tiktok', 'video', $url, $status);
        if (is_string($video['cover'] ?? null)) {
            $item['cover'] = $video['cover'];
        }

        return [$item];
    }

    private function watermark(array $metadata): string
    {
        $flags = [$metadata['hasWatermark'] ?? null, $metadata['has_watermark'] ?? null, $metadata['is_watermarked'] ?? null];
        if (in_array(true, $flags, true)) {
            return 'present';
        }

        return in_array(false, $flags, true) ? 'clean' : 'unknown';
    }

    private function item(string $platform, string $type, mixed $url, string $watermark = 'unknown'): array
    {
        $this->validate($url, $platform);

        return compact('platform', 'type', 'url', 'watermark');
    }

    public function validate(mixed $url, string $platform): string
    {
        if (in_array($platform, PublicPosts::PLATFORMS, true)) {
            return PublicPosts::validate($url, $platform);
        }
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
