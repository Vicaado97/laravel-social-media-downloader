<?php

namespace App\Http\Controllers;

use App\Jobs\TelegramUpdate;
use App\Models\TelegramMember;
use App\Telegram\Bot;
use App\Telegram\Progress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TelegramController
{
    public function __invoke(Request $request, Bot $bot): Response
    {
        abort_unless($bot->configured(), 404);
        abort_unless(hash_equals($bot->secret(), (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);
        abort_if(strlen($request->getContent()) > 65536, 413);
        $update = $request->json()->all();
        $callback = $update['callback_query'] ?? null;
        $message = $callback['message'] ?? $update['message'] ?? null;
        $chat = $message['chat']['id'] ?? null;
        $from = $callback['from']['id'] ?? $message['from']['id'] ?? null;
        $text = $callback ? ($callback['data'] ?? '') : ($message['text'] ?? '');
        $callbackId = $callback['id'] ?? null;
        if (! is_int($update['update_id'] ?? null) || ($message['chat']['type'] ?? '') !== 'private'
            || ! is_int($chat) || $chat < 1 || $chat !== $from || ! is_string($text) || $text === '' || strlen($text) > 2048
            || ($callback && ! is_string($callbackId))) {
            return response()->noContent();
        }
        // Telegram executes the callback acknowledgement as the webhook returns,
        // independent of the queue's current backlog.
        $ack = $callbackId ? response()->json(['method' => 'answerCallbackQuery', 'callback_query_id' => $callbackId])
            : response()->noContent();
        if (! $bot->active()) {
            return $ack;
        }
        $key = 'telegram:update:'.$bot->id().':'.$update['update_id'];
        if (! Cache::add($key, true, now()->addDay())) {
            return $ack;
        }

        try {
            $rate = 'telegram:'.hash_hmac('sha256', (string) $chat, config('app.key'));
            if (RateLimiter::tooManyAttempts($rate, 20)) {
                return $ack;
            }
            RateLimiter::hit($rate);
            $sender = $callback['from'] ?? $message['from'];
            $member = TelegramMember::observeChat($bot, (string) $chat, $sender);
            // A busy worker may be transferring this very file. Revoke it immediately.
            if ($callback && str_starts_with($text, 'stop:')) {
                Progress::cancel($member, $text);

                return $ack;
            }
            TelegramUpdate::dispatch($member->id, trim($text), $callbackId !== null);
        } catch (Throwable) {
            Cache::forget($key);
            abort(503);
        }

        return $ack;
    }
}
