<?php

namespace ZidDevKit\Laravel\Events;

use Illuminate\Foundation\Events\Dispatchable;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\ZidClient;

/**
 * Every Zid event the package receives — App Market events (app.market.*), store webhooks (order.create, …)
 * and app.installed — after authentication and de-duplication. Listen to all of them with
 *   Event::listen(ZidEvent::class, fn (ZidEvent $e) => …)
 * or to one name with
 *   Zid::on('order.create', fn (ZidEvent $e) => $e->client()->get("/managers/store/orders/{$e->id()}/view"));
 */
class ZidEvent
{
    use Dispatchable;

    /** store.export listeners add their own data here through attach(); it lands under "app" in the bundle. */
    public array $attachments = [];

    public function __construct(
        public string $source,           // app | store | install | maintenance | export | rotation
        public string $name,             // e.g. order.create, app.market.subscription.expired, app.installed
        public ?ZidStore $store,
        public array $payload = [],
    ) {}

    /** Fire the class event and the named one ("zid:order.create") that Zid::on() listens to. */
    public static function fire(string $source, string $name, ?ZidStore $store, array $payload = []): self
    {
        $e = new self($source, $name, $store, $payload);
        event($e);
        event('zid:'.$name, [$e]);

        return $e;
    }

    /** store.export: add your own data for this store to the merchant's export (under "app" → $key). */
    public function attach(string $key, mixed $data): void
    {
        $this->attachments[$key] = $data;
    }

    /** API client scoped to this event's store. */
    public function client(?string $language = null): ZidClient
    {
        $client = $this->store->zid();

        return $language ? $client->lang($language) : $client;
    }

    /** The resource id in the payload (order id, product id, …). */
    public function id(): mixed
    {
        return $this->payload['id'] ?? data_get($this->payload, 'data.id');
    }
}
