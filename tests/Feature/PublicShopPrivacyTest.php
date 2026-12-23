<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductImage;
use App\Models\ResellerProductPage;
use App\Models\ResellerStoreProfile;
use App\Models\Upload;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Public shop pages never show the reseller's account, the supplier or the base price. */
class PublicShopPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const PRIVATE = ['owner@private.test', '01999000111', 'Private Home Road', 'device-token-abc', '01888000222', '7777.77'];

    private User $owner;
    private User $vendorUser;
    private Product $product;
    private ResellerStoreProfile $profile;
    private ResellerProductPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->user('dropshipper');
        $this->owner->forceFill([
            'email' => 'owner@private.test', 'phone' => '01999000111', 'address' => 'Private Home Road', 'device_token' => 'device-token-abc',
        ])->save();
        $this->vendorUser = $this->user('vendor');
        $vendor = Vendor::create(['user_id' => $this->vendorUser->id, 'shop_name' => 'Supplier', 'whatsapp' => '01888000222', 'is_active' => true]);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen', 'commision_rate' => 9]);
        $upload = Upload::create(['file_original_name' => 'a.jpg', 'file_name' => 'uploads/a.jpg', 'user_id' => $this->vendorUser->id, 'file_size' => 1, 'extension' => 'jpg', 'type' => 'image']);
        $this->product = Product::create([
            'name' => 'Cooker', 'slug' => 'cooker', 'sku' => 'p1v1', 'description' => 'Nice cooker', 'vendor_id' => $vendor->id,
            'category_id' => $category->id, 'thumbnail_img' => $upload->id, 'current_stock' => 5,
            'unit_price' => 1000, 'admin_price' => 1050, 'max_resell_price' => 2000, 'purchase_price' => 7777.77,
            'variations' => json_encode([['id' => 1, 'name' => 'Red', 'price' => 1700, 'unit_price' => 7777.77]]),
        ]);
        ProductImage::create(['product_id' => $this->product->id, 'image' => $upload->id, 'sort_order' => 1]);
        $color = Attribute::create(['name' => 'Color']);
        $red = AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Red']);
        ProductAttribute::create(['product_id' => $this->product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $red->id, 'stock' => 5, 'is_active' => 1]);

        $this->profile = ResellerStoreProfile::create([
            'reseller_id' => $this->owner->id, 'shop_name' => 'My Shop', 'phone' => '01700000001', 'whatsapp' => '01700000002',
            'address' => 'Shop Road', 'facebook_pixel_id' => '123456789012345', 'status' => 'active',
        ]);
        $this->page = ResellerProductPage::create([
            'reseller_id' => $this->owner->id, 'product_id' => $this->product->id, 'slug' => 'cooker-1',
            'selling_price' => 1600, 'discount_price' => 1500, 'published_status' => 'published',
        ]);
    }

    private function user(string $type): User
    {
        return User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => 0]);
    }

    private function auth(?User $user): array
    {
        return $user ? ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']] : [];
    }

    private function shopUrls(): array
    {
        return [
            "/api/reseller-product-pages/slug/{$this->page->slug}",
            "/api/reseller-product-pages/slug/{$this->product->slug}",
            "/api/reseller-product-pages/{$this->page->id}",
            "/api/reseller-store-profiles/reseller/{$this->owner->id}",
            "/api/reseller-store-profiles/{$this->profile->id}",
        ];
    }

    private function assertNothingPrivate(string $body, string $url): void
    {
        foreach (self::PRIVATE as $secret) {
            $this->assertStringNotContainsString($secret, $body, $url);
        }
        foreach (['"unit_price"', '"admin_price"', '"purchase_price"', '"max_resell_price"', '"commision_rate"', '"vendor"', '"email"', '"device_token"'] as $key) {
            $this->assertStringNotContainsString($key, $body, $url);
        }
    }

    public function test_visitors_and_other_accounts_never_get_the_resellers_account_or_base_price(): void
    {
        $bannedAdmin = $this->user('admin');
        $bannedAdmin->forceFill(['banned' => 1])->save();

        foreach ([null, $this->user('dropshipper'), $this->vendorUser, $bannedAdmin] as $viewer) {
            foreach ($this->shopUrls() as $url) {
                $this->assertNothingPrivate($this->getJson($url, $this->auth($viewer))->assertOk()->getContent(), $url);
            }
        }
    }

    public function test_the_shop_page_still_gets_everything_it_shows(): void
    {
        $this->getJson("/api/reseller-product-pages/slug/{$this->page->slug}")->assertOk()
            ->assertJsonPath('data.id', $this->page->id)
            ->assertJsonPath('data.reseller_id', $this->owner->id)
            ->assertJsonPath('data.product_id', $this->product->id)
            ->assertJsonPath('data.published_status', 'published')
            ->assertJsonPath('data.selling_price', 1600)
            ->assertJsonPath('data.discount_price', 1500)
            ->assertJsonPath('data.reseller.shop_name', 'My Shop')
            ->assertJsonPath('data.reseller.phone', '01700000001')
            ->assertJsonPath('data.reseller.whatsapp', '01700000002')
            ->assertJsonPath('data.reseller.address', 'Shop Road')
            ->assertJsonPath('data.reseller.facebook_pixel_id', '123456789012345')
            ->assertJsonPath('data.product.name', 'Cooker')
            ->assertJsonPath('data.product.description', 'Nice cooker')
            ->assertJsonPath('data.product.primary_image.file_name', 'uploads/a.jpg')
            ->assertJsonPath('data.product.images.0.image.file_name', 'uploads/a.jpg')
            ->assertJsonPath('data.product.variations', [['id' => 1, 'name' => 'Red', 'price' => 1700]]);
    }

    public function test_a_page_without_its_own_price_still_shows_the_right_price(): void
    {
        $this->page->update(['selling_price' => 0, 'discount_price' => null]);
        $url = "/api/reseller-product-pages/slug/{$this->page->slug}";
        $this->assertEquals(1050, $this->getJson($url)->assertOk()->json('data.selling_price'));

        $this->product->newQuery()->whereKey($this->product->id)->update(['admin_price' => 0, 'unit_price' => 999]);
        $body = $this->getJson($url)->assertOk();
        $this->assertEquals(1048.95, $body->json('data.selling_price'));
        $this->assertStringNotContainsString('"unit_price"', $body->getContent());

        // A discount price alone is already the shown price.
        $this->page->update(['discount_price' => 1500]);
        $this->assertEquals(0, $this->getJson($url)->json('data.selling_price'));
    }

    public function test_owner_and_admin_keep_the_full_record(): void
    {
        foreach ([$this->owner, $this->user('admin')] as $viewer) {
            $this->getJson("/api/reseller-product-pages/{$this->page->id}", $this->auth($viewer))->assertOk()
                ->assertJsonPath('data.reseller.reseller.email', 'owner@private.test')
                ->assertJsonPath('data.product.id', $this->product->id)
                ->assertJsonStructure(['data' => ['product' => ['unit_price', 'admin_price']]]);
            $this->getJson("/api/reseller-store-profiles/reseller/{$this->owner->id}", $this->auth($viewer))->assertOk()
                ->assertJsonPath('data.reseller.email', 'owner@private.test')
                ->assertJsonPath('data.facebook_capi_connected', false);
        }
    }

    public function test_visitors_see_the_product_without_any_price(): void
    {
        $url = "/api/products/details/{$this->product->id}?reseller_id={$this->owner->id}";
        $body = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.name', 'Cooker')
            ->assertJsonPath('data.sku', 'p1v1')
            ->assertJsonPath('data.current_stock', 5)
            ->assertJsonPath('data.star_rating', 4)
            ->assertJsonPath('data.category.name', 'Kitchen')
            ->assertJsonPath('data.primary_image.file_name', 'uploads/a.jpg')
            ->assertJsonPath('data.images.0.image.file_name', 'uploads/a.jpg')
            ->assertJsonPath('data.product_attributes.0.attribute.name', 'Color')
            ->assertJsonPath('data.product_attributes.0.value.value', 'Red')
            ->assertJsonMissingPath('data.variations')
            ->assertJsonMissingPath('data.reseller_product_page');
        $this->assertNothingPrivate($body->getContent(), $url);

        // A wrong token is a visitor too.
        $this->assertNothingPrivate($this->getJson($url, ['Authorization' => 'Bearer nope'])->assertOk()->getContent(), $url);
    }

    public function test_logged_in_accounts_keep_the_prices_they_need(): void
    {
        $url = "/api/products/details/{$this->product->id}";

        $dropshipper = $this->getJson("{$url}?reseller_id={$this->owner->id}", $this->auth($this->user('dropshipper')))->assertOk()
            ->assertJsonMissingPath('data.purchase_price')
            ->assertJsonPath('data.reseller_product_page.id', $this->page->id);
        $this->assertEquals([1000, 1050, 2000], [$dropshipper->json('data.unit_price'), $dropshipper->json('data.admin_price'), $dropshipper->json('data.max_resell_price')]);
        $this->assertStringNotContainsString('owner@private.test', $dropshipper->getContent());

        foreach ([$this->vendorUser, $this->user('admin')] as $viewer) {
            $this->assertEquals(7777.77, $this->getJson($url, $this->auth($viewer))->assertOk()->json('data.purchase_price'));
        }
    }
}
