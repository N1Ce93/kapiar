<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstagramAccount extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'consecutive_failures' => 'integer',
            'initialized_at' => 'datetime',
            'last_media_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'last_backfilled_at' => 'datetime',
            'last_queued_at' => 'datetime',
            'next_check_at' => 'datetime',
            'check_pending_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_error_at' => 'datetime',
            'paused_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function posts(): HasMany
    {
        return $this->hasMany(InstagramPost::class);
    }
}
