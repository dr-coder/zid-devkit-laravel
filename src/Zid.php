<?php

namespace ZidDevKit\Laravel;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use ZidDevKit\Laravel\Events\ZidEvent;
use ZidDevKit\Laravel\Jobs\RegisterStoreWebhooks;
use ZidDevKit\Laravel\Models\ZidError;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Models\ZidWebhookEvent;

/** Entry point behind the Zid facade. */
class Zid
{
    /** @var array<int, Closure> */
    private array $errorHooks = [];

    /** Listen to one Zid event by name ('order.create', 'app.market.subscription.warning', 'app.installed', 'store.export', '*'). */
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

    // ------------------------------------------------------------------ monitoring

    /**
     * Forward failures to Sentry & co: fn(Throwable $e, array $context) with context
     * {kind, store_id, status, endpoint, message}; kind: api | rate_limit | refresh | webhook | install | purge | rotation.
     * A hook that throws is ignored.
     */
    public function onError(Closure $hook): void
    {
        $this->errorHooks[] = $hook;
    }

    /** Store a failure in zid_errors (pruned after zid.keep_errors_days) and call the onError hooks. Never throws. */
    public function recordError(string $kind, ?int $storeId = null, ?int $status = null, ?string $endpoint = null, ?string $message = null, ?Throwable $e = null): void
    {
        $context = ['kind' => $kind, 'store_id' => $storeId, 'status' => $status, 'endpoint' => $endpoint,
            'message' => self::scrub($message ?? $e?->getMessage() ?? $kind)];
        try {
            ZidError::create([...$context, 'endpoint' => $endpoint === null ? null : Str::limit($endpoint, 490, ''),
                'status' => $status !== null && $status >= 0 && $status < 65536 ? $status : null]);
        } catch (Throwable $err) {
            Log::warning('Zid: could not record an error', ['reason' => $err->getMessage()]);
        }
        foreach ($this->errorHooks as $hook) {
            try {
                $hook($e ?? new \RuntimeException($context['message']), $context);
            } catch (Throwable) {
                // a broken hook must not break the app
            }
        }
    }

    /** Error text is stored and shown in the console: strip anything that looks like a credential. */
    public static function scrub(?string $message): string
    {
        $m = preg_replace('/\b(bearer|basic)\s+[\w.~+\/=-]+/i', '$1 [redacted]', (string) $message) ?? '';
        $m = preg_replace('/\b(access_token|refresh_token|authorization|password|client_secret|token)(["\']?\s*[:=]\s*["\']?)[^\s"\'&,}]+/i', '$1$2[redacted]', $m) ?? '';

        return Str::limit($m, 1000, '');
    }

