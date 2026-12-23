<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAssistantQa;
use App\Models\ProductWinningProfile;
use App\Models\SocialMediaTextContent;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Vendor panel product tabs: Social Content, Product Q&A and Winning Product — own products only. */
class VendorProductContentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendorUser;
    private User $otherVendorUser;
    private User $dropshipper;
    private Product $own;
    private Product $notOwn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->vendorUser = User::factory()->create(['user_type' => 'vendor', 'role' => 'vendor', 'banned' => 0]);
        $this->otherVendorUser = User::factory()->create(['user_type' => 'vendor', 'role' => 'vendor', 'banned' => 0]);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $vendor = Vendor::create(['user_id' => $this->vendorUser->id, 'shop_name' => 'Electric Ghor']);
        $other = Vendor::create(['user_id' => $this->otherVendorUser->id, 'shop_name' => 'Other Shop']);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->own = Product::create(['name' => 'Cooker', 'slug' => 'cooker', 'vendor_id' => $vendor->id, 'category_id' => $category->id, 'unit_price' => 1000, 'admin_price' => 1050]);
        $this->notOwn = Product::create(['name' => 'Kettle', 'slug' => 'kettle', 'vendor_id' => $other->id, 'category_id' => $category->id, 'unit_price' => 500, 'admin_price' => 550]);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    public function test_social_content_vendor_edits_own_products_only(): void
    {
        $v = $this->h($this->vendorUser);
        $id = $this->postJson('/api/social-media-text-contents/add', ['product_id' => $this->own->id, 'content' => 'Ranna hobe 10 minute e'], $v)
            ->assertStatus(201)->json('data.id');
        $this->postJson("/api/social-media-text-contents/update/{$id}", ['content' => 'Updated'], $v)->assertOk();
        $this->patchJson("/api/social-media-text-contents/toggle-active/{$id}", [], $v)->assertOk();

        // Not their product, no product, or moving content onto someone else's product.
        $this->postJson('/api/social-media-text-contents/add', ['product_id' => $this->notOwn->id, 'content' => 'x'], $v)->assertStatus(403);
        $this->postJson('/api/social-media-text-contents/add', ['content' => 'x'], $v)->assertStatus(403);
        $this->postJson("/api/social-media-text-contents/update/{$id}", ['product_id' => $this->notOwn->id], $v)->assertStatus(403);

        $foreign = SocialMediaTextContent::create(['product_id' => $this->notOwn->id, 'content' => 'theirs']);
        $this->postJson("/api/social-media-text-contents/update/{$foreign->id}", ['content' => 'hacked'], $v)->assertStatus(403);
        $this->deleteJson("/api/social-media-text-contents/delete/{$foreign->id}", [], $v)->assertStatus(403);
        $this->assertSame('theirs', $foreign->fresh()->content);

        // Dropshippers could write here before; now they cannot. Admins still can everywhere.
        $this->postJson('/api/social-media-text-contents/add', ['product_id' => $this->own->id, 'content' => 'x'], $this->h($this->dropshipper))->assertStatus(403);
        $this->postJson("/api/social-media-text-contents/update/{$foreign->id}", ['content' => 'admin edit'], $this->h($this->admin))->assertOk();
        $this->postJson('/api/social-media-text-contents/add', ['content' => 'general'], $this->h($this->admin))->assertStatus(201);

        $this->deleteJson("/api/social-media-text-contents/delete/{$id}", [], $v)->assertOk();
    }

    public function test_product_qa_vendor_edits_own_products_only(): void
    {
        $v = $this->h($this->vendorUser);
        $id = $this->postJson('/api/product-assistant-qas/add', ['product_id' => $this->own->id, 'question' => 'Warranty?', 'answer' => '1 year'], $v)
            ->assertStatus(201)->json('data.id');
        $this->postJson("/api/product-assistant-qas/update/{$id}", ['answer' => '2 years'], $v)->assertOk();

        $foreign = ProductAssistantQa::create(['product_id' => $this->notOwn->id, 'question' => 'Q', 'answer' => 'A']);
        $this->postJson("/api/product-assistant-qas/update/{$foreign->id}", ['answer' => 'x'], $v)->assertStatus(403);
        $this->deleteJson("/api/product-assistant-qas/delete/{$foreign->id}", [], $this->h($this->otherVendorUser))->assertOk();

        $this->postJson('/api/product-assistant-qas/add', ['product_id' => $this->own->id, 'answer' => 'x'], $this->h($this->otherVendorUser))->assertStatus(403);
        $this->deleteJson("/api/product-assistant-qas/delete/{$id}", [], $v)->assertOk();
    }

    public function test_vendor_product_list_shows_pending_content_per_product_and_summary(): void
    {
        $vendorId = $this->own->vendor_id;
        // A second product with almost everything done: 3 photos, video, long description, FB post, 3 Q&As, winning.
        $ready = Product::create(['name' => 'Blender', 'slug' => 'blender', 'vendor_id' => $vendorId, 'category_id' => $this->own->category_id,
            'unit_price' => 900, 'admin_price' => 950, 'photos' => '11,12,13', 'video_link' => 'https://youtu.be/x', 'description' => str_repeat('Strong motor blender. ', 8)]);
        SocialMediaTextContent::create(['product_id' => $ready->id, 'platform' => 'facebook', 'content' => 'post', 'is_active' => true]);
        foreach ([1, 2, 3] as $n) {
            ProductAssistantQa::create(['product_id' => $ready->id, 'question' => "Q{$n}", 'answer' => 'A', 'is_active' => true]);
        }
        ProductWinningProfile::create(['product_id' => $ready->id, 'hook' => 'h', 'ad_angle' => 'a', 'is_winning' => false]);

        $d = $this->getJson("/api/vendors/products/{$vendorId}", $this->h($this->vendorUser))->assertOk()->json('data');
        $rows = collect($d['data'])->keyBy('id');

        // Pricing is the admin's job, so the vendor list counts 6 items, not 7.
        $this->assertSame(6, $rows[$this->own->id]['content_total']);
        $this->assertSame(6, $rows[$this->own->id]['content_pending']);
        $this->assertSame(['photos', 'video', 'description', 'facebook_content', 'product_qa', 'winning_profile'], $rows[$this->own->id]['content_missing']);
        $this->assertSame(0, $rows[$ready->id]['content_pending']);
        $this->assertArrayNotHasKey('rc_images', $rows[$ready->id]);
        $this->assertArrayNotHasKey($this->notOwn->id, $rows->all());

        $this->assertSame(['products' => 2, 'products_pending' => 1, 'items_pending' => 6,
            'by_item' => ['photos' => 1, 'video' => 1, 'description' => 1, 'facebook_content' => 1, 'product_qa' => 1, 'winning_profile' => 1]], $d['content_summary']);
    }

    public function test_vendor_writes_winning_content_but_only_admin_publishes_it(): void
    {
        $v = $this->h($this->vendorUser);
        $this->getJson("/api/vendor/products/{$this->own->id}/winning", $v)->assertOk()->assertJsonPath('data', null);
        $this->getJson("/api/vendor/products/{$this->notOwn->id}/winning", $v)->assertStatus(403);
        $this->postJson("/api/vendor/products/{$this->notOwn->id}/winning", ['hook' => 'h', 'ad_angle' => 'a'], $v)->assertStatus(403);
        $this->postJson("/api/vendor/products/{$this->own->id}/winning", ['hook' => 'h', 'ad_angle' => 'a'], $this->h($this->dropshipper))->assertStatus(403);

        // New content from a vendor stays hidden from marketers, even if they send is_winning=1.
        $this->postJson("/api/vendor/products/{$this->own->id}/winning", ['hook' => 'Gorom e ranna', 'ad_angle' => 'Before/after', 'is_winning' => 1], $v)
            ->assertOk()->assertJsonPath('data.is_winning', false);

        // Admin publishes; a later vendor edit keeps it published.
        $this->postJson("/api/admin/products/{$this->own->id}/winning", ['hook' => 'Gorom e ranna', 'ad_angle' => 'Before/after'], $this->h($this->admin))
            ->assertOk()->assertJsonPath('data.is_winning', true);
        $this->postJson("/api/vendor/products/{$this->own->id}/winning", ['hook' => 'Better hook', 'ad_angle' => 'Before/after', 'is_winning' => 0], $v)
            ->assertOk()->assertJsonPath('data.is_winning', true)->assertJsonPath('data.hook', 'Better hook');

        // Vendors cannot use the admin routes.
        $this->deleteJson("/api/admin/products/{$this->own->id}/winning", [], $v)->assertStatus(403);
        $this->assertTrue((bool) ProductWinningProfile::where('product_id', $this->own->id)->value('is_winning'));
    }
}
