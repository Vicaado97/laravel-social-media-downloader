<?php

namespace App\Media;

use App\Models\Download;
use App\Models\ProfileExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class JobHistory
{
    public static function recent(User $user): array
    {
        $jobs = Download::where('user_id', $user->id)->whereNull('profile_id')->where('expires_at', '>', now())->latest()->limit(40)->get();
        $deliveries = Client::channel($user) === 'telegram'
            ? DB::table('media_activity')->whereIn('id', $jobs->modelKeys())->pluck('delivery', 'id')
            : collect();
        $rows = $jobs->map(function ($j) use ($deliveries) {
            $state = $j->status;
            if ($state === 'completed' && $deliveries->has($j->id)) {
                $state = match ($deliveries->get($j->id)) {
                    null => 'uploading','failed','blocked' => 'failed','partial' => 'partial',default => $state
                };
            }

            return self::row($j, 'downloads', $state);
        })->all();
        $exports = ProfileExport::where('user_id', $user->id)->where('expires_at', '>', now())->latest()->limit(40)->get();
        $parts = Download::where('user_id', $user->id)->whereIn('profile_id', $exports->modelKeys())->get(['id', 'profile_id', 'status', 'expires_at', 'error'])->groupBy('profile_id');
        if (Client::channel($user) === 'telegram') {
            $deliveries = DB::table('media_activity')->whereIn('id', Download::select('id')->where('user_id', $user->id)->whereIn('profile_id', $exports->modelKeys()))->pluck('delivery', 'id');
            foreach ($parts as $list) {
                foreach ($list as $part) {
                    if ($part->status !== 'completed' || ! $deliveries->has($part->id)) {
                        continue;
                    }
                    $delivery = $deliveries->get($part->id);
                    if ($delivery === null) {
                        $part->status = 'processing';
                    }
                    if (in_array($delivery, ['failed', 'blocked', 'partial'], true)) {
                        $part->error = ['code' => 'DELIVERY_ISSUE'];
                    }
                }
            }
        }
        foreach ($exports as $export) {
            $list = $parts->get($export->id, collect());
            $ready = $list->filter(fn ($j) => $j->status === 'completed' && $j->expires_at->isFuture());
            $pending = $export->status === 'scanning' || $list->contains(fn ($j) => in_array($j->status, ['queued', 'processing']) && $j->expires_at->isFuture());
            $partial = $export->note || $export->skipped || $list->count() !== $ready->count() || $ready->contains(fn ($j) => $j->error);
            $rows[] = self::row($export, 'profiles', $pending ? 'processing' : (! $ready->count() ? 'failed' : ($partial ? 'partial' : 'completed')));
        }

        return collect($rows)->sortByDesc('created_at')->take(40)->values()->all();
    }

    private static function row($model, string $kind, string $status): array
    {
        return ['kind' => $kind, 'id' => $model->id, 'platform' => $model->platform, 'format' => $model->format, 'status' => $status,
            'created_at' => $model->created_at->toISOString(), 'expires_at' => $model->expires_at->toISOString()];
    }

    public static function remove(Download $job): void
    {
        if (in_array($job->status, ['queued', 'processing'], true)) {
            Activity::change($job->id, ['status' => 'cancelled']);
        }
        $job->delete();
        Storage::disk('local')->deleteDirectory($job->directory());
    }

    public static function removeProfile(ProfileExport $profile): void
    {
        $profile->delete();
        foreach (Download::where('profile_id', $profile->id)->where('user_id',$profile->user_id)->get() as $job) {
            self::remove($job);
        }
    }
}
