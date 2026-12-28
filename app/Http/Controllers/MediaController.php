<?php

namespace App\Http\Controllers;

use App\Media\Platforms;
use App\Media\Resolver;
use App\Models\ServiceSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MediaController
{
    public function platforms(Platforms $platforms): JsonResponse
    {
        $policy = ServiceSetting::settings();
        $rows = $platforms->listing();
        foreach ($rows as &$row) {
            if ($policy['maintenance'] || in_array($row['id'], $policy['disabled'], true)) {
                $row['routes'] = array_map(fn () => false, $row['routes']);
            }
        }

        return response()->json(['data' => $rows,
            'limits' => ['max_bytes' => ServiceSetting::maxBytes($policy), 'max_items' => $policy['max_items']]])->header('Cache-Control', 'private, no-store');
    }

    public function resolve(Request $request, Resolver $resolver): JsonResponse
    {
        $input = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'rights_confirmed' => ['required', 'accepted'],
            'quality' => ['sometimes', 'string', 'in:max,2160,1440,1080,720,480,360'],
            'watermark' => ['sometimes', 'in:prefer_clean,clean_only,source'],
        ]);
        $result = $resolver->resolve($request->user(), $input['url'], $input['quality'] ?? 'max', $input['watermark'] ?? 'prefer_clean');
        $items = [];
        foreach ($result->items as $i => $entry) {
            $items[] = ['position' => $i + 1, 'type' => $entry['type'], 'watermark' => $entry['watermark']];
        }

        return response()->json(['data' => ['id' => $result->id, 'platform' => $result->platform,
            'provider' => $result->provider, 'expires_at' => $result->expires_at->toISOString(), 'items' => $items]], 201)
            ->header('Cache-Control', 'private, no-store');
    }
}
