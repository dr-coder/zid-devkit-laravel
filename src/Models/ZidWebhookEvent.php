<?php

namespace ZidDevKit\Laravel\Models;

use Illuminate\Database\Eloquent\Model;

class ZidWebhookEvent extends Model
{
    protected $fillable = ['dedupe_key', 'source', 'event', 'store_id', 'payload', 'status', 'error', 'processed_at'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
