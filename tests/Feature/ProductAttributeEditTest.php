<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductAttributeEditTest extends TestCase
{
    use RefreshDatabase;

    private function setUpProduct(): array
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'banned' => 0]);
        $category = Category::create(['name' => 'Bags', 'slug' => 'bags']);
        $product = Product::create(['vendor_id' => 1, 'category_id' => $category->id, 'name' => 'Tote bag', 'slug' => 'tote-bag', 'unit_price' => 100, 'admin_price' => 110]);
        $color = Attribute::create(['name' => 'Color']);
        $size = Attribute::create(['name' => 'Size']);
        $values = [
            'red' => AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Red', 'color_code' => '#ff0000']),
            'blue' => AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Blue', 'color_code' => '#0000ff']),
            'green' => AttributeValue::create(['attribute_id' => $color->id, 'value' => 'Green']),
            'xl' => AttributeValue::create(['attribute_id' => $size->id, 'value' => 'XL']),
        ];

        return [$admin, $product, $color, $values];
    }

    public function test_admin_adds_edits_and_removes_variants(): void
    {
        [$admin, $product, $color, $v] = $this->setUpProduct();
        $this->withToken(ApiTokenService::create($admin, ['basic', 'admin'])['plain']);

        $red = $this->postJson('/api/product-attributes/create', ['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $v['red']->id, 'stock' => 5])
            ->assertStatus(201)->assertJsonPath('data.value.value', 'Red')->json('data.id');
        // Same colour twice, or a value of another attribute: refused.
        $this->postJson('/api/product-attributes/create', ['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $v['red']->id, 'stock' => 1])->assertStatus(422);
        $this->postJson('/api/product-attributes/create', ['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $v['xl']->id])->assertStatus(422);
        $blue = $this->postJson('/api/product-attributes/create', ['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $v['blue']->id, 'stock' => 2])->assertStatus(201)->json('data.id');

        // Change colour + stock + off in one save.
        $this->putJson("/api/product-attributes/update/{$red}", ['attribute_value_id' => $v['green']->id, 'stock' => 9, 'is_active' => false])
            ->assertOk()->assertJsonPath('data.value.value', 'Green')->assertJsonPath('data.stock', 9)->assertJsonPath('data.is_active', false);
        // Into a colour the product already has: refused.
        $this->putJson("/api/product-attributes/update/{$red}", ['attribute_value_id' => $v['blue']->id])->assertStatus(422);
        $this->putJson("/api/product-attributes/update/{$red}", ['attribute_value_id' => $v['xl']->id])->assertStatus(422);

        // Used by an order: stock and on/off still change, the colour and delete do not.
        OrderItem::create(['product_id' => $product->id, 'attribute_id' => $blue, 'product_name' => 'Tote bag', 'qty' => 1]);
        $this->getJson("/api/product-attributes/by-product/{$product->id}")->assertOk()
            ->assertJsonPath('data.1.id', $blue)->assertJsonPath('data.1.order_count', 1)->assertJsonPath('data.0.order_count', 0);
        $this->putJson("/api/product-attributes/update/{$blue}", ['attribute_value_id' => $v['red']->id])->assertStatus(422)->assertJsonPath('errors.order_count', 1);
        $this->putJson("/api/product-attributes/update/{$blue}", ['stock' => 0, 'is_active' => false])->assertOk()->assertJsonPath('data.stock', 0);
        $this->deleteJson("/api/product-attributes/delete/{$blue}")->assertStatus(422);
        $this->assertDatabaseHas('product_attributes', ['id' => $blue, 'attribute_value_id' => $v['blue']->id]);

        $this->deleteJson("/api/product-attributes/delete/{$red}")->assertOk();
        $this->assertDatabaseMissing('product_attributes', ['id' => $red]);
    }

    public function test_dropshipper_cannot_change_variants(): void
    {
        [, $product, $color, $v] = $this->setUpProduct();
        $pa = ProductAttribute::create(['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $v['red']->id, 'stock' => 3]);
        $dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->withToken(ApiTokenService::create($dropshipper, ['basic'])['plain']);

        $this->postJson('/api/product-attributes/create', ['product_id' => $product->id, 'attribute_id' => $color->id, 'attribute_value_id' => $v['blue']->id])->assertStatus(403);
        $this->putJson("/api/product-attributes/update/{$pa->id}", ['stock' => 99])->assertStatus(403);
        $this->deleteJson("/api/product-attributes/delete/{$pa->id}")->assertStatus(403);
        $this->assertDatabaseHas('product_attributes', ['id' => $pa->id, 'stock' => 3]);
    }
}
