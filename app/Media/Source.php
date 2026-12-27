<?php

namespace App\Media;

final readonly class Source
{
    public function __construct(public string $platform, public string $url, public string $provider, public ?string $objectId = null) {}

    public function key(): string
    {
        return hash('sha256', $this->url);
    }
}
