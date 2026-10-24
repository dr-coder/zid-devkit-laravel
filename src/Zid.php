<?php

namespace ZidDevKit\Laravel;

use Closure;
use Illuminate\Support\Facades\Event;
use ZidDevKit\Laravel\Models\ZidStore;

/** Entry point behind the Zid facade. */
class Zid
{
    /** Listen to one Zid event by name ('order.create', 'app.market.subscription.warning', 'app.installed', '*'). */
    public function on(string $event, Closure|string|array $listener): void
    {
        Event::listen($event === '*' ? Events\ZidEvent::class : 'zid:'.$event, $listener);
    }

    /** API client for a store (Zid store id). */
    public function client(int $storeId, ?string $language = null): ZidClient
    {
        $client = ZidStore::active()->where('store_id', $storeId)->firstOrFail()->zid();

        return $language ? $client->lang($language) : $client;
    }

    /** The store behind a request coming from the embedded iframe (_ctx field or X-Zid-Context header), or null. */
    public function embeddedStore(\Illuminate\Http\Request $request): ?ZidStore
    {
        $ctx = $request->input('_ctx', $request->header('X-Zid-Context'));

        $resolved = is_string($ctx) && $ctx !== '' ? EmbeddedContext::resolve($ctx) : null;

        return $resolved[0] ?? null;
    }
}
