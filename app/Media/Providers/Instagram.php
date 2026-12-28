<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\ProviderHttp;

final class Instagram
{
    private const SITE = 'https://www.instagram.com';

    public function __construct(private ProviderHttp $http) {}

    public function page(string $handle, ?string $cursor): array
    {
        if ($cursor === null) {
            $html = $this->http->page(self::SITE.'/'.$handle.'/embed/');
            $profile = PublicPage::instagram($html)['context'] ?? [];
            $list = $profile['graphql_media'] ?? null;
            if (! empty($profile['is_private']) || strcasecmp((string) ($profile['username'] ?? ''), $handle)
                || ! is_array($list) || ! array_is_list($list) || count($list) > 24) {
                throw new MediaError('PROFILE_UNAVAILABLE', 'Instagram did not return a matching public profile.');
            }
            $posts = array_map(fn ($entry) => $entry['shortcode_media'] ?? null, $list);
            $total = (int) ($profile['posts_count'] ?? -1);
            $id = (string) ($profile['owner_id'] ?? '');
            $more = $total < 0 || $total > count($posts);

            // The public preview is useful even when the network declines to list older posts.
            return [$posts, $more && ctype_digit($id) ? $id.':start:'.$total : null, $more, $total];
        }

        [$owner,$after,$total] = array_pad(explode(':', $cursor, 3), 3, '');
        if (! ctype_digit($owner) || ! preg_match('/^[a-zA-Z0-9_.=-]{1,512}$/D', $after)) {
            throw MediaError::invalid();
        }
        $query = ['count' => 12];
        if ($after !== 'start') {
            $query['max_id'] = $after;
        }
        try {
            $feed = $this->http->json(self::SITE.'/api/v1/feed/user/'.$owner.'/?'.http_build_query($query), limit: 6291456);
        } catch (MediaError $error) {
            if ($error->reason === 'PROVIDER_BUSY') {
                throw $error;
            }
            throw new MediaError('LIMITED_PROFILE', 'Instagram only shared recent posts. The rest of this profile was unavailable.');
        }
        $posts = $feed['items'] ?? null;
        if (! empty($feed['user']['is_private']) || ! is_array($posts) || ! array_is_list($posts) || count($posts) > 50
            || ($feed['status'] ?? 'ok') !== 'ok' || strcasecmp((string) ($feed['user']['username'] ?? $handle), $handle)) {
            throw new MediaError('LIMITED_PROFILE', 'Instagram did not provide any more public posts.');
        }
        $more = (bool) ($feed['more_available'] ?? isset($feed['next_max_id']));
        $next = $feed['next_max_id'] ?? null;
        $cursor = $more && (is_string($next) || is_int($next)) && $next !== '' ? $owner.':'.$next.':'.$total : null;

        return [$posts, $cursor, $more, (int) $total];
    }

    public function post(string $code): array
    {
        if (! preg_match('/^[\w-]{1,64}$/D', $code)) {
            throw MediaError::invalid();
        }
        $html = $this->http->page(self::SITE.'/p/'.$code.'/embed/', 7);
        $data = PublicPage::instagram($html);
        if (! empty($data['context']['copyright_blocked']) || ! empty($data['context']['is_private'])) {
            throw new MediaError('DOWNLOAD_RESTRICTED', 'Instagram restricted this post.', 403);
        }
        $post = $data['gql_data']['shortcode_media'] ?? null;
        if (is_array($post) && ($post['shortcode'] ?? '') === $code) {
            return $post;
        }
        // Single photos can arrive as a plain embedded image without a JSON payload.
        if (! $data && str_contains($html, '"isRichEmbed":false') && str_contains($html, '"isSidecar":false')
            && str_contains($html, '"isProfileEmbed":false')) {
            $src = PublicPage::xpath($html)->evaluate('string(//img[@class="EmbeddedMediaImage"]/@src)');
            if ($src) {
                return ['shortcode' => $code, 'is_video' => false, 'display_url' => $src];
            }
        }
        throw new MediaError('POST_UNAVAILABLE', 'Instagram did not provide public media for this post.');
    }
}
