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
