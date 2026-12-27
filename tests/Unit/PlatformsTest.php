<?php

namespace Tests\Unit;

use App\Media\Platforms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlatformsTest extends TestCase
{
    #[DataProvider('links')]
    public function test_matches_an_individual_post_or_file(string $url, string $platform, string $provider): void
    {
        $result = (new Platforms)->parse('https://'.$url);
        $this->assertSame($platform, $result->platform);
        $this->assertSame($provider, $result->provider);
        $this->assertStringNotContainsString('utm_source', $result->url);
    }

    public static function links(): iterable
    {
        foreach ([
            'tiktok' => 'vm.tiktok.com/ZXY987/',
            'instagram' => 'www.instagram.com/p/Abc123/?utm_source=test',
            'facebook' => 'web.facebook.com/watch/?v=12345&utm_source=test',
            'x' => 'x.com/user/status/2345',
            'pinterest' => 'pin.it/Ab12cd',
            'reddit' => 'www.reddit.com/r/test/comments/abc12/my_post/',
            'bluesky' => 'bsky.app/profile/example.com/post/abc3',
            'snapchat' => 'www.snapchat.com/spotlight/abc456',
            'vimeo' => 'vimeo.com/12345678',
            'dailymotion' => 'www.dailymotion.com/video/xabc',
            'twitch' => 'clips.twitch.tv/SmallDemoClip',
            'tumblr' => 'www.tumblr.com/example/12345',
            'streamable' => 'streamable.com/abcd',
            'loom' => 'www.loom.com/share/54321',
            'bilibili' => 'www.bilibili.com/video/BV12345',
            'vk' => 'vk.com/video-123_456',
            'ok' => 'ok.ru/video/12345',
            'rutube' => 'rutube.ru/video/f435edf4/',
            'newgrounds' => 'www.newgrounds.com/portal/view/12345',
            'youtube' => 'www.youtube.com/shorts/ABC01234567',
        ] as $name => $link) {
            yield $name => [$link, $name, 'cobalt'];
        }
        foreach ([
            'reddit' => 'i.redd.it/example.png',
            'pinterest' => 'i.pinimg.com/originals/12/34/56/abcdef.jpg',
            'x' => 'pbs.twimg.com/media/example?format=jpg&name=large',
            'imgur' => 'i.imgur.com/abcd.png',
            'tenor' => 'media.tenor.com/abc/test.gif',
            'giphy' => 'media.giphy.com/media/demo/giphy.gif',
            'wikimedia' => 'upload.wikimedia.org/wikipedia/commons/a/a9/Example.jpg',
            'flickr' => 'live.staticflickr.com/123/12345_abcdef_b.jpg',
        ] as $name => $link) {
            yield $name.' file' => [$link, $name, 'direct'];
        }
        yield 'mastodon' => ['mastodon.social/@user/123', 'mastodon', 'mastodon'];
        yield 'photo' => ['www.facebook.com/photo.php?fbid=1234567', 'facebook', 'graph_photo'];
    }
}
