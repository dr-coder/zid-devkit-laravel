<?php

namespace ZidDevKit\Laravel\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class ZidWebhookEvent extends Model
{
    use MassPrunable;

    protected $fillable = ['dedupe_key', 'source', 'event', 'store_id', 'payload', 'status', 'error', 'processed_at'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    /** `php artisan model:prune` (scheduled daily by the package): handled events older than zid.keep_events_days. */
    public function prunable(): Builder
    {
        return static::whereIn('status', ['processed', 'ignored'])
            ->where('created_at', '<', now()->subDays((int) config('zid.keep_events_days', 30)));
    }
}
