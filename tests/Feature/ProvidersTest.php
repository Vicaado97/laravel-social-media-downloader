<?php

namespace Tests\Feature;

use App\Models\Resolution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ProvidersTest extends TestCase
{
    use RefreshDatabase;

    private const TT = 'https://www.tiktok.com/@demo/video/1234567890123456789';

    private const IG = 'https://www.instagram.com/reel/Example123';

    private const FB = 'https://www.facebook.com/reel/123456';

    private const BASE = 'http://127.0.0.1:9000/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['media.cobalt_url' => rtrim(self::BASE, '/'), 'media.youtube' => false]);
    }

    private function client(): void
    {
        Sanctum::actingAs(User::create(['name' => 'api']));
    }

    private function resolve(string $url, string $mode = 'prefer_clean')
    {
        return $this->postJson('/api/v1/resolve', ['url' => $url, 'watermark' => $mode, 'rights_confirmed' => true]);
    }

    public function test_token_and_rights_confirmation_required(): void
    {
        $this->getJson('/api/v1/platforms')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->client();
        $this->postJson('/api/v1/resolve', ['url' => self::TT])->assertUnprocessable()->assertJsonValidationErrors('rights_confirmed', 'error.fields');
        $this->getJson('/api/v1/platforms')->assertOk()->assertJsonCount(26, 'data');
        Http::assertNothingSent();
    }

    public function test_untrusted_hosts_and_unsupported_content_never_make_a_request(): void
    {
        $this->client();
        foreach (['file:///etc/hosts', 'http://127.0.0.1/a', 'https://localhost/test', 'https://169.254.169.254/latest',
            'https://i.redd.it.bad.test/test.png', 'https://i.redd.it@evil.test/test.png', 'https://i.redd.it:80/test.png',
            'https://www.instagram.com/%2e%2e/p/abc', 'https://www.youtube.com/playlist?list=abc', 'https://example.org/a.jpg'] as $url) {
            $this->resolve($url)->assertUnprocessable();
        }
        $this->resolve('https://youtu.be/0123456789X')->assertForbidden()->assertJsonPath('error.code', 'PLATFORM_DISABLED');
        Http::assertNothingSent();
    }

    public function test_cobalt_tiktok_photo_picker_skips_audio_and_strips_tracking(): void
    {
        $this->client();
        Http::fake([self::BASE => Http::response(['status' => 'picker', 'audio' => 'https://invalid.test',
            'picker' => [['type' => 'photo', 'url' => self::BASE.'tunnel?id=1'], ['type' => 'photo', 'url' => self::BASE.'tunnel?id=2']]])]);
        $this->resolve('https://www.tiktok.com/@demo/photo/12345678?utm_source=tracker')
            ->assertCreated()->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.1.position', 2)
            ->assertJsonPath('data.items.1.watermark', 'unknown');
        Http::assertSent(fn ($r) => $r['url'] === 'https://www.tiktok.com/@demo/photo/12345678' && $r['alwaysProxy'] === true && $r['localProcessing'] === 'disabled');
    }

    public function test_cobalt_rejects_wrong_tunnel_origin_cover_only_reels_redirects_and_expired_urls(): void
    {
        $this->client();
        Http::fakeSequence()
            ->push(['status' => 'tunnel', 'url' => 'http://127.0.0.1:9001/tunnel?id=1', 'filename' => 'a.mp4'])
            ->push(['status' => 'tunnel', 'url' => self::BASE.'tunnel?id=1', 'filename' => 'cover.jpg'])
            ->push(['status' => 'redirect', 'url' => 'https://untrusted.test/file.png'])
            ->push(['status' => 'tunnel', 'url' => self::BASE.'tunnel?id=1&exp=10000', 'filename' => 'old.mp4'])
            ->push(['status' => 'error', 'error' => ['code' => 'error.api.fetch.fail']], 400)
            ->push($this->tiktok(['video' => ['playAddr' => 'https://v1.tiktokcdn.com/v.mp4']]))
            ->push([], 429);
        $this->resolve(self::TT)->assertStatus(502);
        $this->resolve(self::IG)->assertUnprocessable()->assertJsonPath('error.code', 'VIDEO_UNAVAILABLE');
        $this->resolve(self::FB)->assertStatus(502);
        $this->resolve(self::FB)->assertStatus(410);
        $this->resolve(self::TT)->assertCreated()->assertJsonPath('data.provider', 'public_page');
        $this->resolve(self::TT)->assertStatus(503)->assertJsonPath('error.code', 'PROVIDER_BUSY');
        $this->assertDatabaseCount('resolutions', 1);
    }

    private function tiktok(array $post): string
    {
        $post += ['id' => '1234567890123456789', 'author' => ['uniqueId' => 'demo']];

        return '<script id="__UNIVERSAL_DATA_FOR_REHYDRATION__" type="application/json">'.json_encode(['__DEFAULT_SCOPE__' => [
            'webapp.video-detail' => ['statusCode' => 0, 'itemInfo' => ['itemStruct' => $post]]]]).'</script>';
    }

    public function test_facebook_photos_require_a_matching_canonical_id_and_trusted_image(): void
    {
        $this->client();
        $url = 'https://facebook.com/photo.php?fbid=999&set=a.10';
        $html = '<meta property="og:url" content="https://www.facebook.com/photo/?fbid=999"><meta property="og:image" content="https://scontent.xx.fbcdn.net/full.jpg">';
        Http::fakeSequence()->push(str_replace('999', '9991', $html))->push(str_replace('fbcdn.net', 'other.example', $html))->push($html);
        $this->resolve($url)->assertUnprocessable();
        $this->resolve($url)->assertStatus(502);
        $this->resolve($url)->assertCreated()->assertJsonPath('data.provider', 'public_page');
        $this->assertSame('https://scontent.xx.fbcdn.net/full.jpg', Resolution::first()->items[0]['url']);
        Http::assertSent(fn ($r) => $r->url() === 'https://www.facebook.com/photo/?fbid=999' && ! $r->hasHeader('Authorization'));
    }

    public function test_tiktok_only_uses_explicit_clean_metadata_in_strict_mode(): void
    {
        $this->client();
        config(['media.cobalt_url' => '']);
        $video = ['playAddr' => 'https://v1.tiktokcdn-us.com/video.mp4'];
        $clean = $this->tiktok(['video' => ['hasWatermark' => false] + $video]);
        $marked = $this->tiktok(['video' => ['hasWatermark' => true] + $video]);
        Http::fakeSequence()->push($clean)->push($marked)->push($this->tiktok(['video' => $video]))->push($marked)
            ->push($this->tiktok(['item_control' => ['can_download' => false], 'video' => $video]));
        $this->resolve(self::TT, 'clean_only')->assertCreated()->assertJsonPath('data.items.0.watermark', 'clean');
        $this->resolve(self::TT, 'clean_only')->assertUnprocessable()->assertJsonPath('error.code', 'CLEAN_COPY_UNAVAILABLE');
        $this->resolve(self::TT, 'clean_only')->assertUnprocessable();
        $this->resolve(self::TT, 'source')->assertCreated()->assertJsonPath('data.items.0.watermark', 'present');
        $this->resolve(self::TT)->assertForbidden();
        Http::assertSentCount(5);
    }

    public function test_no_remote_resolver_is_allowed_and_public_page_fallback_has_no_key(): void
    {
        $this->client();
        config(['media.cobalt_url' => 'https://service.invalid']);
        $this->resolve(self::FB)->assertStatus(503);
        Http::assertNothingSent();
        $data = ['gql_data' => ['shortcode_media' => ['shortcode' => 'Example123', 'is_video' => true, 'video_url' => 'https://scontent.cdninstagram.com/test.mp4']]];
        $embed = '<script>init('.json_encode(['contextJSON' => json_encode($data)]).')</script>';
        $image = ['imageURL' => ['urlList' => ['https://p1.tiktokcdn.com/image.jpg']]];
        Http::fake(['https://www.instagram.com/p/Example123/embed/' => Http::response($embed),
            self::TT => Http::response($this->tiktok(['imagePost' => ['images' => [$image, $image]]]))]);
        $this->resolve(self::IG)->assertCreated()->assertJsonPath('data.items.0.type', 'video');
        $this->resolve(str_replace('/video/', '/photo/', self::TT))->assertCreated()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.type', 'image')->assertDontSee('tiktokcdn');
        $this->resolve(self::IG, 'clean_only')->assertUnprocessable()->assertJsonPath('error.code', 'CLEAN_COPY_UNAVAILABLE');
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => $r->hasHeader('x-api-key') || $r->hasHeader('Authorization'));
    }

    public function test_private_content_mismatches_and_video_covers_are_rejected(): void
    {
        $this->client();
        config(['media.cobalt_url' => '']);
        $post = ['shortcode' => 'Example123', 'is_video' => true, 'display_url' => 'https://s.cdninstagram.com/cover.jpg'];
        $page = fn ($data) => '<script>init('.json_encode(['contextJSON' => json_encode($data)]).')</script>';
        Http::fakeSequence()->push($page(['context' => ['copyright_blocked' => true], 'gql_data' => ['shortcode_media' => $post]]))
            ->push($page(['gql_data' => ['shortcode_media' => $post]]))
            ->push($this->tiktok(['id' => '1234567890123456790', 'video' => ['playAddr' => 'https://v.tiktokcdn.com/other.mp4']]))
            ->push($this->tiktok(['privateItem' => true, 'video' => ['playAddr' => 'https://v.tiktokcdn.com/private.mp4']]));
        $this->resolve(self::IG)->assertForbidden();
        $this->resolve(self::IG)->assertStatus(502);
        $this->resolve(self::TT)->assertUnprocessable();
        $this->resolve(self::TT)->assertForbidden();
        $this->assertDatabaseCount('resolutions', 0);
    }

    public function test_mastodon_requires_public_non_sensitive_posts(): void
    {
        $this->client();
        $url = 'https://mastodon.social/@demo/123';
        Http::fakeSequence()->push(['visibility' => 'private'])->push(['visibility' => 'public', 'sensitive' => true])
            ->push(['visibility' => 'public', 'sensitive' => false, 'media_attachments' => [
                ['type' => 'video', 'url' => 'https://files.mastodon.social/media_attachments/files/xyz/original/file.mp4'],
            ]]);
        $this->resolve($url)->assertUnprocessable();
        $this->resolve($url)->assertUnprocessable();
        $this->resolve($url)->assertCreated()->assertJsonPath('data.items.0.type', 'video');
    }

    public function test_public_post_readers_resolve_without_a_sidecar_and_keep_cdn_links_private(): void
    {
        $this->client();
        config(['media.cobalt_url' => '']);
        $vk = 'https://vk.com/video-15_222';
        $ng = 'https://www.newgrounds.com/portal/view/123456';
        $snap = 'https://www.snapchat.com/spotlight/abcdef';
        $player = ['flashvars' => ['metadata' => json_encode(['movie' => ['id' => 123],
            'videos' => [['name' => 'hd', 'url' => 'https://test.okcdn.ru/video.mp4']]])]];
        $page = fn ($url, $media) => '<meta property="og:url" content="'.$url.'"><video src="'.$media.'"></video>';
        $post = ['id' => 'demo', 'over_18' => false, 'subreddit_type' => 'public', 'gallery_data' => ['items' => [['media_id' => 'img']]],
            'media_metadata' => ['img' => ['status' => 'valid', 's' => ['u' => 'https://preview.redd.it/test.jpg']]]];
        Http::fake([
            'https://www.reddit.com/comments/demo.json?raw_json=1' => Http::response([['data' => ['children' => [['data' => $post]]]]]),
            $vk => Http::response($page($vk, 'https://v.vkuser.net/video.mp4')),
            $ng => Http::response($page($ng, 'https://uploads.ngfiles.com/video.webm')),
            $snap => Http::response('<meta property="og:video" content="https://media.sc-cdn.net/clip.mp4">'),
            'https://ok.ru/videoembed/123' => Http::response('<div data-movie-id="123" data-options="'.htmlspecialchars(json_encode($player)).'"></div>'),
            'https://api.bilibili.com/x/web-interface/view?bvid=BV1234567890' => Http::response(['code' => 0, 'data' => ['bvid' => 'BV1234567890', 'cid' => 2, 'rights' => ['download' => 1]]]),
            'https://api.bilibili.com/x/player/playurl*' => Http::response(['code' => 0, 'data' => ['durl' => [['url' => 'https://media.bilivideo.com/sample.mp4']]]]),
        ]);
        foreach ([$vk, $ng, $snap, 'https://ok.ru/video/123', 'https://www.bilibili.com/video/BV1234567890', 'https://www.reddit.com/gallery/demo'] as $link) {
            $this->resolve($link)->assertCreated()->assertJsonPath('data.provider', 'public_page')
                ->assertJsonPath('data.items.0.type', str_contains($link, 'reddit') ? 'image' : 'video')->assertDontSee('https://');
        }
    }

    public function test_private_snapshots_foreign_cdns_and_paid_streams_are_rejected(): void
    {
        $this->client();
        config(['media.cobalt_url' => '']);
        $snap = 'https://www.snapchat.com/spotlight/abc';
        $data = ['props' => ['pageProps' => ['spotlight' => ['snap' => ['isPrivate' => true]]]]];
        Http::fake([
            $snap => Http::response('<meta property="og:video" content="https://media.sc-cdn.net/clip.mp4"><script id="__NEXT_DATA__">'.json_encode($data).'</script>'),
            'https://www.newgrounds.com/portal/view/123' => Http::response('<link rel="canonical" href="https://www.newgrounds.com/portal/view/123"><video src="https://uploads.ngfiles.com.invalid/video.mp4"></video>'),
            'https://api.bilibili.com/x/web-interface/*' => Http::response(['code' => 0, 'data' => ['bvid' => 'BV1234567890', 'cid' => 2, 'rights' => ['download' => 1, 'pay' => 1]]]),
        ]);
        $this->resolve($snap)->assertUnprocessable();
        $this->resolve('https://www.newgrounds.com/portal/view/123')->assertStatus(502);
        $this->resolve('https://www.bilibili.com/video/BV1234567890')->assertUnprocessable();
        Http::assertSentCount(3);
    }

    public function test_strict_mode_uses_explicitly_clean_variants_and_rejects_ambiguous_metadata(): void
    {
        $this->client();
        config(['media.cobalt_url' => '']);
        $variant = ['hasWatermark' => false, 'PlayAddr' => ['UrlList' => ['https://a.tiktokcdn.com/clean.mp4']]];
        $video = ['hasWatermark' => true, 'playAddr' => 'https://a.tiktokcdn.com/marked.mp4', 'bitrateInfo' => [$variant]];
        $ig = ['shortcode' => 'Example123', 'is_video' => true, 'is_watermarked' => false, 'video_url' => 'https://media.cdninstagram.com/test.mp4'];
        $embed = fn ($post) => '<script>init('.json_encode(['contextJSON' => json_encode(['gql_data' => ['shortcode_media' => $post]])]).')</script>';
        Http::fakeSequence()->push($this->tiktok(['video' => $video]))->push($embed($ig))->push($embed($ig + ['hasWatermark' => true]));
        $this->resolve(self::TT, 'clean_only')->assertCreated()->assertJsonPath('data.items.0.watermark', 'clean');
        $this->assertSame('https://a.tiktokcdn.com/clean.mp4', Resolution::first()->items[0]['url']);
        $this->resolve(self::IG, 'clean_only')->assertCreated()->assertJsonPath('data.items.0.watermark', 'clean');
        $this->resolve(self::IG, 'clean_only')->assertUnprocessable();
    }
}
