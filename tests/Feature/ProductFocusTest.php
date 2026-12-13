<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAssistantQa;
use App\Models\ProductImage;
use App\Models\ProductWinningProfile;
use App\Models\SocialMediaTextContent;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Product command center, phase 1: admin_fav focus pin + live content checklist.
class ProductFocusTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $dropshipper;
    private Vendor $vendor;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'banned' => 0]);
        $this->vendor = Vendor::create(['user_id' => $vendorUser->id, 'shop_name' => 'Shop']);
        $this->category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
    }

    private int $made = 0;

    /** Each product is a minute newer than the previous one (latest() ties otherwise). */
    private function product(string $name, array $over = []): Product
    {
        $p = Product::create($over + [
            'name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'vendor_id' => $this->vendor->id,
            'category_id' => $this->category->id, 'unit_price' => 1000, 'admin_price' => 1050, 'current_stock' => 5,
        ]);
        $p->forceFill(['created_at' => now()->subHour()->addMinutes(++$this->made)])->saveQuietly();

        return $p;
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    public function test_admin_pins_a_focus_product_and_it_goes_to_the_top_of_the_admin_list(): void
    {
        $old = $this->product('Old cooker');
        $this->product('Newer kettle');
        $this->product('Newest blender');

        $this->patchJson("/api/products/{$old->id}/admin-fav", ['admin_fav' => true], $this->h($this->admin))
            ->assertOk()->assertJsonPath('data.admin_fav', true)->assertJsonPath('data.admin_fav_by.id', $this->admin->id);

        $list = $this->getJson('/api/products/list?admin_view=1', $this->h($this->admin))->assertOk()->json('data.data');
        $this->assertSame($old->id, $list[0]['id']);
        $this->assertTrue($list[0]['admin_fav']);

        $focus = $this->getJson('/api/products/list?admin_view=1&admin_fav=1', $this->h($this->admin))->json('data.data');
        $this->assertCount(1, $focus);

        // Unpin → back to newest first.
        $this->patchJson("/api/products/{$old->id}/admin-fav", ['admin_fav' => false], $this->h($this->admin))
            ->assertOk()->assertJsonPath('data.admin_fav', false)->assertJsonPath('data.admin_fav_by', null);
        $this->assertSame('Newest blender', $this->getJson('/api/products/list?admin_view=1', $this->h($this->admin))->json('data.data.0.name'));
    }

    public function test_only_admins_can_pin_and_product_update_cannot_set_the_pin(): void
    {
        $p = $this->product('Cooker');
        $this->patchJson("/api/products/{$p->id}/admin-fav", ['admin_fav' => true], $this->h($this->dropshipper))->assertStatus(403);
        $this->getJson("/api/products/{$p->id}/focus", $this->h($this->dropshipper))->assertStatus(403);

        $p->update(['admin_fav' => true]); // not mass-assignable
        $this->assertFalse((bool) $p->fresh()->admin_fav);
    }

    public function test_content_checklist_counts_what_is_missing(): void
    {
        $p = $this->product('Cooker', ['max_resell_price' => 0, 'description' => 'short']);

        $c = $this->getJson("/api/products/{$p->id}/focus", $this->h($this->admin))->assertOk()->json('data.checklist');
        $this->assertSame(7, $c['total']);
        $this->assertSame(7, $c['pending']);

        foreach ([1, 2, 3] as $i) {
            ProductImage::create(['product_id' => $p->id, 'image' => "p{$i}.jpg", 'sort_order' => $i]);
            ProductAssistantQa::create(['product_id' => $p->id, 'question' => "Q{$i}?", 'answer' => "A{$i}", 'is_active' => true]);
        }
        SocialMediaTextContent::create(['product_id' => $p->id, 'title' => 'FB post', 'platform' => 'facebook', 'content' => 'Buy now', 'is_active' => true]);
        SocialMediaTextContent::create(['product_id' => $p->id, 'title' => 'IG', 'platform' => 'instagram', 'content' => 'x', 'is_active' => true]);
        ProductWinningProfile::create(['product_id' => $p->id, 'is_winning' => true, 'hook' => 'Cook in 5 minutes', 'ad_angle' => 'Busy mothers']);
        $p->forceFill(['video_link' => 'https://youtu.be/dQw4w9WgXcQ', 'max_resell_price' => 1500,
            'description' => str_repeat('Detailed product description. ', 6)])->saveQuietly();

        $c = $this->getJson("/api/products/{$p->id}/focus", $this->h($this->admin))->json('data.checklist');
        $this->assertSame(0, $c['pending'], json_encode($c));

        // Same numbers in the admin list, in one query per page.
        $row = $this->getJson('/api/products/list?admin_view=1', $this->h($this->admin))->json('data.data.0');
        $this->assertSame(0, $row['content_pending']);
        $this->assertSame([], $row['content_missing']);
        $this->assertArrayNotHasKey('rc_images', $row);
    }

    public function test_list_without_admin_view_is_unchanged(): void
    {
        $old = $this->product('Old cooker');
        $this->product('Newest blender');
        $old->forceFill(['admin_fav' => true, 'admin_fav_at' => now()])->saveQuietly();

        $row = $this->getJson('/api/products/list', $this->h($this->dropshipper))->assertOk()->json('data.data.0');
        $this->assertSame('Newest blender', $row['name']);
        $this->assertArrayNotHasKey('content_pending', $row);
    }
}
