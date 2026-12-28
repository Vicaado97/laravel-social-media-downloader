<?php

namespace App\Jobs;

use App\Media\Client;
use App\Media\MediaError;
use App\Media\Platforms;
use App\Media\Resolver;
use App\Media\StartDownload;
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

    public function __construct(private string $chat, private string $text, private bool $callback) {}

    public function handle(Bot $bot, Platforms $platforms, Resolver $resolver, StartDownload $start): void
    {
        if (! $bot->configured()) {
            return;
        }
        try {
            if (! $this->callback) {
                $this->offer($bot, $platforms);

                return;
            }
            if (! preg_match('/^save:([a-zA-Z0-9]{24}):(max|2160|1440|1080|720|480|360|cancel)$/D', $this->text, $parts)) {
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
            $client = Client::temporary('telegram', $this->chat);
            $bot->say($this->chat, 'Checking the post and preparing your files…');
            $source = $resolver->resolve($client, Crypt::decryptString($encrypted), $parts[2], 'prefer_clean');
            $count = count($source->items);
            $start->create($client, $source, range(1, $count), $count > 1 ? 'zip' : 'file', chat: $this->chat, quality: $parts[2]);
        } catch (MediaError $error) {
            $bot->say($this->chat, $error->getMessage());
        } catch (Throwable) {
            $bot->say($this->chat, 'Something went wrong. Please send your link again.');
        }
    }

    private function offer(Bot $bot, Platforms $platforms): void
    {
        if (str_starts_with($this->text, '/')) {
            $bot->say($this->chat, 'Send one public post link you have permission to download. I’ll identify the platform and ask you to confirm before downloading.');

            return;
        }
        // Parsing is offline. Never contact a provider until the user confirms.
        $source = $platforms->parse($this->text);
        $nonce = Str::random(24);
        Cache::put($this->key($nonce), Crypt::encryptString($source->url), 300);
        $name = match ($source->platform) {
            'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'x' => 'X / Twitter', default => ucfirst($source->platform)
        };
        $prefix = 'save:'.$nonce.':';
        $rows = [[['text' => 'Confirm & download · Best', 'callback_data' => $prefix.'max']]];
        if ($source->provider === 'cobalt' || ($source->provider === 'direct'
            && preg_match('/\.(mp4|webm)$/iD', parse_url($source->url, PHP_URL_PATH)))) {
            foreach ([[2160, 1440, 1080], [720, 480, 360]] as $qualities) {
                $rows[] = array_map(fn ($q) => ['text' => $q.'p', 'callback_data' => $prefix.$q], $qualities);
            }
        }
        $rows[] = [['text' => 'Cancel', 'callback_data' => $prefix.'cancel']];
        $bot->say($this->chat, "$name link detected. Download from $name?\n\nBy choosing a download you confirm you have permission to save it. Quality applies to video only. Galleries arrive as ZIP files. This choice expires in 5 minutes.", $rows);
    }

    private function key(string $nonce): string
    {
        return 'telegram:choice:'.hash_hmac('sha256', $this->chat.':'.$nonce, config('app.key'));
    }
}
