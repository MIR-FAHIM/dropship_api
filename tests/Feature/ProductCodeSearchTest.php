<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductCodeSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_lists_find_a_product_by_its_code(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'banned' => 0]);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $base = ['vendor_id' => $admin->id, 'category_id' => $category->id, 'unit_price' => 100, 'admin_price' => 110];

        $kettle = Product::create($base + ['name' => 'Electric kettle', 'slug' => 'electric-kettle']);
        $kettle->update(['sku' => 'p' . $kettle->id . 'v' . $admin->id]);
        // SKU customised: the auto code still finds it by id.
        $pan = Product::create($base + ['name' => 'Frying pan', 'slug' => 'frying-pan', 'sku' => 'PAN-RED-01']);
        Product::create($base + ['name' => 'Rice cooker', 'slug' => 'rice-cooker', 'sku' => 'RC-1']);

        $this->withToken(ApiTokenService::create($admin, ['basic', 'admin'])['plain']);

        $cases = [
            $kettle->sku => $kettle->id,                       // exact auto code
            strtoupper($kettle->sku) => $kettle->id,           // case-insensitive
            'PAN-RED' => $pan->id,                             // part of a custom SKU
            'p' . $pan->id . 'v999' => $pan->id,               // auto code after the SKU changed
        ];

        foreach ($cases as $search => $expectedId) {
            $this->getJson('/api/products/list?admin_view=1&search=' . urlencode($search))
                ->assertOk()
                ->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.data.0.id', $expectedId);
        }

        // Name search still works.
        $this->getJson('/api/products/list?search=kettle')->assertOk()->assertJsonPath('data.total', 1);
    }
}
