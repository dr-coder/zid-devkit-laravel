<?php

namespace ZidDevKit\Laravel\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** A failure the package recorded (see Zid::recordError). Pruned by `model:prune` after zid.keep_errors_days. */
class ZidError extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['kind', 'store_id', 'status', 'endpoint', 'message'];

    protected function casts(): array
    {
        return ['store_id' => 'integer', 'status' => 'integer', 'created_at' => 'datetime'];
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays((int) config('zid.keep_errors_days', 30)));
    }
}
