<?php

namespace App\Jobs;

use App\Media\MediaError;
use App\Media\ProfileFeed;
use App\Media\StartDownload;
use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\ProfileSetting;
use App\Models\Resolution;
use App\Models\TelegramMember;
use App\Models\User;
use App\Telegram\Access;
use App\Telegram\Bot;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ScanProfile implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public bool $failOnTimeout = true;

    public function __construct(private string $id, private ?string $cursor = null, private array $seen = [], private array $cursors = []) {}

    public function handle(ProfileFeed $feed, StartDownload $start): void
    {
        $export = ProfileExport::find($this->id);
        if (! $export || $export->status !== 'scanning' || $export->expires_at->isPast()) {
            return;
        }
        $member = $export->telegram_member_id ? TelegramMember::findOrFail($export->telegram_member_id) : null;
        try {
            if ($member) {
                Access::check(new Bot, $member, $export->platform);
            }
            $policy = ProfileSetting::allowed($export->channel);
            if ($export->pages >= $policy->page_limit) {
                $this->finish($export, 'The configured page limit was reached.');

                return;
            }
            $settings = ProfileSetting::allowed($export->channel, true);
            [$posts,$next,$more] = $feed->page($export->platform, $export->handle, $this->cursor, $settings->provider_key);
            $items = [];
            $skipped = 0;
            foreach ($posts as $post) {
                $id = $post['aweme_id'] ?? $post['pk'] ?? $post['id'] ?? $post['code'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || $id === '' || ! is_array($post)) {
                    $skipped++;

                    continue;
                }
                if (isset($this->seen[$id])) {
                    continue;
                }
                $this->seen[$id] = true;
                try {
                    $items = array_merge($items, $feed->extract($post, $export->platform, $export->selection, $export->watermark));
                } catch (MediaError) {
                    $skipped++;
                }
            }
            if (! ProfileExport::whereKey($this->id)->where('status', 'scanning')->exists()) {
                return;
            }
            $client = User::findOrFail($export->user_id);
            $part = Download::where('profile_id', $export->id)->max('part') ?? 0;
            foreach (array_chunk($items, min(15, config('media.max_items'))) as $chunk) {
                if (! ProfileExport::whereKey($this->id)->where('status', 'scanning')->exists()) {
                    return;
                }
                $source = Resolution::create(['user_id' => $client->id, 'platform' => $export->platform, 'provider' => 'scrapecreators',
                    'items' => $chunk, 'expires_at' => now()->addMinutes(10)]);
                $start->create($client, $source, range(1, count($chunk)), 'zip', member: $member, quality: $export->quality,
                    export: $export, part: ++$part);
            }
            $export->update(['pages' => $export->pages + 1, 'skipped' => $export->skipped + $skipped]);
            if (! $more) {
                $this->finish($export);
            } elseif ($export->pages >= $policy->page_limit) {
                $this->finish($export, 'The configured page limit was reached.');
            } elseif (! $next || strlen($next) > 1024 || in_array($next, $this->cursors, true)) {
                $this->finish($export, 'The provider did not supply a new page cursor.');
            } else {
                self::dispatch($this->id, $next, $this->seen, [...$this->cursors, $next]);
            }
        } catch (MediaError $error) {
            $this->finish($export, $error->getMessage());
        }
    }

    private function finish(ProfileExport $export, ?string $note = null): void
    {
        $count = Download::where('profile_id', $export->id)->count();
        $note ??= $count ? null : 'No eligible media was found for this selection.';
        if (! ProfileExport::whereKey($export->id)->where('status', 'scanning')->update(['status' => 'indexed', 'note' => $note])) {
            return;
        }
        if ($export->telegram_member_id) {
            $member = TelegramMember::find($export->telegram_member_id);
            $bot = new Bot;
            if ($member && $member->bot_id === $bot->id() && $member->status === 'active' && $bot->active()) {
                $bot->say($member->chat_id, trim("Scanned {$export->pages} page(s). {$export->skipped} posts skipped. $count ZIP part(s) requested. ".$note));
            }
        }
    }

    public function failed(?Throwable $error): void
    {
        if ($export = ProfileExport::find($this->id)) {
            $this->finish($export, 'The profile scan stopped unexpectedly.');
        }
    }
}
