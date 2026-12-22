<?php

namespace ZidDevKit\Laravel\Http\Controllers;

use ZidDevKit\Laravel\Jobs\ProcessWebhookEvent;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Models\ZidWebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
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
    /** Largest webhook body accepted (bytes): bigger ones get 413. Same cap as the Node and Python packages. */
    public const MAX_BODY_BYTES = 1048576;

    public function app(Request $request): JsonResponse
    {
        $secret = (string) config('zid.app_events_secret');
        $previous = (string) config('zid.app_events_secret_previous');
        $given = (string) $request->header(config('zid.app_events_header'));
        // During a rotation both the new and the previous header secret are accepted (ZID_APP_EVENTS_SECRET_PREVIOUS).
        if ($secret === '' || ! (hash_equals($secret, $given) || ($previous !== '' && hash_equals($previous, $given)))) {
            return response()->json(['message' => 'unauthorized'], 401);
        }

        $p = $this->payload($request);
        if ($p instanceof JsonResponse) {
            return $p;
        }
        // Usage-based payment events use {action, envelope{...}} instead of event_name.
        $name = $p['event_name'] ?? $p['action'] ?? null;
        if ($name !== null && ! is_string($name)) {
            return response()->json(['message' => 'bad payload: event_name'], 400);
        }
        $event = $name ?: 'unknown';
        $storeId = self::storeId($p['store_id'] ?? (is_array($p['envelope'] ?? null) ? ($p['envelope']['store_id'] ?? null) : null));
        // Lifecycle events (install/uninstall/authorized) carry the same dates every time, so without an install
        // "generation" the 2nd uninstall of a store (after a reinstall) would be dropped as a duplicate.
        $generation = str_starts_with($event, 'app.market.application.') && $storeId !== null
            ? (string) optional(ZidStore::where('store_id', $storeId)->first())->installed_at?->getTimestamp()
            : '';
        // Usage-based payment events carry no dates or event_name: hash the raw body plus today's date, so a retry
        // (minutes apart) is a duplicate but next month's identical-looking payment is not. Key stays 64 chars.
        // Add-on events carry none of the subscription fields: key them by purchase, payment and lifecycle stamps, or every
        // add-on bought by a store after the first would look like a duplicate (only for add-on events: other keys unchanged).
        $pay = is_array($p['payment'] ?? null) ? $p['payment'] : [];
        $addon = str_starts_with($event, 'app.market.addon.')
            ? [$p['addon_purchase_id'] ?? null, $pay['purchase_id'] ?? null, $p['period_end'] ?? null, $p['cancelled_at'] ?? null,
                $p['expired_at'] ?? null, $p['refunded_at'] ?? null, $p['next_attempt_at'] ?? null]
            : [];
        $key = hash('sha256', implode('|', array_map(self::keyPart(...), [$event, $storeId, $p['start_date'] ?? null, $p['end_date'] ?? null,
            $p['payment_date'] ?? null, $p['plan_id'] ?? null, $generation, ...$addon]))
            .(is_string($p['event_name'] ?? null) && $p['event_name'] !== '' ? '' : '|'.now()->format('Y-m-d').'|'.$request->getContent()));

        return $this->accept('app', $event, $storeId, $p, $key);
    }

    public function store(Request $request): JsonResponse
    {
        $user = (string) $request->getUser();
        $pass = (string) $request->getPassword();
        $store = $user !== '' ? ZidStore::where('webhook_username', $user)->first() : null;
        if (! $store || ! $store->webhookPasswordMatches($pass)) {   // the previous password works during a rotation's grace period
            return response()->json(['message' => 'unauthorized'], 401);
        }

        $p = $this->payload($request);
        if ($p instanceof JsonResponse) {
            return $p;
        }
        // Event from our own target URL (set at registration); the header/body fallbacks are undocumented guesses.
        $event = 'unknown';
        foreach ([$request->route('event'), $request->header('X-Zid-Event'), $p['event'] ?? null, $p['event_name'] ?? null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                $event = $candidate;
                break;
            }
        }
        $data = is_array($p['data'] ?? null) ? $p['data'] : [];
        $resourceId = $p['id'] ?? $data['id'] ?? '';
        // the body itself, not updated_at: that has whole seconds, so "ready" and "cancelled" in one second would look like a repeat
        $version = hash('sha256', $request->getContent());
        $key = hash('sha256', implode('|', array_map(self::keyPart(...), [$store->store_id, $event, $resourceId, $version])));

        return $this->accept('store', $event, $store->store_id, $p, $key);
    }

    /** The JSON object in the body; 413 when it is too big, 400 when it isn't a JSON object. An empty body is []. */
    private function payload(Request $request): array|JsonResponse
    {
        $raw = $request->getContent();
        if ((int) $request->header('Content-Length', '0') > self::MAX_BODY_BYTES || strlen($raw) > self::MAX_BODY_BYTES) {
            return response()->json(['message' => 'payload too large'], 413);
        }
        if (trim($raw) === '') {
            return [];
        }
        try {
            $p = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // Zid sends webhooks as JSON; a form or other body is refused like in the Node and Python packages
            return response()->json(['message' => 'bad json'], 400);
        }
        if (! is_array($p) || ($p !== [] && array_is_list($p))) {
            return response()->json(['message' => 'bad json: expected an object'], 400);
        }

        return $p;
    }

    /** A positive integer store id, or null for anything else (arrays, objects, junk). */
    private static function storeId(mixed $v): ?int
    {
        return (is_int($v) && $v > 0) || (is_string($v) && preg_match('/^\d{1,15}$/', $v)) ? (int) $v : null;
    }

    /** Dedupe-key part: scalars as text, arrays as JSON (payload fields may be arrays). */
    private static function keyPart(mixed $v): string
    {
        return $v === null ? '' : (is_scalar($v) ? (string) $v : (string) json_encode($v));
    }

    private function accept(string $source, string $event, mixed $storeId, array $payload, string $key): JsonResponse
    {
        try {
            // A transaction (a savepoint when one is already open) so that on PostgreSQL the expected unique violation
            // doesn't abort an enclosing transaction — e.g. a middleware or a test wrapping the request in one.
            $row = DB::transaction(fn () => ZidWebhookEvent::create([
                'dedupe_key' => $key,
                'source' => $source,
                'event' => $event,
                'store_id' => is_numeric($storeId) ? (int) $storeId : null,
                'payload' => $payload,
            ]));
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'duplicate']);   // already received — 200 so Zid stops retrying
        }

        ProcessWebhookEvent::dispatch($row->id);
        Log::info('Zid webhook accepted', ['source' => $source, 'event' => $event, 'store_id' => $storeId]);

        return response()->json(['message' => 'ok']);
    }
}
