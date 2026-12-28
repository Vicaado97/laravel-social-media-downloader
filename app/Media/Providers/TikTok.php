<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\ProviderHttp;

final class TikTok
{
    private const SITE = 'https://www.tiktok.com';

    public function __construct(private ProviderHttp $http) {}

    public function page(string $handle, ?string $cursor): array
    {
        if ($cursor === null) {
            $page = PublicPage::tiktok($this->http->page(self::SITE.'/@'.$handle), 'webapp.user-detail');
            $user = $page['userInfo']['user'] ?? [];
            if (! empty($user['privateAccount']) || strcasecmp((string) ($user['uniqueId'] ?? ''), $handle)) {
                throw new MediaError('PROFILE_UNAVAILABLE', 'TikTok did not return a matching public profile.');
            }
            $uid = $user['secUid'] ?? '';
            $before = '0';
            $total = (int) ($page['userInfo']['stats']['videoCount'] ?? -1);
        } else {
            [$uid,$before,$total] = array_pad(explode(':', $cursor, 3), 3, '');
        }
        if (! is_string($uid) || ! preg_match('/^[a-zA-Z0-9=_-]{8,256}$/D', $uid) || ! preg_match('/^\d{1,15}$/D', $before)) {
            throw new MediaError('PROFILE_UNAVAILABLE', 'TikTok did not provide a public feed.');
        }
        $query = http_build_query(['aid' => 1988, 'app_name' => 'tiktok_web', 'device_platform' => 'web_pc',
            'language' => 'en', 'secUid' => $uid, 'type' => 1, 'count' => 15, 'cursor' => $before]);
        $data = $this->http->json(self::SITE.'/api/creator/item_list/?'.$query, limit: 6291456);
        $posts = $data['itemList'] ?? null;
        if (! empty($data['statusCode']) || ! empty($data['status_code']) || ! is_array($posts) || ! array_is_list($posts) || count($posts) > 50) {
            throw new MediaError('PROFILE_UNAVAILABLE', 'TikTok did not return a public post list.');
        }
        $more = (bool) ($data['hasMorePrevious'] ?? $data['hasMore'] ?? (count($posts) === 15));
        $next = $data['cursor'] ?? null;
        if ($next === null && $posts) {
            $oldest = $posts[array_key_last($posts)]['createTime'] ?? null;
            if (is_numeric($oldest) && $oldest > 0) {
                $next = (int) $oldest * 1000;
            }
        }
        $cursor = $more && is_numeric($next) && $next > 0 ? $uid.':'.$next.':'.$total : null;

        return [$posts, $cursor, $more, (int) $total];
    }

    public function post(string $handle, string $kind, string $id): array
    {
        // TikTok publishes the page data for both photo posts and videos on its video route.
        $html = $this->http->page(self::SITE.'/@'.$handle.'/video/'.$id);
        $data = PublicPage::tiktok($html, 'webapp.video-detail');
        $post = $data['itemInfo']['itemStruct'] ?? null;
        if (! is_array($post) || ($kind === 'photo' && empty($post['imagePost']['images'])) || (string) ($post['id'] ?? '') !== $id || strcasecmp((string) ($post['author']['uniqueId'] ?? ''), $handle)) {
            throw new MediaError('POST_UNAVAILABLE', 'TikTok did not return the requested public post.');
        }

        return $post;
    }
}
