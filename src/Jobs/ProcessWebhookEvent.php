<?php

namespace ZidDevKit\Laravel\Jobs;

use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Models\ZidWebhookEvent;
use ZidDevKit\Laravel\Events\ZidEvent;
use ZidDevKit\Laravel\ZidApiException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Applies a stored webhook. App Market events drive install/subscription state;
 * store events are notifications — re-fetch the resource from the API before acting on it.
 */
class ProcessWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $eventId) {}

    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(): void
    {
        $row = ZidWebhookEvent::find($this->eventId);
        if (! $row || $row->status === 'processed') {
            return;
        }

        try {
            $row->source === 'app' ? $this->handleAppEvent($row) : $this->handleStoreEvent($row);
            // Handlers may have marked the row 'ignored' — don't overwrite that with 'processed'.
            $row->forceFill(['status' => $row->status === 'ignored' ? 'ignored' : 'processed', 'processed_at' => now(), 'error' => null])->save();
        } catch (Throwable $e) {
            $row->forceFill(['status' => 'failed', 'error' => \ZidDevKit\Laravel\Zid::scrub($e->getMessage())])->save();
            app(\ZidDevKit\Laravel\Zid::class)->recordError('webhook', $row->store_id, $e instanceof ZidApiException ? $e->status : null, $row->event, null, $e);
            throw $e;
        }
    }

    /** Branch on event_name — never on `status` (it's abbreviated: suspend, expire, refund…). */
    private function handleAppEvent(ZidWebhookEvent $row): void
    {
        $p = $row->payload;
        $store = $row->store_id ? ZidStore::where('store_id', $row->store_id)->first() : null;
        if (! $store) {
            // install/authorized can arrive before the OAuth callback finished — nothing to update yet.
            $row->forceFill(['status' => 'ignored'])->save();

            return;
        }

        $sub = fn (string $status) => $store->forceFill([
            'subscription_status' => $status,
            'plan_name' => $p['plan_name'] ?? $store->plan_name,
            'subscription_ends_at' => $p['end_date'] ?? $store->subscription_ends_at,
        ])->save();

        match ($row->event) {
            'app.market.application.install', 'app.market.application.authorized' => null, // tokens arrive via the OAuth callback
            'app.market.application.uninstall' => $this->uninstall($store),
            'app.market.subscription.active',
            'app.market.subscription.renew',
            'app.market.subscription.upgrade' => $sub('active'),
            'app.market.subscription.warning' => $sub('warning'),       // show a renewal banner
            'app.market.subscription.suspended' => $sub('suspended'),   // restrict paid features
            'app.market.subscription.expired' => tap($sub('expired'), fn () => $this->uninstall($store)),
            'app.market.subscription.refunded' => $sub('refunded'),
            // The docs name these app.market.subscription.usage_based.*; the payload itself carries `action`.
            'usage_based_subscription_payment_success',
            'app.market.subscription.usage_based.payment_success' => $sub('active'),
            'usage_based_subscription_payment_failure',
            'app.market.subscription.usage_based.payment_failure' => $sub('warning'),
            'app.market.application.rated', 'app.market.private.plan.request' => null, // notify your team
            default => null,
        };

        ZidEvent::fire('app', $row->event, $store->fresh(), $p);
    }

    private function uninstall(ZidStore $store): void
    {
        // Tokens are already revoked by Zid — don't call the API (the embedded token dies with the install).
        $store->forceFill([
            'status' => 'uninstalled',
            'uninstalled_at' => now(),
            'embedded_token' => null,
            // PDPL: Zid revoked the tokens — keep no credentials we can't use
            'authorization_token' => null,
            'manager_token' => null,
            'refresh_token' => null,
            'expires_at' => null,
        ])->save();
    }

    /**
     * Store events: order.create, order.status.update, order.payment_status.update, product.*, customer.*,
     * abandoned_cart.*, category.*. Re-fetch before acting (payloads are notifications; also defends against spoofing).
     */
    private function handleStoreEvent(ZidWebhookEvent $row): void
    {
        $store = ZidStore::active()->where('store_id', $row->store_id)->first();
        if (! $store) {
            $row->forceFill(['status' => 'ignored'])->save();

            return;
        }

        $id = $row->payload['id'] ?? data_get($row->payload, 'data.id');

        try {
            $this->dispatchStoreEvent($row, $store, $id);
        } catch (ZidApiException $e) {
            if ($e->isPermissionsPending()) {
                // Merchant hasn't approved a newly added scope yet — retrying won't help.
                $row->forceFill(['status' => 'ignored', 'error' => $e->getMessage()])->save();

                return;
            }
            throw $e;
        }
    }

    /** Hand the event to your listeners:  Zid::on('order.create', fn (ZidEvent $e) => ...)  or  Event::listen(ZidEvent::class, ...). */
    private function dispatchStoreEvent(ZidWebhookEvent $row, ZidStore $store, mixed $id): void
    {
        // Payloads are notifications — listeners re-fetch what they act on through $e->client() (also defends against spoofing).
        ZidEvent::fire('store', $row->event, $store, (array) $row->payload);
    }
}
