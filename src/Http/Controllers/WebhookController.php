<?php

namespace ZidDevKit\Laravel\Http\Controllers;

use ZidDevKit\Laravel\Jobs\ProcessWebhookEvent;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Models\ZidWebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * Two endpoints, two auth schemes (Zid documents no payload signature):
 *  - POST /zid/webhooks/app    App Market events (install/uninstall/subscription.*) — custom header you set in the Partner Dashboard
 *  - POST /zid/webhooks/store/v1/{event}  Store events registered via API (order.*, product.*, …) — per-store HTTP Basic credentials
 * Both: authenticate → dedupe → persist → 200 fast → process in a queued job.
 * Exclude these routes from CSRF (see routes/zid.php).
 */
class WebhookController extends Controller
{
    public function app(Request $request): JsonResponse
    {
        $secret = (string) config('zid.app_events_secret');
        $given = (string) $request->header(config('zid.app_events_header'));
        if ($secret === '' || ! hash_equals($secret, $given)) {
            return response()->json(['message' => 'unauthorized'], 401);
        }

        $p = $request->all();
        // Usage-based payment events use {action, envelope{...}} instead of event_name.
        $event = $p['event_name'] ?? $p['action'] ?? 'unknown';
        $storeId = $p['store_id'] ?? data_get($p, 'envelope.store_id');
        // Lifecycle events (install/uninstall/authorized) carry the same dates every time, so without an install
        // "generation" the 2nd uninstall of a store (after a reinstall) would be dropped as a duplicate.
        $generation = str_starts_with($event, 'app.market.application.') && is_numeric($storeId)
            ? (string) optional(ZidStore::where('store_id', (int) $storeId)->first())->installed_at?->getTimestamp()
            : '';
        // Usage-based payment events carry no dates or event_name: hash the raw body plus today's date, so a retry
        // (minutes apart) is a duplicate but next month's identical-looking payment is not. Key stays 64 chars.
        $key = hash('sha256', implode('|', [$event, $storeId, $p['start_date'] ?? '', $p['end_date'] ?? '', $p['payment_date'] ?? '', $p['plan_id'] ?? '', $generation])
            .(isset($p['event_name']) ? '' : '|'.now()->format('Y-m-d').'|'.$request->getContent()));

        return $this->accept('app', $event, $storeId, $p, $key);
    }

    public function store(Request $request): JsonResponse
    {
        $user = (string) $request->getUser();
        $pass = (string) $request->getPassword();
        $store = $user !== '' ? ZidStore::where('webhook_username', $user)->first() : null;
        if (! $store || ! hash_equals((string) $store->webhook_password, $pass)) {
            return response()->json(['message' => 'unauthorized'], 401);
        }

        $p = $request->all();
        // Event from our own target URL (set at registration); the header/body fallbacks are undocumented guesses.
        $event = (string) ($request->route('event') ?? $request->header('X-Zid-Event') ?? $p['event'] ?? $p['event_name'] ?? 'unknown');
        $resourceId = $p['id'] ?? data_get($p, 'data.id') ?? '';
        $version = $p['updated_at'] ?? data_get($p, 'data.updated_at') ?? hash('sha256', $request->getContent());
        $key = hash('sha256', implode('|', [$store->store_id, $event, $resourceId, $version]));

        return $this->accept('store', $event, $store->store_id, $p, $key);
    }

    private function accept(string $source, string $event, mixed $storeId, array $payload, string $key): JsonResponse
    {
        try {
            $row = ZidWebhookEvent::create([
                'dedupe_key' => $key,
                'source' => $source,
                'event' => $event,
                'store_id' => is_numeric($storeId) ? (int) $storeId : null,
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'duplicate']);   // already received — 200 so Zid stops retrying
        }

        ProcessWebhookEvent::dispatch($row->id);
        Log::info('Zid webhook accepted', ['source' => $source, 'event' => $event, 'store_id' => $storeId]);

        return response()->json(['message' => 'ok']);
    }
}
