<?php

// Run from the repository root after composer install, with MEDIA_TOKEN in the environment.
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

require dirname(__DIR__).'/vendor/autoload.php';

$origin = rtrim((string) (getenv('MEDIA_ORIGIN') ?: 'http://127.0.0.1:8000'), '/');
$token = getenv('MEDIA_TOKEN');
if (! $token || ! preg_match('~^(?:https://[a-zA-Z0-9.-]+|http://(?:127\.0\.0\.1|localhost))(?::\d+)?$~D', $origin)) {
    fwrite(STDERR, "Set MEDIA_TOKEN and a trusted HTTPS or local MEDIA_ORIGIN.\n");
    exit(1);
}

$client = new Client(['base_uri' => $origin, 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 130]);
$api = function (string $method, string $path, ?array $body = null) use ($client, $token) {
    $options = ['headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token]];
    if ($body !== null) {
        $options['json'] = $body;
    }
    $r = $client->request($method, '/api/v1'.$path, $options);
    $result = json_decode((string) $r->getBody(), true);
    if ($r->getStatusCode() >= 300) {
        throw new RuntimeException($r->getStatusCode().' '.($result['error']['code'] ?? 'REQUEST_FAILED'));
    }

    return $result['data'] ?? [];
};

$job = null;
$failed = false;
try {
    $url = $argv[1] ?? 'https://upload.wikimedia.org/wikipedia/commons/a/a9/Example.jpg';
    if (isset($argv[1]) && ! in_array('--authorized', $argv, true)) {
        throw new RuntimeException('Pass --authorized only for content you have permission to download.');
    }
    $source = $api('POST', '/resolve', ['url' => $url, 'rights_confirmed' => true, 'watermark' => in_array('--clean-only', $argv, true) ? 'clean_only' : 'prefer_clean']);
    echo $source['platform'].' via '.$source['provider'].' • '.count($source['items'])." item(s)\n";
    $job = $api('POST', '/downloads', ['resolution_id' => $source['id']]);
    $deadline = time() + 250;
    while (in_array($job['status'], ['queued', 'processing'], true)) {
        if (time() > $deadline) {
            throw new RuntimeException('Job timed out. Check the queue worker.');
        }
        sleep(2);
        $job = $api('GET', '/downloads/'.$job['id']);
    }
    if ($job['status'] !== 'completed') {
        throw new RuntimeException($job['error']['code'] ?? 'JOB_FAILED');
    }
    if (! str_starts_with($job['file_url'], '/api/v1/downloads/'.$job['id'].'/file?')) {
        throw new RuntimeException('Unexpected file URL.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'media-');
    $file = $client->get($job['file_url'], ['sink' => $tmp]);
    clearstatcache(true, $tmp);
    if ($file->getStatusCode() !== 200 || filesize($tmp) !== (int) $job['bytes'] || ! $job['bytes']) {
        throw new RuntimeException('Incomplete file.');
    }
    echo $job['filename'].' • '.filesize($tmp)." bytes\n";
    if ($job['format'] === 'zip') {
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::CHECKCONS) !== true || $zip->numFiles !== count($source['items'])) {
            throw new RuntimeException('Invalid archive.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $stream = $zip->getStreamIndex($i);
            $crc = hash_init('crc32b');
            $read = hash_update_stream($crc, $stream);
            fclose($stream);
            if (! $read || $read !== $stat['size'] || hash_final($crc) !== sprintf('%08x', $stat['crc'])) {
                throw new RuntimeException('Damaged ZIP entry.');
            }
            echo '  '.$stat['name']."\n";
        }
        $zip->close();
    }
    echo "Download verified.\n";
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, ($e instanceof RuntimeException && ! $e instanceof GuzzleException ? $e->getMessage() : 'Check the API connection and local tools.')."\n");
} finally {
    if (isset($tmp) && is_file($tmp)) {
        unlink($tmp);
    }
    if ($job) {
        try {
            $api('DELETE', '/downloads/'.$job['id']);
        } catch (Throwable) {
            fwrite(STDERR, "Temporary export will expire automatically.\n");
            $failed = true;
        }
    }
}
exit($failed ? 1 : 0);
