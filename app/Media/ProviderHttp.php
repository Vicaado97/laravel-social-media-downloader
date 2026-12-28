<?php

namespace App\Media;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

final class ProviderHttp
{
    private function client(int $limit, int $timeout, ?callable $progress = null): PendingRequest
    {
        return Http::connectTimeout(6)->timeout($timeout)->withoutRedirecting()
            ->withUserAgent('SocialMediaDownloader/1.0 (+https://github.com/Vicaado97/laravel-social-media-downloader)')
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions(['decode_content' => false, 'progress' => static function ($total, $received) use ($limit, $progress): void {
                if (max($total, $received) > $limit) {
                    throw MediaError::tooLarge();
                }
                if ($progress && $received > 0) {
                    $progress((int) $received, (int) $total);
                }
            }]);
    }

    /** Read a bounded public page, never follow redirects to login pages or other hosts. */
    public function page(string $url, int $seconds = 12, ?string $spotlight = null): string
    {
        $limit = 6291456;
        try {
            $response = $this->client($limit, $seconds)->accept('text/html')->get($url);
        } catch (Throwable) {
            throw MediaError::unavailable();
        }
        if ($spotlight && $response->redirect()) {
            $location = $response->header('Location');
            if (preg_match('~^(?:https://www\.snapchat\.com)?(/@[\w.-]+/spotlight/'.preg_quote($spotlight, '~').')/?$~D', $location ?? '', $m)) {
                return $this->page('https://www.snapchat.com'.$m[1], $seconds);
            }
        }
        if ($response->status() === 429) {
            throw new MediaError('PROVIDER_BUSY', 'The social network is limiting requests. Try later.', 503);
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new MediaError('PROVIDER_ACCESS_DENIED', 'The platform declined this page request.', 502);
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

    public function save(string $url, string $path, int $limit, int $seconds, ?callable $progress = null): void
    {
        if ($limit <= 0) {
            throw MediaError::tooLarge();
        }
        $deadline = microtime(true) + $seconds;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt) {
                if (is_file($path)) {
                    unlink($path);
                }
                usleep(200000 * $attempt);
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw MediaError::unavailable();
            }
            try {
                $response = $this->client($limit, (int) ceil($left), $progress)->sink($path)->get($url);
            } catch (MediaError $e) {
                throw $e;
            } catch (ConnectionException|TransferException $e) {
                if ($attempt < 2) {
                    continue;
                }
                throw MediaError::unavailable();
            } catch (Throwable) {
                throw MediaError::unavailable();
            }
            if (in_array($response->status(), [408, 500, 502, 503, 504], true)) {
                if ($attempt < 2) {
                    continue;
                }
                throw MediaError::unavailable();
            }
            if ($response->status() === 429) {
                throw new MediaError('PROVIDER_BUSY', 'The source is limiting downloads. Try later.', 503);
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
            if ($bytes && (! is_numeric($length) || (int) $length === $bytes)) {
                return;
            }
            if ($attempt === 2) {
                throw MediaError::invalid();
            }
        }
    }
}
