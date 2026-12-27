<?php

namespace App\Media;

use RuntimeException;

final class MediaError extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function details(): array
    {
        return ['code' => $this->reason, 'message' => $this->getMessage()];
    }

    public static function unavailable(): self
    {
        return new self('PROVIDER_UNAVAILABLE', 'The media provider is unavailable. Please try again later.', 503);
    }

    public static function invalid(): self
    {
        return new self('INVALID_MEDIA', 'The source did not return a supported photo or video.', 502);
    }

    public static function tooLarge(): self
    {
        return new self('SIZE_LIMIT_EXCEEDED', 'The selection exceeds the download size limit.', 413);
    }
}
