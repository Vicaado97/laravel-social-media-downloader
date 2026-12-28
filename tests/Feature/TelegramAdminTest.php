<?php

namespace Tests\Feature;

use App\Jobs\DeliverTelegram;
use App\Jobs\PrepareDownload;
use App\Models\Download;
use App\Models\TelegramMember;
use App\Models\TelegramSetting;
use App\Telegram\Bot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class TelegramAdminTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/telegram';

    private const CONNECT = '/admin/telegram/connection';

    private const SETTINGS = '/admin/telegram/settings';

    private const TOKEN = '12345:local-unit-tests-only-placeholder';

    private const API = 'https://api.telegram.org/bot'.self::TOKEN.'/';

    private const ORIGIN = 'https://droply.example';

    private const HOOK = '/api/telegram/webhook';

    private const PHOTO = 'https://i.redd.it/test.png';

    private const HEADER = 'X-Telegram-Bot-Api-Secret-Token';

    private int $next = 500;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        config(['telegram.token' => null, 'telegram.secret' => null, 'telegram.username' => null, 'app.url' => self::ORIGIN]);
    }

    private function login(): void
    {
        $password = bin2hex(random_bytes(12));
        DB::table('operators')->insert(['email' => 'test@example.test', 'password' => Hash::make($password)]);
        $this->post('/admin/login', ['email' => 'test@example.test', 'password' => $password])->assertRedirect('/admin');
    }

    private function responses(string $existing = ''): void
    {
        Http::fake([
            self::API.'getMe' => fn () => Http::response(['ok' => true, 'result' => ['id' => 12345, 'is_bot' => true, 'username' => 'droply_example_bot']]),
            self::API.'getWebhookInfo' => fn () => Http::response(['ok' => true, 'result' => ['url' => $existing]]),
            self::API.'*' => fn () => Http::response(['ok' => true, 'result' => true]),
            self::PHOTO => fn () => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')),
        ]);
    }

    private function connect(): void
    {
        $this->login();
        $this->responses(self::ORIGIN.self::HOOK);
        $this->postJson(self::CONNECT, ['action' => 'connect', 'token' => self::TOKEN])->assertOk();
    }

    private function send(string $text = '/start', int $chat = 177): void
    {
        $from = ['id' => $chat, 'first_name' => 'Riley', 'last_name' => 'Walker', 'username' => 'person_'.$chat];
        $message = ['from' => $from, 'chat' => ['id' => $chat, 'type' => 'private'], 'text' => $text];
        $callback = str_starts_with($text, 'save:');
        $event = $callback ? ['callback_query' => ['id' => 'cb'.$this->next, 'message' => $message, 'data' => $text, 'from' => $from]] : ['message' => $message];
        $r = $this->postJson(self::HOOK, ['update_id' => $this->next++] + $event, [self::HEADER => (new Bot)->secret()]);
        $callback ? $r->assertOk() : $r->assertNoContent();
    }

    private function choice(): string
    {
        return Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
    }

    public function test_only_operators_can_read_settings_or_make_changes(): void
    {
        foreach (['', '/users', '/platforms'] as $path) {
            $this->get(self::URL.$path)->assertRedirect('/admin/login');
        }
        foreach ([self::CONNECT, self::SETTINGS, self::URL.'/users/1'] as $path) {
            $this->postJson($path, ['token' => self::TOKEN])->assertUnauthorized();
        }
        $this->login();
        $this->get('/admin')->assertSee('/admin/telegram');
        $this->get(self::URL)->assertOk()->assertSee('Connect your bot');
        $this->post(self::CONNECT, ['action' => 'connect', 'token' => self::TOKEN])->assertStatus(415);
        $this->postJson(self::SETTINGS, ['platform' => 'invalid', 'allowed' => true])->assertUnprocessable();
        $this->postJson(self::SETTINGS, ['max_mb' => 55])->assertUnprocessable();
        $this->postJson(self::SETTINGS, ['token' => self::TOKEN])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_one_token_creates_verified_connection_with_encrypted_credentials_and_private_webhook(): void
    {
        $this->connect();
        $row = DB::table('telegram_settings')->first();
        $bot = new Bot;
        $this->assertNotSame(self::TOKEN, $row->token);
        $this->assertNotSame($bot->secret(), $row->secret);
        $this->assertSame(64, strlen($bot->secret()));
        $this->assertTrue($bot->active());
        $this->assertSame('https://t.me/droply_example_bot', $bot->publicLink());
        Http::assertSent(fn ($req) => $req->url() === self::API.'setWebhook'
            && $req['url'] === self::ORIGIN.self::HOOK && $req['secret_token'] === $bot->secret());
        $this->postJson(self::HOOK, [], [self::HEADER => 'not-the-secret'])->assertForbidden();
        $this->postJson(self::CONNECT, ['action' => 'check'])->assertOk()->assertJsonPath('checks.Bot credentials accepted', true);
        foreach (['/', self::URL, self::URL.'/users', self::URL.'/platforms'] as $url) {
            $this->get($url)->assertOk()->assertDontSee(self::TOKEN)->assertDontSee($bot->secret());
        }
        $this->postJson(self::CONNECT, ['action' => 'repair'])->assertOk();
        $this->postJson(self::CONNECT, ['action' => 'disconnect'])->assertOk();
        Http::assertSent(fn ($req) => $req->url() === self::API.'deleteWebhook');
        $this->assertFalse((new Bot)->configured());
        $this->assertNull(DB::table('telegram_settings')->value('token'));
        $this->assertStringNotContainsString(self::TOKEN, json_encode(DB::table('telegram_changes')->get()));
    }

    public function test_invalid_token_local_origin_and_unrelated_webhook_do_not_overwrite_connection(): void
    {
        $this->login();
        $this->responses('https://other.example/hook');
        $data = ['action' => 'connect', 'token' => self::TOKEN];
        config(['app.url' => 'http://127.0.0.1:8000']);
        $this->postJson(self::CONNECT, $data)->assertUnprocessable();
        config(['app.url' => self::ORIGIN]);
        $this->postJson(self::CONNECT, ['token' => 'invalid'] + $data)->assertUnprocessable()->assertDontSee('invalid');
        Http::assertNothingSent();
        $this->postJson(self::CONNECT, $data)->assertUnprocessable()->assertDontSee(self::TOKEN);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/setWebhook'));
        $this->assertFalse((new Bot)->configured());
    }

    public function test_failed_rotation_preserves_existing_token_and_secret(): void
    {
        $this->connect();
        $secret = (new Bot)->secret();
        $bad = '12345:invalid-token-replacement-for-test';
        Http::fake(['https://api.telegram.org/bot'.$bad.'/*' => Http::response(['ok' => false], 401)]);
        $this->postJson(self::CONNECT, ['action' => 'connect', 'token' => $bad])->assertUnprocessable()->assertDontSee($bad);
        $this->assertSame(self::TOKEN, TelegramSetting::current()->token);
        $this->assertSame($secret, (new Bot)->secret());
    }

    public function test_new_user_approval_custom_greeting_search_and_block_stick_across_messages(): void
    {
        $this->connect();
        $this->postJson(self::SETTINGS, ['approval' => true, 'welcome' => 'Welcome to the test bot', 'max_mb' => 12])->assertOk();
        $this->assertSame(12000000, TelegramSetting::current()->uploadLimit());
        $this->send();
        $member = TelegramMember::firstOrFail();
        $this->assertNotSame('177', DB::table('telegram_members')->value('chat_id'));
        $this->assertSame('pending', $member->status);
        Http::assertSent(fn ($r) => str_contains((string) ($r['text'] ?? ''), 'approval'));
        foreach (['person_177', 'Riley', '177'] as $q) {
            $this->get(self::URL.'/users?status=pending&q='.$q)->assertOk()->assertSee('Riley Walker');
        }
        $this->get(self::URL.'/users?status=blocked')->assertDontSee('Riley Walker');
        $user = self::URL.'/users/'.$member->id;
        $this->postJson($user, ['status' => 'active'])->assertOk();
        $this->send();
        Http::assertSent(fn ($r) => ($r['text'] ?? '') === 'Welcome to the test bot');
        $this->postJson($user, ['status' => 'blocked'])->assertOk();
        $this->send(self::PHOTO);
        $this->assertSame('blocked', $member->fresh()->status);
        $this->assertDatabaseCount('resolutions', 0);
        $this->postJson($user, ['status' => 'active', 'denied' => ['bogus']])->assertUnprocessable();
    }

    public function test_global_and_individual_platform_controls_cannot_be_bypassed_with_old_buttons(): void
    {
        $this->connect();
        $this->send(self::PHOTO);
        $choice = $this->choice();
        $this->postJson(self::SETTINGS, ['platform' => 'reddit', 'allowed' => false])->assertOk();
        $this->send($choice);
        $this->assertDatabaseCount('resolutions', 0);
        $this->postJson(self::SETTINGS, ['platform' => 'all', 'allowed' => true])->assertOk();
        $this->send(self::PHOTO);
        $choice = $this->choice();
        $this->postJson(self::URL.'/users/'.TelegramMember::first()->id, ['denied' => ['reddit']])->assertOk();
        $this->send($choice);
        $this->assertDatabaseCount('resolutions', 0);
        $this->send(self::PHOTO, 999);
        $this->send($this->choice(), 999);
        $this->assertDatabaseCount('downloads', 1);
        $this->postJson(self::SETTINGS, ['platform' => 'all', 'allowed' => false])->assertOk();
        $this->assertCount(26, TelegramSetting::current()->denied);
        $this->postJson('/web/resolve', ['url' => self::PHOTO, 'rights_confirmed' => true])->assertCreated();
    }

    public function test_limits_reset_daily_and_allow_individual_overrides(): void
    {
        $this->travelTo(now()->setTime(23, 58));
        $this->connect();
        $this->postJson(self::SETTINGS, ['daily_limit' => 1])->assertOk();
        for ($n = 0; $n < 2; $n++) {
            $this->send(self::PHOTO);
            $this->send($this->choice());
        }
        $member = TelegramMember::first();
        $this->assertDatabaseCount('downloads', 1);
        $this->assertSame(1, $member->usedToday());
        $this->assertSame(1, $member->delivered);
        $this->travel(3)->minutes();
        $this->send(self::PHOTO);
        $this->send($this->choice());
        $this->assertSame(1, $member->fresh()->usedToday());
        $this->postJson(self::URL.'/users/'.$member->id, ['daily_limit' => 0])->assertOk();
        $this->send(self::PHOTO);
        $this->send($this->choice());
        $this->assertSame(3, $member->fresh()->requests);
    }

    public function test_pause_and_delivery_rules_protect_existing_file_links(): void
    {
        config(['telegram.max_bytes' => 1]);
        $this->connect();
        $this->send(self::PHOTO);
        $this->send($this->choice());
        $url = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][0]['url'];
        $path = substr($url, strlen(self::ORIGIN));
        $this->get($path)->assertDownload();
        $this->postJson(self::SETTINGS, ['allow_links' => false])->assertOk();
        $this->get($path)->assertForbidden();
        $this->postJson(self::SETTINGS, ['enabled' => false, 'allow_links' => true])->assertOk();
        $this->get($path)->assertForbidden();
        $this->assertNull((new Bot)->publicLink());
        $this->send(self::PHOTO, 888);
        $this->assertDatabaseCount('telegram_members', 1);
    }

    public function test_queued_job_rechecks_member_status_before_fetching_or_delivering(): void
    {
        $this->connect();
        Queue::fake([PrepareDownload::class, DeliverTelegram::class]);
        $this->send(self::PHOTO);
        $this->send($this->choice());
        $download = Download::firstOrFail();
        $this->postJson(self::URL.'/users/'.$download->telegram_member_id, ['status' => 'blocked'])->assertOk();
        app()->call([new PrepareDownload($download->id), 'handle']);
        $this->assertSame('MEMBER_RESTRICTED', $download->fresh()->error['code']);
        app()->call([new DeliverTelegram($download->id), 'handle']);
        Http::assertNotSent(fn ($r) => $r->url() === self::PHOTO || str_ends_with($r->url(), '/sendDocument'));
        $this->assertDatabaseHas('media_activity', ['delivery' => 'blocked']);
    }

    public function test_platform_edits_do_not_consume_connection_quota(): void
    {
        $this->connect();
        foreach (['x', 'tiktok', 'instagram', 'facebook', 'reddit', 'pinterest'] as $platform) {
            $this->postJson(self::SETTINGS, ['platform' => $platform, 'allowed' => false])->assertOk();
        }
        $this->postJson(self::CONNECT, ['action' => 'check'])->assertOk();
    }
}
