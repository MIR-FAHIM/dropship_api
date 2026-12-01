<?php

namespace Tests\Feature;

use App\Models\CheckoutAttempt;
use App\Models\Order;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Quick order "Continue to Checkout" clicks and the admin Checkout Attempts report. */
class CheckoutAttemptTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->reseller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'name' => 'Karim']);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain']];
    }

    private function click(string $uid, array $extra = [])
    {
        return $this->postJson('/api/checkout-attempts', $extra + [
            'uid' => $uid, 'outcome' => 'continued', 'product_id' => 7, 'product_name' => 'Smart Watch',
            'quantity' => 1, 'collection_amount' => 1500, 'delivery_charge' => 130, 'estimated_profit' => 300,
            'district_name' => 'Dhaka',
        ], $this->h($this->reseller));
    }

    public function test_click_is_recorded_and_a_blocked_then_successful_click_is_one_attempt(): void
    {
        $uid = (string) Str::uuid();
        $this->click($uid, ['outcome' => 'blocked', 'block_reason' => 'থানা / উপজেলা নির্বাচন করুন'])->assertCreated();
        $this->assertSame('blocked', CheckoutAttempt::first()->outcome);

        $this->click($uid)->assertCreated();
        $this->assertSame(1, CheckoutAttempt::count());
        $attempt = CheckoutAttempt::first();
        $this->assertSame('continued', $attempt->outcome);
        $this->assertNull($attempt->block_reason);
        $this->assertSame($this->reseller->id, $attempt->user_id);

        // Not logged in: refused.
        $this->postJson('/api/checkout-attempts', ['uid' => (string) Str::uuid(), 'outcome' => 'continued'])->assertStatus(401);
        // Someone else can't overwrite this attempt.
        $other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->postJson('/api/checkout-attempts', ['uid' => $uid, 'outcome' => 'blocked'], $this->h($other))->assertStatus(422);
    }

    public function test_placed_order_marks_the_attempt_ordered_and_report_counts_it(): void
    {
        $orderedUid = (string) Str::uuid();
        $this->click($orderedUid)->assertCreated();
        $this->click((string) Str::uuid())->assertCreated(); // reached checkout, never ordered
        $this->click((string) Str::uuid(), ['outcome' => 'blocked', 'block_reason' => 'সঠিক মোবাইল নম্বর দিন'])->assertCreated();

        $order = Order::create(['user_id' => $this->reseller->id, 'order_number' => 'ORD-CA-1', 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 1500, 'reseller_price' => 1500,
            'reseller_profit' => 300, 'shipping_fee' => 130, 'discount' => 0, 'total' => 1630, 'remaining_cod' => 1630]);
        CheckoutAttempt::markOrdered($orderedUid, $order);
        $this->assertSame($order->id, CheckoutAttempt::where('uid', $orderedUid)->value('order_id'));

        $data = $this->getJson('/api/reports/checkout-attempts', $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(3, $data['summary']['total_attempts']);
        $this->assertSame(1, $data['summary']['blocked']);
        $this->assertSame(2, $data['summary']['reached_checkout']);
        $this->assertSame(1, $data['summary']['ordered']);
        $this->assertSame(1, $data['summary']['reached_but_not_ordered']);
        $this->assertEquals(33.3, $data['summary']['conversion_percent']);
        $this->assertSame('সঠিক মোবাইল নম্বর দিন', $data['summary']['top_block_reasons'][0]['block_reason']);
        $this->assertSame(3, $data['attempts']['total']);

        $notOrdered = $this->getJson('/api/reports/checkout-attempts?status=not_ordered', $this->h($this->admin))->json('data.attempts.total');
        $this->assertSame(2, $notOrdered);

        $this->getJson('/api/reports/checkout-attempts', $this->h($this->reseller))->assertStatus(403);
    }
}
