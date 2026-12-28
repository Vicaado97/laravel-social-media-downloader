<?php

namespace App\Http\Controllers;

use App\Http\Middleware\OperatorSession;
use App\Media\Providers\Cobalt;
use App\Telegram\Bot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class AdminController
{
    public function login(Request $request)
    {
        $input = $request->validate(['email' => 'required|email|max:254', 'password' => 'required|string|max:72']);
        $operator = DB::table('operators')->where('email', strtolower($input['email']))->first();
        $hash = $operator?->password ?? Hash::make(bin2hex(random_bytes(32)));
        if (! Hash::check($input['password'], $hash) || ! $operator) {
            return back()->withErrors(['email' => 'The email or password is incorrect.'])->onlyInput('email');
        }
        $request->session()->regenerate(true);
        $request->session()->put([
            'operator_id' => $operator->id, 'operator_stamp' => OperatorSession::stamp($operator),
            'operator_until' => now()->addHours(8)->timestamp,
        ]);

        return redirect()->route('admin.overview');
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['operator_id', 'operator_stamp', 'operator_until']);
        $request->session()->regenerate(true);

        return redirect()->route('admin.login');
    }

    public function dashboard(Request $request)
    {
        return view('dashboard', ['email' => $request->attributes->get('operator')->email]);
    }

    public function stats(Request $request, Bot $bot, Cobalt $cobalt)
    {
        $request->validate(['days' => 'sometimes|in:1,7,30', 'channel' => 'sometimes|in:web,telegram,api,all', 'status' => 'sometimes|in:all,failed,completed,queued,processing,expired,cancelled']);
        $days = (int) $request->input('days', 7);
        $start = now()->startOfDay()->subDays($days - 1);
        $events = DB::table('media_activity')->where('created_at', '>=', $start);
        if ($request->input('channel', 'all') !== 'all') {
            $events->where('channel', $request->input('channel'));
        }
        $counts = (clone $events)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $platforms = (clone $events)->selectRaw('platform, count(*) as total')->groupBy('platform')->orderByDesc('total')->limit(5)->get();
        $recent = (clone $events)->orderByDesc('created_at')->orderByDesc('id');
        if ($request->input('status', 'all') !== 'all') {
            $recent->where('status', $request->input('status'));
        }

        // UTC timestamps, portable across SQLite and MySQL.
        $size = $days === 1 ? 13 : 10;
        $buckets = (clone $events)->selectRaw("substr(created_at, 1, $size) as stamp, count(*) as total")
            ->groupBy('stamp')->pluck('total', 'stamp');
        $series = [];
        for ($n = 0; $n < ($days === 1 ? 24 : $days); $n++) {
            $tick = $days === 1 ? $start->copy()->addHours($n) : $start->copy()->addDays($n);
            $series[] = [
                'label' => $tick->format($days === 1 ? 'H:00' : 'M j'),
                'value' => (int) ($buckets[$tick->format($days === 1 ? 'Y-m-d H' : 'Y-m-d')] ?? 0),
            ];
        }

        $service = Cache::remember('monitor:cobalt', 45, function () use ($cobalt) {
            if (! config('media.cobalt_url')) {
                return 'Disabled';
            }
            try {
                $metadata = $cobalt->check();

                return rtrim($metadata['url'] ?? '', '/') === config('media.cobalt_url') ? 'Online' : 'Check URL';
            } catch (Throwable) {
                return 'Unreachable';
            }
        });
        $disk = storage_path('app/private');
        try {
            $backlog = Queue::size();
        } catch (Throwable) {
            $backlog = null;
        }

        return response()->json([
            'requests' => (int) $counts->sum(), 'completed' => (int) ($counts['completed'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0), 'bytes' => (int) (clone $events)->sum('bytes'),
            'series' => $series, 'platforms' => $platforms,
            'services' => [
                'Cobalt' => $service, 'Queue worker' => config('queue.default') === 'sync' ? 'Synchronous' : (Cache::has('monitor:worker') ? 'Online' : 'No heartbeat'),
                'Scheduler' => Cache::has('monitor:schedule') ? 'Recent run' : 'No recent run',
                'Telegram' => $bot->configured() ? ($bot->active() ? 'Configured' : 'Paused') : 'Not set up',
                'Private storage' => is_writable($disk) ? 'Writable' : 'Unavailable',
            ],
            'backlog' => $backlog, 'free_bytes' => is_dir($disk) ? disk_free_space($disk) : null,
            'recent' => $recent->limit(40)->get(['platform', 'status', 'channel', 'bytes', 'created_at', 'failure', 'delivery']),
            'updated' => now()->toISOString(),
        ]);
    }
}
