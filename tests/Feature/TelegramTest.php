<?php

namespace Tests\Feature;

use App\Jobs\PrepareDownload;
use App\Media\MediaFiles;
use App\Models\Download;
use App\Models\TelegramSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TelegramTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK = '/api/telegram/webhook';

    private const HEADER = 'X-Telegram-Bot-Api-Secret-Token';

    private const POST = 'https://www.instagram.com/p/Example12/';

    private const DIRECT = 'https://i.redd.it/photo.png';

    private const SECRET = 'unit-test-only-secret-123456789012345';

    private const API = 'https://api.telegram.org/bot111:local-test-credential-placeholder/';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        config([
            'telegram.token' => '111:local-test-credential-placeholder', 'telegram.secret' => self::SECRET,
            'telegram.username' => 'test_demo_bot', 'telegram.max_bytes' => 50000000,
            'media.cobalt_url' => 'http://127.0.0.1:9000', 'app.url' => 'https://droply.example',
        ]);
    }

    private function mockServices(bool $rejectAlbum = false): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $base = 'http://127.0.0.1:9000/';
        Http::fake([
            self::API.'*' => fn ($request) => Http::response(['ok' => ! $rejectAlbum || $request->url() !== self::API.'sendMediaGroup', 'result' => ['message_id' => 731]]),
            self::DIRECT => Http::response($png),
            $base => Http::response(['status' => 'picker', 'picker' => [
                ['type' => 'photo', 'url' => $base.'tunnel?id=aaa'],
                ['type' => 'photo', 'url' => $base.'tunnel?id=bbb'],
            ]]),
            $base.'tunnel*' => fn () => Http::response($png),
        ]);
    }

    private function link(string $link = self::POST, string $type = 'private'): array
    {
        return ['update_id' => 10, 'message' => ['text' => $link, 'from' => ['id' => 45], 'chat' => ['type' => $type, 'id' => 45]]];
    }

    private function confirm(string $data, int $update = 11, int $chat = 45): void
    {
        $this->postJson(self::HOOK, ['update_id' => $update, 'callback_query' => [
            'id' => 'choice-'.$update, 'data' => $data, 'from' => ['id' => $chat],
            'message' => ['chat' => ['type' => 'private', 'id' => $chat]],
        ]], [self::HEADER => self::SECRET])->assertOk()->assertJsonPath('method', 'answerCallbackQuery')->assertJsonPath('callback_query_id', 'choice-'.$update);
    }

    private function offer(string $link = self::POST): array
    {
        $this->postJson(self::HOOK, $this->link($link), [self::HEADER => self::SECRET])->assertNoContent();
        $request = Http::recorded()->first()[0];
        $this->assertSame(self::API.'sendMessage', $request->url());

        return $request->data();
    }

    public function test_unconfigured_wrong_secret_groups_and_other_senders_never_start_work(): void
    {
        Http::fake();
        $this->postJson(self::HOOK, $this->link())->assertForbidden();
        $this->postJson(self::HOOK, $this->link(), [self::HEADER => 'wrong'])->assertForbidden();
        $this->postJson(self::HOOK, $this->link(self::POST, 'group'), [self::HEADER => self::SECRET])->assertNoContent();
        $spoof = $this->link();
        $spoof['message']['from']['id'] = 46;
        $this->postJson(self::HOOK, $spoof, [self::HEADER => self::SECRET])->assertNoContent();
        config(['telegram.token' => '']);
        $this->postJson(self::HOOK, $this->link(), [self::HEADER => self::SECRET])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_private_link_waits_for_confirmation_then_prepares_and_uploads_one_zip(): void
    {
        $this->mockServices();
        $response = $this->offer();
        $this->assertStringContainsString('Instagram', $response['text']);
        $this->assertStringContainsString('permission', $response['text']);
        $choice = $response['reply_markup']['inline_keyboard'][1][2]['callback_data'];
        $this->assertStringEndsWith(':1080', $choice);
        $this->assertLessThanOrEqual(64, strlen($choice));
        $this->postJson(self::HOOK, $this->link(), [self::HEADER => self::SECRET])->assertNoContent();
        Http::assertSentCount(1);
        $this->confirm($choice, 11, 68);
        $this->assertDatabaseCount('resolutions', 0);
        $this->confirm($choice, 12);
        $this->assertDatabaseCount('downloads', 0);
        $zip = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][1]['callback_data'];
        $this->assertStringEndsWith(':zip', $zip);
        $this->confirm($zip, 14);
        $this->confirm($zip, 15);
        $this->confirm($choice, 12);
        $this->confirm($choice, 13);
        $this->assertDatabaseCount('downloads', 1);
        $this->assertNull(Download::first()->error);
        $this->assertDatabaseHas('downloads', ['format' => 'zip', 'quality' => '1080', 'status' => 'completed']);
        $uploads = Http::recorded(fn ($r) => $r->url() === self::API.'sendDocument');
        $this->assertCount(1, $uploads);
        $this->assertTrue($uploads->first()[0]->hasFile('document', null, 'instagram-media.zip'));
        $this->assertDatabaseHas('media_activity', ['delivery' => 'uploaded', 'channel' => 'telegram']);
    }

    public function test_gallery_individual_files_use_one_quota_slot_and_one_document_per_file(): void
    {
        $this->mockServices();
        $this->confirm($this->offer()['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $files = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->assertStringEndsWith(':files', $files);
        $this->confirm($files, 12, 67);
        $this->assertDatabaseCount('downloads', 0);
        $this->confirm($files, 13);
        $this->confirm($files, 14);
        $this->assertDatabaseHas('downloads', ['format' => 'files', 'status' => 'completed']);
        $this->assertDatabaseHas('telegram_members', ['requests' => 1, 'delivered' => 2]);
        $uploads = Http::recorded(fn ($r) => $r->url() === self::API.'sendDocument');
        $this->assertCount(2, $uploads);
        $this->assertTrue($uploads->first()[0]->hasFile('document', null, 'instagram-001.png'));
        $this->assertTrue($uploads->last()[0]->hasFile('document', null, 'instagram-002.png'));
    }

    public function test_telegram_policy_is_rechecked_between_queued_uploads(): void
    {
        $this->mockServices();
        $this->confirm($this->offer()['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $files = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        config(['queue.default' => 'database']);
        $run = function () {
            $job = Queue::connection('database')->pop();
            $this->assertNotNull($job);
            $job->fire();
        };
        $this->confirm($files, 12);
        $run(); // Accept delivery choice.
        $run(); // Prepare both files.
        $run(); // Upload the first document.
        $this->assertDatabaseHas('telegram_members', ['requests' => 1, 'delivered' => 1]);
        TelegramSetting::current()->update(['denied' => ['instagram']]);
        $this->travel(2)->seconds();
        $run();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('media_activity', ['delivery' => 'blocked']);
        $this->assertCount(1, Http::recorded(fn ($r) => $r->url() === self::API.'sendDocument'));
    }

    public function test_cancelled_gallery_delivery_cannot_be_replayed(): void
    {
        $this->mockServices();
        $this->confirm($this->offer()['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $buttons = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'];
        $this->confirm(end($buttons)[0]['callback_data'], 12);
        $this->confirm($buttons[0][0]['callback_data'], 13);
        $this->assertDatabaseCount('downloads', 0);
        $this->assertDatabaseHas('telegram_members', ['requests' => 1, 'delivered' => 0]);
        Http::assertNotSent(fn ($request) => $request->url() === self::API.'sendDocument');
    }

    public function test_gallery_links_are_scoped_to_each_oversized_file(): void
    {
        config(['telegram.max_bytes' => 1]);
        $this->mockServices();
        $this->confirm($this->offer()['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->confirm(Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'], 12);
        $links = Http::recorded(fn ($r) => $r->url() === self::API.'sendMessage' && isset($r['reply_markup']['inline_keyboard'][0][0]['url']));
        $this->assertCount(2, $links);
        foreach ($links->values() as $index => [$request]) {
            $url = $request['reply_markup']['inline_keyboard'][0][0]['url'];
            $this->get(substr($url, strlen('https://droply.example')))->assertDownload(sprintf('instagram-%03d.png', $index + 1));
        }
    }

    public function test_cancelled_and_expired_buttons_are_not_reusable(): void
    {
        $this->mockServices();
        $offer = $this->offer();
        $buttons = $offer['reply_markup']['inline_keyboard'];
        $this->confirm(end($buttons)[0]['callback_data']);
        $this->confirm($buttons[0][0]['callback_data'], 12);
        $this->assertDatabaseCount('downloads', 0);
        $this->postJson(self::HOOK, ['update_id' => 24] + $this->link(), [self::HEADER => self::SECRET])->assertNoContent();
        $choice = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->travel(6)->minutes();
        $this->confirm($choice, 25);
        $this->assertDatabaseCount('resolutions', 0);
    }

    public function test_large_file_uses_short_lived_signed_link_on_trusted_origin(): void
    {
        config(['telegram.max_bytes' => 1]);
        $this->mockServices();
        $offer = $this->offer(self::DIRECT);
        $this->confirm($offer['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        Http::assertNotSent(fn ($request) => $request->url() === self::API.'sendDocument');
        $url = Http::recorded(fn ($r) => $r->url() === self::API.'sendMessage')->last()[0]['reply_markup']['inline_keyboard'][0][0]['url'];
        $this->assertStringStartsWith('https://droply.example/api/v1/downloads/', $url);
        $path = substr($url, strlen('https://droply.example'));
        $this->get($path)->assertDownload(Download::first()->filename);
        $this->travel(6)->minutes();
        $this->get($path)->assertForbidden();
        $this->assertDatabaseHas('media_activity', ['delivery' => 'link']);
    }

    public function test_queue_hides_submitted_data_and_webhook_setup_uses_secret(): void
    {
        config(['queue.default' => 'database']);
        $this->mockServices();
        $this->postJson(self::HOOK, $this->link(), [self::HEADER => self::SECRET])->assertNoContent();
        $this->assertStringNotContainsString('Example12', DB::table('jobs')->value('payload'));
        $this->artisan('telegram:webhook')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->url() === self::API.'setWebhook'
            && $r['secret_token'] === self::SECRET && $r['url'] === 'https://droply.example/api/telegram/webhook');
    }

    public function test_database_queue_runs_confirmation_preparation_and_delivery_in_order(): void
    {
        config(['queue.default' => 'database']);
        $this->mockServices();
        $this->postJson(self::HOOK, $this->link(self::DIRECT), [self::HEADER => self::SECRET])->assertNoContent();
        $run = function () {
            $job = Queue::connection('database')->pop();
            $this->assertNotNull($job);
            $job->fire();
        };
        $run();
        $choice = Http::recorded()->first()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->confirm($choice);
        $run();
        $this->assertDatabaseHas('downloads', ['status' => 'queued']);
        $run();
        $this->assertDatabaseHas('downloads', ['status' => 'completed']);
        $run();
        $this->assertDatabaseHas('media_activity', ['delivery' => 'uploaded']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_bot_diagnostics_detect_the_wrong_registered_webhook(): void
    {
        Http::fake([
            self::API.'getMe' => Http::response(['ok' => true, 'result' => ['is_bot' => true, 'username' => 'test_demo_bot']]),
            self::API.'getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => 'https://another.example/']]),
        ]);
        $this->artisan('telegram:check')->expectsOutput('Bot credentials accepted OK')
            ->expectsOutput('Public bot username matches OK')
            ->expectsOutput('Webhook registered at this HTTPS endpoint FAILED')->assertFailed();
        Http::assertSentCount(2);
    }

    public function test_preview_album_progress_history_and_cancel_are_scoped_to_the_chat(): void
    {
        $this->mockServices();
        $keys = $this->offer()['reply_markup']['inline_keyboard'];
        $this->confirm($keys[count($keys) - 2][0]['callback_data']);
        Http::assertSent(fn ($r) => $r->url() === self::API.'sendPhoto' && $r->hasFile('photo', null, 'preview.jpg'));
        $this->assertDatabaseCount('downloads', 0);
        $this->confirm(Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'], 12);
        $album = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][1][0]['callback_data'];
        $this->assertStringEndsWith(':album', $album);
        $this->confirm($album, 13);
        $this->assertDatabaseHas('downloads', ['format' => 'album', 'status' => 'completed']);
        Http::assertSent(fn ($r) => $r->url() === self::API.'sendMediaGroup' &&
            $r->hasFile('media0', null, 'instagram-001.png') && $r->hasFile('media1', null, 'instagram-002.png') && json_decode(collect($r->data())->firstWhere('name', 'media')['contents'], true)[1]['media'] === 'attach://media1');
        Http::assertSent(fn ($r) => $r->url() === self::API.'editMessageText' && $r['message_id'] === 731 &&
            str_contains($r['text'], 'Delivered') && $r['reply_markup']['inline_keyboard'] === []);
        $this->assertDatabaseHas('telegram_members', ['requests' => 1, 'delivered' => 2]);
        $this->postJson(self::HOOK, ['update_id' => 14] + $this->link('/history'), [self::HEADER => self::SECRET])->assertNoContent();
        $history = Http::recorded()->last()[0];
        $this->assertStringContainsString('album · completed', $history['text']);
        $remove = $history['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->confirm($remove, 15, 67);
        $this->assertDatabaseCount('downloads', 1);
        $this->confirm($remove, 16);
        $this->assertDatabaseCount('downloads', 0);
    }

    public function test_active_job_cancellation_stops_work_even_with_a_busy_queue(): void
    {
        $this->mockServices();
        Queue::fake([PrepareDownload::class]);
        $this->confirm($this->offer(self::DIRECT)['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $job = Download::firstOrFail();
        $this->assertSame('queued', $job->status);
        $this->confirm('stop:d:'.$job->id, 12);
        $this->assertDatabaseMissing('downloads', ['id' => $job->id]);
        (new PrepareDownload($job->id))->handle(app(MediaFiles::class));
        Http::assertNotSent(fn ($r) => $r->url() === self::DIRECT);
        $this->assertDatabaseHas('media_activity', ['id' => $job->id, 'status' => 'cancelled']);
    }

    public function test_rejected_album_falls_back_to_attached_documents(): void
    {
        $this->mockServices(rejectAlbum: true);
        $this->confirm($this->offer()['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->confirm(Http::recorded()->last()[0]['reply_markup']['inline_keyboard'][1][0]['callback_data'], 12);
        $this->assertCount(1, Http::recorded(fn ($r) => $r->url() === self::API.'sendMediaGroup'));
        $this->assertCount(2, Http::recorded(fn ($r) => $r->url() === self::API.'sendDocument'));
        $this->assertDatabaseHas('telegram_members', ['requests' => 1, 'delivered' => 2]);
        $this->assertDatabaseHas('media_activity',['delivery' => 'uploaded']);
    }
}
