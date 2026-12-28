<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Download extends Model
{
    use HasUuids;

    protected $fillable = ['profile_id', 'part', 'telegram_member_id', 'quality', 'user_id', 'resolution_id', 'platform', 'format', 'positions',
        'status', 'processed', 'idempotency_key', 'expires_at', 'filename', 'bytes', 'error'];

    protected $casts = ['positions' => 'array', 'error' => 'array', 'expires_at' => 'datetime'];

    public function directory(): string
    {
        return 'downloads/'.$this->id;
    }
}
