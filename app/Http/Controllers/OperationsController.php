<?php

namespace App\Http\Controllers;

use App\Media\MediaError;
use App\Media\Platforms;
use App\Media\RetryDownload;
use App\Models\Download;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class OperationsController
{
    public function index(Request $request, Platforms $platforms)
    {
        return view('system', [
            'email' => $request->attributes->get('operator')->email,
            'settings' => ServiceSetting::settings(), 'platforms' => $platforms->listing(),
        ]);
    }

    public function save(Request $request, Platforms $platforms)
    {
        $input = $request->validate([
            'name' => 'required|string|max:32', 'title' => 'required|string|max:100',
            'description' => 'required|string|max:320', 'accent' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'logo' => 'nullable|file|image|mimes:png,jpg,jpeg,webp|max:256|dimensions:max_width=1500,max_height=1500',
            'remove_logo' => 'sometimes|boolean', 'maintenance' => 'sometimes|boolean', 'indexable' => 'sometimes|boolean',
            'notice' => 'required|string|max:220',
            'max_mb' => 'nullable|integer|min:1|max:'.intdiv(config('media.max_bytes'), 1048576),
            'max_items' => 'required|integer|min:1|max:'.config('media.max_items'),
            'minutes' => 'required|integer|min:1|max:1440',
            'storage_mb' => 'required|integer|min:0|max:10000000',
            'bandwidth_mb' => 'required|integer|min:0|max:10000000',
            'disabled' => 'sometimes|array',
            'disabled.*' => ['string', 'distinct', Rule::in(array_column($platforms->listing(), 'id'))],
        ]);
        $previous = ServiceSetting::settings()['logo'];
        $input['logo'] = $request->boolean('remove_logo') ? null : $previous;
        unset($input['remove_logo']);
        if ($request->hasFile('logo')) {
            $input['logo'] = (string) Str::uuid();
            abort_unless($request->file('logo')->storeAs('branding', $input['logo'], 'local'), 500);
        }
        foreach (['maintenance', 'indexable'] as $key) {
            $input[$key] = $request->boolean($key);
        }
        foreach (['max_mb', 'max_items', 'minutes', 'storage_mb', 'bandwidth_mb'] as $key) {
            $input[$key] = $request->integer($key);
        }
        $input['disabled'] = array_values($input['disabled'] ?? []);
        ServiceSetting::findOrFail(1)->update(['options' => $input]);
        if ($previous && $input['logo'] !== $previous) {
            Storage::disk('local')->delete('branding/'.$previous);
        }

        return redirect()->route('admin.system')->with('notice', 'Settings saved. Changes apply to new requests.');
    }

    public function logo(string $id)
    {
        $disk = Storage::disk('local');
        abort_unless(ServiceSetting::settings()['logo'] === $id && $disk->exists('branding/'.$id), 404);

        return response()->file($disk->path('branding/'.$id), [
            'Content-Type' => $disk->mimeType('branding/'.$id), 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function metrics(Platforms $platforms)
    {
        $settings = ServiceSetting::settings();
        $counts = DB::table('media_activity')->where('created_at', '>=', now()->subDay())
            ->select('platform', 'status')->selectRaw('count(*) as quantity')
            ->groupBy('platform', 'status')->get()->groupBy('platform');
        $health = [];
        foreach ($platforms->listing() as $entry) {
            $key = $entry['id'];
            $stats = $counts->get($key, collect())->pluck('quantity', 'status');
            $health[$key] = ['completed' => (int) ($stats['completed'] ?? 0), 'failed' => (int) ($stats['failed'] ?? 0),
                'paused' => $settings['maintenance'] || in_array($key, $settings['disabled'], true),
                'available' => (bool) array_filter($entry['routes'])];
        }
        $jobs = Download::where('expires_at', '>', now())->whereIn('status', ['queued', 'processing', 'failed'])
            ->latest('updated_at')->limit(50)->get();
        $sources = Resolution::whereIn('id', $jobs->pluck('resolution_id'))->where('expires_at', '>', now())->pluck('id');
        $issues = DB::table('media_activity')->where('created_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->where('status', 'failed')->orWhereIn('delivery', ['failed', 'partial', 'blocked']))
            ->select('platform', 'failure', 'delivery')->selectRaw('count(*) as quantity')
            ->groupBy('platform', 'failure', 'delivery')->orderByDesc('quantity')->limit(25)->get();

        return response()->json([
            'stored' => ServiceSetting::stored(), 'reserved' => (int) Download::where('status', 'processing')->sum('reserved'),
            'outgoing' => ServiceSetting::findOrFail(1)->usedToday(),
            'disk_free' => disk_free_space(storage_path('app')) ?: 0,
            'storage_limit' => $settings['storage_mb'] * 1048576, 'outgoing_limit' => $settings['bandwidth_mb'] * 1048576,
            'platforms' => $health, 'issues' => $issues,
            'jobs' => $jobs->map(fn ($job) => [
                'platform' => $job->platform, 'status' => $job->status, 'processed' => $job->processed, 'total' => count($job->positions),
                'transfer' => $job->transfer, 'reason' => $job->error['code'] ?? null, 'retries' => $job->retries,
                'time' => $job->updated_at->toISOString(),
                'retry' => $job->status === 'failed' && $job->retries < 3 && $sources->contains($job->resolution_id)
                    && ! $settings['maintenance'] && ! in_array($job->platform, $settings['disabled'], true) ? $job->id : null,
            ]),
        ]);
    }

    public function retry(string $id, RetryDownload $retry)
    {
        try {
            $retry->run(Download::findOrFail($id));

            return response()->json(['message' => 'Download sent to the queue.'], 202);
        } catch (MediaError $error) {
            return response()->json(['message' => $error->getMessage()], $error->status);
        }
    }

    public function cleanup()
    {
        $code = Artisan::call('media:prune');

        return response()->json(['message' => trim(Artisan::output())],$code ? 500 : 200);
    }
}
