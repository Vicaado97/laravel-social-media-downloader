<?php

namespace App\Media\Providers;

use App\Media\MediaError;
use DOMDocument;
use DOMXPath;

/** Only read HTML and JSON. Never execute scripts or load subresources. */
final class PublicPage
{
    public static function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        if (! @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw MediaError::invalid();
        }

        return new DOMXPath($dom);
    }

    public static function tiktok(string $html, string $section): array
    {
        $json = self::xpath($html)->evaluate('string(//script[@id="__UNIVERSAL_DATA_FOR_REHYDRATION__"])');
        $entry = json_decode($json, true, 64, JSON_BIGINT_AS_STRING)['__DEFAULT_SCOPE__'][$section] ?? null;
        if (! is_array($entry) || ! empty($entry['statusCode'])) {
            throw new MediaError('PAGE_UNAVAILABLE', 'TikTok did not publish this page.');
        }

        return $entry;
    }

    public static function instagram(string $html): array
    {
        // Instagram embeds put a JSON string inside a larger script. Walk the
        // string boundary without evaluating JavaScript or matching captions.
        if (! preg_match('/"contextJSON"\s*:\s*(?=")/', $html, $match, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $start = $match[0][1] + strlen($match[0][0]);
        $i = $start + 1;
        while (($end = strpos($html, '"', $i)) !== false) {
            $slashes = 0;
            for ($n = $end - 1; $n > $start && $html[$n] === '\\'; $n--) {
                $slashes++;
            }
            if ($slashes % 2 === 0) {
                $value = json_decode(substr($html, $start, $end - $start + 1), true);
                $data = is_string($value) ? json_decode($value, true, 64, JSON_BIGINT_AS_STRING) : null;

                return is_array($data) ? $data : [];
            }
            $i = $end + 1;
        }

        return [];
    }
}
