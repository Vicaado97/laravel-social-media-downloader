<?php

namespace App\Jobs;

use App\Media\MediaError;
use App\Media\ProfileFeed;
use App\Media\Providers\SocialMedia;
use App\Media\StartDownload;
use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\ProfileSetting;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use App\Models\TelegramMember;
use App\Models\User;
use App\Telegram\Access;
use App\Telegram\Bot;
use App\Telegram\Progress;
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

    public function handle(ProfileFeed $feed, StartDownload $start, SocialMedia $media): void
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
            $limits = ServiceSetting::check($export->platform);
            $policy = ProfileSetting::allowed($export->channel);
            if ($export->pages >= $policy->page_limit) {
                $this->finish($export, 'The configured page limit was reached.');

                return;
            }
            ProfileSetting::allowed($export->channel, true);
            [$posts,$next,$more,$total] = $feed->page($export->platform, $export->handle, $this->cursor);
            $items = [];
            $skipped = 0;
            foreach ($posts as $post) {
                if (! ProfileExport::whereKey($this->id)->where('status', 'scanning')->exists()) {
                    return;
                }
                $id = $post['pk'] ?? $post['id'] ?? $post['shortcode'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || $id === '' || strlen((string) $id) > 128 || ! is_array($post)) {
                    $skipped++;

                    continue;
                }
                // Instagram may return the same post as a numeric ID or an ID with the owner suffix.
                if ($export->platform === 'instagram' && preg_match('/^(\d+)_\d+$/D', (string) $id, $ids)) {
                    $id = $ids[1];
                }
                if (isset($this->seen[$id])) {
                    continue;
                }
                $this->seen[$id] = true;
                try {
                    $items = array_merge($items, $media->items($post, $export->platform, $export->selection, $export->watermark, $export->handle));
                } catch (MediaError) {
                    $skipped++;
                }
            }
            if (! ProfileExport::whereKey($this->id)->where('status', 'scanning')->exists()) {
                return;
            }
            $client = User::findOrFail($export->user_id);
            $part = Download::where('profile_id', $export->id)->max('part') ?? 0;
            foreach (array_chunk($items, min($export->format === 'album' ? 10 : 15, $limits['max_items'])) as $chunk) {
                if (! ProfileExport::whereKey($this->id)->where('status', 'scanning')->exists()) {
                    return;
                }
                $source = Resolution::create(['user_id' => $client->id, 'platform' => $export->platform, 'provider' => 'public_page',
                    'items' => $chunk, 'expires_at' => now()->addMinutes(10)]);
                $start->create($client, $source, range(1, count($chunk)), $export->format, member: $member, quality: $export->quality,
                    export: $export, part: ++$part);
            }
            $export->update(['pages' => $export->pages + 1, 'skipped' => $export->skipped + $skipped]);
            Progress::update($export, 'Scanned '.count($this->seen).' posts. Preparing eligible files…');
            if (! $more) {
                $this->finish($export, $total > count($this->seen) ? 'The network returned fewer posts than the profile lists.' : null);
            } elseif ($export->pages >= $policy->page_limit) {
                $this->finish($export, 'The configured page limit was reached.');
            } elseif (! $next || strlen($next) > 1024 || in_array($next, $this->cursors, true)) {
                $this->finish($export, 'The social network did not provide another page.');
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
                Progress::report($export);
                $pages = trans_choice('{1} 1 page|[0,*] :count pages', $export->pages);
                $parts = $export->format !== 'zip'
                    ? trans_choice('{1} 1 file|[0,*] :count files', Download::where('profile_id', $export->id)->get(['positions'])->sum(fn ($job) => count($job->positions)))
                    : trans_choice('{1} 1 ZIP part|[0,*] :count ZIP parts', $count);
                $skipped = trans_choice('{1} 1 post|[0,*] :count posts', $export->skipped);
                $bot->say($member->chat_id, trim("Scanned $pages. $skipped skipped. $parts requested. ".$note));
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
