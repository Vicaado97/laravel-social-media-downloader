<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Resolution extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'platform', 'provider', 'items', 'expires_at'];

    protected $hidden = ['items', 'user_id'];

    protected $casts = ['items' => 'encrypted:array', 'expires_at' => 'datetime'];
}
