<?php

namespace App\Http\Controllers;

use App\Media\JobHistory;
use App\Media\MediaError;
use App\Media\RetryDownload;
use App\Media\StartDownload;
use App\Media\VideoQuality;
use App\Models\Download;
use App\Models\Resolution;
use App\Telegram\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class DownloadController
{
    public function store(Request $request, StartDownload $start): JsonResponse
    {
        $input = $request->validate([
            'resolution_id' => ['required', 'uuid'],
            'positions' => ['sometimes', 'array', 'list', 'min:1', 'max:'.config('media.max_items')],
            'positions.*' => ['integer', 'distinct', 'min:1'],
            'format' => ['sometimes', 'in:file,files,zip'],
        ]);
        $quality = $request->validate(['quality' => ['sometimes', 'string', 'in:'.implode(',', VideoQuality::OPTIONS)]])['quality'] ?? 'max';
        $owner = $request->user()->id;
        $key = $request->header('Idempotency-Key');
        if ($key !== null && ! preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $key)) {
            throw ValidationException::withMessages(['Idempotency-Key' => ['Use 1–128 letters, digits, dots, colons, underscores or hyphens.']]);
        }
        $key = $key !== null ? hash('sha256', $key) : null;
        $source = Resolution::where('user_id', $owner)->find($input['resolution_id']);
        $previous = $key ? Download::where('user_id', $owner)->where('idempotency_key', $key)->first() : null;
        if (! $source && ! $previous) {
            abort(404);
        }
        $positions = array_map('intval', $input['positions'] ?? ($source ? range(1, count($source->items)) : $previous->positions));
        sort($positions);
        $format = $input['format'] ?? (count($positions) > 1 ? 'zip' : 'file');
        if (! $previous) {
            $download = $start->create($request->user(), $source, $positions, $format, $key, quality: $quality);
            if ($download->wasRecentlyCreated) {
                return $this->result($download->refresh(), 202);
            }
            $previous = $download;
        }
        if ($previous->quality !== $quality || $previous->resolution_id !== $input['resolution_id'] || $previous->positions !== $positions || $previous->format !== $format) {
            throw new MediaError('IDEMPOTENCY_CONFLICT', 'This key was used for a different selection.', 409);
        }

        return $this->result($previous);
    }

    public function retry(Request $request, string $id, RetryDownload $retry)
    {
        $job = Download::where('user_id', $request->user()->id)->findOrFail($id);

        return $this->result($retry->run($job), 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->result(Download::where('user_id', $request->user()->id)->findOrFail($id));
    }

    private function result(Download $download, int $status = 200): JsonResponse
    {
        if ($download->expires_at->isPast()) {
            throw new MediaError('DOWNLOAD_EXPIRED', 'The download has expired.', 410);
        }
        $response = response()->json(['data' => [
            'id' => $download->id, 'platform' => $download->platform, 'status' => $download->status, 'format' => $download->format,
            'transfer' => $download->transfer, 'processed' => (int) $download->processed, 'total' => count($download->positions), 'filename' => $download->filename,
            'bytes' => $download->bytes, 'expires_at' => $download->expires_at->toISOString(), ...$download->links(), 'error' => $download->error,
        ]], $status)->header('Cache-Control', 'private, no-store');
        if (in_array($download->status, ['queued', 'processing'], true)) {
            $response->header('Retry-After', '2');
        }

        return $response;
    }

    public function destroy(Request $request, string $id): Response
    {
        $download = Download::where('user_id', $request->user()->id)->findOrFail($id);
        JobHistory::remove($download);

        return response()->noContent();
    }

    public function file(Request $request, string $id): BinaryFileResponse
    {
        $download = Download::where('status', 'completed')->findOrFail($id);
        if ($download->expires_at->isPast()) {
            throw new MediaError('DOWNLOAD_EXPIRED', 'The download has expired.', 410);
        }
        Access::checkDownload($download, link: true);
        $filename = $download->filename;
        if (in_array($download->format, ['files', 'album'], true)) {
            $item = $request->query('item');
            abort_unless(is_string($item) && ctype_digit($item), 404);
            // Only serve a published manifest entry. Never turn user input into a path.
            $filename = collect($download->files)->firstWhere('position', '===', (int) $item)['filename'] ?? null;
        }
        abort_unless($filename, 404);
        $path = Storage::disk('local')->path($download->directory().'/'.$filename);
        abort_unless(is_file($path), 404);
        $file = response()->download($path, $filename, [
            'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
        ]);
        $file->headers->set('Cache-Control', 'private, no-store');

        return $file;
    }
}
