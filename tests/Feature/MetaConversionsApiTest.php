<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\LandingPageOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\ResellerProductPage;
use App\Models\ResellerStoreProfile;
use App\Models\User;
use App\Service\ApiTokenService;
use App\Service\MetaConversionsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Facebook Pixel phase 2: owner-only store edits, Conversions API token, Purchase + Delivered events. */
class MetaConversionsApiTest extends TestCase
{
    use RefreshDatabase;

    private const PIXEL = '123456789012345';
    private const TOKEN = 'EAAtesttoken123';

    private User $reseller;
    private ResellerStoreProfile $profile;
    private ResellerProductPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reseller = $this->user('dropshipper');
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen', 'order_level' => 1, 'commision_rate' => 0]);
        $product = Product::create([
            'name' => 'Multi Cooker', 'slug' => 'multi-cooker', 'added_by' => 'admin', 'vendor_id' => \App\Models\Vendor::create(['user_id' => $this->reseller->id, 'shop_name' => 'Shop', 'is_active' => true])->id,
            'category_id' => $category->id, 'unit_price' => 500, 'admin_price' => 550, 'max_resell_price' => 1500,
            'purchase_price' => 450, 'published' => 1, 'approved' => 1,
        ]);
        $this->profile = ResellerStoreProfile::create(['reseller_id' => $this->reseller->id, 'shop_name' => 'Pixel Shop']);
        $this->page = ResellerProductPage::create([
            'reseller_id' => $this->reseller->id, 'product_id' => $product->id, 'slug' => 'multi-cooker-1',
            'selling_price' => 1200, 'delivery_charge' => 60, 'published_status' => 'published',
        ]);
    }

    private function user(string $type): User
    {
        return User::create([
            'name' => ucfirst($type) . ' User', 'email' => $type . '_' . uniqid() . '@example.com', 'password' => bcrypt('password123'),
            'role' => $type, 'user_type' => $type, 'banned' => 0,
        ]);
    }

    private function auth(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function connect(): void
    {
        $this->profile->update(['facebook_pixel_id' => self::PIXEL, 'facebook_capi_token' => self::TOKEN]);
    }

    private function placeOrder(array $extra = [])
    {
        return $this->withHeaders(['User-Agent' => 'TestBrowser/1.0'])->postJson('/api/landing-page-orders/add', array_merge([
            'reseller_product_page_id' => $this->page->id,
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01711-111111',
            'customer_address' => 'Mirpur, Dhaka',
            'quantity' => 1,
        ], $extra));
    }

    private function graphOk(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1, 'fbtrace_id' => 'x'])]);
    }

    public function test_only_the_owner_or_an_admin_can_edit_a_store(): void
    {
        $other = $this->user('dropshipper');
        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['facebook_pixel_id' => '999999999999999'], $this->auth($other))
            ->assertStatus(403);
        $this->postJson('/api/reseller-store-profiles/add', ['reseller_id' => $this->reseller->id], $this->auth($other))
            ->assertStatus(403);
        $this->assertNull($this->profile->fresh()->facebook_pixel_id);

        // Owner can't hand the store to someone else; admin can edit.
        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['reseller_id' => $other->id, 'shop_name' => 'Mine'], $this->auth($this->reseller))
            ->assertOk();
        $this->assertSame($this->reseller->id, (int) $this->profile->fresh()->reseller_id);

        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['shop_name' => 'By admin'], $this->auth($this->user('admin')))
            ->assertOk();
        $this->assertSame('By admin', $this->profile->fresh()->shop_name);
    }

    public function test_token_is_stored_encrypted_and_never_returned(): void
    {
        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", [
            'facebook_pixel_id' => self::PIXEL, 'facebook_capi_token' => '  ' . self::TOKEN . '  ',
        ], $this->auth($this->reseller))
            ->assertOk()
            ->assertJsonPath('data.facebook_capi_connected', true)
            ->assertJsonMissingPath('data.facebook_capi_token');

        $raw = DB::table('reseller_store_profiles')->where('id', $this->profile->id)->value('facebook_capi_token');
        $this->assertNotSame(self::TOKEN, $raw);
        $this->assertSame(self::TOKEN, $this->profile->fresh()->facebook_capi_token);

        // Public endpoints never carry it.
        $this->assertStringNotContainsString(self::TOKEN, $this->getJson("/api/reseller-product-pages/slug/{$this->page->slug}")->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $this->getJson("/api/reseller-store-profiles/reseller/{$this->reseller->id}")->getContent());

        // Saving other fields keeps it; the clear flag removes it.
        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['shop_name' => 'X', 'facebook_capi_token' => ''], $this->auth($this->reseller))->assertOk();
        $this->assertSame(self::TOKEN, $this->profile->fresh()->facebook_capi_token);
        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['clear_facebook_capi_token' => true], $this->auth($this->reseller))
            ->assertOk()->assertJsonPath('data.facebook_capi_connected', false);
        $this->assertNull($this->profile->fresh()->facebook_capi_token);
    }

    public function test_order_sends_a_server_side_purchase_matching_the_browser_event(): void
    {
        $this->connect();
        $this->graphOk();

        $res = $this->placeOrder(['fbclid' => 'CLICK1', 'fbp' => 'fb.1.111.222', 'page_url' => 'https://resellerbrain.com/store/product/multi-cooker-1?fbclid=CLICK1'])
            ->assertStatus(201)
            ->assertJsonMissingPath('data.client_ip')
            ->assertJsonMissingPath('data.fbp');
        $id = $res->json('data.id');

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $r) use ($id) {
            $e = $r['data'][0];

            return str_contains($r->url(), '/' . self::PIXEL . '/events')
                && $r['access_token'] === self::TOKEN
                && $e['event_name'] === 'Purchase'
                && $e['event_id'] === 'lpo_' . $id
                && $e['action_source'] === 'website'
                && $e['user_data']['ph'] === [hash('sha256', '8801711111111')]
                && $e['user_data']['fn'] === [hash('sha256', 'rahim')]
                && $e['user_data']['client_user_agent'] === 'TestBrowser/1.0'
                && $e['user_data']['fbp'] === 'fb.1.111.222'
                && str_ends_with($e['user_data']['fbc'], '.CLICK1')
                && $e['custom_data']['currency'] === 'BDT'
                && (float) $e['custom_data']['value'] === 1260.0
                && $e['event_source_url'] === 'https://resellerbrain.com/store/product/multi-cooker-1?fbclid=CLICK1';
        });

        $order = LandingPageOrder::find($id);
        $this->assertNotNull($order->meta_purchase_sent_at);
        $this->assertNull($order->meta_last_error);
    }

    public function test_no_token_means_no_server_event_and_meta_errors_never_break_the_order(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.', 'code' => 190]], 400)]);

        $this->profile->update(['facebook_pixel_id' => self::PIXEL]);
        $this->placeOrder()->assertStatus(201);
        Http::assertNothingSent();

        $this->connect();
        $id = $this->placeOrder()->assertStatus(201)->json('data.id');
        $order = LandingPageOrder::find($id);
        $this->assertNull($order->meta_purchase_sent_at);
        $this->assertStringContainsString('Invalid OAuth access token', $order->meta_last_error);
    }

    public function test_delivered_event_once_when_the_courier_delivers(): void
    {
        $this->connect();
        $this->graphOk();
        $lpoId = $this->placeOrder()->json('data.id');

        $order = Order::create(['user_id' => $this->reseller->id, 'order_number' => 'ORD-META-1', 'status' => 4, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 1200, 'reseller_price' => 1200,
            'reseller_profit' => 200, 'shipping_fee' => 60, 'discount' => 0, 'total' => 1260, 'remaining_cod' => 1260]);
        LandingPageOrder::whereKey($lpoId)->update(['order_id' => $order->id]);

        // Not delivered yet: nothing.
        $order->update(['status' => 5]);
        $this->app->terminate();
        Http::assertSentCount(1); // only the Purchase

        $order->update(['status' => 6]);
        $this->app->terminate();
        $order->update(['status' => 10]);
        $this->app->terminate();

        $delivered = collect(Http::recorded())->filter(fn ($pair) => $pair[0]['data'][0]['event_name'] === 'Delivered');
        $this->assertCount(1, $delivered);
        $e = $delivered->first()[0]['data'][0];
        $this->assertSame('lpo_delivered_' . $lpoId, $e['event_id']);
        $this->assertSame('website', $e['action_source']);
        $this->assertNotNull(LandingPageOrder::find($lpoId)->meta_delivered_sent_at);
    }

    public function test_send_test_event_with_the_events_manager_code(): void
    {
        $this->graphOk();

        $this->postJson("/api/reseller-store-profiles/{$this->profile->id}/meta-test", ['test_event_code' => 'TEST123'], $this->auth($this->reseller))
            ->assertStatus(422); // not connected yet

        $this->connect();
        $this->postJson("/api/reseller-store-profiles/{$this->profile->id}/meta-test", ['test_event_code' => 'TEST123'], $this->auth($this->user('dropshipper')))
            ->assertStatus(403);

        $this->postJson("/api/reseller-store-profiles/{$this->profile->id}/meta-test", ['test_event_code' => 'TEST123'], $this->auth($this->reseller))
            ->assertOk()
            ->assertJsonPath('data.events_received', 1);
        Http::assertSent(fn (HttpRequest $r) => $r['test_event_code'] === 'TEST123' && $r['data'][0]['event_name'] === 'PageView');
    }

    public function test_bangladesh_phone_normalisation(): void
    {
        $this->assertSame('8801711111111', MetaConversionsService::normalizePhone('01711-111111'));
        $this->assertSame('8801711111111', MetaConversionsService::normalizePhone('+880 1711 111111'));
        $this->assertSame('8801711111111', MetaConversionsService::normalizePhone('1711111111'));
        $this->assertNull(MetaConversionsService::normalizePhone(''));
    }
}
