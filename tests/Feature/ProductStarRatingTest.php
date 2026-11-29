<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Product star shown to sellers: admin star wins, then active reviews' average, then 4.
class ProductStarRatingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendorUser;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->vendorUser = User::factory()->create(['user_type' => 'vendor', 'banned' => 0]);
        $vendor = Vendor::create(['user_id' => $this->vendorUser->id, 'shop_name' => 'Shop']);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->product = Product::create([
            'name' => 'Cooker', 'slug' => 'cooker', 'vendor_id' => $vendor->id, 'category_id' => $category->id,
            'unit_price' => 1000, 'admin_price' => 1050, 'current_stock' => 5,
        ]);
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    private function details(): array
    {
        return $this->getJson("/api/products/details/{$this->product->id}")->assertOk()->json('data');
    }

    public function test_no_reviews_and_no_admin_star_shows_four(): void
    {
        $d = $this->details();
        $this->assertSame(4, $d['star_rating'] ?? $d['product']['star_rating']);
    }

    public function test_active_reviews_average_is_used_when_admin_has_not_set_a_star(): void
    {
        $u = User::factory()->create(['banned' => 0]);
        Review::create(['user_id' => $u->id, 'product_id' => $this->product->id, 'comment' => 'ok', 'star_count' => 2, 'status' => 1]);
        Review::create(['user_id' => $u->id, 'product_id' => $this->product->id, 'comment' => 'ok', 'star_count' => 3, 'status' => 1]);
        Review::create(['user_id' => $u->id, 'product_id' => $this->product->id, 'comment' => 'hidden', 'star_count' => 5, 'status' => 0]);

        $d = $this->details();
        $p = $d['product'] ?? $d;
        $this->assertSame(3, $p['star_rating']); // avg 2.5 → 3, removed review ignored
        $this->assertSame('reviews', $p['star_rating_source']);
    }

    public function test_admin_sets_star_and_can_reset_to_automatic(): void
    {
        $url = "/api/products/{$this->product->id}/star-rating";

        $this->patchJson($url, ['rating' => 1], $this->headers($this->admin))
            ->assertOk()->assertJsonPath('data.star_rating', 1)->assertJsonPath('data.star_rating_source', 'admin');

        $this->patchJson($url, ['rating' => 0], $this->headers($this->admin))
            ->assertOk()->assertJsonPath('data.star_rating', 4)->assertJsonPath('data.star_rating_source', 'default');

        $this->patchJson($url, ['rating' => 6], $this->headers($this->admin))->assertStatus(422);
    }

    public function test_vendor_cannot_set_the_star(): void
    {
        $this->patchJson("/api/products/{$this->product->id}/star-rating", ['rating' => 5], $this->headers($this->vendorUser))
            ->assertStatus(403);

        // The normal product update ignores rating now.
        $this->postJson("/api/products/update/{$this->product->id}", ['rating' => 5, 'name' => 'Cooker 2'], $this->headers($this->vendorUser));
        $this->assertEquals(0, (float) $this->product->fresh()->rating);
    }
}
