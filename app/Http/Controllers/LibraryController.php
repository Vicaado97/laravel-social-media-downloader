<?php

namespace App\Http\Controllers;

use App\Media\Client;
use App\Media\JobHistory;
use App\Media\MediaError;
use App\Media\Preview;
use App\Media\ProfileFeed;
use App\Media\Providers\SocialMedia;
use App\Models\ProfileSetting;
use App\Models\Resolution;
use App\Models\ServiceSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

final class LibraryController
{
    public function history(Request $request)
    {
        return response()->json(['data' => JobHistory::recent($request->user())])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, string $id, int $position, Preview $preview)
    {
        $source = Resolution::where('user_id', $request->user()->id)->findOrFail($id);
        $bytes = $preview->jpeg($source, $position);
        ServiceSetting::charge(strlen($bytes));

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function browse(Request $request, ProfileFeed $feed, SocialMedia $social)
    {
        $input = $request->validate(['url' => 'required|string|max:2048', 'rights_confirmed' => 'required|accepted',
            'selection' => 'required|in:photos,videos,both', 'watermark' => 'sometimes|in:prefer_clean,source,clean_only', 'next' => 'sometimes|uuid']);
        $source = ProfileFeed::parse($input['url']);
        if (! $source) {
            throw new MediaError('INVALID_PROFILE', 'Use a public TikTok or Instagram profile.');
        }
        $client = $request->user();
        $policy = ServiceSetting::check($source->platform);
        $channel = Client::channel($client);
        $mode = $input['watermark'] ?? 'prefer_clean';
        $prefix = 'profile:'.$client->id.':'.$source->key().':'.$input['selection'].':'.$mode.':';
        $cursor = null;
        $page = 1;
        $seen = [];
        $items = [];
        $more = false;
        $next = null;
        $skipped = 0;
        if (isset($input['next'])) {
            $state = Cache::get($prefix.$input['next']);
            if (! $state) {
                throw new MediaError('PAGE_EXPIRED', 'Open the profile again to refresh this page.', 410);
            }
            [$page,$cursor,$seen,$items,$more,$next] = Crypt::decrypt($state);
        }
        $settings = ProfileSetting::allowed($channel, cached: ! empty($items));
        if ($page > $settings->page_limit) {
            throw new MediaError('PAGE_LIMIT', 'The profile page limit was reached.');
        }
        if (! $items) {
            ProfileSetting::allowed($channel, true);
            [$posts,$next,$more] = $feed->page($source->platform, $source->objectId, $cursor);
            foreach ($posts as $post) {
                if (! is_array($post)) {
                    $skipped++;

                    continue;
                }
                $id = $post['pk'] ?? $post['id'] ?? $post['shortcode'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || $id === '' || strlen((string) $id) > 128) {
                    $skipped++;

                    continue;
                }
                if ($source->platform === 'instagram') {
                    $id = preg_replace('/^(\d+)_\d+$/', '$1', (string) $id);
                }
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                try {
                    $media = $social->items($post, $source->platform, $input['selection'], $mode, $source->objectId);
                    foreach ($media as $entry) {
                        $items[] = $entry + ['post' => count($seen)];
                    }
                } catch (MediaError) {
                    $skipped++;
                }
            }
        }
        $batch = array_splice($items, 0, $policy['max_items']);
        $token = null;
        $hasNext = $more && $next && $cursor !== $next && $page < $settings->page_limit;
        if ($items || $hasNext) {
            $token = (string) Str::uuid();
            Cache::put($prefix.$token, Crypt::encrypt([$items ? $page : $page + 1, $items ? $cursor : $next, $seen, $items, $more, $next]), 600);
        }
        $resolution = $batch ? Resolution::create(['platform' => $source->platform, 'provider' => 'public_page', 'user_id' => $client->id,
            'items' => $batch, 'expires_at' => now()->addMinutes(10)]) : null;
        $list = [];
        foreach ($batch as $i => $entry) {
            $list[] = ['post' => $entry['post'], 'position' => $i + 1, 'type' => $entry['type'], 'watermark' => $entry['watermark']];
        }

        return response()->json(['data' => ['id' => $resolution?->id, 'platform' => $source->platform, 'page' => $page, 'skipped' => $skipped,
            'items' => $list, 'next' => $token, 'limited' => $more && ! $token]], 200)->header('Cache-Control','private, no-store');
    }
}
