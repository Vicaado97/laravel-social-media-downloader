<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use App\Media\ProviderHttp;
use App\Media\Source;

final class Cobalt
{
    public function __construct(private ProviderHttp $http) {}

    public static function configured(): bool
    {
        return (bool) preg_match('~^https?://(?:127\.0\.0\.1|localhost|cobalt)(?::[0-9]{1,5})?$~D', (string) config('media.cobalt_url'));
    }

    private function origin(): string
    {
        $base = (string) config('media.cobalt_url');
        if (! self::configured()) {
            throw new MediaError('PROVIDER_NOT_CONFIGURED', 'This link needs the local Cobalt container.', 503);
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
        $data = $this->http->json($this->origin().'/', [
            'url' => $source->url, 'downloadMode' => 'auto', 'videoQuality' => $quality,
            'alwaysProxy' => true, 'localProcessing' => 'disabled',
        ]);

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
