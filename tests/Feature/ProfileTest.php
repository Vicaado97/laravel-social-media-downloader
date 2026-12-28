<?php

namespace Tests\Feature;

use App\Jobs\ScanProfile;
use App\Media\ProfileFeed;
use App\Models\Download;
use App\Models\ProfileSetting;
use App\Models\TelegramSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

final class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = 'https://scontent.cdninstagram.com/test.png';

    private const IG = 'https://api.scrapecreators.com/v2/instagram/user/posts?handle=demo';

    private const TT = 'https://api.scrapecreators.com/v3/tiktok/profile/videos?handle=demo';

    private const FORM = ['url' => 'https://www.instagram.com/demo/', 'rights_confirmed' => true, 'selection' => 'both'];

    private const TIKTOK = 'https://www.tiktok.com/@demo?share=1';

    private const KEY = 'profile-provider-test-key';

    private string $png;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $this->withSession(['browser_client' => 'test-visitor']);
    }

    private function enable(array $extra = []): void
    {
        ProfileSetting::first()->update($extra + ['provider_key' => self::KEY, 'web' => true, 'api' => true, 'telegram' => true]);
    }

    private function photo(string $id): array
    {
        return ['pk' => $id, 'image_versions2' => ['candidates' => [['url' => self::PHOTO]]]];
    }

    public function test_only_profile_urls_are_recognized(): void
    {
        foreach (['https://www.instagram.com/p/abc/', 'https://instagram.com/reels/', 'https://tiktok.com/@someone/video/12345',
            'https://instagram.com.bad.example/abc', 'https://instagram.com/../', 'https://tiktok.com/@abc./', 'http://instagram.com/demo/'] as $url) {
            $this->assertNull(ProfileFeed::parse($url));
        }
        $this->assertSame('demo', ProfileFeed::parse(self::TIKTOK)->objectId);
        $this->assertSame('demo', ProfileFeed::parse(self::FORM['url'])->objectId);
    }

    public function test_admin_opt_in_keeps_provider_key_secret_and_separates_channels(): void
    {
        $this->get('/admin/profiles')->assertRedirect('/admin/login');
        $this->postJson('/web/profiles', self::FORM)->assertForbidden();
        $this->postJson('/api/v1/profiles', self::FORM)->assertUnauthorized();
        $pass = bin2hex(random_bytes(12));
        DB::table('operators')->insert(['email' => 'profiles@example.test', 'password' => Hash::make($pass)]);
        $this->post('/admin/login', ['email' => 'profiles@example.test', 'password' => $pass])->assertRedirect('/admin');
        $settings = ['api' => true, 'web' => false, 'telegram' => true, 'page_limit' => 3, 'daily_budget' => 10];
        $this->postJson('/admin/profiles', $settings)->assertUnprocessable();
        $this->postJson('/admin/profiles', $settings + ['provider_key' => self::KEY])->assertOk()->assertDontSee(self::KEY);
        $this->get('/admin/profiles')->assertOk()->assertDontSee(self::KEY);
        $this->assertNotSame(self::KEY, DB::table('profile_settings')->value('provider_key'));
        $this->postJson('/web/profiles', self::FORM)->assertForbidden();
        $this->postJson('/admin/profiles', $settings + ['remove' => true])->assertOk();
        $this->assertNull(ProfileSetting::first()->provider_key);
        Http::assertNothingSent();
    }

    public function test_instagram_profile_paginates_deduplicates_handles_mixed_carousels_and_checks_ownership(): void
    {
        $this->enable();
        $mixed = ['pk' => '1', 'carousel_media' => [$this->photo('a'), $this->photo('b'), ['media_type' => 2, 'video_versions' => [['url' => 'https://scontent.cdninstagram.com/not-selected.mp4']]]]];
        Http::fake([self::IG => Http::response(['success' => true, 'items' => [$mixed], 'more_available' => true, 'next_max_id' => 'page_2']),
            self::IG.'&next_max_id=page_2' => Http::response(['success' => true, 'items' => [$mixed, $this->photo('2')], 'more_available' => false]),
            self::PHOTO => fn () => Http::response($this->png)]);
        $id = $this->postJson('/web/profiles', ['selection' => 'photos'] + self::FORM)->assertAccepted()->json('data.id');
        $data = $this->getJson('/web/profiles/'.$id)->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonCount(2, 'data.parts')
            ->assertJsonPath('data.pages', 2)->assertJsonPath('data.parts.0.items', 2)->assertJsonPath('data.parts.1.items', 1)
            ->assertDontSee('cdninstagram')->json('data');
        Http::assertSent(fn ($r) => $r->url() === self::IG.'&next_max_id=page_2' && $r->hasHeader('x-api-key', self::KEY));
        $file = $this->get($data['parts'][0]['file_url'])->assertDownload('instagram-part-001.zip');
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($file->baseResponse->getFile()->getPathname()));
        $this->assertSame(2, $archive->numFiles);
        $this->assertSame($this->png, $archive->getFromIndex(1));
        $archive->close();
        $this->withSession(['browser_client' => 'other']);
        $this->getJson('/web/profiles/'.$id)->assertNotFound();
        $this->deleteJson('/web/profiles/'.$id)->assertNotFound();
        $this->withSession(['browser_client' => 'test-visitor']);
        $this->deleteJson('/web/profiles/'.$id)->assertNoContent();
        $this->get($data['parts'][0]['file_url'])->assertNotFound();
    }

    public function test_tiktok_follows_empty_page_and_selects_only_permitted_videos(): void
    {
        $this->enable();
        Sanctum::actingAs(User::create(['name' => 'api-test']));
        $file = Storage::disk('local')->path('short.mp4');
        (new Process(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=size=64x48:duration=0.2', '-an', '-c:v', 'mpeg4', '-y', $file]))->mustRun();
        $url = 'https://v16.tiktokcdn.com/file.mp4';
        $clip = ['aweme_id' => '2', 'video' => ['play_addr' => ['url_list' => [$url]]]];
        $image = ['aweme_id' => '3', 'image_post_info' => ['images' => [['display_image' => ['url_list' => ['https://p.tiktokcdn.com/x.png']]]]]];
        Http::fake([self::TT => Http::response(['success' => true, 'aweme_list' => [], 'has_more' => 1, 'max_cursor' => 301]),
            self::TT.'&max_cursor=301' => Http::response(['success' => true, 'aweme_list' => [$image, $clip, ['aweme_id' => '4', 'prevent_download' => true] + $clip], 'has_more' => 0]),
            $url => Http::response(file_get_contents($file))]);
        $id = $this->postJson('/api/v1/profiles', ['url' => self::TIKTOK, 'selection' => 'videos'] + self::FORM)->assertAccepted()->json('data.id');
        $this->getJson('/api/v1/profiles/'.$id)->assertJsonPath('data.status', 'partial')->assertJsonPath('data.parts.0.items', 1)
            ->assertJsonPath('data.pages', 2)->assertJsonPath('data.skipped_posts', 1);
        Http::assertSentCount(3);
    }

    public function test_repeated_cursor_and_daily_cap_cannot_run_away(): void
    {
        $this->enable(['daily_budget' => 2]);
        $body = ['success' => true, 'items' => [$this->photo('1')], 'next_max_id' => 'same', 'more_available' => true];
        Http::fake([self::IG.'*' => fn () => Http::response($body), self::PHOTO => Http::response($this->png)]);
        $id = $this->postJson('/web/profiles', self::FORM)->assertAccepted()->json('data.id');
        $this->getJson('/web/profiles/'.$id)->assertJsonPath('data.status', 'partial')->assertJsonPath('data.pages', 2)
            ->assertJsonPath('data.note', 'The provider did not supply a new page cursor.');
        $this->postJson('/web/profiles', self::FORM)->assertStatus(429);
        Http::assertSentCount(3);
    }

    public function test_web_cancellation_prevents_metered_requests(): void
    {
        $this->enable();
        Queue::fake();
        $id = $this->postJson('/web/profiles', self::FORM)->assertAccepted()->json('data.id');
        $this->deleteJson('/web/profiles/'.$id)->assertNoContent();
        app()->call([new ScanProfile($id), 'handle']);
        Http::assertNothingSent();
    }

    public function test_restricted_or_non_cdn_items_are_never_fetched(): void
    {
        $this->enable();
        $private = ['pk' => 'p', 'user' => ['is_private' => true]] + $this->photo('1');
        $denied = ['pk' => 'denied', 'is_downloadable' => 0, 'carousel_media' => [$this->photo('x')]];
        $untrusted = ['pk' => 'unknown', 'image_versions2' => ['candidates' => [['url' => 'https://example.org/other.jpg']]]];
        Http::fake([self::IG => Http::response(['success' => true, 'items' => [$private, $untrusted, $denied]])]);
        $id = $this->postJson('/web/profiles', self::FORM)->assertAccepted()->json('data.id');
        $this->getJson('/web/profiles/'.$id)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.skipped_posts', 3);
        Http::assertSentCount(1);
    }

    public function test_telegram_profile_requires_opt_in_before_sending_a_zip_and_obeys_platform_policy(): void
    {
        $this->enable(['page_limit' => 1]);
        $secret = str_repeat('a', 40);
        config(['telegram.token' => '1234:fixture-telegram-provider-test', 'telegram.secret' => $secret]);
        Http::fake(['https://api.telegram.org/*' => fn () => Http::response(['ok' => true]),
            self::IG => Http::response(['success' => true, 'items' => [$this->photo('a')], 'more_available' => true, 'next_max_id' => 'b']),
            self::PHOTO => Http::response($this->png)]);
        $message = ['text' => self::FORM['url'], 'from' => ['id' => 42], 'chat' => ['type' => 'private', 'id' => 42]];
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $secret];
        $this->postJson('/api/telegram/webhook', ['update_id' => 1, 'message' => $message], $headers)->assertNoContent();
        Http::assertSentCount(1);
        $button = Http::recorded()->first()[0]['reply_markup']['inline_keyboard'][1][0]['callback_data'];
        $this->assertStringEndsWith(':both', $button);
        $this->postJson('/api/telegram/webhook', ['update_id' => 2, 'callback_query' => ['data' => $button, 'from' => ['id' => 42], 'id' => 'select', 'message' => $message]], $headers)->assertOk();
        $this->assertDatabaseHas('media_activity', ['channel' => 'telegram', 'delivery' => 'uploaded']);
        $this->assertSame(1, ProfileSetting::first()->usedToday());
        TelegramSetting::current()->update(['denied' => ['instagram']]);
        $this->postJson('/api/telegram/webhook', ['update_id' => 3, 'message' => $message], $headers)->assertNoContent();
        $this->assertStringContainsString('disabled', Http::recorded()->last()[0]['text']);
        $this->assertSame(1, Download::count());
    }
}
