<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\LandingPageOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductClicks;
use App\Models\RelatedProduct;
use App\Models\ResellerProductPage;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WishList;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A product whose vendor is switched off (or that is not approved) can't be ordered from anywhere. */
class InactiveVendorOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $dropshipper;
    private Vendor $vendor;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\OrderStatus::updateOrCreate(['id' => 1], ['name' => 'Pending', 'type' => 'pending', 'is_active' => true]);
        $this->dropshipper = $this->person('dropshipper');
        $this->vendor = Vendor::create(['user_id' => $this->person('vendor')->id, 'shop_name' => 'Off Shop', 'is_active' => true]);
        $this->product = Product::create([
            'name' => 'Grinder', 'vendor_id' => $this->vendor->id, 'category_id' => 1, 'sku' => 'g1', 'slug' => 'grinder',
            'unit_price' => 620, 'admin_price' => 651, 'max_resell_price' => 1200, 'current_stock' => 10, 'published' => 1, 'approved' => 1,
        ]);
    }

    private function person(string $role): User
    {
        return User::create(['name' => $role, 'email' => uniqid($role) . '@example.com', 'password' => 'x', 'role' => $role, 'user_type' => $role, 'banned' => 0]);
    }

    private function as(User $user): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . $this->token($user));
    }

    private function token(User $user): string
    {
        return ApiTokenService::create($user, ['basic'], 1, 'test')['plain'];
    }

    private function vendorOff(): void
    {
        $this->vendor->update(['is_active' => false]);
    }

    private function checkoutData(array $extra = []): array
    {
        return $extra + ['user_id' => $this->dropshipper->id, 'customer_name' => 'C', 'customer_phone' => '01700000000',
            'shipping_address' => 'Dhaka', 'district' => 'Dhaka', 'delivery_charge' => 70];
    }

    private function quickOrder(): array
    {
        return $this->checkoutData(['product_id' => $this->product->id, 'qty' => 1, 'reseller_price' => 800]);
    }

    public function test_quick_order_works_until_the_vendor_is_switched_off(): void
    {
        $this->as($this->dropshipper)->postJson('/api/orders/checkout', $this->quickOrder())->assertSuccessful();
        $this->assertSame(1, Order::count());

        $this->vendorOff();
        $res = $this->as($this->dropshipper)->postJson('/api/orders/checkout', $this->quickOrder())->assertStatus(422);
        $this->assertStringContainsString('Grinder', $res->json('message'));
        $this->assertSame(1, Order::count());
    }

    public function test_an_unapproved_product_cannot_be_ordered(): void
    {
        $this->product->update(['approved' => 0]);
        $this->as($this->dropshipper)->postJson('/api/orders/checkout', $this->quickOrder())->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_cart_refuses_it_and_an_old_cart_cannot_check_out(): void
    {
        $add = ['user_id' => $this->dropshipper->id, 'product_id' => $this->product->id, 'qty' => 1, 'reseller_price' => 800];
        $this->as($this->dropshipper)->postJson('/api/carts/items/add', $add)->assertStatus(201);
        $this->vendorOff();

        $this->as($this->dropshipper)->postJson('/api/carts/items/add', $add)->assertStatus(422)
            ->assertJsonPath('message', Product::NOT_ORDERABLE_MESSAGE);
        $this->as($this->dropshipper)->getJson('/api/carts/active/' . $this->dropshipper->id)
            ->assertOk()->assertJsonPath('data.items.0.product.is_orderable', false);
        $this->as($this->dropshipper)->postJson('/api/orders/checkout', $this->checkoutData())->assertStatus(422);
        $this->assertSame(0, Order::count());
        $this->assertSame(1, CartItem::count());
    }

    public function test_landing_page_and_pass_to_resellerbrain_refuse_it(): void
    {
        $page = ResellerProductPage::create(['reseller_id' => $this->dropshipper->id, 'product_id' => $this->product->id,
            'slug' => 'my-grinder', 'selling_price' => 850, 'delivery_charge' => 70, 'published_status' => 'published']);
        $body = ['reseller_product_page_id' => $page->id, 'customer_name' => 'C', 'customer_phone' => '01700000000', 'customer_address' => 'Dhaka'];

        $this->postJson('/api/landing-page-orders/add', $body)->assertStatus(201);
        $this->getJson('/api/reseller-product-pages/slug/my-grinder')->assertOk()->assertJsonPath('data.product.is_orderable', true);
        $this->vendorOff();

        $this->postJson('/api/landing-page-orders/add', $body)->assertStatus(422)->assertJsonPath('message', Product::NOT_ORDERABLE_MESSAGE);
        $this->getJson('/api/reseller-product-pages/slug/my-grinder')->assertOk()->assertJsonPath('data.product.is_orderable', false);
        $this->as($this->dropshipper)->getJson('/api/reseller-product-pages/slug/my-grinder')->assertOk()->assertJsonPath('data.product.is_orderable', false);
        $this->as($this->dropshipper)->postJson('/api/landing-page-orders/pass-order-to-reseller-brain/' . LandingPageOrder::value('id'))->assertStatus(422);
        $this->assertSame(1, LandingPageOrder::count());
        $this->assertSame(0, Order::count());
    }

    public function test_favourites_and_details_mark_it_without_showing_vendor_data(): void
    {
        WishList::create(['user_id' => $this->dropshipper->id, 'product_id' => $this->product->id]);
        $url = '/api/wishlists/list/' . $this->dropshipper->id;
        $this->as($this->dropshipper)->getJson($url)->assertOk()->assertJsonPath('items.0.product.is_orderable', true);
        $this->vendorOff();
        $this->as($this->dropshipper)->getJson($url)->assertOk()->assertJsonPath('items.0.product.is_orderable', false)
            ->assertJsonMissingPath('items.0.product.vendor');
        $this->as($this->dropshipper)->getJson('/api/products/details/' . $this->product->id)
            ->assertOk()->assertJsonPath('data.is_orderable', false);
        $this->as($this->dropshipper)->getJson('/api/products/list')->assertOk()->assertJsonPath('data.data.0.is_orderable', false);
    }

    public function test_leaderboard_and_related_hide_it_from_dropshippers_only(): void
    {
        $other = Product::create(['name' => 'Other', 'vendor_id' => $this->vendor->id, 'category_id' => 1, 'sku' => 'o1', 'slug' => 'other', 'unit_price' => 100, 'admin_price' => 105, 'approved' => 1]);
        ProductClicks::create(['product_id' => $this->product->id, 'page' => 'product_details']);
        RelatedProduct::create(['product_id' => $other->id, 'related_product_id' => $this->product->id, 'status' => 1, 'priority' => 1]);
        $admin = $this->person('admin');
        $counts = fn (User $u) => [
            count($this->as($u)->getJson('/api/product-clicks/leaderboard')->assertOk()->json('data.leaderboard')),
            $this->as($u)->getJson('/api/related-products/list/' . $other->id)->assertOk()->json('count'),
        ];

        $this->assertSame([1, 1], $counts($this->dropshipper));
        $this->vendorOff();
        $this->assertSame([0, 0], $counts($this->dropshipper));
        $this->assertSame([1, 1], $counts($admin));
    }
}
