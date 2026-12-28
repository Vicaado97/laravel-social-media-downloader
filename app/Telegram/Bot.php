<?php

namespace App\Telegram;

use Illuminate\Support\Facades\Http;
use Throwable;

final class Bot
{
    public function configured(): bool
    {
        return preg_match('/^\d+:[\w-]{20,}$/D', (string) config('telegram.token'))
            && preg_match('/^[a-zA-Z0-9_-]{32,256}$/D', (string) config('telegram.secret'));
    }

    public function publicLink(): ?string
    {
        $username = ltrim((string) config('telegram.username'), '@');

        return $this->configured() && preg_match('/^[a-z0-9_]{5,32}$/iD', $username) ? 'https://t.me/'.$username : null;
    }

    public function request(string $method, array $payload, ?string $file = null): bool
    {
        return $this->call($method, $payload, $file) !== null;
    }

    // Only return safe diagnostic flags, never a token, chat or raw Telegram response.
    public function diagnostics(): array
    {
        if (! $this->configured()) {
            return ['Bot token and webhook secret configured' => false];
        }
        $me = $this->call('getMe', []);
        $webhook = $this->call('getWebhookInfo', []);
        $expected = rtrim((string) config('app.url'), '/').'/api/telegram/webhook';

        return [
            'Bot credentials accepted' => ($me['result']['is_bot'] ?? false) === true,
            'Public bot username matches' => $this->publicLink() && strcasecmp($this->publicLink(), 'https://t.me/'.($me['result']['username'] ?? '')) === 0,
            'Webhook registered at this HTTPS endpoint' => str_starts_with($expected, 'https://') && ($webhook['result']['url'] ?? '') === $expected,
        ];
    }

    private function call(string $method, array $payload, ?string $file = null): ?array
    {
        if (! $this->configured()) {
            return null;
        }
        $handle = null;
        try {
            $http = Http::connectTimeout(5)->timeout($file ? 120 : 10)->withoutRedirecting();
            if ($file) {
                $handle = fopen($file, 'rb');
                if (! $handle) {
                    return null;
                }
                $http->attach('document', $handle, basename($file), ['Content-Type' => 'application/octet-stream']);
            }
            $reply = $http->post('https://api.telegram.org/bot'.config('telegram.token').'/'.$method, $payload);

            return $reply->successful() && $reply->json('ok') === true ? $reply->json() : null;
        } catch (Throwable) {
            // A transport exception can include the token in its request URI.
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

        return $this->request('sendMessage', $payload);
    }
}
