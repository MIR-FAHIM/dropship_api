<?php

namespace Tests\Feature;

use App\Models\LandingPageOrder;
use App\Models\Product;
use App\Models\ResellerProductPage;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Shop-page orders hold customers' names, phones and addresses: only the shop's reseller or an admin gets in. */
class LandingPageOrderAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/landing-page-orders';

    private User $owner;
    private User $other;
    private User $admin;
    private LandingPageOrder $order;
    private LandingPageOrder $otherOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->order = $this->orderFor($this->owner, '01811111111');
        $this->otherOrder = $this->orderFor($this->other, '01822222222');
    }

    private function orderFor(User $reseller, string $phone): LandingPageOrder
    {
        $product = Product::create(['name' => 'Grinder', 'slug' => 'grinder-' . $reseller->id, 'added_by' => 'admin', 'vendor_id' => \App\Models\Vendor::create(['user_id' => $reseller->id, 'shop_name' => 'Shop', 'is_active' => true])->id,
            'category_id' => 1, 'unit_price' => 500, 'admin_price' => 550, 'published' => 1, 'approved' => 1]);
        $page = ResellerProductPage::create(['reseller_id' => $reseller->id, 'product_id' => $product->id, 'slug' => 'page-' . $reseller->id,
            'title' => 'Grinder', 'selling_price' => 900, 'status' => 'published']);
        $id = $this->postJson(self::URL . '/add', ['reseller_product_page_id' => $page->id, 'customer_name' => 'Buyer',
            'customer_phone' => $phone, 'customer_address' => 'Dhaka'])->assertCreated()->json('data.id');

        return LandingPageOrder::findOrFail($id);
    }

    private function h(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    public function test_guests_are_refused_everywhere_except_placing_an_order(): void
    {
        $id = $this->order->id;
        $this->getJson(self::URL . '/list')->assertUnauthorized();
        $this->getJson(self::URL . "/details/{$id}")->assertUnauthorized();
        $this->putJson(self::URL . "/update/{$id}", ['status' => 'cancelled'])->assertUnauthorized();
        $this->deleteJson(self::URL . "/delete/{$id}")->assertUnauthorized();
        $this->assertModelExists($this->order);
    }

    public function test_another_reseller_can_not_read_change_or_delete_the_order(): void
    {
        $id = $this->order->id;
        $h = $this->h($this->other);

        $this->getJson(self::URL . "/details/{$id}", $h)->assertForbidden()->assertDontSee('01811111111');
        $this->putJson(self::URL . "/update/{$id}", ['customer_name' => 'Changed'], $h)->assertForbidden();
        $this->deleteJson(self::URL . "/delete/{$id}", [], $h)->assertForbidden();
        $this->deleteJson(self::URL . "/remove/{$id}", [], $h)->assertForbidden();
        $this->postJson(self::URL . "/pass-order-to-reseller-brain/{$id}", [], $h)->assertForbidden();
        $this->assertSame('Buyer', $this->order->fresh()->customer_name);

        // Asking for someone else's list, or for everything, still gives only their own.
        foreach (["/list?reseller_id={$this->owner->id}", '/list'] as $url) {
            $this->getJson(self::URL . $url, $h)->assertOk()->assertJsonCount(1, 'data.data')
                ->assertJsonPath('data.data.0.id', $this->otherOrder->id);
        }
        $this->getJson(self::URL . '/list?all=1', $h)->assertOk()->assertJsonCount(1, 'data')->assertDontSee('01811111111');
    }

    public function test_the_owner_manages_their_orders_but_can_not_move_them_to_another_shop(): void
    {
        $id = $this->order->id;
        $h = $this->h($this->owner);

        $this->getJson(self::URL . "/details/{$id}", $h)->assertOk()->assertJsonPath('data.customer_phone', '01811111111');
        $this->getJson(self::URL . "/list?reseller_id={$this->owner->id}", $h)->assertOk()->assertJsonCount(1, 'data.data');
        $this->putJson(self::URL . "/update/{$id}", ['customer_name' => 'New name', 'reseller_id' => $this->other->id], $h)->assertOk();
        $this->assertSame('New name', $this->order->fresh()->customer_name);
        $this->assertSame($this->owner->id, (int) $this->order->fresh()->reseller_id);
        $this->putJson(self::URL . "/update/{$id}", ['reseller_product_page_id' => $this->otherOrder->reseller_product_page_id], $h)->assertForbidden();
        $this->putJson(self::URL . "/update/{$id}", ['reseller_product_page_id' => $this->order->reseller_product_page_id, 'quantity' => 2], $h)->assertOk();
        $this->assertSame(2, (int) $this->order->fresh()->quantity);
        $this->deleteJson(self::URL . "/delete/{$id}", [], $h)->assertOk();
    }

    public function test_an_admin_can_see_and_manage_every_order(): void
    {
        $h = $this->h($this->admin);

        $this->getJson(self::URL . '/list', $h)->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson(self::URL . "/list?reseller_id={$this->owner->id}", $h)->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson(self::URL . "/details/{$this->order->id}", $h)->assertOk();
        $this->putJson(self::URL . "/update/{$this->order->id}", ['status' => 'confirmed'], $h)->assertOk();
        $this->deleteJson(self::URL . "/delete/{$this->order->id}", [], $h)->assertOk();
    }
}
