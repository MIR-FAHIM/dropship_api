<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Models\UserEditLog;
use App\Models\WalletTopup;
use App\Service\ApiTokenService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Admin switches on a dropshipper: verified badge and "no reliability deposit". */
class DropshipperFlagsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $reseller;
    private OrderAccountingService $acc;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        OrderStatus::updateOrCreate(['id' => 1], ['name' => 'Pending', 'type' => 'order', 'is_active' => true]);
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->reseller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->acc = app(OrderAccountingService::class);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain']];
    }

    private function flags(array $body, ?User $as = null)
    {
        return $this->patchJson("/api/users/{$this->reseller->id}/dropshipper-flags", $body, $this->h($as ?? $this->admin));
    }

    private function waitingOrder(): Order
    {
        $n = ++$this->seq;
        $o = Order::create(['user_id' => $this->reseller->id, 'order_number' => 'ORD-F-' . $n, 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800, 'reseller_price' => 800,
            'reseller_profit' => 200, 'shipping_fee' => 130, 'discount' => 0, 'total' => 930, 'remaining_cod' => 930]);
        $this->acc->processOrderBooking($o, ['amount' => 130, 'status' => 'pending', 'recipient' => 'platform']);

        return $o->fresh();
    }

    public function test_admin_ticks_the_verified_badge_and_can_remove_it(): void
    {
        $this->flags(['is_verified' => true])->assertOk()->assertJsonPath('data.user.is_verified', true);
        $this->reseller->refresh();
        $this->assertNotNull($this->reseller->verified_at);
        $this->assertSame($this->admin->id, $this->reseller->verified_by);

        $this->getJson("/api/users/details/{$this->reseller->id}", $this->h($this->admin))->assertJsonPath('data.is_verified', true);

        $this->flags(['is_verified' => false])->assertOk()->assertJsonPath('data.user.is_verified', false);
        $this->assertSame(2, UserEditLog::where('user_id', $this->reseller->id)->count());
    }

    public function test_deposit_switch_off_means_no_deposit_and_waives_unpaid_waiting_ones(): void
    {
        $this->assertTrue($this->acc->checkAdvanceEligibility($this->reseller->id)['requires_advance']);

        $unpaid = $this->waitingOrder();
        $withRecharge = $this->waitingOrder();
        WalletTopup::create(['user_id' => $this->reseller->id, 'order_id' => $withRecharge->id, 'amount' => 130,
            'payment_method' => 'bkash', 'trx_id' => 'BK-WAIT', 'status' => 'pending']);

        $this->flags(['advance_exempt' => true])->assertOk()
            ->assertJsonPath('data.user.advance_exempt', true)
            ->assertJsonPath('data.waived_deposit_orders', [$unpaid->order_number]);

        $eligibility = $this->acc->checkAdvanceEligibility($this->reseller->id);
        $this->assertFalse($eligibility['requires_advance']);
        $this->assertTrue($eligibility['advance_exempt']);
        $this->getJson('/api/orders/check-advance-requirement', $this->h($this->reseller))
            ->assertJsonPath('data.requires_advance', false);

        $this->assertSame('none', $unpaid->fresh()->advance_status);
        $this->assertSame('pending', $withRecharge->fresh()->advance_status); // money waiting: left for the admin

        // Switched back on: deposits are asked again (fewer than 5 completed orders).
        $this->flags(['advance_exempt' => false])->assertOk();
        $this->assertTrue($this->acc->checkAdvanceEligibility($this->reseller->id)['requires_advance']);
    }

    public function test_only_admins_can_change_the_switches(): void
    {
        $this->flags(['is_verified' => true, 'advance_exempt' => true], $this->reseller)->assertStatus(403);
        $this->reseller->refresh();
        $this->assertFalse($this->reseller->is_verified);
        $this->assertFalse((bool) $this->reseller->advance_exempt);

        // Profile edits can't set them either.
        $this->putJson("/api/users/update/{$this->reseller->id}", ['verified_at' => now(), 'advance_exempt' => true], $this->h($this->reseller));
        $this->reseller->refresh();
        $this->assertFalse($this->reseller->is_verified);
        $this->assertFalse((bool) $this->reseller->advance_exempt);
    }
}
