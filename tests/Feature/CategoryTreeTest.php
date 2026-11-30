<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// /categories/with-children: full tree with child and product counts (admin tree view).
class CategoryTreeTest extends TestCase
{
    use RefreshDatabase;

    private function headers(): array
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($admin, ['basic'])['plain']];
    }

    public function test_tree_nests_three_levels_with_counts(): void
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'banned' => 0]);
        $vendor = Vendor::create(['user_id' => $vendorUser->id, 'shop_name' => 'Shop']);

        $home = Category::create(['name' => 'Home', 'slug' => 'home', 'parent_id' => 0, 'level' => 0]);
        $kitchen = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen', 'parent_id' => $home->id, 'level' => 1]);
        $cookers = Category::create(['name' => 'Cookers', 'slug' => 'cookers', 'parent_id' => $kitchen->id, 'level' => 2]);
        Category::create(['name' => 'Decor', 'slug' => 'decor', 'parent_id' => $home->id, 'level' => 1]);
        $orphan = Category::create(['name' => 'Lost', 'slug' => 'lost', 'parent_id' => 99999, 'level' => 1]);

        foreach ([[$home, 1], [$kitchen, 2], [$cookers, 3]] as [$cat, $n]) {
            for ($i = 0; $i < $n; $i++) {
                Product::create([
                    'name' => "{$cat->name} {$i}", 'slug' => "{$cat->slug}-{$i}", 'vendor_id' => $vendor->id,
                    'category_id' => $cat->id, 'unit_price' => 100, 'admin_price' => 120, 'current_stock' => 1,
                ]);
            }
        }

        $tree = $this->getJson('/api/categories/with-children', $this->headers())->assertOk()->json('data');

        $this->assertCount(1, $tree); // the orphan is left out by default
        $root = $tree[0];
        $this->assertSame('Home', $root['name']);
        $this->assertSame(1, $root['products_count']);
        $this->assertSame(2, $root['children_count']);
        $this->assertSame(3, $root['descendants_count']);
        $this->assertSame(6, $root['total_products_count']);

        $kitchenNode = collect($root['children'])->firstWhere('name', 'Kitchen');
        $this->assertSame(2, $kitchenNode['products_count']);
        $this->assertSame(5, $kitchenNode['total_products_count']);
        $this->assertSame('Cookers', $kitchenNode['children'][0]['name']);
        $this->assertSame(0, $kitchenNode['children'][0]['children_count']);

        // Admin view can see categories whose parent was deleted.
        $withOrphans = $this->getJson('/api/categories/with-children?include_orphans=1', $this->headers())->json('data');
        $this->assertContains($orphan->id, array_column($withOrphans, 'id'));
    }
}
