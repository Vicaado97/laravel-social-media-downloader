<?php

namespace App\Media;

use App\Media\Providers\Instagram;
use App\Media\Providers\TikTok;

final class ProfileFeed
{
    public function __construct(private Instagram $instagram, private TikTok $tiktok) {}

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

    /** @return array{array,?string,bool,int} Posts, next cursor, more pages, reported total (-1 if unknown). */
    public function page(string $platform, string $handle, ?string $cursor): array
    {
        if (! self::parse(match ($platform) {
            'instagram' => 'https://www.instagram.com/'.$handle.'/',
            'tiktok' => 'https://www.tiktok.com/@'.$handle,
            default => '',
        }) || ! preg_match('/^[a-zA-Z0-9_.]+$/D', $handle)) {
            throw MediaError::invalid();
        }

        return $platform === 'instagram' ? $this->instagram->page($handle, $cursor) : $this->tiktok->page($handle, $cursor);
    }
}
