<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductDiscount;
use App\Models\ProductImage;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Products are changed by admins, product managers and the product's own supplier.
 * Catalogue settings are changed by admins and product managers; suppliers may also add brands
 * and remove brands no other supplier uses.
 */
class CatalogueChangeAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $rival;
    private Vendor $shop;
    private Vendor $rivalShop;
    private Category $category;
    private Brand $brand;
    private Product $product;
    private ProductImage $image;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->user('vendor');
        $this->rival = $this->user('vendor');
        $this->shop = Vendor::create(['user_id' => $this->owner->id, 'shop_name' => 'Own Shop', 'is_active' => true]);
        $this->rivalShop = Vendor::create(['user_id' => $this->rival->id, 'shop_name' => 'Rival Shop', 'is_active' => true]);
        $this->category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->brand = Brand::create(['name' => 'Acme', 'slug' => 'acme']);
        $this->product = $this->product($this->shop);
        $this->image = ProductImage::create(['product_id' => $this->product->id, 'image' => 'a.jpg', 'status' => 'active']);
    }

    private function user(string $type, int $banned = 0): User
    {
        return User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => $banned]);
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    private function product(Vendor $vendor, array $extra = []): Product
    {
        return Product::create($extra + [
            'name' => 'Cooker', 'slug' => 'cooker-' . uniqid(), 'vendor_id' => $vendor->id, 'category_id' => $this->category->id,
            'brand_id' => $this->brand->id, 'unit_price' => 100, 'admin_price' => 120, 'approved' => 1, 'current_stock' => 5,
        ]);
    }

    /** Every change of one existing product. */
    private function productRequests(): array
    {
        $id = $this->product->id;

        return [
            ['POST', "/api/products/update/{$id}", ['unit_price' => 1, 'name' => 'Hijacked']],
            ['POST', "/api/products/update/{$id}", ['current_stock' => 0]],
            ['PATCH', "/api/products/approval/{$id}", ['approved' => 0]],
            ['POST', "/api/products/duplicate/{$id}", []],
            ['POST', "/api/products/images/add/{$id}", ['image' => 1, 'is_primary' => true]],
            ['POST', "/api/products/images/upload/{$id}", []],
            ['DELETE', "/api/products/images/delete/{$this->image->id}", []],
            ['DELETE', "/api/products/delete/{$id}", []],
        ];
    }

    /** Settings shared by the whole shop. */
    private function settingRequests(): array
    {
        $attribute = Attribute::firstOrCreate(['name' => 'Colour']);
        $banner = Banner::first() ?? Banner::forceCreate(['banner_name' => 'Eid']);
        $discount = ProductDiscount::first() ?? ProductDiscount::create(['product_id' => $this->product->id, 'type' => 'flat', 'value' => 5]);

        return [
            ['POST', '/api/categories/create', ['name' => 'New category']],
            ['PUT', "/api/categories/update/{$this->category->id}", ['name' => 'Hijacked']],
            ['DELETE', "/api/categories/delete/{$this->category->id}", []],
            ['PUT', "/api/brands/update/{$this->brand->id}", ['name' => 'Hijacked']],
            ['POST', '/api/attributes/create', ['name' => 'Size']],
            ['PUT', "/api/attributes/update/{$attribute->id}", ['name' => 'Hijacked']],
            ['DELETE', "/api/attributes/delete/{$attribute->id}", []],
            ['POST', '/api/attributes/values/create', ['attribute_id' => $attribute->id, 'value' => 'Red']],
            ['PUT', '/api/attributes/values/update/1', ['value' => 'Red']],
            ['DELETE', '/api/attributes/values/delete/1', []],
            ['POST', '/api/banners/add', ['title' => 'New']],
            ['DELETE', "/api/banners/remove/{$banner->id}", []],
            ['POST', '/api/related-products/add', ['product_id' => $this->product->id, 'related_product_id' => $this->product->id]],
            ['DELETE', '/api/related-products/remove/1', []],
            ['POST', '/api/product-discounts/create', ['product_id' => $this->product->id, 'type' => 'flat', 'value' => 99]],
            ['PUT', "/api/product-discounts/update/{$discount->id}", ['value' => 99]],
            ['DELETE', "/api/product-discounts/delete/{$discount->id}", []],
            ['POST', '/api/shops/create', ['name' => 'Fake']],
            ['POST', '/api/shops/update/1', ['name' => 'Fake']],
            ['PATCH', '/api/shops/status/1', ['status' => 'banned']],
            ['DELETE', '/api/shops/delete/1', []],
        ];
    }

    private function brandRequests(): array
    {
        return [
            ['POST', '/api/brands/create', ['name' => 'New brand']],
            ['DELETE', "/api/brands/delete/{$this->brand->id}", []],
        ];
    }

    private function assertAllRefused(array $requests, ?User $user, string $who): void
    {
        $before = $this->snapshot();
        $headers = $user ? $this->auth($user) : [];
        $wrong = [];
        foreach ($requests as [$method, $url, $data]) {
            $status = $this->json($method, $url, $data, $headers)->status();
            if ($status !== ($user ? 403 : 401)) {
                $wrong[] = "{$method} {$url} gave {$status}";
            }
        }
        $this->assertSame([], $wrong, "Not refused for {$who}");
        $this->assertSame($before, $this->snapshot(), "{$who} changed something");
    }

    private function snapshot(): array
    {
        return [
            Product::orderBy('id')->get(['id', 'name', 'unit_price', 'admin_price', 'approved', 'current_stock'])->toArray(),
            ProductImage::count(), Category::pluck('name')->all(), Brand::pluck('name')->all(), Attribute::pluck('name')->all(),
            Banner::count(), ProductDiscount::pluck('value')->all(),
        ];
    }

    public function test_guests_and_other_accounts_can_not_change_products_or_catalogue_settings(): void
    {
        $create = [['POST', '/api/products/create', ['name' => 'Fake', 'unit_price' => 10, 'category_id' => $this->category->id]]];
        $all = array_merge($create, $this->productRequests(), $this->settingRequests(), $this->brandRequests());

        $this->assertAllRefused($all, null, 'guest');
        $this->assertAllRefused($all, $this->user('dropshipper'), 'dropshipper');
        $this->assertAllRefused($all, $this->user('customer'), 'customer');
        $this->assertAllRefused($all, $this->user('admin', 1), 'banned admin');
    }

    public function test_a_supplier_can_not_touch_another_suppliers_product_or_the_shared_settings(): void
    {
        $this->assertAllRefused($this->productRequests(), $this->rival, 'another supplier');
        $this->assertAllRefused($this->settingRequests(), $this->owner, 'supplier');

        $this->owner->forceFill(['banned' => 1])->save();
        $this->assertAllRefused(array_merge($this->productRequests(), $this->brandRequests()), $this->owner, 'switched-off supplier');
    }

    public function test_a_supplier_keeps_every_action_on_its_own_products(): void
    {
        Storage::fake('public');
        $headers = $this->auth($this->owner);
        $id = $this->product->id;

        $this->postJson("/api/products/update/{$id}", ['name' => 'Cooker 2', 'unit_price' => 200, 'max_resell_price' => 400, 'sku' => 'MY-1', 'vendor_id' => $this->shop->id], $headers)->assertOk();
        $this->postJson("/api/products/update/{$id}", ['current_stock' => 9], $headers)->assertOk();
        $this->patchJson("/api/products/approval/{$id}", ['approved' => 0], $headers)->assertOk();
        $this->patchJson("/api/products/approval/{$id}", ['approved' => 1], $headers)->assertOk();
        $fresh = $this->product->fresh();
        $this->assertSame(['Cooker 2', 200.0, 9, 1], [$fresh->name, (float) $fresh->unit_price, (int) $fresh->current_stock, (int) $fresh->approved]);

        $this->postJson("/api/products/duplicate/{$id}", [], $headers)->assertCreated()->assertJsonPath('data.vendor_id', $this->shop->id);
        $this->postJson("/api/products/images/add/{$id}", ['alt_text' => 'side'], $headers)->assertCreated();
        $this->post("/api/products/images/upload/{$id}", ['images' => [['image' => UploadedFile::fake()->create('a.png', 5, 'image/png')]]], $headers + ['Accept' => 'application/json'])
            ->assertCreated();
        $this->deleteJson("/api/products/images/delete/{$this->image->id}", [], $headers)->assertOk();
        $this->deleteJson("/api/products/delete/{$id}", [], $headers)->assertOk();
        $this->assertNull($this->product->fresh());
    }

    public function test_a_supplier_creates_products_only_in_its_own_shop_and_can_not_set_the_admin_fields(): void
    {
        $headers = $this->auth($this->owner);
        $data = ['name' => 'Mixer', 'unit_price' => 100, 'category_id' => $this->category->id, 'admin_price' => 1, 'approved' => 1, 'featured' => 1];

        // vendor_id of another shop (or none, when the page had not loaded it yet): saved under its own shop.
        foreach ([['vendor_id' => $this->rivalShop->id], []] as $vendor) {
            $created = $this->postJson('/api/products/create', $data + $vendor, $headers)->assertCreated()->json('data');
            $product = Product::find($created['id']);
            $this->assertSame($this->shop->id, (int) $product->vendor_id);
            $this->assertSame("p{$product->id}v{$this->shop->id}", $product->sku);
            $this->assertGreaterThanOrEqual(100, (float) $product->admin_price);
            $this->assertSame(0, (int) $product->approved);
            $this->assertSame(1, (int) $product->featured); // a choice on the supplier's own form
        }

        $this->postJson("/api/products/update/{$this->product->id}", ['admin_price' => 1, 'show_home' => 1, 'name' => 'Renamed'], $headers)->assertOk();
        $fresh = $this->product->fresh();
        $this->assertSame('Renamed', $fresh->name);
        $this->assertSame(120.0, (float) $fresh->admin_price);
        $this->assertSame(0, (int) $fresh->show_home);
    }

    public function test_suppliers_add_brands_and_remove_only_brands_no_other_supplier_uses(): void
    {
        $headers = $this->auth($this->owner);
        $this->postJson('/api/brands/create', ['name' => 'Mine'], $headers)->assertCreated();
        $mine = Brand::where('name', 'Mine')->first();
        $this->product->update(['brand_id' => $mine->id]);

        $other = $this->product($this->rivalShop); // uses Acme
        $this->deleteJson("/api/brands/delete/{$this->brand->id}", [], $headers)->assertForbidden();
        $this->assertNotNull($this->brand->fresh());
        $this->deleteJson("/api/brands/delete/{$mine->id}", [], $headers)->assertOk();

        $this->assertSame($this->brand->id, (int) $other->fresh()->brand_id);
        $this->deleteJson("/api/brands/delete/{$this->brand->id}", [], $this->auth($this->user('admin')))->assertOk();
    }

    public function test_admins_and_product_managers_keep_every_action(): void
    {
        foreach (['admin', 'superadmin', 'product manager'] as $type) {
            $headers = $this->auth($this->user($type));
            $this->product = $this->product($this->shop);
            $this->image = ProductImage::create(['product_id' => $this->product->id, 'image' => 'a.jpg', 'status' => 'active']);

            $created = $this->postJson('/api/products/create', ['name' => "By {$type}", 'unit_price' => 100, 'admin_price' => 130, 'vendor_id' => $this->shop->id, 'category_id' => $this->category->id], $headers)->assertCreated();
            $this->assertSame(130.0, (float) $created->json('data.admin_price'));
            $this->postJson("/api/products/update/{$this->product->id}", ['admin_price' => 150, 'show_home' => 1], $headers)->assertOk();
            $this->assertSame(150.0, (float) $this->product->fresh()->admin_price);

            foreach (array_merge($this->settingRequests(), $this->brandRequests(), $this->productRequests()) as [$method, $url, $data]) {
                $status = $this->json($method, $url, $data, $headers)->status();
                // Shops are accounts, not catalogue: admins only.
                if ($type === 'product manager' && str_starts_with($url, '/api/shops/')) {
                    $this->assertSame(403, $status, $url);
                    continue;
                }
                $this->assertNotContains($status, [401, 403, 500], "{$type}: {$method} {$url}");
            }
            $this->category = Category::create(['name' => "Kitchen {$type}", 'slug' => 'kitchen-' . uniqid()]);
            $this->brand = Brand::create(['name' => "Acme {$type}", 'slug' => 'acme-' . uniqid()]);
        }
    }

    public function test_an_order_line_status_is_changed_only_by_an_admin_or_the_supplier_of_that_line(): void
    {
        $dropshipper = $this->user('dropshipper');
        $order = Order::forceCreate(['user_id' => $dropshipper->id, 'vendor_id' => $this->shop->id, 'order_number' => 'ORD-1', 'status' => 1, 'total' => 100]);
        $item = OrderItem::create([
            'order_id' => $order->id, 'product_id' => $this->product->id, 'shop_id' => $this->shop->id, 'product_name' => 'Cooker',
            'unit_price' => 100, 'qty' => 1, 'line_total' => 100, 'status' => 'pending',
        ]);
        $url = "/api/orders/item/status/{$item->id}";

        $this->patchJson($url, ['status' => 'delivered'])->assertUnauthorized();
        foreach ([$dropshipper, $this->rival, $this->user('product manager'), $this->user('admin', 1)] as $user) {
            $this->patchJson($url, ['status' => 'delivered'], $this->auth($user))->assertForbidden();
        }
        $this->assertSame('pending', $item->fresh()->status);

        $this->patchJson($url, ['status' => 'packed'], $this->auth($this->owner))->assertOk();
        $this->assertSame('packed', $item->fresh()->status);
        $this->patchJson($url, ['status' => 'shipped'], $this->auth($this->user('admin')))->assertOk();
        $this->assertSame('shipped', $item->fresh()->status);

        // The second way to mark an order CarryBee-paid follows the same rule as the first (admins only).
        foreach ([$dropshipper, $this->owner] as $user) {
            $this->postJson("/api/orders/{$order->id}/manual-carrybee-payment", ['action' => 'mark_paid'], $this->auth($user))->assertForbidden();
        }
        $this->assertNull($order->fresh()->carrybee_paid_at);
    }
}
