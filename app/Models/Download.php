<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

class Download extends Model
{
    use HasUuids;

    protected $fillable = ['profile_id', 'part', 'telegram_member_id', 'quality', 'user_id', 'resolution_id', 'platform', 'format', 'positions',
        'status', 'processed', 'idempotency_key', 'expires_at', 'filename', 'files', 'bytes', 'error'];

    protected $casts = ['positions' => 'array', 'files' => 'array', 'error' => 'array', 'expires_at' => 'datetime', 'transfer' => 'array'];

    public function signedUrl(?int $position = null): string
    {
        $params = ['id' => $this->id];
        if ($position !== null) {
            $params['item'] = $position;
        }

        return URL::temporarySignedRoute('media.file', min(now()->addMinutes(5), $this->expires_at), $params, absolute: false);
    }

    public function links(): array
    {
        if ($this->status !== 'completed' || $this->expires_at->isPast()) {
            return ['file_url' => null, 'files' => []];
        }
        if (in_array($this->format, ['files', 'album'], true)) {
            return ['file_url' => null, 'files' => array_map(fn ($file) => $file + [
                'file_url' => $this->signedUrl($file['position']),
            ], $this->files ?? [])];
        }

        return ['file_url' => $this->signedUrl(), 'files' => []];
    }

    public function directory(): string
    {
        return 'downloads/'.$this->id;
    }
}
