<?php

namespace Tests\Feature\Zid;

use App\Zid\Recipes\Shipping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use ZidDevKit\Laravel\Events\ZidEvent;
use ZidDevKit\Laravel\Models\ZidStore;

/**
 * The shipping recipe (skills/zid-dev/assets/recipes/shipping/Shipping.php) inside a real Laravel app: Zid's API and
 * the carrier are faked. CI sets ZDK_ROOT to the kit so the recipe file can be loaded.
 */
class ShippingRecipeTest extends TestCase
{
    use RefreshDatabase;

    private array $order;

    private array $zidCalls = [];

    private array $carrierCalls = [];

    private int $carrierStatus = 201;

    protected function setUp(): void
    {
        parent::setUp();
        $recipe = rtrim((string) getenv('ZDK_ROOT'), '/').'/skills/zid-dev/assets/recipes/shipping/Shipping.php';
        if (! is_file($recipe)) {
            $this->markTestSkipped('ZDK_ROOT is not set to the Zid DevKit folder');
        }
        require_once $recipe;
        config(['zid.api_url' => 'https://api.zid.sa/v1', 'zid.oauth_url' => 'https://oauth.zid.sa']);
        foreach (['CARRIER_API_URL' => 'https://carrier.test/v1', 'CARRIER_API_KEY' => 'k', 'CARRIER_WEBHOOK_SECRET' => 'hook-secret',
            'ZID_INVENTORY_ADDRESS_ID' => '8f0c3f3e-1111-4c2a-9a55-1a2b3c4d5e6f', 'ZID_CARRIER_DELIVERY_OPTION_ID' => ''] as $k => $v) {
            putenv("$k=$v");
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
        ZidStore::create(['store_id' => 55, 'name' => 'Store 55', 'language' => 'ar', 'status' => 'active',
            'authorization_token' => 'auth-55', 'manager_token' => 'mgr-55', 'refresh_token' => 'ref-55',
            'expires_at' => now()->addYear(), 'refreshed_at' => now(), 'webhook_username' => 'zid_55', 'webhook_password' => 'pw-55']);
        $this->order = ['id' => 7, 'code' => '7', 'order_status' => ['code' => 'ready'], 'payment_status' => 'pending',
            'payment' => ['method' => ['code' => 'zid_cod', 'type' => 'cod']], 'order_total' => 391.0, 'currency_code' => 'SAR',
            'customer' => ['name' => 'نورة', 'mobile' => '966551234567'],
            'shipping' => ['method' => ['id' => 77, 'tracking' => ['number' => null]],
                'address' => ['city' => ['name' => 'الرياض'], 'country' => ['code' => 'SA']]],
            'products' => [['sku' => 'A', 'name' => 'تمر', 'quantity' => 2, 'price' => 85, 'weight' => 1.1]]];
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_starts_with($url, 'https://carrier.test/v1/shipments')) {
                $this->carrierCalls[] = [$url, $r->data()];
                if ($this->carrierStatus >= 400) {
                    return Http::response(['error' => 'address_not_covered', 'message' => 'Outside coverage'], $this->carrierStatus);
                }

                return Http::response(['tracking_number' => 'ZDK123456789', 'tracking_url' => 'https://carrier.test/t/ZDK123456789',
                    'label_url' => 'https://carrier.test/v1/labels/ZDK123456789.pdf', 'status' => 'created'], 201);
            }
            if (str_contains($url, '/managers/store/orders/7/view')) {
                return Http::response(['order' => $this->order]);
            }
            if (str_contains($url, '/managers/store/orders/7/')) {
                $this->zidCalls[] = [basename(parse_url($url, PHP_URL_PATH)), $r->data()];
                if (str_ends_with($url, 'change-order-status')) {
                    $this->order['order_status']['code'] = $r->data()['order_status'];
                    if ($tn = $r->data()['tracking_number'] ?? null) {
                        $this->order['shipping']['method']['tracking']['number'] = $tn;
                    }
                }

                return Http::response(['order' => $this->order]);
            }

            return Http::response([], 404);
        });
        Shipping::register(['webhook_url' => 'https://app.test/carrier/webhook']);
        Route::post('/carrier/webhook', [Shipping::class, 'carrierWebhook']);
    }

    private function fire(): void
    {
        ZidEvent::fire('store', 'order.status.update', ZidStore::where('store_id', 55)->first(), ['id' => 7]);
    }

    public function test_ready_books_once_and_writes_waybill_back(): void
    {
        $this->fire();
        $this->assertCount(1, $this->carrierCalls);
        $sent = $this->carrierCalls[0][1];
        $this->assertSame(['55:7', 391.0, 2.2, 'hook-secret'], [$sent['reference'], $sent['cod_amount'], $sent['parcels'][0]['weight_kg'], $sent['webhook_secret']]);
        [$what, $body] = end($this->zidCalls);
        $this->assertSame('change-order-status', $what);
        $this->assertSame(['ready', 'ZDK123456789', 'https://carrier.test/v1/labels/ZDK123456789.pdf', '8f0c3f3e-1111-4c2a-9a55-1a2b3c4d5e6f'],
            [$body['order_status'], $body['tracking_number'], $body['waybill_url'], $body['inventory_address_id']]);
        $this->fire();                                           // our own update coming back → no second shipment
        $this->assertCount(1, $this->carrierCalls);
    }

    public function test_carrier_updates_move_the_order_and_need_the_secret(): void
    {
        $this->fire();
        $hook = ['reference' => '55:7', 'status' => 'picked_up'];
        $this->postJson('/carrier/webhook', $hook)->assertUnauthorized();
        $this->postJson('/carrier/webhook', $hook, ['X-Carrier-Secret' => 'nope'])->assertUnauthorized();
        $this->postJson('/carrier/webhook', $hook, ['X-Carrier-Secret' => 'hook-secret'])->assertOk()->assertJson(['status' => 'indelivery']);
        $this->assertSame('indelivery', $this->order['order_status']['code']);
        $this->postJson('/carrier/webhook', ['reference' => '55:7', 'status' => 'delivered'], ['X-Carrier-Secret' => 'hook-secret'])->assertJson(['status' => 'delivered']);
        $this->postJson('/carrier/webhook', ['reference' => '55:7', 'status' => 'delivered'], ['X-Carrier-Secret' => 'hook-secret'])->assertJson(['unchanged' => 'delivered']);
        $this->postJson('/carrier/webhook', ['reference' => '99:7', 'status' => 'delivered'], ['X-Carrier-Secret' => 'hook-secret'])->assertNotFound();
    }

    public function test_refusal_leaves_a_comment_and_cancel_cancels(): void
    {
        $this->carrierStatus = 422;
        $this->fire();
        $this->assertSame(['add-order-comment', ['comment' => 'Shipping: Outside coverage']], end($this->zidCalls));
        $this->assertSame('ready', $this->order['order_status']['code']);
        $this->carrierStatus = 201;
        $this->fire();
        $this->order['order_status']['code'] = 'cancelled';
        $this->fire();
        $this->assertStringEndsWith('/shipments/ZDK123456789/cancel', end($this->carrierCalls)[0]);
    }
}
