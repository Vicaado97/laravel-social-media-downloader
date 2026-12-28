<?php

namespace App\Models;

use App\Telegram\Bot;
use Illuminate\Database\Eloquent\Model;

final class TelegramMember extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['identity', 'chat_id'];

    protected $casts = [
        'chat_id' => 'encrypted', 'denied' => 'array', 'last_seen_at' => 'datetime',
        'daily_limit' => 'integer', 'used' => 'integer',
    ];

    public static function identity(string $bot, string $chat): string
    {
        return hash_hmac('sha256', $bot.':'.$chat, config('app.key'));
    }

    public static function observeChat(Bot $bot, string $chat, array $sender): self
    {
        $id = $bot->id();
        $profile = ['last_seen_at' => now()];
        if (is_string($sender['first_name'] ?? null)) {
            $profile['display_name'] = mb_substr(trim($sender['first_name'].' '.(is_string($sender['last_name'] ?? null) ? $sender['last_name'] : '')), 0, 160);
            $profile['username'] = is_string($sender['username'] ?? null) ? mb_substr($sender['username'], 0, 64) : null;
        }
        $member = self::firstOrCreate(['identity' => self::identity($id, $chat)], $profile + [
            'bot_id' => $id, 'chat_id' => $chat, 'status' => $bot->settings->approval ? 'pending' : 'active',
        ]);
        if (! $member->wasRecentlyCreated) {
            $member->update($profile);
        }

        return $member->refresh();
    }

    public function usedToday(): int
    {
        return $this->request_day === now()->toDateString() ? $this->used : 0;
    }
}
