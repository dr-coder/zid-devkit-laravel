<?php

namespace ZidDevKit\Laravel\Models;

use ZidDevKit\Laravel\ZidClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ZidStore extends Model
{
    protected $fillable = [
        'store_id', 'store_uuid', 'name', 'url', 'email', 'language',
        'authorization_token', 'manager_token', 'refresh_token', 'expires_at', 'refreshed_at',
        'embedded_token', 'webhook_username', 'webhook_password',
        'status', 'plan_name', 'subscription_status', 'subscription_ends_at',
        'installed_at', 'uninstalled_at',
    ];

    protected $hidden = ['authorization_token', 'manager_token', 'refresh_token', 'webhook_password', 'embedded_token'];

    protected function casts(): array
    {
        return [
            'authorization_token' => 'encrypted',
            'manager_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'webhook_password' => 'encrypted',
            'expires_at' => 'datetime',
            'refreshed_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
            'installed_at' => 'datetime',
            'uninstalled_at' => 'datetime',
        ];
    }

    /** The only way to talk to the Zid API: always scoped to one store. */
    public function zid(): ZidClient
    {
        return new ZidClient($this);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', 'active');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Gate paid features on this. Free plans and trials report as active too. */
    public function hasActiveSubscription(): bool
    {
        return $this->isActive() && in_array($this->subscription_status, [null, 'active', 'warning'], true);
    }
}
