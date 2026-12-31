<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PaymentErrorLog;
use App\Models\User;
use App\Models\WalletTopup;
use App\Service\ApiTokenService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Failed wallet recharges and advance payments are written to payment_error_logs. */
class PaymentErrorLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        OrderStatus::updateOrCreate(['id' => 1], ['name' => 'Pending', 'type' => 'order', 'is_active' => true]);
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->reseller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'name' => 'Rahim']);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain']];
    }

    public function test_duplicate_recharge_trx_is_logged_with_the_message_the_user_saw(): void
    {
        $h = $this->h($this->reseller);
        $this->postJson('/api/wallet/topup', ['amount' => 500, 'payment_method' => 'bkash', 'trx_id' => 'DL168QTSNW'], $h)->assertCreated();
        $this->assertSame(0, PaymentErrorLog::count()); // success is not logged

        $this->postJson('/api/wallet/topup', ['amount' => 500, 'payment_method' => 'bkash', 'trx_id' => 'DL168QTSNW'], $h)->assertStatus(422);

        $log = PaymentErrorLog::firstOrFail();
        $this->assertSame('recharge_request', $log->context);
        $this->assertSame($this->reseller->id, $log->user_id);
        $this->assertSame(422, $log->status_code);
        $this->assertSame('DL168QTSNW', $log->trx_id);
        $this->assertEquals(500.0, $log->amount);
        $this->assertStringContainsString('already submitted', $log->message);
    }

    public function test_validation_and_advance_failures_are_logged(): void
    {
        $h = $this->h($this->reseller);
        // Too small: message comes from the field error.
        $this->postJson('/api/wallet/topup', ['amount' => 9, 'payment_method' => 'bkash', 'trx_id' => 'T-1'], $h)->assertStatus(422);
        $this->assertStringContainsString('amount', PaymentErrorLog::latest('id')->first()->message);
        $this->postJson('/api/wallet/topup', ['amount' => 10, 'payment_method' => 'bkash', 'trx_id' => 'T-1'], $h)->assertCreated();

        // Advance payment without a trx id, for an order.
        $order = Order::create(['user_id' => $this->reseller->id, 'order_number' => 'ORD-PE-1', 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800, 'reseller_price' => 800,
            'reseller_profit' => 200, 'shipping_fee' => 130, 'discount' => 0, 'total' => 930, 'remaining_cod' => 930]);
        app(OrderAccountingService::class)->processOrderBooking($order, ['amount' => 130, 'status' => 'pending', 'recipient' => 'platform']);
        $this->postJson("/api/orders/{$order->id}/pay-advance", ['payment_method' => 'bkash', 'amount' => 130], $h)->assertStatus(422);

        $log = PaymentErrorLog::latest('id')->first();
        $this->assertSame('advance_pay', $log->context);
        $this->assertSame($order->id, $log->order_id);
    }

    public function test_admin_recharge_approve_conflict_is_logged_and_admins_can_list_logs(): void
    {
        WalletTopup::create(['user_id' => $this->reseller->id, 'amount' => 200, 'payment_method' => 'bkash', 'trx_id' => 'DUP', 'status' => 'rejected']);
        $pending = WalletTopup::create(['user_id' => $this->reseller->id, 'amount' => 200, 'payment_method' => 'bkash', 'trx_id' => 'DUP', 'status' => 'pending']);
        $rejected = WalletTopup::where('status', 'rejected')->first();

        $this->postJson("/api/wallet/topup/{$rejected->id}/approve", [], $this->h($this->admin))->assertStatus(422);
        $log = PaymentErrorLog::latest('id')->first();
        $this->assertSame('recharge_approve', $log->context);
        $this->assertSame($rejected->id, $log->topup_id);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertStringContainsString("#{$pending->id}", $log->message);

        $this->getJson('/api/error-logs/payment?context=recharge_approve', $this->h($this->admin))->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.context_label', 'Recharge approve (admin)');
        $this->getJson('/api/error-logs/payment', $this->h($this->reseller))->assertStatus(403);
        $this->getJson('/api/error-logs/report/overall', $this->h($this->admin))->assertOk()
            ->assertJsonPath('data.today_separated_error_count.payment', 1);
    }
}