    public static function version(): string
    {
        try {
            return InstalledVersions::isInstalled('zid-devkit/laravel')
                ? (string) (InstalledVersions::getPrettyVersion('zid-devkit/laravel') ?? 'unknown') : 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /** What GET /zid/health returns. */
    public function health(): array
    {
        $stores = ZidStore::query()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $events = ZidWebhookEvent::query()->whereIn('status', ['pending', 'failed'])->selectRaw('status, COUNT(*) AS n')->groupBy('status')
            ->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $last = ZidError::where('kind', 'refresh')->orderByDesc('id')->first();
        $count = fn (int $seconds) => ZidError::where('created_at', '>=', now()->subSeconds($seconds))->selectRaw('kind, COUNT(*) AS n')
            ->groupBy('kind')->pluck('n', 'kind')->map(fn ($n) => (int) $n)->all();

        return [
            'ok' => true,
            'version' => self::version(),
            'time' => now()->toIso8601ZuluString(),
            'stores' => ['installed' => $stores['active'] ?? 0, 'uninstalled' => $stores['uninstalled'] ?? 0,
                'other' => $stores->except(['active', 'uninstalled'])->sum()],
            'events' => ['pending' => $events['pending'] ?? 0, 'failed' => $events['failed'] ?? 0],
            'last_refresh_failure' => $last ? ['at' => $last->created_at?->toIso8601ZuluString(), 'store_id' => $last->store_id,
                'status' => $last->status, 'message' => $last->message] : null,
            'errors' => ['last_hour' => (object) $count(3600), 'last_24h' => (object) $count(86400)],
        ];
    }

    // ------------------------------------------------------------------ PDPL portability

    /**
     * Everything the package holds about a store — the store row without tokens or webhook credentials, and its webhook
     * events — plus what Zid::on('store.export', fn (ZidEvent $e) => $e->attach('key', $data)) listeners add. Null if unknown.
     */
    public function exportStore(int $storeId): ?array
    {
        $store = ZidStore::where('store_id', $storeId)->first();
        if (! $store) {
            return null;
        }
        $events = ZidWebhookEvent::where('store_id', $storeId)->orderByDesc('id')->limit(10000)->get()
            ->map(fn (ZidWebhookEvent $e) => ['id' => $e->id, 'source' => $e->source, 'event' => $e->event, 'status' => $e->status,
                'received_at' => $e->created_at?->toIso8601ZuluString(), 'processed_at' => $e->processed_at?->toIso8601ZuluString(),
                'payload' => $e->payload])->all();
        $bundle = ['format' => 'zid-devkit.store-export/1', 'generated_at' => now()->toIso8601ZuluString(),
            'store' => $store->publicFields(), 'webhook_events' => $events];
        $e = ZidEvent::fire('export', 'store.export', $store, $bundle);
        $bundle['app'] = (object) $e->attachments;

        return $bundle;
    }

    // ------------------------------------------------------------------ secret rotation

    /**
     * Zero-downtime rotation of the per-store webhook Basic Auth passwords (all active stores, or $storeIds):
     *  1. a new password becomes current; the old one keeps working for $graceHours (zid.webhook_rotation_grace_hours, 24),
     *     so deliveries and Zid retries signed with it still pass;
     *  2. the store's webhooks are re-registered with it. Zid documents no update call, so this is
     *     DELETE /managers/webhooks?original_id=<app id> then POST each event — a gap of a few requests; the
     *     'webhooks.rotated' event carries deleted_at / registered_at to reconcile what changed inside it.
     * Calls go through the store's client (60/min budget respected). A store whose list holds webhooks this package didn't
     * register (same original_id, other URLs) is skipped. On failure the old password is restored and missing webhooks re-created.
     *
     * @param  array<int>|null  $storeIds  Zid store ids
     * @return array{rotated: array<int>, skipped: array<array{store_id:int, reason:string}>, failed: array<array{store_id:int, error:string}>}
     */
    public function rotateWebhookCredentials(?array $storeIds = null, ?float $graceHours = null): array
    {
        $grace = $graceHours ?? (float) config('zid.webhook_rotation_grace_hours', 24);
        $out = ['rotated' => [], 'skipped' => [], 'failed' => []];
        $appId = (string) config('zid.app_id');
        $prefix = route('zid.webhooks.store').'/';
        $query = ZidStore::active()->whereNotNull('webhook_username')->orderBy('id');
        if ($storeIds !== null) {
            $query->whereIn('store_id', array_map('intval', $storeIds));
        }

        foreach ($query->get() as $store) {
            $before = ['webhook_password' => $store->webhook_password, 'webhook_password_previous' => $store->webhook_password_previous,
                'webhook_password_previous_until' => $store->webhook_password_previous_until];
            $deleted = null;
            try {
                $client = $store->zid();
                $existing = $client->get('/managers/webhooks');
                $items = $existing['data'] ?? $existing['webhooks'] ?? (array_is_list($existing) ? $existing : []);
                $foreign = array_filter($items, fn ($w) => ! str_starts_with((string) ($w['target_url'] ?? ''), $prefix));
                if ($foreign) {
                    $out['skipped'][] = ['store_id' => $store->store_id, 'reason' => count($foreign).' webhook(s) not registered by this package share original_id'];

                    continue;
                }
                $conditions = (array) config('zid.store_webhook_conditions', []);
                foreach ($items as $w) {
                    if (! empty($w['conditions']) && ! empty($w['event'])) {
                        $conditions[$w['event']] ??= $w['conditions'];
                    }
                }
                $events = array_values(array_unique([...config('zid.store_webhooks'), ...array_filter(array_column($items, 'event'))]));
                $password = Str::random(48);
                $store->forceFill(['webhook_password' => $password, 'webhook_password_previous' => $before['webhook_password'],
                    'webhook_password_previous_until' => now()->addSeconds((int) round($grace * 3600))])->save();
                if ($items) {
                    $client->delete('/managers/webhooks', ['original_id' => $appId]);
                    $deleted = now();
                }
                foreach ($events as $event) {
                    $client->post('/managers/webhooks', array_filter([
                        'event' => $event, 'target_url' => route('zid.webhooks.store', ['event' => $event]), 'original_id' => $appId,
                        'conditions' => $conditions[$event] ?? null, 'username' => $store->webhook_username, 'password' => $password,
                    ], fn ($v) => $v !== null));
                }
                $out['rotated'][] = $store->store_id;
                try {
                    ZidEvent::fire('rotation', 'webhooks.rotated', $store->fresh(), ['store_id' => $store->store_id, 'events' => $events,
                        'deleted_at' => $deleted?->toIso8601ZuluString(), 'registered_at' => now()->toIso8601ZuluString()]);
                } catch (Throwable $e) {
                    Log::warning('Zid: webhooks.rotated listener failed', ['reason' => $e->getMessage()]);
                }
            } catch (Throwable $e) {
                $out['failed'][] = ['store_id' => $store->store_id, 'error' => self::scrub($e->getMessage())];
                $this->recordError('rotation', $store->store_id, $e instanceof ZidApiException ? $e->status : null, 'webhooks', null, $e);
                try {   // put the old credentials back, then re-create whatever is missing with them
                    $store->forceFill($before)->save();
                    if ($deleted) {
                        (new RegisterStoreWebhooks($store->id))->handle();
                    }
                } catch (Throwable $e2) {
                    Log::warning('Zid: webhook rotation rollback failed', ['store_id' => $store->store_id, 'reason' => $e2->getMessage()]);
                }
            }
        }

        return $out;
    }
}
