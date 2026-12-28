<?php

namespace Tests\Feature;

use App\Media\Inspector;
use App\Media\VideoQuality;
use App\Models\Download;
use App\Models\ServiceSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class WebTest extends TestCase
{
    use RefreshDatabase;

    private const IMAGE = 'https://i.redd.it/test.png';

    private const EMAIL = 'ops@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['telegram.token' => null, 'telegram.secret' => null, 'media.cobalt_url' => '']);
    }

    public function test_landing_page_preserves_api_authentication_and_hides_secrets(): void
    {
        config(['telegram.token' => '123:credential-should-never-be-shown', 'telegram.secret' => str_repeat('b', 40), 'telegram.username' => 'droply_test_bot']);
        $this->get('/')->assertOk()->assertSee('Social media')->assertSee('2160p')->assertSee('Telegram')
            ->assertSee('Individual files')->assertSee('ZIP archive')->assertSee('role="progressbar"', false)
            ->assertSee('https://t.me/droply_test_bot')->assertDontSee('credential-should-never-be-shown');
        $this->postJson('/web/resolve', ['url' => self::IMAGE])->assertUnprocessable();
        $this->postJson('/web/resolve', ['url' => 'https://example.test/bad.jpg', 'rights_confirmed' => true])
            ->assertUnprocessable()->assertJsonPath('error.code', 'UNSUPPORTED_URL');
        $this->getJson('/api/v1/platforms')->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_separate_sessions_cannot_read_cancel_or_replay_another_browsers_selection(): void
    {
        Queue::fake();
        $this->withSession(['browser_client' => 'visitor-a']);
        $source = $this->postJson('/web/resolve', ['url' => self::IMAGE, 'rights_confirmed' => true])->assertCreated()->json('data');
        $body = ['resolution_id' => $source['id'], 'quality' => '720'];
        $key = ['Idempotency-Key' => 'browser-1'];
        $job = $this->postJson('/web/downloads', $body, $key)->assertAccepted()->json('data');
        $this->postJson('/web/downloads', $body, $key)->assertOk()->assertJsonPath('data.id', $job['id']);
        $this->postJson('/web/downloads', ['quality' => '480'] + $body, $key)->assertConflict();
        $this->postJson('/web/downloads', ['quality' => '8000'] + $body)->assertUnprocessable();
        $this->withSession(['browser_client' => 'visitor-b']);
        $this->postJson('/web/downloads', $body, $key)->assertNotFound();
        $this->getJson('/web/downloads/'.$job['id'])->assertNotFound();
        $this->deleteJson('/web/downloads/'.$job['id'])->assertNotFound();
        $this->withSession(['browser_client' => 'visitor-a']);
        $this->deleteJson('/web/downloads/'.$job['id'])->assertNoContent();
        $this->assertDatabaseHas('media_activity', ['channel' => 'web', 'status' => 'cancelled']);
        $this->assertDatabaseCount('downloads', 0);
    }

    public function test_video_quality_caps_portrait_output_and_does_not_enlarge_small_video(): void
    {
        $path = Storage::disk('local')->path('portrait.mp4');
        (new Process(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=size=540x960:duration=0.25', '-an', '-c:v', 'mpeg4', '-y', $path]))->mustRun();
        $service = app(VideoQuality::class);
        $hash = hash_file('sha256', $path);
        $service->limit($path, '1080', 1000000, time() + 30);
        $this->assertSame($hash, hash_file('sha256', $path));
        $this->assertSame('mp4', $service->limit($path, '360', 1000000, time() + 30));
        $info = app(Inspector::class)->inspect($path, 'video');
        $this->assertSame([360, 640], [$info['width'], $info['height']]);
    }

    public function test_operator_sign_in_dashboard_and_logout_do_not_grant_an_api_token(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->getJson('/admin/stats')->assertUnauthorized();
        $this->get('/admin/login')->assertOk();
        $pass = bin2hex(random_bytes(13));
        $this->artisan('admin:create', ['email' => self::EMAIL])
            ->expectsQuestion('Password (12–72 bytes)', $pass)
            ->expectsQuestion('Confirm password', $pass)->assertSuccessful();
        $this->post('/admin/login', ['email' => self::EMAIL, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/admin/login', ['email' => self::EMAIL, 'password' => $pass])->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('System overview');
        $this->getJson('/api/v1/platforms')->assertUnauthorized();
        $this->getJson('/admin/stats?days=3')->assertUnprocessable();
        $this->getJson('/admin/stats?days=1')->assertOk()->assertJsonCount(24, 'series')->assertJsonPath('requests', 0);
        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->getJson('/admin/stats')->assertUnauthorized();
    }

    public function test_metrics_are_scoped_redacted_retained_and_revoked_on_password_rotation(): void
    {
        $pass = bin2hex(random_bytes(12));
        DB::table('operators')->insert(['email' => self::EMAIL, 'password' => Hash::make($pass)]);
        $this->post('/admin/login', ['email' => self::EMAIL, 'password' => $pass])->assertRedirect('/admin');
        Http::fake([self::IMAGE => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='))]);
        $url = ['url' => self::IMAGE, 'rights_confirmed' => true];
        $this->postJson('/web/resolve', $url + ['watermark' => 'clean_only'])->assertUnprocessable();
        $source = $this->postJson('/web/resolve', $url)->assertCreated()->json('data');
        $this->postJson('/web/downloads', ['resolution_id' => $source['id']])->assertJsonPath('data.status', 'completed');
        $this->getJson('/admin/stats?days=7&channel=web&status=failed')->assertOk()->assertJsonCount(7, 'series')
            ->assertJsonCount(1, 'recent')->assertJsonPath('requests', 2)->assertJsonPath('completed', 1)->assertJsonPath('failed', 1)
            ->assertJsonPath('recent.0.failure', 'CLEAN_COPY_UNAVAILABLE')->assertDontSee('i.redd.it')
            ->assertDontSee(Download::first()->id)->assertDontSee(User::first()->name);
        $this->getJson('/admin/stats?days=30&channel=telegram')->assertJsonPath('requests', 0)->assertJsonCount(30, 'series');
        DB::table('operators')->update(['password' => Hash::make('rotated-test-password')]);
        $this->getJson('/admin/stats')->assertUnauthorized();
        $this->travel(2)->days();
        $this->artisan('media:prune')->assertSuccessful();
        $this->assertDatabaseCount('downloads', 0);
        $this->assertDatabaseCount('media_activity', 2);
        $this->travel(30)->days();
        $this->artisan('media:prune')->assertSuccessful();
        $this->assertDatabaseCount('media_activity', 0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_operator_session_has_an_absolute_timeout_even_during_polling(): void
    {
        $pass = bin2hex(random_bytes(12));
        DB::table('operators')->insert(['email' => self::EMAIL, 'password' => Hash::make($pass)]);
        $this->post('/admin/login', ['email' => self::EMAIL, 'password' => $pass])->assertRedirect('/admin');
        $this->travel(7)->hours();
        $this->getJson('/admin/stats')->assertOk();
        $this->travel(2)->hours();
        $this->getJson('/admin/stats')->assertUnauthorized();
    }

    private function operator(): void
    {
        $pass = 'operator-test-password';
        DB::table('operators')->insert(['email' => self::EMAIL, 'password' => Hash::make($pass)]);
        $this->post('/admin/login', ['email' => self::EMAIL, 'password' => $pass])->assertRedirect('/admin');
    }

    public function test_only_admin_can_save_valid_settings_and_the_public_policy_is_enforced(): void
    {
        $this->get('/admin/system')->assertRedirect('/admin/login');
        $this->getJson('/admin/operations')->assertUnauthorized();
        $this->postJson('/admin/operations/cleanup')->assertUnauthorized();
        $this->postJson('/admin/system')->assertUnauthorized();
        $this->operator();
        $this->get('/admin/system')->assertOk()->assertSee('Live jobs');
        $form = ['name' => 'Studio', 'accent' => '#125321', 'title' => 'Save photos', 'description' => 'My media library',
            'notice' => 'Paused briefly', 'max_items' => 4, 'minutes' => 45, 'storage_mb' => 50, 'bandwidth_mb' => 500, 'disabled' => ['reddit']];
        $this->post('/admin/system', ['accent' => 'red;'] + $form)->assertSessionHasErrors('accent');
        $this->post('/admin/system', ['disabled' => ['unknown']] + $form)->assertSessionHasErrors('disabled.0');
        $this->post('/admin/system', $form)->assertRedirect('/admin/system');
        $this->get('/')->assertSee('Studio — Save photos')->assertSee('My media library')->assertSee('noindex,nofollow')->assertSee('#125321');
        $this->postJson('/web/resolve', ['url' => self::IMAGE, 'rights_confirmed' => true])->assertForbidden()->assertJsonPath('error.code', 'PLATFORM_DISABLED');
        $this->post('/admin/system', ['maintenance' => 1] + $form)->assertRedirect('/admin/system');
        $this->get('/')->assertSee('Paused briefly');
        $this->postJson('/web/resolve', ['url' => self::IMAGE, 'rights_confirmed' => true])->assertStatus(503)->assertJsonPath('error.code', 'MAINTENANCE');
        $this->getJson('/admin/operations')->assertOk()->assertJsonPath('platforms.reddit.paused', true)
            ->assertJsonPath('outgoing_limit', 500 * 1048576)->assertJsonPath('storage_limit', 50 * 1048576);
        Http::assertNothingSent();
    }

    public function test_failed_download_report_retry_and_expiry_cleanup_are_scoped_and_redacted(): void
    {
        Http::fake([self::IMAGE => Http::sequence()->pushStatus(403)->push(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='))]);
        $this->withSession(['browser_client' => 'tester']);
        $id = $this->postJson('/web/resolve', ['url' => self::IMAGE, 'rights_confirmed' => true])->assertCreated()->json('data.id');
        $job = $this->postJson('/web/downloads', ['resolution_id' => $id])->assertAccepted()->assertJsonPath('data.status', 'failed')->json('data.id');
        $this->postJson('/admin/operations/retry/'.$job)->assertUnauthorized();
        $this->operator();
        $this->getJson('/admin/operations')->assertOk()->assertJsonPath('platforms.reddit.failed', 1)
            ->assertJsonPath('jobs.0.retry', $job)->assertJsonPath('issues.0.failure', 'SOURCE_EXPIRED')->assertDontSee('i.redd.it')->assertDontSee('user_id');
        $this->postJson('/admin/operations/retry/'.$job)->assertAccepted();
        $this->postJson('/admin/operations/retry/'.$job)->assertConflict();
        $this->getJson('/admin/operations')->assertJsonPath('platforms.reddit.completed', 1)->assertJsonCount(0, 'jobs');
        $this->postJson('/admin/operations/cleanup')->assertOk();
        $this->assertDatabaseHas('downloads', ['status' => 'completed', 'retries' => 1]);
        Download::whereKey($job)->update(['expires_at' => now()->subSecond()]);
        $this->postJson('/admin/operations/cleanup')->assertOk();
        $this->assertDatabaseMissing('downloads', ['id' => $job]);
    }

    public function test_logo_upload_accepts_small_images_and_revokes_replaced_assets(): void
    {
        $this->operator();
        $form = ['name' => 'Acme', 'accent' => '#1f6aff', 'title' => 'My photos', 'description' => 'Save a public photo',
            'notice' => 'Back soon', 'max_items' => 4, 'minutes' => 30, 'storage_mb' => 0, 'bandwidth_mb' => 0];
        $fake = UploadedFile::fake()->createWithContent('unsafe.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->post('/admin/system', $form + ['logo' => $fake])->assertSessionHasErrors('logo');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $file = UploadedFile::fake()->createWithContent('brand.png', $png);
        $this->post('/admin/system', $form + ['logo' => $file])->assertSessionHasNoErrors();
        $link = '/brand/'.ServiceSetting::settings()['logo'];
        $this->get('/')->assertSee($link);
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->post('/admin/system', $form + ['remove_logo' => 1])->assertSessionHasNoErrors();
        $this->get($link)->assertNotFound();
    }
}
