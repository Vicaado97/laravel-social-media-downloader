<?php

namespace App\Media;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

final class ProviderHttp
{
    private function client(int $limit, int $timeout): PendingRequest
    {
        return Http::connectTimeout(6)->timeout($timeout)->withoutRedirecting()
            ->withUserAgent('SocialMediaDownloader/1.0 (+https://github.com/Vicaado97/laravel-social-media-downloader)')
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions(['decode_content' => false, 'progress' => static function ($total, $received) use ($limit): void {
                if (max($total, $received) > $limit) {
                    throw MediaError::tooLarge();
                }
            }]);
    }

    /** Read a bounded public page, never follow redirects to login pages or other hosts. */
    public function page(string $url, int $seconds = 12): string
    {
        $limit = 6291456;
        try {
            $response = $this->client($limit, $seconds)->accept('text/html')->get($url);
        } catch (Throwable) {
            throw MediaError::unavailable();
        }
        if ($response->status() === 429) {
            throw new MediaError('PROVIDER_BUSY', 'The social network is limiting requests. Try later.', 503);
        }
        if (! $response->ok() || ! $response->body() || strlen($response->body()) > $limit) {
            throw new MediaError('PAGE_UNAVAILABLE', 'The network did not return a public page.');
        }

        return $response->body();
    }

    public function json(string $url, ?array $body = null, int $limit = 2097152): array
    {
        $http = $this->client($limit, 25)->acceptJson();
        try {
            $response = $body === null ? $http->get($url) : $http->post($url, $body);
            $data = $response->json();
        } catch (Throwable) {
            throw MediaError::unavailable();
        }
        if ($response->status() === 429) {
            throw new MediaError('PROVIDER_BUSY', 'Source rate limit reached. Try later.', 503);
        }
        if ($response->unauthorized() || $response->forbidden()) {
            throw new MediaError('PROVIDER_ACCESS_DENIED', 'The provider denied access.', 502);
        }
        if ($response->serverError() || $response->redirect()) {
            throw MediaError::unavailable();
        }
        if (! $response->ok() || isset($data['error']) || ($data['success'] ?? true) === false || ($data['status'] ?? '') === 'error') {
            throw new MediaError('POST_UNAVAILABLE', 'The post is missing, restricted or unavailable from this provider.');
        }
        if (! is_array($data)) {
            throw MediaError::invalid();
        }

        return $data;
    }

    public function save(string $url, string $path, int $limit, int $seconds): void
    {
        if ($limit <= 0) {
            throw MediaError::tooLarge();
        }
        try {
            $response = $this->client($limit, $seconds)->sink($path)->get($url);
        } catch (MediaError $e) {
            throw $e;
        } catch (Throwable) {
            throw MediaError::unavailable();
        }
        clearstatcache(true, $path);
        if (! is_file($path) || ! $response->ok()) {
            throw new MediaError('SOURCE_EXPIRED', 'The media is no longer accessible. Resolve the post again.', 410);
        }
        $bytes = filesize($path);
        if ($bytes > $limit) {
            throw MediaError::tooLarge();
        }
        $length = $response->header('Content-Length');
        if (! $bytes || (is_numeric($length) && (int) $length !== $bytes)) {
            throw MediaError::invalid();
        }
    }
}
