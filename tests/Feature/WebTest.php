<?php

namespace Tests\Feature;

use App\Media\Inspector;
use App\Media\VideoQuality;
use App\Models\Download;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
