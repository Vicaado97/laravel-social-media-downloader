<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\Platforms;
use App\Media\ProviderHttp;
use App\Media\Source;
use App\Models\User;

final class NativeMedia
{
    public function __construct(private ProviderHttp $http, private Platforms $platforms) {}

    public function resolve(User $client, Source $source): array
    {
        if ($source->provider === 'graph_photo') {
            if (! $this->platforms->graph($client)) {
                throw new MediaError('PROVIDER_NOT_CONFIGURED', 'Facebook photos require an authorized Graph client.', 503);
            }
            $data = $this->http->json('https://graph.facebook.com/'.config('media.facebook_version').'/'.$source->objectId.'?fields=images',
                headers: ['Authorization' => 'Bearer '.config('media.facebook_token')]);
            $largest = collect($data['images'] ?? [])->filter(fn ($v) => is_array($v) && isset($v['source']))
                ->sortByDesc(fn ($v) => (int) ($v['width'] ?? 0) * (int) ($v['height'] ?? 0))->first();

            return [$this->item($source, 'image', $largest['source'] ?? null)];
        }
        if ($source->provider === 'mastodon') {
            $data = $this->http->json('https://mastodon.social/api/v1/statuses/'.$source->objectId);
            if (($data['visibility'] ?? null) !== 'public' || ($data['sensitive'] ?? true)) {
                throw new MediaError('POST_UNAVAILABLE', 'Only unrestricted public Mastodon posts are supported.');
            }
            $items = [];
            foreach ($data['media_attachments'] ?? [] as $media) {
                $type = $media['type'] ?? '';
                if (in_array($type, ['image', 'video', 'gifv'], true)) {
                    $items[] = $this->item($source, $type === 'gifv' ? 'video' : $type, $media['url'] ?? null);
                }
            }

            return $items;
        }
        $type = match (strtolower(pathinfo(parse_url($source->url, PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'mp4','webm' => 'video','gif' => 'gif',default => 'image',
        };

        return [$this->item($source, $type, $source->url)];
    }

    private function item(Source $source, string $type, mixed $url): array
    {
        return ['type' => $type, 'url' => $this->validate($source->provider, $url), 'watermark' => 'unknown'];
    }

    public function validate(string $provider, mixed $url): string
    {
        if (! is_string($url) || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw MediaError::invalid();
        }
        $ok = match ($provider) {
            'direct' => $this->platforms->parse($url)->provider === 'direct',
            'mastodon' => preg_match('~^https://(?:files\.mastodon\.social|mastodon\.social)/(?:media_attachments|system/media_attachments)/~D', $url),
            'graph_photo' => preg_match('~^https://(?:[a-z0-9-]+\.)+fbcdn\.net/~iD', $url),
            default => false,
        };
        if (! $ok) {
            throw MediaError::invalid();
        }

        return $url;
    }
}
