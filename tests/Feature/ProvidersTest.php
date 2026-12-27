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
        config(['media.cobalt_url' => rtrim(self::BASE, '/'), 'media.sc_key' => null, 'media.facebook_token' => null, 'media.youtube' => false]);
    }

    private function client(bool $external = false): void
    {
        Sanctum::actingAs(User::create(['name' => 'api']));
        if ($external) {
            config(['media.sc_key' => 'fixture', 'media.sc_client' => 'api', 'media.sc_platforms' => ['tiktok', 'instagram', 'facebook']]);
        }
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
            ->push([], 429);
        $this->resolve(self::TT)->assertStatus(502);
        $this->resolve(self::IG)->assertUnprocessable()->assertJsonPath('error.code', 'VIDEO_UNAVAILABLE');
        $this->resolve(self::FB)->assertStatus(502);
        $this->resolve(self::FB)->assertStatus(410);
        $this->resolve(self::TT)->assertUnprocessable()->assertJsonPath('error.code', 'POST_UNAVAILABLE');
        $this->resolve(self::TT)->assertStatus(503)->assertJsonPath('error.code', 'PROVIDER_BUSY');
        $this->assertDatabaseCount('resolutions', 0);
    }

    public function test_facebook_graph_honors_client_and_uses_largest_photo(): void
    {
        $this->client();
        $url = 'https://facebook.com/photo.php?fbid=999&set=a.10';
        config(['media.facebook_token' => 'fixture', 'media.facebook_version' => 'v99.0', 'media.facebook_client' => 'other']);
        $this->resolve($url)->assertStatus(503);
        Http::assertNothingSent();
        config(['media.facebook_client' => 'api']);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['images' => [
            ['width' => 40, 'height' => 40, 'source' => 'https://scontent.xx.fbcdn.net/s.jpg'],
            ['width' => 400, 'height' => 600, 'source' => 'https://scontent.xx.fbcdn.net/l.jpg'],
        ]])]);
        $this->resolve($url)->assertCreated()->assertJsonPath('data.provider', 'graph_photo');
        $this->assertSame('https://scontent.xx.fbcdn.net/l.jpg', Resolution::first()->items[0]['url']);
        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v99.0/999?fields=images' && $r->hasHeader('Authorization', 'Bearer fixture'));
    }

    public function test_tiktok_only_uses_explicit_clean_metadata_in_strict_mode(): void
    {
        $this->client(true);
        $post = fn ($video) => ['success' => true, 'aweme_detail' => ['video' => $video]];
        $video = ['has_watermark' => true, 'play_addr' => ['url_list' => ['https://v.tiktokcdn-us.com/marked.mp4']]];
        $explicit = $video + ['download_no_watermark_addr' => ['url_list' => ['https://v.tiktokcdn-eu.com/clean.mp4']]];
        Http::fakeSequence()->push($post($explicit))->push($post($video))->push($post(['has_watermark' => false] + $video))
            ->push($post($video))->push(['success' => true, 'aweme_detail' => ['aweme_control' => ['can_download' => false], 'video' => $explicit]]);
        $this->resolve(self::TT, 'clean_only')->assertCreated()->assertJsonPath('data.items.0.watermark', 'clean');
        $this->assertSame('https://v.tiktokcdn-eu.com/clean.mp4', Resolution::first()->items[0]['url']);
        $this->resolve(self::TT, 'clean_only')->assertUnprocessable()->assertJsonPath('error.code', 'CLEAN_COPY_UNAVAILABLE');
        $this->resolve(self::TT, 'clean_only')->assertCreated()->assertJsonPath('data.items.0.watermark', 'clean');
        $this->resolve(self::TT, 'source')->assertCreated()->assertJsonPath('data.items.0.watermark', 'present');
        $this->resolve(self::TT)->assertForbidden();
        Http::assertSent(fn ($r) => $r->hasHeader('x-api-key', 'fixture') && str_starts_with($r->url(), 'https://api.scrapecreators.com/v2/tiktok/video?'));
    }

    public function test_provider_selection_and_instagram_and_facebook_shapes(): void
    {
        $this->client(true);
        Http::fakeSequence()
            ->push(['success' => true, 'data' => ['xdt_shortcode_media' => ['is_video' => true, 'video_url' => 'https://scontent.cdninstagram.com/test.mp4']]])
            ->push(['success' => true, 'video' => ['hd_url' => 'https://video.xx.fbcdn.net/video.mp4']])
            ->push(['success' => true, 'video' => ['hd_url' => 'https://outside.invalid/video.mp4']])
            ->push(['success' => true, 'aweme_detail' => ['image_post_info' => ['images' => [
                ['display_image' => ['url_list' => ['https://p1.tiktokcdn.com/image.jpg']]],
            ]]]]);
        $this->resolve(self::IG)->assertCreated()->assertJsonPath('data.items.0.type', 'video');
        $this->resolve(self::FB)->assertCreated()->assertJsonPath('data.provider', 'scrapecreators');
        $this->resolve(self::FB)->assertStatus(502);
        $this->resolve(self::TT)->assertCreated()->assertJsonPath('data.items.0.type', 'image');
        $this->resolve(self::IG, 'clean_only')->assertUnprocessable();
        Http::assertSentCount(4);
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
}
