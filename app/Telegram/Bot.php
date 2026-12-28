<?php

namespace App\Telegram;

use App\Models\TelegramSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class Bot
{
    public readonly TelegramSetting $settings;

    public function __construct()
    {
        // Resolve on every request and job so queue workers see admin changes.
        $this->settings = TelegramSetting::current();
    }

    private function token(): string
    {
        return (string) ($this->settings->managed ? $this->settings->token : config('telegram.token'));
    }

    public function secret(): string
    {
        return (string) ($this->settings->managed ? $this->settings->secret : config('telegram.secret'));
    }

    public function username(): string
    {
        return ltrim((string) ($this->settings->managed ? $this->settings->username : config('telegram.username')), '@');
    }

    public function id(): string
    {
        return explode(':', $this->token(), 2)[0];
    }

    public function configured(): bool
    {
        return preg_match('/^\d{1,32}:[A-Za-z0-9_-]{20,180}$/D', $this->token())
            && preg_match('/^[a-zA-Z0-9_-]{32,256}$/D', $this->secret());
    }

    public function active(): bool
    {
        return $this->settings->enabled && $this->configured();
    }

    public function publicLink(): ?string
    {
        return $this->active() && preg_match('/^[a-z0-9_]{5,32}$/iD', $this->username()) ? 'https://t.me/'.$this->username() : null;
    }

    public function endpoint(): ?string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $host = parse_url($origin, PHP_URL_HOST);
        if (! filter_var($origin, FILTER_VALIDATE_URL) || ! preg_match('~^https://[a-z0-9.-]+(?::(?:443|80|88|8443))?$~iD', $origin)
            || ! str_contains((string) $host, '.') || str_ends_with(strtolower($host), '.local')
            || (filter_var($host, FILTER_VALIDATE_IP) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            return null;
        }

        return $origin.'/api/telegram/webhook';
    }

    public function request(string $method, array $payload, ?string $file = null): bool
    {
        return $this->call($method, $payload, $file) !== null;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['connection' => [$message]]);
    }

    // The trusted server origin is never taken from a request header or form.
    public function connect(#[\SensitiveParameter] ?string $token): void
    {
        if (! $this->endpoint()) {
            $this->invalid('Set APP_URL to this server’s public HTTPS origin before connecting.');
        }
        $token ??= $this->token();
        if (! preg_match('/^(\d{1,32}):[A-Za-z0-9_-]{20,180}$/D', $token, $match)) {
            $this->invalid('Enter the complete bot token from BotFather.');
        }
        if ($this->configured() && $match[1] !== $this->id()) {
            $this->invalid('Disconnect the existing bot before switching to a different bot.');
        }
        $secret = $this->configured() ? $this->secret() : Str::random(64);
        $this->settings->fill(['managed' => true, 'token' => $token, 'secret' => $secret]);
        $me = $this->call('getMe', [])['result'] ?? [];
        if (! ($me['is_bot'] ?? false) || (string) ($me['id'] ?? '') !== $match[1]
            || ! preg_match('/^[a-z0-9_]{5,32}$/iD', (string) ($me['username'] ?? ''))) {
            $this->invalid('Telegram could not verify this bot. Check the token and server connection.');
        }
        $info = $this->call('getWebhookInfo', [])['result'] ?? null;
        if (! is_array($info) || ! isset($info['url'])) {
            $this->invalid('Could not check the current webhook. Please retry.');
        }
        if ($info['url'] !== '' && $info['url'] !== $this->endpoint()) {
            $this->invalid('This bot already serves another webhook. Disconnect it there or use a dedicated bot.');
        }
        if (! $this->register()) {
            $this->invalid('Telegram could not register this site. Check public HTTPS access and retry.');
        }
        $this->settings->username = $me['username'];
        $this->settings->saveOrFail();
    }

    public function register(): bool
    {
        return $this->endpoint() && $this->request('setWebhook', [
            'url' => $this->endpoint(), 'secret_token' => $this->secret(),
            'allowed_updates' => ['message', 'callback_query'],
        ]);
    }

    public function disconnect(): void
    {
        if ($this->configured()) {
            $hook = $this->call('getWebhookInfo', [])['result']['url'] ?? null;
            if ($hook === null || ($hook !== '' && $hook === $this->endpoint() && ! $this->request('deleteWebhook', []))) {
                $this->invalid('Could not confirm webhook removal. The connection is unchanged. Pause the bot or retry.');
            }
        }
        // Keep the managed flag to prevent reactivating a previous .env credential.
        $this->settings->fill(['managed' => true, 'token' => null, 'username' => null, 'secret' => null])->saveOrFail();
    }

    public function diagnostics(): array
    {
        if (! $this->configured()) {
            return ['Bot token and webhook secret configured' => false];
        }
        $me = $this->call('getMe', []);
        $webhook = $this->call('getWebhookInfo', []);
        $expected = $this->endpoint();

        return [
            'Bot credentials accepted' => ($me['result']['is_bot'] ?? false) === true,
            'Public bot username matches' => $this->username() !== '' && strcasecmp($this->username(), $me['result']['username'] ?? '') === 0,
            'Webhook registered at this HTTPS endpoint' => $expected && ($webhook['result']['url'] ?? '') === $expected,
        ];
    }

    public function beginProgress(string $chat, string $text, string $callback): ?int
    {
        $reply = $this->call('sendMessage', ['chat_id' => $chat, 'text' => $text, 'reply_markup' => ['inline_keyboard' => [[['text' => 'Cancel download', 'callback_data' => $callback]]]]]);

        return $reply['result']['message_id'] ?? null;
    }

    public function thumbnail(string $chat, string $jpeg): bool
    {
        return $this->call('sendPhoto', ['chat_id' => $chat, 'caption' => 'Preview of the first item'], attachments: ['photo' => [$jpeg, 'preview.jpg']]) !== null;
    }

    public function album(string $chat, string $directory, array $files): bool
    {
        $attachments = [];
        $media = [];
        $handles = [];
        try {
            foreach ($files as $i => $entry) {
                $name = 'media'.$i;
                $handle = fopen($directory.'/'.$entry['filename'], 'rb');
                if (! $handle) {
                    return false;
                }
                $handles[] = $handle;
                $attachments[$name] = [$handle, $entry['filename']];
                $media[] = ['type' => str_ends_with($entry['filename'], '.mp4') ? 'video' : 'photo', 'media' => 'attach://'.$name];
            }

            return $this->call('sendMediaGroup', ['chat_id' => $chat, 'media' => json_encode($media)], attachments: $attachments) !== null;
        } finally {
            foreach ($handles as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }
    }

    private function call(string $method, array $payload, ?string $file = null, array $attachments = []): ?array
    {
        if (! $this->configured()) {
            return null;
        }
        $handle = null;
        try {
            $http = Http::connectTimeout(4)->timeout(($file || $attachments) ? ($method === 'sendPhoto' ? 12 : 120) : ($method === 'editMessageText' ? 3 : 8))->withoutRedirecting();
            foreach ($attachments as $field => [$contents,$filename]) {
                $http->attach($field, $contents, $filename);
            }
            if ($file) {
                $handle = fopen($file, 'rb');
                if (! $handle) {
                    return null;
                }
                $http->attach('document', $handle, basename($file), ['Content-Type' => 'application/octet-stream']);
            }
            $reply = $http->post('https://api.telegram.org/bot'.$this->token().'/'.$method, $payload);

            return $reply->successful() && $reply->json('ok') === true ? $reply->json() : null;
        } catch (Throwable) {
            return null;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public function say(string $chat, string $text, array $rows = []): bool
    {
        $payload = ['chat_id' => $chat, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];
        if ($rows) {
            $payload['reply_markup'] = ['inline_keyboard' => $rows];
        }

        return $this->active() && $this->request('sendMessage', $payload);
    }
}
