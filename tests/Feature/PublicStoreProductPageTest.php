<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\LandingPageOrder;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\ProductClicks;
use App\Models\RelatedProduct;
use App\Models\ResellerProductPage;
use App\Models\ResellerStoreProfile;
use App\Models\Review;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicStoreProductPageTest extends TestCase
{
    use RefreshDatabase;

    private function createSeedData(): array
    {
        $reseller = User::create([
            'name'      => 'Top Dropshipper',
            'email'     => 'dropshipper_' . uniqid() . '@example.com',
            'password'  => bcrypt('password123'),
            'role'      => 'dropshipper',
            'user_type' => 'dropshipper',
            'banned'    => 0,
        ]);

        $category = Category::create([
            'name'           => 'Kitchen Appliances',
            'slug'           => 'kitchen-appliances',
            'order_level'    => 1,
            'commision_rate' => 0,
        ]);

        $product = Product::create([
            'name'             => 'Silver Crest Electric Grinder 1500 Watt',
            'slug'             => 'silver-crest-grinder-base',
            'added_by'         => 'admin',
            'vendor_id'        => \App\Models\Vendor::create(['user_id' => $reseller->id, 'shop_name' => 'Shop', 'is_active' => true])->id,
            'category_id'      => $category->id,
            'unit_price'       => 500,
            'admin_price'      => 550,
            'max_resell_price' => 1200,
            'purchase_price'   => 450,
            'description'      => 'High speed stainless steel grinder',
            'published'        => 1,
            'approved'         => 1,
        ]);

        $storeProfile = ResellerStoreProfile::create([
            'reseller_id' => $reseller->id,
            'shop_name'   => 'Electro Gadget Store',
            'phone'       => '01712345678',
            'whatsapp'    => '01712345678',
        ]);

        $page = ResellerProductPage::create([
            'reseller_id'    => $reseller->id,
            'product_id'     => $product->id,
            'slug'           => 'silver-crest-electric-grinder-1500-watt-stainless-steel-smart-electric-grinder-7',
            'selling_price'  => 850,
            'discount_price' => 799,
            'custom_title'   => 'Silver Crest Electric Grinder 1500 Watt',
            'delivery_charge'=> 60,
            'template_id'    => 'modern',
            'published_status'=> 'published',
        ]);

        return [$reseller, $product, $storeProfile, $page];
    }

    public function test_public_can_get_reseller_product_page_by_slug_without_token(): void
    {
        [$reseller, $product, $storeProfile, $page] = $this->createSeedData();

        $response = $this->getJson("/api/reseller-product-pages/slug/{$page->slug}");

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'id' => $page->id,
                    'slug' => $page->slug,
                    'selling_price' => 850,
                    'discount_price' => 799,
                    'product' => [
                        'id' => $product->id,
                        'name' => $product->name,
                    ],
                    'reseller' => [
                        'shop_name' => 'Electro Gadget Store',
                    ],
                ],
            ]);

        // Verify guest click was tracked
        $this->assertDatabaseHas('product_clicks', [
            'product_id' => $product->id,
            'page'       => 'reseller_product_page',
            'clicked_by' => null,
            'is_guest'   => 1,
        ]);
    }

    public function test_product_details_tracks_the_authenticated_viewer_not_the_query_user(): void
    {
        [$reseller, $product] = $this->createSeedData();
        $viewer = User::factory()->create(['banned' => 0]);
        $token = ApiTokenService::create($viewer, ['basic'])['plain'];

        $this->withToken($token)->getJson("/api/products/details/{$product->id}?reseller_id={$reseller->id}&user_id={$reseller->id}")
            ->assertOk();

        $this->assertDatabaseHas('product_clicks', [
            'product_id' => $product->id, 'page' => 'product_details', 'clicked_by' => $viewer->id, 'is_guest' => 0,
        ]);
    }

    public function test_public_product_details_does_not_trust_a_revoked_token_or_query_user(): void
    {
        [$reseller, $product] = $this->createSeedData();
        $token = ApiTokenService::create($reseller, ['basic']);
        $token['token']->update(['is_revoked' => true]);

        $this->withToken($token['plain'])->getJson("/api/products/details/{$product->id}?user_id={$reseller->id}")
            ->assertOk();

        $this->assertDatabaseHas('product_clicks', [
            'product_id' => $product->id, 'page' => 'product_details', 'clicked_by' => null, 'is_guest' => 0,
        ]);
    }

    public function test_authenticated_landing_page_click_keeps_the_landing_page_flag(): void
    {
        [, $product, , $page] = $this->createSeedData();
        $viewer = User::factory()->create(['banned' => 0]);
        $token = ApiTokenService::create($viewer, ['basic'])['plain'];

        $this->withToken($token)->getJson("/api/reseller-product-pages/slug/{$page->slug}")->assertOk();

        $this->assertDatabaseHas('product_clicks', [
            'product_id' => $product->id, 'page' => 'reseller_product_page', 'clicked_by' => $viewer->id, 'is_guest' => 1,
        ]);
    }

    public function test_public_can_get_reseller_product_page_by_product_slug_fallback(): void
    {
        [$reseller, $product, $storeProfile, $page] = $this->createSeedData();

        // Query using product's base slug instead of reseller custom slug
        $response = $this->getJson("/api/reseller-product-pages/slug/{$product->slug}");

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'id' => $page->id,
                    'slug' => $page->slug,
                    'product_id' => $product->id,
                ],
            ]);
    }

    public function test_public_can_get_reseller_product_page_details_by_id_without_token(): void
    {
        [$reseller, $product, $storeProfile, $page] = $this->createSeedData();

        $response = $this->getJson("/api/reseller-product-pages/{$page->id}");

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'id' => $page->id,
                    'slug' => $page->slug,
                ],
            ]);
    }

    public function test_public_can_get_reseller_store_profile_without_token(): void
    {
        [$reseller, $product, $storeProfile] = $this->createSeedData();

        $response = $this->getJson("/api/reseller-store-profiles/reseller/{$reseller->id}");

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'reseller_id' => $reseller->id,
                    'shop_name' => 'Electro Gadget Store',
                ],
            ]);
    }

    public function test_public_can_create_landing_page_order_without_token(): void
    {
        [$reseller, $product, $storeProfile, $page] = $this->createSeedData();

        $payload = [
            'reseller_product_page_id' => $page->id,
            'customer_name'            => 'Rahim Ahmed',
            'customer_phone'           => '01811223344',
            'customer_address'         => 'House 12, Road 4, Dhanmondi, Dhaka',
            'quantity'                 => 2,
        ];

        $response = $this->postJson('/api/landing-page-orders/create', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'message' => 'Landing page order created successfully',
                'data' => [
                    'customer_name' => 'Rahim Ahmed',
                    'customer_phone' => '01811223344',
                    'reseller_id' => $reseller->id,
                    'product_id' => $product->id,
                ],
            ]);

        $orderId = $response->json('data.id');

        // The buyer gets their own order back, not the reseller's account or the base price.
        $response->assertJsonMissingPath('data.reseller')->assertJsonMissingPath('data.product')
            ->assertJsonMissingPath('data.reseller_product_page');
        $this->assertNotEmpty($response->json('data.tracking_code'));

        // Orders hold customers' phones and addresses: never readable without a login.
        $this->getJson("/api/landing-page-orders/details/{$orderId}")->assertUnauthorized()->assertDontSee('01811223344');
    }

    public function test_public_can_get_product_attributes_reviews_and_related_without_token(): void
    {
        [$reseller, $product] = $this->createSeedData();

        $attribute = Attribute::create(['name' => 'Color']);
        $value = AttributeValue::create([
            'attribute_id' => $attribute->id,
            'value'        => 'Silver',
        ]);

        ProductAttribute::create([
            'product_id'         => $product->id,
            'attribute_id'       => $attribute->id,
            'attribute_value_id' => $value->id,
            'stock'              => 50,
            'is_active'          => 1,
        ]);

        Review::create([
            'product_id' => $product->id,
            'user_id'    => $reseller->id,
            'star_count' => 5,
            'comment'    => 'Great electric grinder, works smoothly!',
        ]);

        // Product attributes by product
        $attrResponse = $this->getJson("/api/product-attributes/by-product/{$product->id}");
        $attrResponse->assertStatus(200);

        // Reviews by product
        $reviewResponse = $this->getJson("/api/reviews/product/{$product->id}");
        $reviewResponse->assertStatus(200);

        // Related products
        $relatedResponse = $this->getJson("/api/related-products/list/{$product->id}");
        $relatedResponse->assertStatus(200);
    }
}
