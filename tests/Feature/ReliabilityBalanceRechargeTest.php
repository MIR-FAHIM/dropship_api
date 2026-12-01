<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Models\WalletTopup;
use App\Service\ApiTokenService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The reliability deposit (60/130) is held from the dropshipper's wallet. Money already in
 * the wallet counts: bKash/Nagad only recharges the missing part, and the deposit is taken
 * from the wallet once the admin approves that recharge.
 */
class ReliabilityBalanceRechargeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $reseller;
    private OrderAccountingService $acc;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1 => 'Pending', 7 => 'Cancelled'] as $id => $name) {
            OrderStatus::updateOrCreate(['id' => $id], ['name' => $name, 'type' => 'order', 'is_active' => true]);
        }
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->reseller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->acc = app(OrderAccountingService::class);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain']];
    }

    private function wallet(float $amount): void
    {
        ResellerTransaction::create(['reseller_id' => $this->reseller->id, 'amount' => $amount, 'trx_id' => 'SEED-' . uniqid(),
            'trx_type' => 'credit', 'type' => 'manual_seed', 'status' => 'completed']);
    }

    private function available(): float
    {
        return $this->acc->calculateUserBalances($this->reseller->id)['available_balance'];
    }

    private function pendingOrder(float $deposit = 130): Order
    {
        $n = ++$this->seq;
        $o = Order::create(['user_id' => $this->reseller->id, 'order_number' => 'ORD-RB-' . $n, 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800, 'reseller_price' => 800,
            'reseller_profit' => 200, 'shipping_fee' => $deposit, 'discount' => 0, 'total' => 800 + $deposit, 'remaining_cod' => 800 + $deposit]);
        $this->acc->processOrderBooking($o, ['amount' => $deposit, 'status' => 'pending', 'recipient' => 'platform']);

        return $o->fresh();
    }

    private function pay(Order $o, string $trx)
    {
        return $this->postJson("/api/orders/{$o->id}/pay-advance",
            ['payment_method' => 'bkash', 'trx_id' => $trx, 'amount' => 130, 'sender_phone' => '017'], $this->h($this->reseller));
    }

    public function test_wallet_balance_counts_and_only_the_missing_part_is_recharged(): void
    {
        $this->wallet(50);
        $order = $this->pendingOrder(130);

        $details = $this->getJson("/api/orders/details/{$order->id}", $this->h($this->reseller))->assertOk()->json('data.advance_shortfall');
        $this->assertEquals(50.0, $details['covered_by_wallet']);
        $this->assertEquals(80.0, $details['recharge_needed']);

        $this->pay($order, 'BK-80')->assertOk()->assertJsonPath('data.advance_status', 'pending');
        $topup = WalletTopup::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(80.0, $topup->amount);
        $this->assertSame('pending', $order->fresh()->advance_status);
        $this->assertEquals(50.0, $this->available()); // nothing taken until verified

        // Sending the same recharge again doesn't add a second one.
        $this->pay($order, 'BK-80')->assertOk();
        $this->assertSame(1, WalletTopup::where('order_id', $order->id)->count());
        // A different trx while one is waiting is refused.
        $this->pay($order, 'BK-OTHER')->assertStatus(422);

        // Admin approves the recharge: 80 in, then the full 130 is held from the wallet.
        $this->postJson("/api/wallet/topup/{$topup->id}/approve", [], $this->h($this->admin))->assertOk();
        $order->refresh();
        $this->assertSame('approved', $order->advance_status);
        $this->assertSame('wallet', $order->advance_payment_method);
        $this->assertEquals(130.0, (float) $order->advance_amount);
        $this->assertEquals(0.0, $this->available());

        // Cancelling gives the whole deposit back to the wallet.
        $this->acc->refundOrderAdvance($order, 'cancelled');
        $this->assertEquals(130.0, $this->available());
    }

    public function test_wallet_that_already_covers_the_deposit_needs_no_bkash(): void
    {
        $this->wallet(200);
        $order = $this->pendingOrder(130);

        $this->pay($order, 'BK-NOT-NEEDED')->assertOk()->assertJsonPath('data.advance_status', 'approved');
        $this->assertSame(0, WalletTopup::count());
        $this->assertSame('approved', $order->fresh()->advance_status);
        $this->assertEquals(70.0, $this->available());
    }

    public function test_empty_wallet_recharges_the_full_deposit(): void
    {
        $order = $this->pendingOrder(70);

        $this->pay($order, 'BK-70')->assertOk();
        $topup = WalletTopup::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(70.0, $topup->amount);

        $this->postJson("/api/wallet/topup/{$topup->id}/approve", [], $this->h($this->admin))->assertOk();
        $this->assertSame('approved', $order->fresh()->advance_status);
        $this->assertEquals(0.0, $this->available());
    }

    public function test_rejected_recharge_trx_can_be_submitted_again_but_only_one_is_approved(): void
    {
        $h = $this->h($this->reseller);
        $a = $this->h($this->admin);
        $first = $this->postJson('/api/wallet/topup', ['amount' => 500, 'payment_method' => 'bkash', 'trx_id' => 'DL168QTSNW'], $h)->assertCreated()->json('data.id');

        // While it is pending the same trx is refused.
        $this->postJson('/api/wallet/topup', ['amount' => 500, 'payment_method' => 'bkash', 'trx_id' => 'DL168QTSNW'], $h)->assertStatus(422);

        $this->postJson("/api/wallet/topup/{$first}/reject", ['reason' => 'wrong amount'], $a)->assertOk();
        $second = $this->postJson('/api/wallet/topup', ['amount' => 500, 'payment_method' => 'bkash', 'trx_id' => 'DL168QTSNW'], $h)->assertCreated()->json('data.id');

        // Re-approving the old rejected one would pay the same bKash money twice.
        $this->postJson("/api/wallet/topup/{$first}/approve", [], $a)->assertStatus(422);
        $this->postJson("/api/wallet/topup/{$second}/approve", [], $a)->assertOk();
        $this->assertEquals(500.0, $this->available());
    }

    public function test_admin_takes_the_deposit_from_the_dropshippers_wallet(): void
    {
        $a = $this->h($this->admin);
        $order = $this->pendingOrder(130);

        // Not enough in the wallet: refused with how much is missing, and logged.
        $this->wallet(100);
        $this->postJson("/api/orders/{$order->id}/advance-from-wallet", [], $a)->assertStatus(422)
            ->assertJsonPath('message', "The dropshipper's wallet has only ৳100 available; the deposit is ৳130. They need to recharge ৳30 first.");
        $this->assertSame('advance_from_wallet', \App\Models\PaymentErrorLog::latest('id')->value('context'));
        $this->assertSame('pending', $order->fresh()->advance_status);

        $this->wallet(50);
        $this->postJson("/api/orders/{$order->id}/advance-from-wallet", [], $a)->assertOk();
        $order->refresh();
        $this->assertSame('approved', $order->advance_status);
        $this->assertSame('wallet', $order->advance_payment_method);
        $this->assertSame($this->admin->id, $order->advance_verified_by);
        $this->assertEquals(20.0, $this->available());

        // Only once, and only admins.
        $this->postJson("/api/orders/{$order->id}/advance-from-wallet", [], $a)->assertStatus(422);
        $other = $this->pendingOrder(70);
        $this->postJson("/api/orders/{$other->id}/advance-from-wallet", [], $this->h($this->reseller))->assertStatus(403);

        // Cancelling still gives it back.
        $this->acc->refundOrderAdvance($order, 'cancelled');
        $this->assertEquals(150.0, $this->available());
    }

    public function test_recharge_approved_after_the_wallet_was_spent_keeps_the_order_waiting(): void
    {
        $this->wallet(100);
        $order = $this->pendingOrder(130);
        $this->pay($order, 'BK-30')->assertOk();
        $topup = WalletTopup::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(30.0, $topup->amount);

        // The dropshipper spends the wallet before the admin verifies.
        ResellerTransaction::create(['reseller_id' => $this->reseller->id, 'amount' => 100, 'trx_id' => 'SPEND', 'trx_type' => 'debit',
            'type' => 'manual_seed', 'status' => 'completed']);

        $this->postJson("/api/wallet/topup/{$topup->id}/approve", [], $this->h($this->admin))->assertOk();
        $this->assertSame('pending', $order->fresh()->advance_status);
        $this->assertEquals(30.0, $this->available()); // the recharge is still credited
        $this->assertEquals(100.0, $this->acc->advanceShortfall($order->fresh())['recharge_needed']);
    }
}
