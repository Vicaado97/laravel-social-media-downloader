<?php

namespace App\Http\Controllers;

use App\Media\Platforms;
use App\Models\TelegramMember;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Telegram\Bot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class TelegramAdminController
{
    private function sources(): array
    {
        return app(Platforms::class)->listing(new User(['name' => 'telegram:guest']));
    }

    public function index(Request $request, Bot $bot, string $section = 'settings')
    {
        $request->validate(['q' => 'nullable|string|max:80', 'status' => 'nullable|in:active,pending,blocked']);
        $query = TelegramMember::where('bot_id', $bot->configured() ? $bot->id() : '');
        $counts = (clone $query)->selectRaw('status,count(*) as total')->groupBy('status')->pluck('total', 'status');
        $members = null;
        if ($section === 'users') {
            $search = ltrim(trim((string) $request->input('q')), '@');
            if ($search !== '') {
                $query->where(function ($filter) use ($bot, $search) {
                    $term = '%'.mb_strtolower(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)).'%';
                    $filter->whereRaw("lower(display_name) like ? escape '!'", [$term])
                        ->orWhereRaw("lower(username) like ? escape '!'", [$term])
                        ->orWhere('identity', TelegramMember::identity($bot->id(), $search));
                });
            }
            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }
            $members = $query->orderByDesc('last_seen_at')->orderByDesc('id')->paginate(18)->withQueryString();
        }
        $changes = DB::table('telegram_changes as c')->leftJoin('operators as o', 'o.id', '=', 'c.operator_id')
            ->orderByDesc('c.id')->limit(8)->get(['c.action', 'c.created_at', 'o.email']);

        return view('telegram', [
            'section' => $section, 'email' => $request->attributes->get('operator')->email,
            'settings' => $bot->settings, 'configured' => $bot->configured(), 'username' => $bot->username(),
            'botUrl' => $bot->publicLink(), 'endpoint' => $bot->endpoint(), 'counts' => $counts, 'members' => $members,
            'sources' => $this->sources(), 'changes' => $changes,
        ]);
    }

    public function connection(Request $request)
    {
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        $token = $request->json('token');
        $request->json()->remove('token');
        $action = $request->validate(['action' => 'required|in:connect,disconnect,check,repair'])['action'];
        if ($action === 'connect' && (! is_string($token) || $token === '')) {
            throw ValidationException::withMessages(['connection' => ['Paste the bot token from BotFather.']]);
        }

        $result = Cache::lock('telegram:connection', 45)->get(function () use ($action, $token, $request) {
            $bot = new Bot;
            if ($action === 'check') {
                return response()->json(['checks' => $bot->diagnostics()]);
            }
            if ($action === 'disconnect') {
                $bot->disconnect();
            } else {
                $bot->connect($action === 'connect' ? $token : null);
            }
            $this->record($request, match ($action) {
                'disconnect' => 'Disconnected Telegram',
                'repair' => 'Registered the webhook again',
                default => 'Connected @'.$bot->username(),
            });

            return response()->json(['ok' => true]);
        });

        return $result ?: response()->json(['message' => 'Another connection change is in progress. Try again shortly.'], 409);
    }

    public function update(Request $request)
    {
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        $fields = $request->validate([
            'enabled' => 'sometimes|required|boolean', 'approval' => 'sometimes|required|boolean',
            'allow_links' => 'sometimes|required|boolean', 'daily_limit' => 'sometimes|required|integer|min:0|max:10000',
            'max_mb' => 'sometimes|required|integer|min:1|max:50',
            'welcome' => 'sometimes|nullable|string|max:1000',
            'platform' => ['sometimes', 'required', 'string', Rule::in(array_merge(['all'], array_column($this->sources(), 'id')))],
            'allowed' => 'required_with:platform|boolean',
        ]);
        if (isset($fields['max_mb'])) {
            $fields['max_bytes'] = $fields['max_mb'] * 1000000;
            unset($fields['max_mb']);
        }
        unset($fields['allowed']);
        abort_if(! $fields, 422);

        DB::transaction(function () use ($request, $fields) {
            $settings = TelegramSetting::lockForUpdate()->findOrFail(1);
            if (isset($fields['platform'])) {
                $platform = $fields['platform'];
                $allowed = $request->boolean('allowed');
                $ids = array_column($this->sources(), 'id');
                $denied = $settings->denied ?? [];
                $fields['denied'] = $platform === 'all'
                    ? ($allowed ? [] : $ids)
                    : array_values($allowed ? array_diff($denied, [$platform]) : array_unique([...$denied, $platform]));
                unset($fields['platform']);
                $note = ($allowed ? 'Allowed ' : 'Disabled ').($platform === 'all' ? 'all platforms' : $platform);
            } else {
                $note = isset($fields['enabled']) ? ($fields['enabled'] ? 'Resumed bot' : 'Paused bot')
                    : 'Updated '.str_replace('_', ' ', implode(', ', array_keys($fields)));
            }
            $settings->fill($fields)->saveOrFail();
            $this->record($request, $note);
        }, 3);

        return response()->json(['ok' => true]);
    }

    public function member(Request $request, Bot $bot, int $id)
    {
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        $fields = $request->validate([
            'status' => 'sometimes|required|in:active,pending,blocked',
            'daily_limit' => 'sometimes|nullable|integer|min:0|max:10000',
            'denied' => 'sometimes|array|list|max:100',
            'denied.*' => ['required', 'distinct', 'string', Rule::in(array_column($this->sources(), 'id'))],
        ]);
        abort_if(! $fields, 422);
        DB::transaction(function () use ($request, $bot, $id, $fields) {
            $member = TelegramMember::where('bot_id', $bot->id())->lockForUpdate()->findOrFail($id);
            $member->update($fields);
            $this->record($request, 'User #'.$id.' · '.$member->status.' · '.count($member->denied ?? []).' personal restrictions');
        }, 3);

        return response()->json(['ok' => true]);
    }

    private function record(Request $request, string $action): void
    {
        DB::table('telegram_changes')->insert([
            'operator_id' => $request->attributes->get('operator')->id, 'action' => $action, 'created_at' => now(),
        ]);
    }
}
