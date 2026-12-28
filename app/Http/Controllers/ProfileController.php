<?php

namespace App\Http\Controllers;

use App\Media\Activity;
use App\Media\MediaError;
use App\Media\ProfileFeed;
use App\Media\VideoQuality;
use App\Models\Download;
use App\Models\ProfileExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class ProfileController
{
    public function store(Request $request)
    {
        $in = $request->validate(['url' => 'required|string|max:2048', 'rights_confirmed' => 'required|accepted',
            'format' => 'sometimes|string|in:zip,files', 'selection' => 'required|in:photos,videos,both', 'quality' => 'sometimes|string|in:'.implode(',', VideoQuality::OPTIONS),
            'watermark' => 'sometimes|in:prefer_clean,source,clean_only']);
        $source = ProfileFeed::parse($in['url']);
        if (! $source) {
            throw new MediaError('INVALID_PROFILE', 'Paste an Instagram or TikTok profile link.');
        }
        $export = ProfileExport::begin($request->user(), $source, $in['selection'], $in['quality'] ?? 'max', $in['watermark'] ?? 'prefer_clean', format: $in['format'] ?? 'zip');

        return response()->json(['data' => ['id' => $export->id, 'status' => 'scanning', 'platform' => $export->platform, 'format' => $export->format]], 202)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $id)
    {
        $export = ProfileExport::where('user_id', $request->user()->id)->findOrFail($id);
        if ($export->expires_at->isPast()) {
            throw new MediaError('EXPORT_EXPIRED', 'This profile export expired.', 410);
        }
        $parts = Download::where('profile_id', $id)->where('user_id', $request->user()->id)->orderBy('part')->get();
        $ready = 0;
        $missingFiles = 0;
        $pending = $export->status === 'scanning';
        $files = [];
        foreach ($parts as $job) {
            $state = $job->expires_at->isPast() ? 'expired' : $job->status;
            if ($state === 'completed') {
                $ready++;
                $missingFiles += max(0, count($job->positions) - $job->processed);
            }
            if (in_array($state, ['queued', 'processing'], true)) {
                $pending = true;
            }
            $files[] = ['part' => $job->part, 'status' => $state, 'processed' => (int) $job->processed, 'total' => count($job->positions),
                'items' => $state === 'completed' ? $job->processed : count($job->positions), 'filename' => $job->filename,
                'bytes' => $job->bytes, ...$job->links(), 'error' => $job->error];
        }
        $partial = $missingFiles || $export->note || $export->skipped || $ready < $parts->count();
        $status = $pending ? 'processing' : (! $ready ? 'failed' : ($partial ? 'partial' : 'completed'));

        return response()->json(['data' => ['id' => $id, 'status' => $status, 'platform' => $export->platform, 'format' => $export->format, 'scanning' => $export->status === 'scanning', 'pages' => $export->pages,
            'skipped_posts' => $export->skipped, 'skipped_files' => $missingFiles, 'note' => $export->note, 'parts' => $files, 'expires_at' => $export->expires_at->toISOString()]])
            ->header('Cache-Control', 'private, no-store')->header('Retry-After', '3');
    }

    public function destroy(Request $request, string $id)
    {
        $export = ProfileExport::where('user_id', $request->user()->id)->findOrFail($id);
        $export->delete();
        foreach (Download::where('user_id', $request->user()->id)->where('profile_id', $id)->get() as $job) {
            if (in_array($job->status, ['queued', 'processing'], true)) {
                Activity::change($job->id, ['status' => 'cancelled']);
            }
            $job->delete();
            Storage::disk('local')->deleteDirectory($job->directory());
        }

        return response()->noContent();
    }
}
