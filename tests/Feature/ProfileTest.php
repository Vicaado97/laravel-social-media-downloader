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

    private const IG = 'https://www.instagram.com/demo/embed/';

    private const MORE = 'https://www.instagram.com/api/v1/feed/user/123/?count=12';

    private const TT = 'https://www.tiktok.com/@demo';

    private const FEED = 'https://www.tiktok.com/api/creator/item_list/?aid=1988&app_name=tiktok_web&device_platform=web_pc&language=en&secUid=publicUserId&type=1&count=15&cursor=';

    private const FORM = ['url' => 'https://www.instagram.com/demo/', 'rights_confirmed' => true, 'selection' => 'both'];

    private const TIKTOK = 'https://www.tiktok.com/@demo?share=1';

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
        ProfileSetting::first()->update($extra + ['web' => true, 'api' => true, 'telegram' => true]);
    }

    private function photo(string $id): array
    {
        return ['pk' => $id, 'image_versions2' => ['candidates' => [['url' => self::PHOTO]]]];
    }

    private function instagram(array $posts, ?int $count = null, array $attributes = []): string
    {
        $data = ['context' => $attributes + ['username' => 'demo', 'owner_id' => '123', 'posts_count' => $count ?? count($posts),
            'graphql_media' => array_map(fn ($post) => ['shortcode_media' => $post], $posts)]];

        return '<script>init('.json_encode(['isProfileEmbed' => true, 'contextJSON' => json_encode($data)]).')</script>';
    }

    private function tiktok(array $attributes = []): string
    {
        $user = $attributes + ['uniqueId' => 'demo', 'privateAccount' => false, 'secUid' => 'publicUserId'];

        return '<script type="application/json" id="__UNIVERSAL_DATA_FOR_REHYDRATION__">'.json_encode([
            '__DEFAULT_SCOPE__' => ['webapp.user-detail' => ['userInfo' => ['user' => $user]]]]).'</script>';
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

    public function test_admin_enables_channels_without_a_provider_key(): void
    {
        $this->get('/admin/profiles')->assertRedirect('/admin/login');
        $this->postJson('/web/profiles', self::FORM)->assertForbidden();
        $this->postJson('/api/v1/profiles', self::FORM)->assertUnauthorized();
        $pass = bin2hex(random_bytes(12));
        DB::table('operators')->insert(['email' => 'profiles@example.test', 'password' => Hash::make($pass)]);
        $this->post('/admin/login', ['email' => 'profiles@example.test', 'password' => $pass])->assertRedirect('/admin');
        $settings = ['api' => true, 'web' => false, 'telegram' => true, 'page_limit' => 3, 'daily_budget' => 10];
        $this->postJson('/admin/profiles', ['page_limit' => 0] + $settings)->assertUnprocessable();
        $this->postJson('/admin/profiles', $settings)->assertOk();
        $this->get('/admin/profiles')->assertOk()->assertDontSee('type="password"', false)->assertSee('Your server');
        $this->assertTrue(ProfileSetting::allowed('api')->api);
        $this->assertTrue(ProfileSetting::allowed('telegram')->telegram);
        $this->postJson('/web/profiles', self::FORM)->assertForbidden();
        $this->postJson('/admin/profiles', ['web' => true] + $settings)->assertOk();
        $this->get('/')->assertSee('data-enabled="1"', false);
        Http::assertNothingSent();
    }

    public function test_instagram_profile_paginates_deduplicates_handles_mixed_carousels_and_checks_ownership(): void
    {
        $this->enable();
        $mixed = ['pk' => '1', 'carousel_media' => [$this->photo('a'), $this->photo('b'), ['media_type' => 2, 'video_versions' => [['url' => 'https://scontent.cdninstagram.com/not-selected.mp4']]]]];
        Http::fake([self::IG => Http::response($this->instagram([$mixed], 2)),
            self::MORE => Http::response(['status' => 'ok', 'items' => [$mixed, $this->photo('2')], 'more_available' => false]),
            self::PHOTO => fn () => Http::response($this->png)]);
        $id = $this->postJson('/web/profiles', ['selection' => 'photos'] + self::FORM)->assertAccepted()->json('data.id');
        $data = $this->getJson('/web/profiles/'.$id)->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonCount(2, 'data.parts')
            ->assertJsonPath('data.pages', 2)->assertJsonPath('data.parts.0.items', 2)->assertJsonPath('data.parts.1.items', 1)
            ->assertDontSee('cdninstagram')->json('data');
        Http::assertSent(fn ($r) => $r->url() === self::MORE && ! $r->hasHeader('x-api-key') && ! $r->hasHeader('Authorization'));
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
        $clip = ['id' => '2', 'author' => ['uniqueId' => 'demo'], 'video' => ['playAddr' => $url]];
        $image = ['id' => '3', 'imagePost' => ['images' => [['imageURL' => ['urlList' => ['https://p.tiktokcdn.com/x.png']]]]]];
        Http::fake([self::TT => Http::response($this->tiktok()),
            self::FEED.'0' => Http::response(['itemList' => [], 'hasMore' => true, 'cursor' => 301]),
            self::FEED.'301' => Http::response(['itemList' => [$image, $clip, ['id' => '4', 'prevent_download' => true] + $clip], 'hasMore' => false]),
            $url => Http::response(file_get_contents($file))]);
        $id = $this->postJson('/api/v1/profiles', ['url' => self::TIKTOK, 'selection' => 'videos'] + self::FORM)->assertAccepted()->json('data.id');
        $this->getJson('/api/v1/profiles/'.$id)->assertJsonPath('data.status', 'partial')->assertJsonPath('data.parts.0.items', 1)
            ->assertJsonPath('data.pages', 2)->assertJsonPath('data.skipped_posts', 1);
        Http::assertSentCount(4);
    }

    public function test_repeated_cursor_and_daily_cap_cannot_run_away(): void
    {
        $this->enable(['daily_budget' => 2]);
        $body = ['itemList' => [['id' => '1', 'createTime' => 100, 'imagePost' => ['images' => [['imageURL' => ['urlList' => ['https://p.tiktokcdn.com/x.png']]]]]]], 'hasMorePrevious' => true];
        Http::fake([self::TT => Http::response($this->tiktok()), self::FEED.'0' => Http::response($body), self::FEED.'100000' => Http::response($body),
            'https://p.tiktokcdn.com/x.png' => Http::response($this->png)]);
        $id = $this->postJson('/web/profiles', ['url' => self::TT] + self::FORM)->assertAccepted()->json('data.id');
        $this->getJson('/web/profiles/'.$id)->assertJsonPath('data.status', 'partial')->assertJsonPath('data.pages', 2)
            ->assertJsonPath('data.note', 'The social network did not provide another page.');
        $this->postJson('/web/profiles', self::FORM)->assertStatus(429);
        Http::assertSentCount(4);
    }

    public function test_web_cancellation_prevents_social_network_requests(): void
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
        Http::fake([self::IG => Http::response($this->instagram([$private, $untrusted, $denied]))]);
        $id = $this->postJson('/web/profiles', self::FORM)->assertAccepted()->json('data.id');
        $this->getJson('/web/profiles/'.$id)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.skipped_posts', 3);
        Http::assertSentCount(1);
    }

    public function test_instagram_video_details_skip_covers_and_restricted_or_wrong_owners(): void
    {
        $this->enable();
        $url = 'https://s.cdninstagram.com/authorized.mp4';
        $post = fn ($id) => ['id' => $id, 'shortcode' => 'Clip'.$id, 'is_video' => true, 'display_url' => self::PHOTO];
        $detail = fn ($i, $blocked, $owner) => '<script>init('.json_encode(['contextJSON' => json_encode([
            'context' => ['copyright_blocked' => $blocked],
            'gql_data' => ['shortcode_media' => $post($i) + ['video_url' => $url, 'owner' => ['username' => $owner]]],
        ])]).')</script>';
        $path = Storage::disk('local')->path('silent.mp4');
        (new Process(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=size=64x48:duration=0.2', '-an', '-c:v', 'mpeg4', '-y', $path]))->mustRun();
        Http::fake([
            self::IG => Http::response($this->instagram([$post(1), $post(2), $post(3)])),
            'https://www.instagram.com/p/Clip1/embed/' => Http::response($detail(1, false, 'demo')),
            'https://www.instagram.com/p/Clip2/embed/' => Http::response($detail(2, true, 'demo')),
            'https://www.instagram.com/p/Clip3/embed/' => Http::response($detail(3, false, 'other')),
            $url => Http::response(file_get_contents($path)),
        ]);
        $id = $this->postJson('/web/profiles', ['selection' => 'videos'] + self::FORM)->assertAccepted()->json('data.id');
        $data = $this->getJson('/web/profiles/'.$id)->assertJsonPath('data.status', 'partial')->assertJsonPath('data.skipped_posts', 2)
            ->assertJsonPath('data.parts.0.items', 1)->json('data');
        $file = $this->get($data['parts'][0]['file_url'])->assertDownload();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->baseResponse->getFile()->getPathname()));
        $this->assertSame('instagram-001.mp4', $zip->getNameIndex(0));
        $zip->close();
        Http::assertSentCount(5);
    }

    public function test_unavailable_older_pages_leave_a_downloadable_partial_preview(): void
    {
        $this->enable();
        $photo = ['id' => '999', '__typename' => 'GraphImage', 'owner' => ['username' => 'demo'], 'display_url' => self::PHOTO];
        Http::fake([self::IG => Http::response($this->instagram([$photo], 88)),
            self::MORE => Http::response('Login required', 403), self::PHOTO => Http::response($this->png)]);
        $id = $this->postJson('/web/profiles', self::FORM)->assertAccepted()->json('data.id');
        $link = $this->getJson('/web/profiles/'.$id)->assertOk()->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.parts.0.items', 1)->assertJsonPath('data.pages', 1)->json('data.parts.0.file_url');
        $this->get($link)->assertDownload();
        Http::assertSentCount(3);
    }

    public function test_one_bad_file_does_not_lose_the_rest_of_an_archive(): void
    {
        $this->enable();
        $expired = ['id' => 'x', 'display_url' => 'https://imgs.cdninstagram.com/expired.jpg'];
        Http::fake([self::IG => Http::response($this->instagram([$expired, $this->photo('y')])),
            $expired['display_url'] => Http::response('Gone', 410), self::PHOTO => Http::response($this->png)]);
        $id = $this->postJson('/web/profiles', self::FORM)->assertAccepted()->json('data.id');
        $link = $this->getJson('/web/profiles/'.$id)->assertOk()->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.parts.0.items', 1)->assertJsonPath('data.skipped_files', 1)
            ->assertJsonPath('data.parts.0.error.code', 'INCOMPLETE_PART')->json('data.parts.0.file_url');
        $this->get($link)->assertDownload();
    }

    public function test_progress_distinguishes_discovery_from_files_in_preparation(): void
    {
        $this->enable();
        Queue::fake();
        Http::fake([self::IG => Http::response($this->instagram([$this->photo('x'), $this->photo('y')]))]);
        $id = $this->postJson('/web/profiles', ['format' => 'files'] + self::FORM)->assertAccepted()->json('data.id');
        $this->getJson('/web/profiles/'.$id)->assertOk()->assertJsonPath('data.scanning', true)
            ->assertJsonPath('data.status', 'processing')->assertJsonCount(0, 'data.parts');
        app()->call([new ScanProfile($id), 'handle']);
        Download::where('profile_id', $id)->update(['status' => 'processing', 'processed' => 1]);
        $this->getJson('/web/profiles/'.$id)->assertOk()->assertJsonPath('data.scanning', false)
            ->assertJsonPath('data.parts.0.total', 2)->assertJsonPath('data.parts.0.processed', 1)
            ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.parts.0.files', [])
            ->assertJsonPath('data.parts.0.file_url', null);
        $this->deleteJson('/web/profiles/'.$id)->assertNoContent();
        $this->assertDatabaseCount('downloads', 0);
    }

    public function test_profile_files_are_distinct_across_parts_and_survive_a_missing_file(): void
    {
        $this->enable();
        config(['media.max_items' => 2]);
        Sanctum::actingAs(User::create(['name' => 'profile-api']));
        $expired = ['id' => 'x', 'display_url' => 'https://imgs.cdninstagram.com/gone.jpg'];
        Http::fake([
            self::IG => Http::response($this->instagram([$expired, $this->photo('y'), $this->photo('z')])),
            $expired['display_url'] => Http::response('Gone', 410), self::PHOTO => fn () => Http::response($this->png),
        ]);
        $this->postJson('/api/v1/profiles', ['format' => 'file'] + self::FORM)->assertUnprocessable();
        $id = $this->postJson('/api/v1/profiles', ['format' => 'files'] + self::FORM)->assertAccepted()
            ->assertJsonPath('data.format', 'files')->json('data.id');
        $parts = $this->getJson('/api/v1/profiles/'.$id)->assertOk()->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.format', 'files')->assertJsonPath('data.skipped_files', 1)
            ->assertJsonPath('data.parts.0.file_url', null)->assertJsonCount(2, 'data.parts')->json('data.parts');
        $this->assertSame(2, $parts[0]['files'][0]['position']);
        $this->get($parts[0]['files'][0]['file_url'])->assertDownload('instagram-001-002.png');
        $this->get($parts[1]['files'][0]['file_url'])->assertDownload('instagram-002-001.png');
        $this->deleteJson('/api/v1/profiles/'.$id)->assertNoContent();
        $this->get($parts[0]['files'][0]['file_url'])->assertNotFound();
    }

    public function test_private_or_mismatched_profiles_make_no_media_requests(): void
    {
        $this->enable();
        Http::fake([self::TT => Http::response($this->tiktok(['privateAccount' => true])),
            self::IG => Http::response($this->instagram([$this->photo('x')], 20, ['username' => 'unrelated']))]);
        foreach ([self::TT, self::FORM['url']] as $url) {
            $id = $this->postJson('/web/profiles', ['url' => $url] + self::FORM)->assertAccepted()->json('data.id');
            $this->getJson('/web/profiles/'.$id)->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonCount(0, 'data.parts');
        }
        Http::assertSentCount(2);
    }

    public function test_telegram_profile_requires_opt_in_before_sending_a_zip_and_obeys_platform_policy(): void
    {
        $this->enable(['page_limit' => 1]);
        $secret = str_repeat('a', 40);
        config(['telegram.token' => '1234:fixture-telegram-provider-test', 'telegram.secret' => $secret]);
        Http::fake(['https://api.telegram.org/*' => fn () => Http::response(['ok' => true]),
            self::IG => Http::response($this->instagram([$this->photo('a')], 2)),
            self::PHOTO => Http::response($this->png)]);
        $message = ['text' => self::FORM['url'], 'from' => ['id' => 42], 'chat' => ['type' => 'private', 'id' => 42]];
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => $secret];
        $this->postJson('/api/telegram/webhook', ['update_id' => 1, 'message' => $message], $headers)->assertNoContent();
        Http::assertSentCount(1);
        $button = Http::recorded()->first()[0]['reply_markup']['inline_keyboard'][1][0]['callback_data'];
        $this->assertStringEndsWith(':both', $button);
        $this->postJson('/api/telegram/webhook', ['update_id' => 2, 'callback_query' => ['data' => $button, 'from' => ['id' => 42], 'id' => 'select', 'message' => $message]], $headers)->assertOk();
        $this->assertDatabaseCount('profile_exports', 0);
        $button = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][1]['callback_data'];
        $this->assertStringEndsWith(':zip', $button);
        $this->postJson('/api/telegram/webhook', ['update_id' => 12, 'callback_query' => ['data' => $button, 'from' => ['id' => 42], 'id' => 'delivery', 'message' => $message]], $headers)->assertOk();
        $this->assertDatabaseHas('downloads', ['format' => 'zip']);
        $this->assertDatabaseHas('media_activity', ['channel' => 'telegram', 'delivery' => 'uploaded']);
        $this->assertSame(1, ProfileSetting::first()->usedToday());
        TelegramSetting::current()->update(['denied' => ['instagram']]);
        $this->postJson('/api/telegram/webhook', ['update_id' => 3, 'message' => $message], $headers)->assertNoContent();
        $this->assertStringContainsString('disabled', Http::recorded()->last()[0]['text']);
        $this->assertSame(1, Download::count());
    }

    public function test_browse_pages_are_private_and_allow_saving_an_individual_post(): void
    {
        $this->enable(['daily_budget' => 1]);
        config(['media.max_items' => 2]);
        Http::fake([self::IG => Http::response($this->instagram([$this->photo('101'), $this->photo('102'), $this->photo('103')])),
            self::PHOTO => Http::response($this->png)]);
        $url = '/web/profiles/browse';
        $first = $this->postJson($url, self::FORM)->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.1.post', 2)->assertDontSee('cdninstagram')->json('data');
        $this->assertNotNull($first['next']);
        $body = self::FORM + ['next' => $first['next']];
        $this->withSession(['browser_client' => 'somebody-else'])->postJson($url, $body)->assertGone();
        $this->withSession(['browser_client' => 'test-visitor'])->postJson($url, $body)->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.post', 3)->assertJsonPath('data.next', null);
        $this->postJson('/web/downloads', ['resolution_id' => $first['id'], 'positions' => [2], 'format' => 'file'])
            ->assertAccepted()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.total', 1);
        $this->assertSame([2], Download::firstOrFail()->positions);
    }

    public function test_browsing_requires_permission_and_an_enabled_channel(): void
    {
        $this->postJson('/web/profiles/browse', ['rights_confirmed' => false] + self::FORM)->assertUnprocessable();
        $this->postJson('/web/profiles/browse', self::FORM)->assertForbidden();
        Http::assertNothingSent();
    }
}
