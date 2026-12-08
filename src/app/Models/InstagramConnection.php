<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstagramConnection extends Model
{
    protected $guarded = [];

    protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'expires_at' => 'datetime',
            'paused_at' => 'datetime',
            'rate_limited_until' => 'datetime',
        ];
    }
}
