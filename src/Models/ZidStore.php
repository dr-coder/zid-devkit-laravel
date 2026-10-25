<?php

namespace ZidDevKit\Laravel\Models;

use ZidDevKit\Laravel\ZidClient;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ZidStore extends Model
{
    protected $fillable = [
        'store_id', 'store_uuid', 'name', 'url', 'email', 'language',
        'authorization_token', 'manager_token', 'refresh_token', 'expires_at', 'refreshed_at',
        'embedded_token', 'webhook_username', 'webhook_password', 'webhook_password_previous', 'webhook_password_previous_until',
        'status', 'plan_name', 'subscription_status', 'subscription_ends_at',
        'installed_at', 'uninstalled_at',
    ];

    protected $hidden = ['authorization_token', 'manager_token', 'refresh_token', 'webhook_password', 'webhook_password_previous', 'embedded_token'];

    /** Fields that may leave the package (data export, owner console): never tokens or webhook credentials. */
    public const PUBLIC_FIELDS = ['store_id', 'store_uuid', 'name', 'url', 'email', 'language', 'status', 'subscription_status', 'plan_name',
        'subscription_ends_at', 'installed_at', 'uninstalled_at', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'authorization_token' => 'encrypted',
            'manager_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'webhook_password' => 'encrypted',
            'webhook_password_previous' => 'encrypted',
            'webhook_password_previous_until' => 'datetime',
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

    public const SECRET_COLUMNS = ['authorization_token', 'manager_token', 'refresh_token', 'webhook_password', 'webhook_password_previous'];

    /** The current webhook password, or the previous one while its rotation grace period lasts (constant-time). */
    public function webhookPasswordMatches(string $given): bool
    {
        $read = function (string $k): ?string {
            try {
                return $this->getAttribute($k);
            } catch (DecryptException) {
                return null;   // encrypted with an APP_KEY we no longer have
            }
        };
        if ($given !== '' && hash_equals((string) $read('webhook_password'), $given)) {
            return true;
        }

        return $given !== '' && $this->webhook_password_previous_until?->isFuture()
            && ($prev = $read('webhook_password_previous')) !== null && hash_equals($prev, $given);
    }

    /**
     * Secrets encrypted with an APP_KEY that is gone can be neither read nor re-saved (Eloquent decrypts the original value to
     * compare). Set them to NULL, in the database and on this model. Returns the cleared columns.
     */
    public function clearUnreadableSecrets(): array
    {
        $cleared = [];
        foreach (self::SECRET_COLUMNS as $k) {
            if (($this->getAttributes()[$k] ?? null) === null) {
                continue;
            }
            try {
                $this->getAttribute($k);
            } catch (DecryptException) {
                $cleared[] = $k;
            }
        }
        if ($cleared) {
            $nulls = array_fill_keys($cleared, null);
            if ($this->exists) {
                static::query()->whereKey($this->getKey())->update($nulls);
            }
            $this->setRawAttributes(array_merge($this->getAttributes(), $nulls), true);
        }

        return $cleared;
    }

    /** @return array<string, mixed> */
    public function publicFields(): array
    {
        $out = [];
        foreach (self::PUBLIC_FIELDS as $k) {
            $v = $this->getAttribute($k);
            $out[$k] = $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : $v;
        }

        return $out;
    }

    /** Gate paid features on this. Free plans and trials report as active too. */
    public function hasActiveSubscription(): bool
    {
        return $this->isActive() && in_array($this->subscription_status, [null, 'active', 'warning'], true);
    }
}
