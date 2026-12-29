<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PartnerStore;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// Partner API used by outside stores such as AddaBuy (X-RB-API-KEY / X-RB-API-SECRET).
class PartnerApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private PartnerStore $store;
    private Product $product;
    private Product $hidden;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([1 => ['Pending', 'pending'], 7 => ['Cancelled', 'cancelled'], 9 => ['Delivered', 'delivered']] as $id => [$name, $type]) {
            OrderStatus::updateOrCreate(['id' => $id], ['name' => $name, 'type' => $type, 'is_active' => true]);
        }

        $this->owner = User::factory()->create(['user_type' => 'reseller', 'banned' => 0]);
        $this->store = PartnerStore::create([
            'user_id' => $this->owner->id,
            'store_name' => 'AddaBuy',
            'api_key' => PartnerStore::generateApiKey(),
            'api_secret' => PartnerStore::generateApiSecret(),
            'webhook_url' => 'https://addabuy.test/api/webhooks/resellerbrain',
            'webhook_secret' => 'rb_whsec_test',
            'is_active' => true,
        ]);

        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'banned' => 0]);
        $vendor = Vendor::create(['user_id' => $vendorUser->id, 'shop_name' => 'Shop', 'is_active' => true]);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);

        $this->product = Product::create([
            'name' => 'Cooker', 'slug' => 'cooker', 'vendor_id' => $vendor->id, 'category_id' => $category->id,
            'unit_price' => 700, 'admin_price' => 750, 'current_stock' => 5, 'published' => 1, 'approved' => 1,
        ]);
        $this->hidden = Product::create([
            'name' => 'Old pan', 'slug' => 'old-pan', 'vendor_id' => $vendor->id, 'category_id' => $category->id,
            'unit_price' => 100, 'admin_price' => 150, 'current_stock' => 5, 'published' => 0, 'approved' => 1,
        ]);

        Http::fake();
    }

    private function headers(): array
    {
        return ['X-RB-API-KEY' => $this->store->api_key, 'X-RB-API-SECRET' => $this->store->api_secret];
    }

    private function orderBody(array $override = []): array
    {
        return array_merge([
            'external_order_id' => 'AB-1001',
            'customer_name' => 'Rahim',
            'customer_phone' => '01700000000',
            'shipping_address' => 'House 1, Road 2',
            'district' => 'Jashore',
            'shipping_fee' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'selling_price' => 1000]],
        ], $override);
    }

    public function test_wrong_secret_is_refused(): void
    {
        $this->getJson('/api/partner/v1/products', ['X-RB-API-KEY' => $this->store->api_key, 'X-RB-API-SECRET' => 'nope'])
            ->assertStatus(401);
    }

    public function test_keys_of_a_blocked_account_stop_working_until_it_is_active_again(): void
    {
        $this->owner->update(['banned' => 1]);
        foreach (['auth/verify', 'categories', 'products', "products/{$this->product->id}", 'orders/AB-1001/status'] as $path) {
            $this->getJson("/api/partner/v1/{$path}", $this->headers())->assertForbidden()->assertJsonMissingPath('data');
        }
        $this->postJson('/api/partner/v1/orders/create', $this->orderBody(), $this->headers())->assertForbidden();
        $this->postJson('/api/partner/v1/webhook/test', [], $this->headers())->assertForbidden();
        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($this->store->fresh()->last_sync_at);
        // A wrong secret does not reveal that the account is blocked.
        $this->getJson('/api/partner/v1/products', ['X-RB-API-SECRET' => 'nope'] + $this->headers())->assertUnauthorized();

        $this->owner->update(['banned' => 0]);
        $this->postJson('/api/partner/v1/orders/create', $this->orderBody(), $this->headers())->assertCreated();
    }

    public function test_catalog_lists_only_published_products_and_hides_vendor_price(): void
    {
        $res = $this->getJson('/api/partner/v1/products', $this->headers())->assertOk();

        $products = $res->json('data.products');
        $this->assertCount(1, $products);
        $this->assertSame($this->product->id, $products[0]['id']);
        $this->assertEquals(750, $products[0]['admin_price']);
        $this->assertTrue($products[0]['available']);
        // Suggested price is above wholesale, never the vendor's 700.
        $this->assertGreaterThan(750, $products[0]['suggested_price']);
        $this->assertArrayNotHasKey('unit_price', $products[0]);
    }

    public function test_categories_carry_parent_so_partners_can_rebuild_the_tree(): void
    {
        $kitchen = Category::where('slug', 'kitchen')->firstOrFail();
        $cookers = Category::create(['name' => 'Cookers', 'slug' => 'cookers', 'parent_id' => $kitchen->id, 'level' => 1]);
        $lost = Category::create(['name' => 'Lost', 'slug' => 'lost', 'parent_id' => 99999, 'level' => 1]);

        $rows = collect($this->getJson('/api/partner/v1/categories', $this->headers())->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(0, $rows[$kitchen->id]['parent_id']);
        $this->assertSame($kitchen->id, $rows[$cookers->id]['parent_id']);
        $this->assertSame(1, $rows[$cookers->id]['level']);
        $this->assertSame(0, $rows[$lost->id]['parent_id']); // parent deleted: shown at the top
    }

    public function test_variants_carry_names_values_and_stock(): void
    {
        $size = Attribute::create(['name' => 'Size', 'status' => 1]);
        $large = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'Large', 'status' => 1]);
        $pa = ProductAttribute::create([
            'product_id' => $this->product->id, 'attribute_id' => $size->id,
            'attribute_value_id' => $large->id, 'stock' => 3, 'is_active' => true,
        ]);

        $v = $this->getJson("/api/partner/v1/products/{$this->product->id}", $this->headers())
            ->assertOk()->json('data.variants.0');

        $this->assertSame($pa->id, $v['id']);
        $this->assertSame('Size', $v['attribute']);
        $this->assertSame('Large', $v['value']);
        $this->assertSame(3, $v['stock']);
    }

    public function test_ids_lookup_reports_unpublished_and_missing_products(): void
    {
        $res = $this->getJson("/api/partner/v1/products?ids={$this->product->id},{$this->hidden->id},999999", $this->headers())
            ->assertOk();

        $this->assertSame([$this->product->id], array_column($res->json('data.products'), 'id'));
        $this->assertEqualsCanonicalizing([$this->hidden->id, 999999], $res->json('data.unavailable_ids'));
    }

    public function test_order_uses_panel_money_rules(): void
    {
        $res = $this->postJson('/api/partner/v1/orders/create', $this->orderBody(), $this->headers())
            ->assertStatus(201);

        // Outside Dhaka: 130 delivery, whatever the client sent.
        $this->assertEquals(130, $res->json('data.delivery_charge'));
        $this->assertEquals(1130, $res->json('data.total_cod'));
        // 1000 − 750 − 1% of 1130 = 238.70
        $this->assertEquals(238.70, $res->json('data.reseller_profit'));
        // New account: deposit asked, pay later.
        $this->assertTrue($res->json('data.advance_required'));
        $this->assertSame('pending', $res->json('data.advance_status'));

        $order = Order::where('order_number', $res->json('data.order_number'))->firstOrFail();
        $this->assertSame($this->owner->id, (int) $order->user_id);
        $this->assertEquals(238.70, (float) $order->reseller_profit);
        $this->assertEquals(238.70, (float) $order->items()->sum('line_total_reseller_profit'));
        // Stock is not taken at Pending (same as panel orders).
        $this->assertSame(5, (int) $this->product->fresh()->current_stock);
    }

    public function test_dhaka_delivery_is_70(): void
    {
        $res = $this->postJson('/api/partner/v1/orders/create', $this->orderBody(['district' => 'Dhaka']), $this->headers())
            ->assertStatus(201);
        $this->assertEquals(70, $res->json('data.delivery_charge'));
    }

    public function test_same_external_order_is_booked_once(): void
    {
        $this->postJson('/api/partner/v1/orders/create', $this->orderBody(), $this->headers())->assertStatus(201);
        $this->postJson('/api/partner/v1/orders/create', $this->orderBody(), $this->headers())->assertStatus(409);
        $this->assertSame(1, Order::count());
    }

    public function test_unpublished_product_and_price_below_wholesale_are_refused(): void
    {
        $this->postJson('/api/partner/v1/orders/create', $this->orderBody([
            'items' => [['product_id' => $this->hidden->id, 'quantity' => 1, 'selling_price' => 500]],
        ]), $this->headers())->assertStatus(422);

        $this->postJson('/api/partner/v1/orders/create', $this->orderBody([
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'selling_price' => 700]],
        ]), $this->headers())->assertStatus(422);

        $this->assertSame(0, Order::count());
    }

    public function test_products_of_an_inactive_vendor_are_not_sold(): void
    {
        $this->product->vendor->update(['is_active' => false]);

        $this->getJson('/api/partner/v1/products', $this->headers())->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson("/api/partner/v1/products/{$this->product->id}", $this->headers())->assertNotFound();
        $this->getJson("/api/partner/v1/products?ids={$this->product->id}", $this->headers())
            ->assertOk()->assertJsonPath('data.unavailable_ids', [$this->product->id]);
        $this->postJson('/api/partner/v1/orders/create', $this->orderBody(), $this->headers())->assertStatus(422);
    }

    public function test_variant_must_belong_to_the_product(): void
    {
        $size = Attribute::create(['name' => 'Size', 'status' => 1]);
        $val = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'L', 'status' => 1]);
        $other = ProductAttribute::create([
            'product_id' => $this->hidden->id, 'attribute_id' => $size->id, 'attribute_value_id' => $val->id, 'stock' => 1,
        ]);

        $this->postJson('/api/partner/v1/orders/create', $this->orderBody([
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'selling_price' => 1000, 'attribute_id' => $other->id]],
        ]), $this->headers())->assertStatus(422);
    }

    public function test_status_change_sends_signed_webhook(): void
    {
        $number = $this->postJson('/api/partner/v1/orders/create', $this->orderBody(), $this->headers())
            ->json('data.order_number');

        Order::where('order_number', $number)->firstOrFail()->update(['status' => 7]);
        app()->terminate(); // afterResponse jobs run here

        Http::assertSent(function ($request) use ($number) {
            $body = $request->body();
            $data = json_decode($body, true);
            return $request->url() === 'https://addabuy.test/api/webhooks/resellerbrain'
                && $data['event'] === 'order.status_changed'
                && $data['data']['order_number'] === $number
                && $data['data']['external_order_id'] === 'AB-1001'
                && $data['data']['status_type'] === 'cancelled'
                && $request->header('X-RB-Signature')[0] === hash_hmac('sha256', $body, 'rb_whsec_test');
        });
    }

    public function test_price_change_sends_product_webhook(): void
    {
        $this->product->update(['admin_price' => 800]);
        app()->terminate();

        Http::assertSent(fn ($r) => json_decode($r->body(), true)['event'] === 'product.updated'
            && json_decode($r->body(), true)['data']['product_id'] === $this->product->id);
    }
}
