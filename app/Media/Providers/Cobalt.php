<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\ProviderHttp;
use App\Media\Source;

final class Cobalt
{
    public function __construct(private ProviderHttp $http) {}

    private function origin(): string
    {
        $base = (string) config('media.cobalt_url');
        if (! preg_match('~^(?:https://[a-zA-Z0-9.-]+|http://(?:127\.0\.0\.1|localhost|cobalt))(?::\d{1,5})?$~D', $base)) {
            throw new MediaError('PROVIDER_NOT_CONFIGURED', 'Configure the Cobalt service origin.', 503);
        }

        return $base;
    }

    public function check(): array
    {
        $response = $this->http->json($this->origin().'/');
        if (! isset($response['cobalt']['version'])) {
            throw MediaError::invalid();
        }

        return $response['cobalt'];
    }

    public function resolve(Source $source, string $quality): array
    {
        if ($source->platform === 'youtube' && ! config('media.youtube')) {
            throw new MediaError('PLATFORM_DISABLED', 'YouTube processing is disabled for this deployment.', 403);
        }
        $key = config('media.cobalt_key');
        $data = $this->http->json($this->origin().'/', [
            'url' => $source->url, 'downloadMode' => 'auto', 'videoQuality' => $quality,
            'alwaysProxy' => true, 'localProcessing' => 'disabled',
        ], $key ? ['Authorization' => 'Api-Key '.$key] : []);

        // With alwaysProxy, Cobalt should only return same-origin tunnels. Never follow an external redirect.
        $items = match ($data['status'] ?? null) {
            'tunnel' => [['url' => $data['url'] ?? '', 'type' => $this->kind($data['filename'] ?? '')]],
            'picker' => $data['picker'] ?? [],
            default => throw MediaError::invalid(),
        };
        if (! is_array($items) || ! array_is_list($items)) {
            throw MediaError::invalid();
        }
        $result = [];
        foreach ($items as $item) {
            $type = match ($item['type'] ?? null) {
                'photo','image' => 'image','gif' => 'gif','video' => 'video',default => throw MediaError::invalid(),
            };
            $result[] = ['type' => $type, 'url' => $this->tunnel($item['url'] ?? null), 'watermark' => 'unknown'];
        }

        return $result;
    }

    public function tunnel(mixed $url): string
    {
        if (! is_string($url) || ! str_starts_with($url, $this->origin().'/tunnel?') || strlen($url) > 4096
            || ! preg_match('/^[A-Za-z0-9_=&%-]+$/D', substr($url, strpos($url, '?') + 1))) {
            throw MediaError::invalid();
        }

        return $url;
    }

    private function kind(mixed $name): string
    {
        return match (strtolower(pathinfo(is_string($name) ? $name : '', PATHINFO_EXTENSION))) {
            'jpg','jpeg','png','webp','avif' => 'image','gif' => 'gif',
            'mp4','m4v','mov','webm','mkv' => 'video',default => throw MediaError::invalid(),
        };
    }
}
