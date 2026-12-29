<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\LandingPageOrder;
use App\Models\Product;
use App\Models\ResellerProductPage;
use App\Models\ResellerStoreProfile;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Facebook Pixel phase 1: Pixel ID on the store profile, ad click info on landing page orders. */
class FacebookPixelTest extends TestCase
{
    use RefreshDatabase;

    private User $reseller;
    private ResellerStoreProfile $profile;
    private ResellerProductPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reseller = User::create([
            'name' => 'Pixel Reseller',
            'email' => 'pixel_' . uniqid() . '@example.com',
            'password' => bcrypt('password123'),
            'role' => 'dropshipper',
            'user_type' => 'dropshipper',
            'banned' => 0,
        ]);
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

    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($this->reseller, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function order(array $extra = []): array
    {
        return array_merge([
            'reseller_product_page_id' => $this->page->id,
            'customer_name' => 'Rahim',
            'customer_phone' => '01711111111',
            'customer_address' => 'Mirpur, Dhaka',
            'quantity' => 1,
        ], $extra);
    }

    public function test_pixel_id_is_saved_cleaned_and_shown_on_the_public_page(): void
    {
        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['facebook_pixel_id' => ' 1234 5678-9012345 '], $this->auth())
            ->assertOk();
        $this->assertSame('123456789012345', $this->profile->fresh()->facebook_pixel_id);

        $this->getJson("/api/reseller-product-pages/slug/{$this->page->slug}")
            ->assertOk()
            ->assertJsonPath('data.reseller.facebook_pixel_id', '123456789012345');

        // Clearing the field removes the Pixel.
        $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['facebook_pixel_id' => ''], $this->auth())
            ->assertOk();
        $this->assertNull($this->profile->fresh()->facebook_pixel_id);
    }

    public function test_pixel_id_rejects_anything_but_digits(): void
    {
        foreach (['<script>alert(1)</script>', 'fbq("init","123")', '12345', 'abc1234567890'] as $bad) {
            $this->putJson("/api/reseller-store-profiles/update/{$this->profile->id}", ['facebook_pixel_id' => $bad], $this->auth())
                ->assertStatus(422);
        }
        $this->assertNull($this->profile->fresh()->facebook_pixel_id);
    }

    public function test_landing_order_keeps_ad_click_info(): void
    {
        $res = $this->postJson('/api/landing-page-orders/add', $this->order([
            'fbclid' => str_repeat('x', 700),
            'utm_source' => 'facebook',
            'utm_medium' => 'paid',
            'utm_campaign' => 'winter-cooker',
            'utm_content' => 'video-1',
        ]))->assertStatus(201)->assertJsonPath('data.from_facebook_ad', true);

        $order = LandingPageOrder::findOrFail($res->json('data.id'));
        $this->assertSame(500, strlen($order->fbclid));
        $this->assertSame('winter-cooker', $order->utm_campaign);
    }

    public function test_from_facebook_ad_flag(): void
    {
        $this->postJson('/api/landing-page-orders/add', $this->order())
            ->assertStatus(201)->assertJsonPath('data.from_facebook_ad', false);

        $this->postJson('/api/landing-page-orders/add', $this->order(['utm_source' => 'Instagram']))
            ->assertStatus(201)->assertJsonPath('data.from_facebook_ad', true);

        $this->postJson('/api/landing-page-orders/add', $this->order(['utm_source' => 'google']))
            ->assertStatus(201)->assertJsonPath('data.from_facebook_ad', false);
    }
}
