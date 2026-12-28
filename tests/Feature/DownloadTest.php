<?php

namespace Tests\Feature;

use App\Jobs\PrepareDownload;
use App\Media\MediaError;
use App\Models\Download;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

final class DownloadTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    private const DIRECT = 'https://i.redd.it/test.png';

    private const POST = 'https://www.instagram.com/p/Example1/';

    private const ORIGIN = 'http://127.0.0.1:9000';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        config(['media.cobalt_url' => self::ORIGIN, 'media.max_items' => 35, 'media.max_bytes' => 268435456]);
        $this->client = User::create(['name' => 'demo']);
        Sanctum::actingAs($this->client);
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    }

    private function resolve(string $url = self::DIRECT, array $options = []): array
    {
        return $this->postJson('/api/v1/resolve', $options + ['url' => $url, 'rights_confirmed' => true])->assertCreated()->json('data');
    }

    private function create(string $id, array $fields = []): array
    {
        return $this->postJson('/api/v1/downloads', ['resolution_id' => $id] + $fields)->assertAccepted()->json('data');
    }

    public function test_file_contents_and_signature_and_expiry_and_delete(): void
    {
        Http::fake([self::DIRECT => Http::response($this->png())]);
        $source = $this->resolve();
        $this->assertSame('unknown', $source['items'][0]['watermark']);
        $this->assertStringNotContainsString('i.redd.it', DB::table('resolutions')->value('items'));
        $job = $this->create($source['id']);
        $this->assertSame('completed', $job['status'], json_encode($job['error']));
        $this->assertSame('reddit-001.png', $job['filename']);
        $file = $this->get($job['file_url'])->assertOk()->assertDownload($job['filename']);
        $this->assertSame($this->png(), file_get_contents($file->baseResponse->getFile()->getPathname()));
        $this->get($job['file_url'].'&bad=1')->assertForbidden();
        $this->travel(6)->minutes();
        $this->get($job['file_url'])->assertForbidden();
        $link = $this->getJson('/api/v1/downloads/'.$job['id'])->assertOk()->json('data.file_url');
        $this->get($link)->assertOk();
        $this->deleteJson('/api/v1/downloads/'.$job['id'])->assertNoContent();
        $this->get($link)->assertNotFound();
        Storage::disk('local')->assertMissing('downloads/'.$job['id']);
    }

    public function test_mixed_gallery_preserves_post_order_and_skips_unselected_files(): void
    {
        $tmp = Storage::disk('local')->path('sample.mp4');
        (new Process(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=size=64x48:duration=0.2', '-an', '-c:v', 'mpeg4', '-y', $tmp]))->mustRun();
        $v = file_get_contents($tmp);
        $root = self::ORIGIN.'/tunnel?id=';
        Http::fake([
            self::ORIGIN.'/' => Http::response(['status' => 'picker', 'picker' => [
                ['type' => 'photo', 'url' => $root.'A'], ['type' => 'photo', 'url' => $root.'B'], ['type' => 'video', 'url' => $root.'C'],
            ]]),
            $root.'A' => Http::response($this->png()),
            $root.'C' => Http::response($v),
        ]);
        $source = $this->resolve(self::POST);
        $this->assertSame(['image', 'image', 'video'], array_column($source['items'], 'type'));
        $this->assertStringNotContainsString('tunnel', json_encode($source));
        $job = $this->create($source['id'], ['positions' => [3, 1]]);
        $this->assertSame('completed', $job['status'], json_encode($job['error']));
        $this->assertSame(2, $job['processed']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path('downloads/'.$job['id'].'/'.$job['filename'])));
        $this->assertSame(2, $zip->numFiles);
        $this->assertSame('instagram-001.png', $zip->getNameIndex(0));
        $this->assertSame('instagram-003.mp4', $zip->getNameIndex(1));
        $this->assertSame($this->png(), $zip->getFromIndex(0));
        $this->assertSame($v, $zip->getFromIndex(1));
        $zip->close();
        Http::assertSentCount(3);
    }

    public function test_separate_gallery_files_are_ordered_individually_signed_and_revocable(): void
    {
        $video = Storage::disk('local')->path('sample.mp4');
        (new Process(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=size=64x48:duration=0.2', '-an', '-c:v', 'mpeg4', '-y', $video]))->mustRun();
        $root = self::ORIGIN.'/tunnel?id=';
        Http::fake([
            self::ORIGIN.'/' => Http::response(['status' => 'picker', 'picker' => [
                ['type' => 'photo', 'url' => $root.'A'], ['type' => 'photo', 'url' => $root.'B'], ['type' => 'video', 'url' => $root.'C'],
            ]]),
            $root.'A' => Http::response($this->png()), $root.'C' => Http::response(file_get_contents($video)),
        ]);
        $body = ['resolution_id' => $this->resolve(self::POST)['id'], 'positions' => [3, 1], 'format' => 'files'];
        $headers = ['Idempotency-Key' => 'gallery-files'];
        $result = $this->postJson('/api/v1/downloads', $body, $headers)->assertAccepted()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.format', 'files')
            ->assertJsonPath('data.filename', null)->assertJsonPath('data.file_url', null)
            ->assertJsonCount(2, 'data.files')->json('data');
        $this->assertSame([1, 3], array_column($result['files'], 'position'));
        $this->assertSame(['instagram-001.png', 'instagram-003.mp4'], array_column($result['files'], 'filename'));
        $this->assertSame(strlen($this->png()) + filesize($video), $result['bytes']);
        foreach ($result['files'] as $index => $item) {
            $file = $this->get($item['file_url'])->assertOk()->assertDownload($item['filename']);
            $this->assertSame($index ? file_get_contents($video) : $this->png(), file_get_contents($file->baseResponse->getFile()->getPathname()));
        }
        $id = $result['id'];
        $link = $result['files'][0]['file_url'];
        $this->get(str_replace('item=1', 'item=3', $link))->assertForbidden();
        $this->get(Download::find($id)->signedUrl(2))->assertNotFound();
        $this->get(Download::find($id)->signedUrl())->assertNotFound();
        $this->postJson('/api/v1/downloads', $body, $headers)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/downloads', ['format' => 'zip'] + $body, $headers)->assertConflict();
        Http::assertSentCount(3);
        $this->travel(6)->minutes();
        $this->get($link)->assertForbidden();
        $refreshed = $this->getJson('/api/v1/downloads/'.$id)->assertOk()->json('data.files.0.file_url');
        $this->get($refreshed)->assertDownload('instagram-001.png');
        $this->deleteJson('/api/v1/downloads/'.$id)->assertNoContent();
        $this->get($refreshed)->assertNotFound();
        Storage::disk('local')->assertMissing('downloads/'.$id);
    }

    public function test_idempotency_and_cancel_before_worker_starts(): void
    {
        Queue::fake();
        $source = $this->resolve();
        $payload = ['resolution_id' => $source['id']];
        $headers = ['Idempotency-Key' => 'attempt_1'];
        $job = $this->postJson('/api/v1/downloads', $payload, $headers)->assertAccepted()->assertHeader('Retry-After', '2')->json('data');
        $this->postJson('/api/v1/downloads', $payload, $headers)->assertOk()->assertJsonPath('data.id', $job['id']);
        $this->postJson('/api/v1/downloads', $payload + ['format' => 'zip'], $headers)->assertConflict();
        Queue::assertPushed(PrepareDownload::class, 1);
        $this->deleteJson('/api/v1/downloads/'.$job['id'])->assertNoContent();
        app()->call([new PrepareDownload($job['id']), 'handle']);
        Http::assertNothingSent();
        $this->assertDatabaseCount('downloads', 0);
    }

    public function test_ownership_is_checked_on_create_status_and_delete(): void
    {
        Queue::fake();
        $source = $this->resolve();
        $job = $this->create($source['id']);
        Sanctum::actingAs(User::create(['name' => 'someone-else']));
        $this->postJson('/api/v1/downloads', ['resolution_id' => $source['id']])->assertNotFound();
        $this->getJson('/api/v1/downloads/'.$job['id'])->assertNotFound();
        $this->deleteJson('/api/v1/downloads/'.$job['id'])->assertNotFound();
    }

    public function test_invalid_selections_and_expired_resolution_are_not_queued(): void
    {
        Queue::fake();
        $source = $this->resolve();
        foreach ([[0], [], [1, 1], [2], ['bad']] as $positions) {
            $this->postJson('/api/v1/downloads', ['resolution_id' => $source['id'], 'positions' => $positions])->assertUnprocessable();
        }
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/downloads', ['resolution_id' => $source['id']])->assertStatus(410);
        Queue::assertNothingPushed();
    }

    public function test_data_is_removed_by_pruning_expired_exports(): void
    {
        Http::fake([self::DIRECT => Http::response($this->png())]);
        $job = $this->create($this->resolve()['id']);
        $this->travel(45)->minutes();
        $this->getJson('/api/v1/downloads/'.$job['id'])->assertStatus(410);
        $this->artisan('media:prune')->assertSuccessful();
        $this->assertSame(0, Resolution::count());
        $this->assertSame(0, Download::count());
        Storage::disk('local')->assertMissing('downloads/'.$job['id']);
    }

    public function test_html_error_disguised_as_png_is_never_delivered(): void
    {
        Http::fake([self::DIRECT => Http::response('<html>Login required</html>', 200, ['Content-Type' => 'image/png'])]);
        $job = $this->create($this->resolve()['id']);
        $this->assertSame('INVALID_MEDIA', $job['error']['code']);
        $this->assertNull($job['file_url']);
        Storage::disk('local')->assertMissing('downloads/'.$job['id']);
    }

    public function test_size_limit_and_redirects_fail_closed(): void
    {
        config(['media.max_bytes' => 10]);
        Http::fakeSequence()->push($this->png())->push('', 302, ['Location' => 'https://example.invalid/']);
        $id = $this->resolve()['id'];
        $this->assertSame('SIZE_LIMIT_EXCEEDED', $this->create($id)['error']['code']);
        $this->assertSame('SOURCE_EXPIRED', $this->create($id)['error']['code']);
        Http::assertSentCount(2);
    }

    public function test_clean_original_is_local_and_belongs_to_one_client(): void
    {
        $path = Storage::disk('local')->path('source.png');
        file_put_contents($path, $this->png());
        $args = ['client' => 'demo', 'url' => self::POST];
        $this->artisan('media:original', $args + ['files' => [$path], '--confirm-clean' => true])->assertSuccessful();
        $source = $this->resolve(self::POST, ['watermark' => 'clean_only']);
        $this->assertSame('original', $source['provider']);
        $this->assertSame('clean', $source['items'][0]['watermark']);
        $this->assertSame('completed', $this->create($source['id'])['status']);
        Http::assertNothingSent();
        $data = ['gql_data' => ['shortcode_media' => ['shortcode' => 'Example1', 'display_url' => 'https://images.cdninstagram.com/photo.png']]];
        $embed = '<script>init('.json_encode(['contextJSON' => json_encode($data)]).')</script>';
        Http::fake(['https://www.instagram.com/p/Example1/embed/' => Http::response($embed)]);
        Sanctum::actingAs(User::create(['name' => 'second']));
        $this->postJson('/api/v1/resolve', ['url' => self::POST, 'rights_confirmed' => true, 'watermark' => 'clean_only'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'CLEAN_COPY_UNAVAILABLE');
        $this->artisan('media:original', $args + ['--remove' => true])->assertSuccessful();
        $this->assertDatabaseCount('originals', 0);
        Http::assertSentCount(1);
    }

    public function test_only_owner_gets_history_and_jpeg_preview_and_expiry_is_enforced(): void
    {
        Http::fake([self::DIRECT => fn () => Http::response($this->png())]);
        $source = $this->resolve();
        $preview = '/api/v1/previews/'.$source['id'].'/1';
        $image = $this->get($preview)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent();
        $this->assertStringStartsWith("\xff\xd8", $image);
        $this->get($preview)->assertOk();
        Http::assertSentCount(1);
        $job = $this->create($source['id']);
        $this->getJson('/api/v1/history')->assertJsonPath('data.0.id', $job['id'])->assertDontSee('file_url')->assertDontSee('i.redd.it');
        Sanctum::actingAs(User::create(['name' => 'different']));
        $this->getJson('/api/v1/history')->assertJsonCount(0, 'data');
        $this->get($preview)->assertNotFound();
        $this->postJson('/api/v1/downloads/'.$job['id'].'/retry')->assertNotFound();
        Sanctum::actingAs($this->client);
        $this->travel(31)->minutes();
        $this->get($preview)->assertGone();
        $this->getJson('/api/v1/history')->assertJsonCount(0, 'data');
    }

    public function test_private_range_transfers_charge_only_sent_bytes_and_respect_daily_limits(): void
    {
        Http::fake([self::DIRECT => Http::response($this->png())]);
        $job = $this->create($this->resolve()['id']);
        $settings = ServiceSetting::findOrFail(1);
        $this->get($job['file_url'], ['Range' => 'bytes=6-15'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 6-15/'.strlen($this->png()))->assertHeader('Content-Length', '10');
        $this->assertSame(10, $settings->refresh()->usedToday());
        $settings->update(['options' => ['bandwidth_mb' => 1], 'bandwidth' => 1048576]);
        $this->getJson($job['file_url'])->assertTooManyRequests()->assertJsonPath('error.code', 'BANDWIDTH_LIMIT');
        $settings->update(['day' => now()->subDay()->toDateString()]);
        $this->get($job['file_url'])->assertOk();
        $this->assertSame(strlen($this->png()), $settings->refresh()->usedToday());
    }

    public function test_network_failures_are_retried_but_denials_require_an_explicit_retry(): void
    {
        Http::fake([self::DIRECT => Http::sequence()->pushStatus(502)->push('x', 200, ['Content-Length' => '25'])->push($this->png())->pushStatus(403)->push($this->png())]);
        $source = $this->resolve();
        $this->assertSame('completed', $this->create($source['id'])['status']);
        Http::assertSentCount(3);
        $job = $this->create($source['id']);
        $this->assertSame('failed', $job['status']);
        Http::assertSentCount(4);
        $url = '/api/v1/downloads/'.$job['id'].'/retry';
        $this->postJson($url)->assertAccepted()->assertJsonPath('data.status', 'completed');
        $this->postJson($url)->assertConflict();
        $this->assertDatabaseHas('downloads', ['id' => $job['id'], 'retries' => 1, 'reserved' => 0]);
        Http::assertSentCount(5);
    }

    public function test_storage_reservations_bound_parallel_jobs_and_release_after_completion(): void
    {
        Queue::fake();
        ServiceSetting::findOrFail(1)->update(['options' => ['storage_mb' => 1]]);
        $source = $this->resolve();
        $one = $this->create($source['id']);
        $two = $this->create($source['id']);
        Download::query()->update(['status' => 'processing']);
        $this->assertSame(1048576, ServiceSetting::reserve(Download::findOrFail($one['id'])));
        try {
            ServiceSetting::reserve(Download::findOrFail($two['id']));
            $this->fail('A second worker should not overbook storage.');
        } catch (MediaError $e) {
            $this->assertSame('STORAGE_LIMIT', $e->reason);
        }
        Download::whereKey($one['id'])->update(['status' => 'completed', 'reserved' => 0, 'bytes' => 1024]);
        $this->assertSame(1047552, ServiceSetting::reserve(Download::findOrFail($two['id'])));
    }

    public function test_retry_cap_and_expired_sources_cannot_restart_work(): void
    {
        Http::fake([self::DIRECT => fn () => Http::response('denied', 403)]);
        $source = $this->resolve();
        $job = $this->create($source['id'], ['quality' => '720']);
        $this->assertDatabaseHas('downloads', ['quality' => '720', 'id' => $job['id']]);
        $url = '/api/v1/downloads/'.$job['id'].'/retry';
        for ($i = 1; $i <= 3; $i++) {
            $this->postJson($url)->assertAccepted()->assertJsonPath('data.status', 'failed');
        }
        $this->postJson($url)->assertConflict();
        $this->travel(7)->minutes();
        $this->postJson($url)->assertGone();
        Http::assertSentCount(4);
    }
}
