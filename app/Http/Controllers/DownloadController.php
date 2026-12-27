<?php

namespace App\Http\Controllers;

use App\Jobs\PrepareDownload;
use App\Media\MediaError;
use App\Models\Download;
use App\Models\Resolution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class DownloadController
{
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'resolution_id' => ['required', 'uuid'],
            'positions' => ['sometimes', 'array', 'list', 'min:1', 'max:'.config('media.max_items')],
            'positions.*' => ['integer', 'distinct', 'min:1'],
            'format' => ['sometimes', 'in:file,zip'],
        ]);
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
            if ($source->expires_at->isPast()) {
                throw new MediaError('RESOLUTION_EXPIRED', 'Resolve the post again.', 410);
            }
            if (max($positions) > count($source->items) || ($format === 'file' && count($positions) !== 1)) {
                throw new MediaError('INVALID_SELECTION', 'Choose valid positions and use ZIP for multiple items.');
            }
            $identity = ['user_id' => $owner, 'idempotency_key' => $key];
            $attributes = [
                'resolution_id' => $source->id, 'platform' => $source->platform, 'format' => $format,
                'positions' => $positions, 'status' => 'queued', 'expires_at' => now()->addMinutes(15),
            ];
            $download = $key ? Download::firstOrCreate($identity, $attributes) : Download::create($identity + $attributes);
            if ($download->wasRecentlyCreated) {
                try {
                    PrepareDownload::dispatch($download->id);
                } catch (Throwable) {
                    $download->delete();
                    throw new MediaError('QUEUE_UNAVAILABLE', 'The download queue is unavailable.', 503);
                }

                return $this->result($download->refresh(), 202);
            }
            $previous = $download;
        }
        if ($previous->resolution_id !== $input['resolution_id'] || $previous->positions !== $positions || $previous->format !== $format) {
            throw new MediaError('IDEMPOTENCY_CONFLICT', 'This key was used for a different selection.', 409);
        }

        return $this->result($previous);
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
        $url = null;
        if ($download->status === 'completed') {
            $url = URL::temporarySignedRoute('media.file', min(now()->addMinutes(5), $download->expires_at), ['id' => $download->id], absolute: false);
        }
        $response = response()->json(['data' => [
            'id' => $download->id, 'platform' => $download->platform, 'status' => $download->status, 'format' => $download->format,
            'processed' => (int) $download->processed, 'total' => count($download->positions), 'filename' => $download->filename,
            'bytes' => $download->bytes, 'expires_at' => $download->expires_at->toISOString(), 'file_url' => $url, 'error' => $download->error,
        ]], $status)->header('Cache-Control', 'private, no-store');
        if (in_array($download->status, ['queued', 'processing'], true)) {
            $response->header('Retry-After', '2');
        }

        return $response;
    }

    public function destroy(Request $request, string $id): Response
    {
        $download = Download::where('user_id', $request->user()->id)->findOrFail($id);
        $download->delete();
        Storage::disk('local')->deleteDirectory($download->directory());

        return response()->noContent();
    }

    public function file(string $id): BinaryFileResponse
    {
        $download = Download::where('status', 'completed')->findOrFail($id);
        if ($download->expires_at->isPast()) {
            throw new MediaError('DOWNLOAD_EXPIRED', 'The download has expired.', 410);
        }
        $path = Storage::disk('local')->path($download->directory().'/'.$download->filename);
        abort_unless(is_file($path), 404);
        $file = response()->download($path, $download->filename, [
            'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
        ]);
        $file->headers->set('Cache-Control', 'private, no-store');

        return $file;
    }
}
