<?php

namespace Tests\Feature\Zid;

use ZidDevKit\Laravel\Jobs\ProcessWebhookEvent;
use ZidDevKit\Laravel\Jobs\RegisterStoreWebhooks;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Models\ZidWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The scenarios Zid's reviewers walk through: install, reinstall (no duplicate store),
 * duplicate webhooks, uninstall, tenant isolation of API headers.
 */
class ZidPackageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'zid.client_id' => '123',
            'zid.client_secret' => 'secret',
            'zid.app_id' => '4820',
            'zid.redirect_uri' => 'https://app.test/zid/oauth/callback',
            'zid.app_events_secret' => 'app-secret',
            'zid.embedded' => false,
            // a developer's .env may point at Zid Local — tests always talk to (faked) real Zid
            'zid.oauth_url' => 'https://oauth.zid.sa',
            'zid.api_url' => 'https://api.zid.sa/v1',
            'zid.dashboard_url' => 'https://web.zid.sa',
        ]);
    }

    private function fakeZid(int $storeId = 77, string $suffix = 'a'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);   // replace earlier fakes (they'd win otherwise)
        Http::fake([
            'oauth.zid.sa/oauth/token' => Http::response([
                'token_type' => 'Bearer', 'expires_in' => 94608000,
                'authorization' => "auth-$suffix", 'access_token' => "mgr-$suffix", 'refresh_token' => "ref-$suffix",
            ]),
            'api.zid.sa/v1/managers/account/store/localization' => Http::response([
                'localization' => ['language' => 'ar', 'languages' => ['ar', 'en'], 'currency' => 'SAR'],
            ]),
            'api.zid.sa/v1/managers/account/store' => Http::response([
                'store' => ['id' => $storeId, 'uuid' => '9f1c2d3e-0000-4000-8000-000000000001', 'title' => 'متجر تجربة', 'email' => 'm@example.com', 'url' => 'https://demo.zid.store'],
            ]),
            '*' => Http::response([], 200),
        ]);
    }

    public function test_redirect_starts_oauth_immediately(): void
    {
        $res = $this->get('/zid/oauth/redirect');
        $res->assertRedirect();
        $this->assertStringStartsWith('https://oauth.zid.sa/oauth/authorize?', $res->headers->get('Location'));
        $this->assertStringContainsString('response_type=code', $res->headers->get('Location'));
        $this->assertStringContainsString('state=', $res->headers->get('Location'));
    }

    public function test_callback_creates_store_with_encrypted_tokens_and_registers_webhooks(): void
    {
        Bus::fake([RegisterStoreWebhooks::class]);
        $this->fakeZid();

        $this->withSession(['zid_oauth_state' => 's1'])
            ->get('/zid/oauth/callback?code=abc&state=s1')
            ->assertRedirect(route('zid.home'));

        $store = ZidStore::where('store_id', 77)->firstOrFail();
        $this->assertSame('auth-a', $store->authorization_token);
        $this->assertSame('mgr-a', $store->manager_token);
        $this->assertNotSame('auth-a', $store->getRawOriginal('authorization_token'), 'tokens must be encrypted at rest');
        Bus::assertDispatched(RegisterStoreWebhooks::class);

        Http::assertSent(fn ($r) => $r->url() === 'https://oauth.zid.sa/oauth/token'
            && $r->isForm() && $r['grant_type'] === 'authorization_code' && $r['code'] === 'abc');
    }

    public function test_state_mismatch_is_rejected(): void
    {
        $this->fakeZid();
        $this->withSession(['zid_oauth_state' => 'expected'])
            ->get('/zid/oauth/callback?code=abc&state=attacker')
            ->assertForbidden();
    }

    public function test_missing_state_is_rejected_when_this_browser_started_the_flow(): void
    {
        $this->fakeZid();
        $this->withSession(['zid_oauth_state' => 'expected'])
            ->get('/zid/oauth/callback?code=abc')
            ->assertForbidden();
        $this->withSession(['zid_oauth_state' => 'expected'])
            ->get('/zid/oauth/callback?code=abc&state[]=x')
            ->assertForbidden();
    }

    public function test_reinstall_updates_the_same_store(): void
    {
        Bus::fake([RegisterStoreWebhooks::class]);
        $this->fakeZid(77, 'a');
        $this->get('/zid/oauth/callback?code=one');
        ZidStore::where('store_id', 77)->update(['status' => 'uninstalled']);

        $this->fakeZid(77, 'b');
        $this->get('/zid/oauth/callback?code=two');

        $this->assertSame(1, ZidStore::where('store_id', 77)->count());
        $store = ZidStore::where('store_id', 77)->first();
        $this->assertSame('active', $store->status);
        $this->assertSame('auth-b', $store->authorization_token);
    }

    public function test_api_calls_carry_both_tokens_and_product_headers(): void
    {
        Http::fake(["*" => Http::response(["order" => ["id" => 7]])]);   // for listeners the host app registered
        $store = $this->makeStore(55);
        Http::fake(['*' => Http::response(['results' => [], 'next' => null])]);

        $store->zid()->get('/products/', ['page' => 1]);

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer auth-55')
            && $r->hasHeader('X-Manager-Token', 'mgr-55')
            && $r->hasHeader('Store-Id', '55')
            && $r->hasHeader('Role', 'Manager'));
    }

    public function test_app_webhook_requires_secret_and_dedupes(): void
    {
        Bus::fake([ProcessWebhookEvent::class]);
        $payload = ['event_name' => 'app.market.subscription.active', 'store_id' => 77, 'start_date' => '2026-10-01', 'end_date' => '2026-11-01'];

        $this->postJson('/zid/webhooks/app', $payload)->assertUnauthorized();

        $headers = [config('zid.app_events_header') => 'app-secret'];
        $this->postJson('/zid/webhooks/app', $payload, $headers)->assertOk()->assertJson(['message' => 'ok']);
        $this->postJson('/zid/webhooks/app', $payload, $headers)->assertOk()->assertJson(['message' => 'duplicate']);

        $this->assertSame(1, ZidWebhookEvent::count());
        Bus::assertDispatchedTimes(ProcessWebhookEvent::class, 1);
    }

    public function test_addon_events_are_not_dropped_as_duplicates(): void
    {
        Bus::fake([ProcessWebhookEvent::class]);
        $headers = [config('zid.app_events_header') => 'app-secret'];
        $ev = fn (string $event, string $purchase, string $payment, string $end) => ['event_name' => "app.market.addon.$event", 'store_id' => 77,
            'addon_purchase_id' => $purchase, 'addon_id' => 'a', 'type' => 'monthly', 'status' => 'active', 'period_end' => $end,
            'payment' => ['purchase_id' => $payment, 'kind' => 'initial']];

        $this->postJson('/zid/webhooks/app', $ev('purchased', 'p1', 'x1', '2026-12-01'), $headers)->assertJson(['message' => 'ok']);
        $this->postJson('/zid/webhooks/app', $ev('purchased', 'p2', 'x2', '2026-12-01'), $headers)->assertJson(['message' => 'ok']);        // another add-on
        $this->postJson('/zid/webhooks/app', $ev('purchased', 'p2', 'x2', '2026-12-01'), $headers)->assertJson(['message' => 'duplicate']); // Zid's retry
        $this->postJson('/zid/webhooks/app', $ev('renewed', 'p2', 'x3', '2027-01-01'), $headers)->assertJson(['message' => 'ok']);
        $this->postJson('/zid/webhooks/app', $ev('renewed', 'p2', 'x4', '2027-02-01'), $headers)->assertJson(['message' => 'ok']);          // next month

        $this->assertSame(4, ZidWebhookEvent::count());
    }

    public function test_uninstall_event_deactivates_store(): void
    {
        $store = $this->makeStore(88);
        $event = ZidWebhookEvent::create([
            'dedupe_key' => str_repeat('a', 64), 'source' => 'app', 'event' => 'app.market.application.uninstall',
            'store_id' => 88, 'payload' => ['event_name' => 'app.market.application.uninstall', 'store_id' => 88],
        ]);

        (new ProcessWebhookEvent($event->id))->handle();

        $this->assertSame('uninstalled', $store->fresh()->status);
        $this->assertSame('processed', $event->fresh()->status);
    }

    public function test_store_webhook_uses_per_store_basic_auth(): void
    {
        Bus::fake([ProcessWebhookEvent::class]);
        $store = $this->makeStore(99);

        $this->postJson('/zid/webhooks/store/v1', ['id' => 1])->assertUnauthorized();
        $this->withHeaders(['Authorization' => 'Basic '.base64_encode($store->webhook_username.':'.$store->webhook_password)])
            ->postJson('/zid/webhooks/store/v1/order.create', ['id' => 1, 'updated_at' => '2026-10-23T10:00:00Z'])
            ->assertOk();
    }

    public function test_listeners_receive_store_and_app_events(): void
    {
        Http::fake(["*" => Http::response(["order" => ["id" => 7]])]);   // for listeners the host app registered
        $store = $this->makeStore(55);
        $seen = [];
        \ZidDevKit\Laravel\Facades\Zid::on('order.create', function (\ZidDevKit\Laravel\Events\ZidEvent $e) use (&$seen) {
            $seen[] = [$e->name, $e->store->store_id, $e->id(), $e->client() instanceof \ZidDevKit\Laravel\ZidClient];
        });
        \ZidDevKit\Laravel\Facades\Zid::on('*', function (\ZidDevKit\Laravel\Events\ZidEvent $e) use (&$seen) {
            $seen[] = ['*', $e->name];
        });
        $auth = ['Authorization' => 'Basic '.base64_encode($store->webhook_username.':'.$store->webhook_password)];
        $body = ['id' => 7, 'updated_at' => '2026-10-23T10:00:00Z'];
        $this->withHeaders($auth)->postJson('/zid/webhooks/store/v1/order.create', $body)->assertOk();
        $this->withHeaders($auth)->postJson('/zid/webhooks/store/v1/order.create', $body)->assertJson(['message' => 'duplicate']);
        $this->postJson('/zid/webhooks/app', ['event_name' => 'app.market.subscription.warning', 'store_id' => 55],
            [config('zid.app_events_header') => 'app-secret'])->assertOk();
        // the same second, another change: not a repeat
        $this->withHeaders($auth)->postJson('/zid/webhooks/store/v1/order.status.update', $body + ['order_status' => ['code' => 'ready']])->assertJsonMissing(['message' => 'duplicate']);
        $this->withHeaders($auth)->postJson('/zid/webhooks/store/v1/order.status.update', $body + ['order_status' => ['code' => 'cancelled']])->assertJsonMissing(['message' => 'duplicate']);
        $seen = array_values(array_filter($seen, fn ($s) => $s !== ['*', 'order.status.update']));

        $this->assertSame([['*', 'order.create'], ['order.create', 55, 7, true], ['*', 'app.market.subscription.warning']], $seen);
        $this->assertSame('warning', $store->fresh()->subscription_status);
    }

    public function test_pdpl_uninstall_wipes_tokens_and_purge_deletes_after_retention(): void
    {
        $store = $this->makeStore(44);
        $purged = [];
        \ZidDevKit\Laravel\Facades\Zid::on('store.purge', function ($e) use (&$purged) { $purged[] = $e->store->store_id; });
        $this->postJson('/zid/webhooks/app', ['event_name' => 'app.market.application.uninstall', 'store_id' => 44],
            [config('zid.app_events_header') => 'app-secret'])->assertOk();
        $store->refresh();
        $this->assertSame('uninstalled', $store->status);
        $this->assertNull($store->authorization_token);
        $this->assertNull($store->refresh_token);

        $this->artisan('zid:purge')->assertSuccessful();
        $this->assertNotNull(ZidStore::where('store_id', 44)->first()); // still inside the retention period
        $store->forceFill(['uninstalled_at' => now()->subDays(31)])->save();
        $this->artisan('zid:purge')->assertSuccessful();
        $this->assertNull(ZidStore::where('store_id', 44)->first());
        $this->assertSame([44], $purged);
    }

    public function test_zatca_qr_matches_the_reference_example(): void
    {
        $this->assertSame('AQxCb2JzIFJlY29yZHMCDzMxMDEyMjM5MzUwMDAwMwMUMjAyMi0wNC0yNVQxNTozMDowMFoEBzEwMDAuMDAFBjE1MC4wMA==',
            \ZidDevKit\Laravel\Zatca::qr('Bobs Records', '310122393500003', '1000', '150', '2022-04-25T15:30:00Z'));
    }

    public function test_second_uninstall_after_reinstall_is_not_dropped_as_duplicate(): void
    {
        Bus::fake([ProcessWebhookEvent::class]);
        $store = $this->makeStore(66);
        $store->forceFill(['installed_at' => now()->subDay()])->save();
        $headers = [config('zid.app_events_header') => 'app-secret'];
        $payload = ['event_name' => 'app.market.application.uninstall', 'store_id' => 66];

        $this->postJson('/zid/webhooks/app', $payload, $headers)->assertJson(['message' => 'ok']);
        $store->forceFill(['installed_at' => now()])->save();   // merchant reinstalled
        $this->postJson('/zid/webhooks/app', $payload, $headers)->assertJson(['message' => 'ok']);

        $this->assertSame(2, ZidWebhookEvent::count());
    }

    public function test_embedded_rejects_non_uuid_token(): void
    {
        $this->get('/zid/embedded?token=not-a-uuid')->assertForbidden();
    }

    // ------------------------------------------------------------------ monitoring, health, console, export, rotation

    public function test_errors_are_recorded_and_sent_to_on_error_hooks(): void
    {
        $store = $this->makeStore(31);
        $hooked = [];
        \ZidDevKit\Laravel\Facades\Zid::onError(function (\Throwable $e, array $ctx) use (&$hooked) { $hooked[] = [$ctx['kind'], $ctx['status']]; });
        \ZidDevKit\Laravel\Facades\Zid::onError(fn () => throw new \RuntimeException('a broken hook is ignored'));
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'oauth.zid.sa/*' => Http::response(['error' => 'invalid_grant'], 400),
            'api.zid.sa/v1/managers/store/orders/1/view' => Http::sequence()
                ->push([], 429, ['Retry-After' => '1'])
                ->push(['message' => ['code' => 'X', 'description' => 'Authorization: Bearer auth-31 leaked?']], 422),
        ]);
        try {
            $store->zid()->get('/managers/store/orders/1/view');
            $this->fail('expected an exception');
        } catch (\ZidDevKit\Laravel\ZidApiException $e) {
            $this->assertSame(422, $e->status);
        }
        $this->assertFalse(app(\ZidDevKit\Laravel\ZidOAuth::class)->refresh($store));

        \ZidDevKit\Laravel\Facades\Zid::on('order.create', fn () => throw new \RuntimeException('handler blew up'));
        $row = ZidWebhookEvent::create(['dedupe_key' => str_repeat('c', 64), 'source' => 'store', 'event' => 'order.create',
            'store_id' => 31, 'payload' => ['id' => 1]]);
        $store->forceFill(['status' => 'active'])->save();   // refresh() above marked it reauthorize
        try {
            (new ProcessWebhookEvent($row->id))->handle();
        } catch (\RuntimeException) {
        }

        $kinds = \ZidDevKit\Laravel\Models\ZidError::orderBy('id')->pluck('kind')->all();
        $this->assertSame(['rate_limit', 'api', 'refresh', 'webhook'], $kinds);
        $api = \ZidDevKit\Laravel\Models\ZidError::where('kind', 'api')->first();
        $this->assertSame([422, 'GET /managers/store/orders/1/view'], [$api->status, $api->endpoint]);
        $this->assertStringNotContainsString('auth-31', $api->message);
        $this->assertSame('order.create', \ZidDevKit\Laravel\Models\ZidError::where('kind', 'webhook')->value('endpoint'));
        $this->assertSame([['rate_limit', 429], ['api', 422], ['refresh', 400], ['webhook', null]], $hooked);
    }

    public function test_health_needs_the_admin_token(): void
    {
        config(['zid.admin_token' => null]);
        $this->getJson('/zid/health')->assertNotFound();
        $this->get('/zid/admin')->assertNotFound();

        config(['zid.admin_token' => 'admin-token-0123456789']);
        $this->getJson('/zid/health')->assertUnauthorized();
        $this->getJson('/zid/health', ['Authorization' => 'Bearer nope'])->assertUnauthorized();
        $this->makeStore(32);
        ZidWebhookEvent::create(['dedupe_key' => str_repeat('d', 64), 'source' => 'store', 'event' => 'order.create', 'store_id' => 32, 'payload' => []]);
        \ZidDevKit\Laravel\Facades\Zid::recordError('refresh', 32, 400, 'POST /oauth/token', 'invalid_grant');
        $r = $this->getJson('/zid/health', ['Authorization' => 'Bearer admin-token-0123456789'])->assertOk();
        $r->assertJsonPath('stores.installed', 1)->assertJsonPath('events.pending', 1)
            ->assertJsonPath('last_refresh_failure.store_id', 32)->assertJsonPath('errors.last_24h.refresh', 1);
        $this->assertNotEmpty($r->json('version'));
        $this->assertStringNotContainsString('auth-32', $r->getContent());
        $this->getJson('/zid/health', ['X-Zid-Admin-Token' => 'admin-token-0123456789'])->assertOk();
    }

    public function test_owner_console_login_and_page_without_secrets(): void
    {
        config(['zid.admin_token' => 'admin-token-0123456789']);
        $store = $this->makeStore(33);
        $store->forceFill(['name' => 'متجر <b>', 'email' => 'owner@example.com', 'embedded_token' => '11111111-2222-4333-8444-555555555555'])->save();
        \ZidDevKit\Laravel\Facades\Zid::recordError('api', 33, 500, 'GET /x', '<script>x</script>');

        $login = $this->get('/zid/admin')->assertOk();
        $login->assertSee('dir="rtl"', false)->assertSee('غير رسمية')->assertHeader('X-Frame-Options', 'DENY');
        $this->post('/zid/admin/login', ['token' => 'wrong', 'lang' => 'en'])->assertStatus(401);
        $this->post('/zid/admin/login', ['token' => 'admin-token-0123456789', 'lang' => 'en'])
            ->assertRedirect(route('zid.admin', ['lang' => 'en']))->assertSessionHas('zid_admin');

        $session = ['zid_admin' => ['h' => hash_hmac('sha256', 'zid-admin', 'admin-token-0123456789'), 'exp' => time() + 60]];
        $page = $this->withSession($session)->get('/zid/admin?lang=en')->assertOk();
        $html = $page->getContent();
        $page->assertSee('dir="ltr"', false)->assertSee('Installed stores')->assertSee('Unofficial');
        $this->assertStringContainsString('متجر &lt;b&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        foreach (['auth-33', 'mgr-33', 'ref-33', 'pw-33', 'admin-token-0123456789', 'owner@example.com', '11111111-2222-4333-8444-555555555555', 'zid_33'] as $secret) {
            $this->assertStringNotContainsString($secret, $html, $secret);
        }
        $this->withSession($session)->get('/zid/admin')->assertSee('المتاجر المثبّتة');

        config(['zid.admin_token' => 'rotated-admin-token']);   // a new admin token ends old sessions
        $this->withSession($session)->get('/zid/admin')->assertSee('name="token"', false);
        $this->post('/zid/admin/logout', ['lang' => 'ar'])->assertRedirect()->assertSessionMissing('zid_admin');
    }

    public function test_export_bundle_endpoint_and_command(): void
    {
        $store = $this->makeStore(34);
        $store->forceFill(['email' => 'owner@example.com', 'embedded_token' => '11111111-2222-4333-8444-555555555555'])->save();
        ZidWebhookEvent::create(['dedupe_key' => str_repeat('e', 64), 'source' => 'store', 'event' => 'order.create', 'store_id' => 34, 'payload' => ['id' => 9]]);
        \ZidDevKit\Laravel\Facades\Zid::on('store.export', fn (\ZidDevKit\Laravel\Events\ZidEvent $e) => $e->attach('notes', [['text' => 'ملاحظة']]));

        $b = \ZidDevKit\Laravel\Facades\Zid::exportStore(34);
        $this->assertSame('zid-devkit.store-export/1', $b['format']);
        $this->assertSame([34, 'owner@example.com'], [$b['store']['store_id'], $b['store']['email']]);
        $this->assertCount(1, $b['webhook_events']);
        $this->assertSame('ملاحظة', $b['app']->notes[0]['text']);
        $raw = json_encode($b);
        foreach (['authorization_token', 'manager_token', 'refresh_token', 'webhook_password', 'embedded_token', 'webhook_username', 'auth-34', 'pw-34'] as $k) {
            $this->assertStringNotContainsString($k, $raw, $k);
        }
        $this->assertNull(\ZidDevKit\Laravel\Facades\Zid::exportStore(999));

        $ctx = \ZidDevKit\Laravel\EmbeddedContext::issue($store, 'ar');
        $this->getJson('/zid/embedded/api/export')->assertUnauthorized();
        $this->getJson('/zid/embedded/api/export', ['X-Zid-Context' => substr($ctx, 0, -3).'abc'])->assertUnauthorized();
        $this->getJson('/zid/embedded/api/me', ['X-Zid-Context' => $ctx])->assertOk()->assertJsonPath('store_id', 34);
        $r = $this->getJson('/zid/embedded/api/export', ['X-Zid-Context' => $ctx])->assertOk()->assertJsonPath('store.store_id', 34);
        $r->assertHeader('Content-Disposition', 'attachment; filename="zid-store-34-export.json"');
        $this->get('/zid/embedded/api/export?_ctx='.urlencode($ctx))->assertOk();

        $page = $this->get('/zid/embedded?token=11111111-2222-4333-8444-555555555555')->assertOk();
        $page->assertSee('/zid/embedded/api/export?_ctx=', false)->assertSee('تنزيل بيانات متجرك');

        $file = tempnam(sys_get_temp_dir(), 'zidexp');
        $this->artisan('zid:export', ['store' => 34, '--output' => $file])->assertSuccessful();
        $this->assertSame(34, json_decode(file_get_contents($file), true)['store']['store_id']);
        @unlink($file);
        $this->artisan('zid:export', ['store' => 999])->assertFailed();
    }

    public function test_rotation_accepts_previous_header_secret_and_client_secret(): void
    {
        Bus::fake([ProcessWebhookEvent::class]);
        config(['zid.app_events_secret_previous' => 'old-app-secret', 'zid.client_secret_previous' => 'old-secret']);
        $payload = ['event_name' => 'app.market.subscription.warning', 'store_id' => 35];
        $this->postJson('/zid/webhooks/app', $payload, [config('zid.app_events_header') => 'app-secret'])->assertOk();
        $this->postJson('/zid/webhooks/app', $payload + ['end_date' => 'x'], [config('zid.app_events_header') => 'old-app-secret'])->assertOk();
        $this->postJson('/zid/webhooks/app', $payload, [config('zid.app_events_header') => 'other'])->assertUnauthorized();

        $store = $this->makeStore(35);
        $used = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (\Illuminate\Http\Client\Request $r) use (&$used) {
            $used[] = $r['client_secret'];

            return $r['client_secret'] === 'old-secret'
                ? Http::response(['authorization' => 'auth-new', 'access_token' => 'mgr-new', 'refresh_token' => 'ref-new', 'expires_in' => 100])
                : Http::response(['error' => 'invalid_client'], 401);
        });
        $this->assertTrue(app(\ZidDevKit\Laravel\ZidOAuth::class)->refresh($store));
        $this->assertSame('auth-new', $store->fresh()->authorization_token);
        $this->assertSame(['secret', 'old-secret'], $used);
    }

    public function test_rotate_webhooks_re_registers_and_keeps_the_old_password_for_the_grace_period(): void
    {
        config(['zid.store_webhooks' => ['order.create', 'order.status.update']]);
        $store = $this->makeStore(36);
        $calls = [];
        $base = route('zid.webhooks.store');
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (\Illuminate\Http\Client\Request $r) use (&$calls, $base) {
            $calls[] = [$r->method(), $r->url(), $r->data()];
            if ($r->method() === 'GET') {
                return Http::response(['data' => [['event' => 'order.create', 'target_url' => $base.'/order.create', 'active' => true],
                    ['event' => 'product.update', 'target_url' => $base.'/product.update', 'active' => true]]]);
            }

            return Http::response([]);
        });
        $seen = [];
        \ZidDevKit\Laravel\Facades\Zid::on('webhooks.rotated', function ($e) use (&$seen) { $seen[] = $e->payload['store_id']; });
        $this->artisan('zid:rotate-webhooks')->assertSuccessful();

        $this->assertSame(['GET', 'DELETE', 'POST', 'POST', 'POST'], array_column($calls, 0));
        $this->assertStringEndsWith('/managers/webhooks?original_id=4820', $calls[1][1]);
        $posted = array_column(array_slice($calls, 2), 2);
        $this->assertEqualsCanonicalizing(['order.create', 'order.status.update', 'product.update'], array_column($posted, 'event'));
        $new = $store->fresh()->webhook_password;
        $this->assertNotSame('pw-36', $new);
        foreach ($posted as $p) {
            $this->assertSame([$new, 'zid_36', '4820'], [$p['password'], $p['username'], $p['original_id']]);
        }
        $this->assertSame([36], $seen);

        Bus::fake([ProcessWebhookEvent::class]);
        $send = fn (string $pw, int $id) => $this->withHeaders(['Authorization' => 'Basic '.base64_encode("zid_36:$pw")])
            ->postJson('/zid/webhooks/store/v1/order.create', ['id' => $id, 'updated_at' => 'x'])->status();
        $this->assertSame([200, 200, 401], [$send($new, 1), $send('pw-36', 2), $send('guess', 3)]);
        $store->fresh()->forceFill(['webhook_password_previous_until' => now()->subSecond()])->save();
        $this->assertSame([401, 200], [$send('pw-36', 4), $send($new, 5)]);
    }

    public function test_rotate_route_header_token_only(): void
    {
        config(['zid.admin_token' => null]);
        $this->postJson('/zid/admin/rotate-webhooks')->assertNotFound();
        config(['zid.admin_token' => 'admin-token-0123456789', 'zid.store_webhooks' => ['order.create']]);
        $this->postJson('/zid/admin/rotate-webhooks')->assertUnauthorized();
        $this->postJson('/zid/admin/rotate-webhooks', [], ['Authorization' => 'Bearer nope'])->assertUnauthorized();
        $this->postJson('/zid/admin/rotate-webhooks', ['store_ids' => []], ['Authorization' => 'Bearer admin-token-0123456789'])->assertStatus(422);
        $this->makeStore(38);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['data' => []])]);
        $r = $this->postJson('/zid/admin/rotate-webhooks', ['grace_hours' => 2], ['Authorization' => 'Bearer admin-token-0123456789'])->assertOk();
        $this->assertSame([38], $r->json('rotated'));
    }

    public function test_rotate_webhooks_skips_foreign_hooks_and_rolls_back_on_failure(): void
    {
        config(['zid.store_webhooks' => ['order.create', 'order.status.update']]);
        $store = $this->makeStore(37);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['data' => [['event' => 'order.create', 'target_url' => 'https://elsewhere.test/h']]])]);
        $out = \ZidDevKit\Laravel\Facades\Zid::rotateWebhookCredentials([37]);
        $this->assertSame(37, $out['skipped'][0]['store_id']);
        $this->assertSame('pw-37', $store->fresh()->webhook_password);

        $calls = [];
        $posts = 0;
        $base = route('zid.webhooks.store');
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (\Illuminate\Http\Client\Request $r) use (&$calls, &$posts, $base) {
            $calls[] = $r->method();
            if ($r->method() === 'GET') {
                return Http::response(['data' => in_array('DELETE', $calls, true) ? [] : [['event' => 'order.create', 'target_url' => $base.'/order.create']]]);
            }
            if ($r->method() === 'POST' && ++$posts === 1) {
                return Http::response(['message' => 'nope'], 422);
            }

            return Http::response([]);
        });
        $this->artisan('zid:rotate-webhooks', ['--store' => [37]])->assertFailed();
        $fresh = $store->fresh();
        $this->assertSame('pw-37', $fresh->webhook_password);
        $this->assertNull($fresh->webhook_password_previous);
        $this->assertSame(['GET', 'DELETE', 'POST', 'GET', 'POST', 'POST'], $calls);
        $this->assertSame(1, \ZidDevKit\Laravel\Models\ZidError::where('kind', 'rotation')->count());
    }

    // ------------------------------------------------------------------ hardening (array input, bodies, context, APP_KEY change)

    public function test_array_query_and_form_input_never_500(): void
    {
        foreach (['token[$ne]=x', 'token[]=1', 'token[a]=b&language=ar', 'token=11111111-2222-4333-8444-555555555555&language[]=en'] as $q) {
            $this->get('/zid/embedded?'.$q)->assertForbidden();
        }
        $this->get('/zid/oauth/callback?code[]=x&state[]=y')->assertStatus(400);
        $this->getJson('/zid/embedded/api/me?_ctx[]=x')->assertUnauthorized();
        config(['zid.admin_token' => 'admin-token-0123456789']);
        $this->get('/zid/admin?lang[]=en&page[]=2')->assertOk();
        $this->post('/zid/admin/login', ['token' => ['x'], 'lang' => ['en']])->assertStatus(401);
    }

    public function test_webhook_bodies_malformed_400_oversized_413_arrays_never_500(): void
    {
        Bus::fake([ProcessWebhookEvent::class]);
        $store = $this->makeStore(61);
        $app = [config('zid.app_events_header') => 'app-secret'];
        $basic = ['Authorization' => 'Basic '.base64_encode('zid_61:pw-61')];
        $send = fn (string $uri, array $headers, string $body, array $server = []) => $this->call('POST', $uri, [], [], [],
            $server + ['CONTENT_TYPE' => 'application/json'] + collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all(), $body);
        $big = json_encode(['event_name' => 'app.market.subscription.active', 'store_id' => 61, 'pad' => str_repeat('x', 5 * 1024 * 1024)]);
        foreach ([['/zid/webhooks/app', $app], ['/zid/webhooks/store/v1/order.create', $basic]] as [$uri, $h]) {
            $send($uri, $h, '{not json')->assertStatus(400);
            $send($uri, $h, 'null')->assertStatus(400);
            $send($uri, $h, '[1,2]')->assertStatus(400);
            $send($uri, $h, $big)->assertStatus(413);
            $send($uri, $h, '{}', ['CONTENT_LENGTH' => (string) (2 * 1024 * 1024)])->assertStatus(413);
        }
        $send('/zid/webhooks/app', $app, json_encode(['event_name' => ['x'], 'store_id' => 61]))->assertStatus(400);
        $send('/zid/webhooks/app', $app, json_encode(['event_name' => 'app.market.subscription.warning', 'store_id' => [61],
            'start_date' => ['x'], 'end_date' => ['a' => 1], 'plan_id' => [1], 'envelope' => 'x']))->assertOk();
        $send('/zid/webhooks/app', $app, json_encode(['action' => 'usage_based_subscription_payment_success', 'envelope' => ['store_id' => '61']]))->assertOk();
        $send('/zid/webhooks/store/v1/order.create', $basic, json_encode(['id' => [1, 2], 'updated_at' => ['t' => 1], 'data' => 'x', 'event' => ['y']]))->assertOk();
        // NoSQL-style operator objects are just data: hashed into the dedupe key, never interpreted
        $send('/zid/webhooks/store/v1/order.create', $basic, json_encode(['id' => ['$ne' => 1], 'updated_at' => ['$gt' => '']]))->assertOk();
        $send('/zid/webhooks/app', $app, json_encode(['event_name' => 'app.market.subscription.renew', 'store_id' => ['$ne' => 1]]))->assertOk();
        $send('/zid/webhooks/app', $app, json_encode(['event_name' => ['$ne' => 1], 'store_id' => 61]))->assertStatus(400);
        $send('/zid/webhooks/app', [], $big)->assertUnauthorized();   // unauthenticated stays 401
        $this->assertSame(5, ZidWebhookEvent::count());
    }

    public function test_context_token_works_for_non_embedded_installs_and_dies_with_a_reinstall(): void
    {
        $store = $this->makeStore(62);
        $store->forceFill(['installed_at' => now()->subHour(), 'embedded_token' => null])->save();
        $ctx = \ZidDevKit\Laravel\EmbeddedContext::issue($store, 'en');
        $this->getJson('/zid/embedded/api/me', ['X-Zid-Context' => $ctx])->assertOk()->assertJsonPath('store_id', 62);
        $this->getJson('/zid/embedded/api/export', ['X-Zid-Context' => $ctx])->assertOk();
        $store->forceFill(['installed_at' => now()])->save();   // a later install
        $this->getJson('/zid/embedded/api/me', ['X-Zid-Context' => $ctx])->assertUnauthorized();
        // the package's own non-embedded landing page issues a context the iframe APIs accept
        Bus::fake([RegisterStoreWebhooks::class]);
        $this->fakeZid(63);
        $this->get('/zid/oauth/callback?code=abc')->assertRedirect(route('zid.home'));
        $home = $this->get('/zid/home')->assertOk();
        preg_match('/name="zid-context" content="([^"]+)"/', $home->getContent(), $m);
        $this->getJson('/zid/embedded/api/me', ['X-Zid-Context' => html_entity_decode($m[1])])->assertOk()->assertJsonPath('store_id', 63);
    }

    public function test_reinstall_after_app_key_change_gets_fresh_webhook_credentials(): void
    {
        $store = $this->makeStore(64);
        $store->forceFill(['status' => 'uninstalled', 'webhook_password_previous' => 'old-prev', 'webhook_password_previous_until' => now()->addDay()])->save();
        $new = new \Illuminate\Encryption\Encrypter(random_bytes(32), 'aes-256-cbc');
        $this->app->instance('encrypter', $new);
        \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
        \Illuminate\Database\Eloquent\Model::encryptUsing($new);
        try {
            Bus::fake([RegisterStoreWebhooks::class, ProcessWebhookEvent::class]);
            $this->withHeaders(['Authorization' => 'Basic '.base64_encode('zid_64:pw-64')])
                ->postJson('/zid/webhooks/store/v1/order.create', ['id' => 1])->assertUnauthorized();   // unreadable password: 401, not 500

            $this->fakeZid(64, 'k');
            $this->get('/zid/oauth/callback?code=abc')->assertRedirect(route('zid.home'));
            $fresh = ZidStore::where('store_id', 64)->first();
            $this->assertSame('active', $fresh->status);
            $this->assertSame('auth-k', $fresh->authorization_token);
            $this->assertSame(48, strlen($fresh->webhook_password));
            $this->assertNull($fresh->webhook_password_previous);
            Bus::assertDispatched(RegisterStoreWebhooks::class, fn ($job) => $job->replace === true);

            $calls = [];
            $base = route('zid.webhooks.store');
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(function (\Illuminate\Http\Client\Request $r) use (&$calls, $base) {
                $calls[] = [$r->method(), $r->url(), $r->data()];

                return Http::response($r->method() === 'GET' ? ['data' => [['event' => 'order.create', 'target_url' => $base.'/order.create']]] : []);
            });
            config(['zid.store_webhooks' => ['order.create']]);
            (new RegisterStoreWebhooks($fresh->id, true))->handle();
            $this->assertSame(['GET', 'DELETE', 'POST'], array_column($calls, 0));
            $this->assertSame($fresh->webhook_password, $calls[2][2]['password']);
        } finally {
            \Illuminate\Database\Eloquent\Model::encryptUsing(null);
        }
    }

    public function test_install_command_adds_a_commented_admin_token_line(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'zidenv');
        file_put_contents($file, "APP_NAME=x\n");
        $env = new \ZidDevKit\Laravel\Console\EnvFile($file);
        $this->assertTrue($env->addCommented('ZID_ADMIN_TOKEN', 'owner console'));
        $this->assertFalse($env->addCommented('ZID_ADMIN_TOKEN', 'owner console'));
        $this->assertStringContainsString("# ZID_ADMIN_TOKEN=\n", file_get_contents($file));
        $this->assertNull($env->get('ZID_ADMIN_TOKEN'));
        @unlink($file);
    }

    private function makeStore(int $storeId): ZidStore
    {
        return ZidStore::create([
            'store_id' => $storeId, 'name' => "Store $storeId", 'language' => 'ar', 'status' => 'active',
            'authorization_token' => "auth-$storeId", 'manager_token' => "mgr-$storeId", 'refresh_token' => "ref-$storeId",
            'expires_at' => now()->addYear(), 'refreshed_at' => now(),
            'webhook_username' => "zid_$storeId", 'webhook_password' => 'pw-'.$storeId,
        ]);
    }
}
