<?php

namespace App\Jobs;

use App\Media\Client;
use App\Media\MediaError;
use App\Media\Platforms;
use App\Media\ProfileFeed;
use App\Media\Resolver;
use App\Media\StartDownload;
use App\Models\ProfileExport;
use App\Models\ProfileSetting;
use App\Models\Resolution;
use App\Models\TelegramMember;
use App\Telegram\Access;
use App\Telegram\Bot;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

final class TelegramUpdate implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    private string $chat;

    public function __construct(private int $memberId, private string $text, private bool $callback) {}

    public function handle(Bot $bot, Platforms $platforms, Resolver $resolver, StartDownload $start): void
    {
        $member = TelegramMember::find($this->memberId);
        if (! $member || ! $bot->active() || $bot->id() !== $member->bot_id) {
            return;
        }
        $this->chat = $member->chat_id;
        try {
            Access::check($bot, $member);
            if (! $this->callback) {
                $this->offer($bot, $platforms, $member);

                return;
            }
            if (! preg_match('/^save:([a-zA-Z0-9]{24}):(max|2160|1440|1080|720|480|360|photos|videos|both|files|zip|cancel)$/D', $this->text, $parts)) {
                return;
            }
            $key = $this->key($parts[1]);
            $encrypted = Cache::get($key);
            if (! $encrypted || ! Cache::add($key.':claimed', true, 360)) {
                $bot->say($this->chat, 'This choice has expired or was already used. Send the link again.');

                return;
            }
            Cache::forget($key);
            if ($parts[2] === 'cancel') {
                $bot->say($this->chat, 'Cancelled. No media was requested.');

                return;
            }
            $payload = Crypt::decryptString($encrypted);
            $delivery = in_array($parts[2], ['files', 'zip'], true);
            if (str_starts_with($payload, '{')) {
                if ($delivery) {
                    $this->deliver($bot, $member, $start, json_decode($payload, true, 8, JSON_THROW_ON_ERROR), $parts[2]);
                }

                return;
            }
            if ($delivery) {
                return;
            }
            $url = $payload;
            $profile = ProfileFeed::parse($url);
            if ($profile) {
                if (! in_array($parts[2], ['photos', 'videos', 'both'], true)) {
                    return;
                }
                ProfileSetting::allowed('telegram');
                Access::check($bot, $member, $profile->platform);
                $this->askDelivery($bot, ['profile' => $url, 'selection' => $parts[2]], 'Profile media selected.');

                return;
            }
            if (in_array($parts[2], ['photos', 'videos', 'both'], true)) {
                return;
            }
            Access::reserve($this->memberId, $platforms->parse($url)->platform);
            $client = Client::temporary('telegram', $member->identity);
            $bot->say($this->chat, 'Checking the post…');
            $source = $resolver->resolve($client, $url, $parts[2], 'prefer_clean');
            $count = count($source->items);
            if ($count > 1) {
                $this->askDelivery($bot, ['resolution' => $source->id, 'quality' => $parts[2]], "$count items found.");

                return;
            }
            $start->create($client, $source, [1], 'file', member: $member, quality: $parts[2]);
        } catch (MediaError $error) {
            $bot->say($this->chat, $error->getMessage());
        } catch (Throwable) {
            $bot->say($this->chat, 'Something went wrong. Please send your link again.');
        }
    }

    private function askDelivery(Bot $bot, array $payload, string $summary): void
    {
        $nonce = Str::random(24);
        Cache::put($this->key($nonce), Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)), 300);
        $prefix = 'save:'.$nonce.':';
        $hint = isset($payload['profile']) ? ' Large profiles may need several ZIPs.' : '';
        $bot->say($this->chat, "$summary How would you like to receive your files? Individual files arrive as separate documents.$hint", [
            [['text' => 'Individual files', 'callback_data' => $prefix.'files'], ['text' => 'ZIP archive', 'callback_data' => $prefix.'zip']],
            [['text' => 'Cancel', 'callback_data' => $prefix.'cancel']],
        ]);
    }

    private function deliver(Bot $bot, TelegramMember $member, StartDownload $start, array $payload, string $format): void
    {
        $client = Client::temporary('telegram', $member->identity);
        if (isset($payload['profile'])) {
            $profile = ProfileFeed::parse($payload['profile']);
            if (! $profile) {
                return;
            }
            ProfileSetting::allowed('telegram');
            Access::reserve($member->id, $profile->platform);
            $bot->say($this->chat, 'Scanning the public profile. Eligible files will arrive '.($format === 'zip' ? 'as ZIP parts.' : 'individually.'));
            ProfileExport::begin($client, $profile, $payload['selection'], member: $member, format: $format);

            return;
        }

        // The earlier post lookup already reserved one request for this gallery.
        $source = Resolution::where('user_id', $client->id)->find($payload['resolution']);
        if (! $source || $source->expires_at->isPast()) {
            throw new MediaError('RESOLUTION_EXPIRED', 'The selection expired. Send the link again.', 410);
        }
        Access::check($bot, $member, $source->platform);
        $start->create($client, $source, range(1, count($source->items)), $format, member: $member, quality: $payload['quality']);
    }

    private function offer(Bot $bot, Platforms $platforms, TelegramMember $member): void
    {
        if (str_starts_with($this->text, '/')) {
            $bot->say($this->chat, $bot->settings->greeting());

            return;
        }
        // Parsing is offline. Never contact a provider until the user confirms.
        $source = ProfileFeed::parse($this->text) ?? $platforms->parse($this->text);
        Access::check($bot, $member, $source->platform);
        $nonce = Str::random(24);
        Cache::put($this->key($nonce), Crypt::encryptString($source->url), 300);
        $name = match ($source->platform) {
            'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'x' => 'X / Twitter', default => ucfirst($source->platform)
        };
        $prefix = 'save:'.$nonce.':';
        if ($source->provider === 'profile') {
            $limit = trans_choice('{1} 1 page|[2,*] :count pages', ProfileSetting::allowed('telegram')->page_limit);
            $bot->say($this->chat, "$name profile detected. Choose the media you have permission to download. This scans up to $limit. Some posts may be unavailable.", [
                [['text' => 'Photos', 'callback_data' => $prefix.'photos'], ['text' => 'Videos', 'callback_data' => $prefix.'videos']],
                [['text' => 'All photos and videos', 'callback_data' => $prefix.'both']],
                [['text' => 'Cancel', 'callback_data' => $prefix.'cancel']],
            ]);

            return;
        }
        $rows = [[['text' => 'Confirm & download · Best', 'callback_data' => $prefix.'max']]];
        if ($source->provider === 'cobalt' || ($source->provider === 'direct'
            && preg_match('/\.(mp4|webm)$/iD', parse_url($source->url, PHP_URL_PATH)))) {
            foreach ([[2160, 1440, 1080], [720, 480, 360]] as $qualities) {
                $rows[] = array_map(fn ($q) => ['text' => $q.'p', 'callback_data' => $prefix.$q], $qualities);
            }
        }
        $rows[] = [['text' => 'Cancel', 'callback_data' => $prefix.'cancel']];
        $bot->say($this->chat, "$name link detected. Download from $name?\n\nBy choosing a download you confirm you have permission to save it. Quality applies to video only. For galleries, you can choose individual files or ZIP. This choice expires in 5 minutes.", $rows);
    }

    private function key(string $nonce): string
    {
        return 'telegram:choice:'.hash_hmac('sha256', $this->memberId.':'.$nonce, config('app.key'));
    }
}
