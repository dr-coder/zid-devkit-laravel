<?php

namespace ZidDevKit\Laravel\Jobs;

use ZidDevKit\Laravel\Models\ZidStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Idempotently subscribe a store to the events in config('zid.store_webhooks').
 * Safe to re-run (reinstall, scope change, URL rotation): lists existing webhooks and creates only what's missing.
 * Requires scopes third_webhook_read + third_webhook_write.
 */
class RegisterStoreWebhooks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @param  bool  $replace  our existing webhooks carry stale credentials: delete them (by original_id) and create them again */
    public function __construct(public int $zidStoreId, public bool $replace = false) {}

    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(): void
    {
        $store = ZidStore::active()->find($this->zidStoreId);
        if (! $store) {
            return;
        }

        // NOTE: route() in a queue worker builds the URL from APP_URL — it must be your public https domain.
        $existing = $store->zid()->get('/managers/webhooks');
        $items = $existing['data'] ?? $existing['webhooks'] ?? (array_is_list($existing) ? $existing : []);

        if ($this->replace && $items) {
            $prefix = route('zid.webhooks.store').'/';
            $foreign = array_filter($items, fn ($w) => ! str_starts_with((string) ($w['target_url'] ?? ''), $prefix));
            if ($foreign) {
                \Illuminate\Support\Facades\Log::warning('Zid: webhooks not registered by this package share original_id — not replacing them', ['store_id' => $store->store_id]);
            } else {
                $store->zid()->delete('/managers/webhooks', ['original_id' => (string) config('zid.app_id')]);
                $items = [];
            }
        }

        $have = collect($items)
            ->filter(fn ($w) => ($w['active'] ?? true))
            ->map(fn ($w) => ($w['event'] ?? '').' '.($w['target_url'] ?? ''))
            ->all();

        $conditions = (array) config('zid.store_webhook_conditions', []);

        foreach (config('zid.store_webhooks') as $event) {
            $target = route('zid.webhooks.store', ['event' => $event]);
            if (in_array($event.' '.$target, $have, true)) {
                continue;
            }
            $store->zid()->post('/managers/webhooks', array_filter([
                'event' => $event,
                'target_url' => $target,
                'original_id' => (string) config('zid.app_id'),
                'conditions' => $conditions[$event] ?? null,
                'username' => $store->webhook_username,
                'password' => $store->webhook_password,
            ], fn ($v) => $v !== null));
        }
    }
}
