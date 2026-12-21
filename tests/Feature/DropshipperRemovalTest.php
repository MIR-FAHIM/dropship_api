<?php

namespace Tests\Feature;

use App\Models\DropshipperRemoval;
use App\Models\Lead;
use App\Models\Order;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Models\UserBankAccount;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Admin → Dropshippers → Remove (2026-12-21): delete entirely without money history,
 * otherwise close the account (login blocked, personal data wiped, orders/money kept).
 */
class DropshipperRemovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->headers = ['Authorization' => 'Bearer ' . ApiTokenService::create($this->admin, ['basic', 'admin'])['plain']];
    }

    private function dropshipper(array $extra = []): User
    {
        return User::factory()->create(array_merge(['user_type' => 'dropshipper', 'banned' => 0, 'phone' => '0171' . random_int(1000000, 9999999)], $extra));
    }

    private function bank(User $u): void
    {
        UserBankAccount::create(['user_id' => $u->id, 'bank_name' => 'bKash', 'account_no' => '01700000000']);
    }

    private function order(User $u, int $status): Order
    {
        return Order::create([
            'user_id' => $u->id, 'order_number' => 'ORD-RM-' . uniqid(), 'status' => $status, 'payment_status' => 'paid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'A', 'subtotal' => 900, 'shipping_fee' => 70, 'total' => 970,
        ]);
    }

    private function trx(User $u, string $type, float $amount): void
    {
        ResellerTransaction::create(['reseller_id' => $u->id, 'amount' => $amount, 'trx_type' => $type, 'type' => 'test', 'status' => 'completed', 'trx_id' => uniqid()]);
    }

    public function test_dropshipper_without_money_is_deleted_entirely(): void
    {
        $d = $this->dropshipper();
        $this->bank($d);
        ApiTokenService::create($d, ['basic']);
        $lead = Lead::create(['name' => 'L', 'phone' => '01800000000', 'phone_normalized' => '8801800000000', 'user_id' => $d->id, 'status' => 'new']);
        $referred = $this->dropshipper(['referred_by' => $d->id]);

        $this->getJson("/api/users/dropshippers/{$d->id}/removal-check", $this->headers)->assertOk()
            ->assertJsonPath('data.mode', 'deleted')
            ->assertJsonPath('data.can_remove', true)
            ->assertJsonPath('data.confirm_text', $d->phone);

        $this->postJson("/api/users/dropshippers/{$d->id}/remove", ['confirm_text' => 'wrong', 'reason' => 'Test account'], $this->headers)->assertStatus(422);
        $this->assertNotNull(User::find($d->id));

        $this->postJson("/api/users/dropshippers/{$d->id}/remove", ['confirm_text' => $d->phone, 'reason' => 'Test account'], $this->headers)
            ->assertOk()->assertJsonPath('data.mode', 'deleted');

        $this->assertNull(User::find($d->id));
        $this->assertSame(0, UserBankAccount::where('user_id', $d->id)->count());
        $this->assertSame(0, DB::table('api_tokens')->where('user_id', $d->id)->count());
        $this->assertNull($lead->fresh()->user_id, 'lead stays, link cleared');
        $this->assertNull($referred->fresh()->referred_by);
        $this->assertDatabaseHas('dropshipper_removals', ['user_id' => $d->id, 'mode' => 'deleted', 'phone' => $d->phone, 'removed_by' => $this->admin->id]);
    }

    public function test_dropshipper_with_settled_history_is_closed_and_money_kept(): void
    {
        $d = $this->dropshipper(['name' => 'Rahim Store', 'email' => 'rahim@example.com']);
        $this->bank($d);
        $order = $this->order($d, 9);
        $this->trx($d, 'credit', 200);
        $this->trx($d, 'debit', 200);

        $this->getJson("/api/users/dropshippers/{$d->id}/removal-check", $this->headers)->assertOk()
            ->assertJsonPath('data.mode', 'closed')
            ->assertJsonPath('data.can_remove', true)
            ->assertJsonPath('data.money.orders.count', 1);

        $this->postJson("/api/users/dropshippers/{$d->id}/remove", ['confirm_text' => $d->phone, 'reason' => 'Asked to leave'], $this->headers)
            ->assertOk()->assertJsonPath('data.mode', 'closed');

        $closed = User::find($d->id);
        $this->assertNotNull($closed);
        $this->assertSame(1, (int) $closed->banned);
        $this->assertNotNull($closed->account_closed_at);
        $this->assertSame("Closed dropshipper #{$d->id}", $closed->name);
        $this->assertNull($closed->phone);
        $this->assertNull($closed->email);
        $this->assertNotNull(Order::find($order->id), 'orders kept');
        $this->assertSame(2, ResellerTransaction::where('reseller_id', $d->id)->count(), 'wallet history kept');
        $this->assertSame(0, UserBankAccount::where('user_id', $d->id)->count());
        $this->assertSame('Rahim Store', DropshipperRemoval::where('user_id', $d->id)->value('name'), 'original name only in the audit log');

        // Gone from the list, cannot be switched back on, cannot be closed twice.
        $ids = collect($this->getJson('/api/users/dropshippers?per_page=100', $this->headers)->json('data.data') ?? $this->getJson('/api/users/dropshippers?per_page=100', $this->headers)->json('data'))->pluck('id');
        $this->assertNotContains($d->id, $ids->all());
        $this->patchJson("/api/users/unban/{$d->id}", [], $this->headers)->assertStatus(422);
        $this->patchJson("/api/users/ban/{$d->id}", [], $this->headers)->assertStatus(422);
        $this->assertSame(1, (int) $closed->fresh()->banned);
        $this->getJson("/api/users/dropshippers/{$d->id}/removal-check", $this->headers)->assertJsonPath('data.can_remove', false);
    }

    public function test_close_is_blocked_until_money_is_settled(): void
    {
        $d = $this->dropshipper();
        $this->order($d, 5); // still on the way
        $this->trx($d, 'credit', 150); // ৳150 in the wallet

        $res = $this->getJson("/api/users/dropshippers/{$d->id}/removal-check", $this->headers)->assertOk()
            ->assertJsonPath('data.mode', 'closed')
            ->assertJsonPath('data.can_remove', false);
        $this->assertCount(2, $res->json('data.blockers'));

        $this->postJson("/api/users/dropshippers/{$d->id}/remove", ['confirm_text' => $d->phone, 'reason' => 'Trying anyway'], $this->headers)->assertStatus(422);
        $this->assertSame(0, (int) $d->fresh()->banned);
        $this->assertSame(0, DropshipperRemoval::count());
    }

    public function test_only_dropshippers_and_old_raw_delete_refuses_them(): void
    {
        $vendor = User::factory()->create(['user_type' => 'vendor', 'banned' => 0]);
        $this->getJson("/api/users/dropshippers/{$vendor->id}/removal-check", $this->headers)->assertStatus(422);

        $d = $this->dropshipper();
        $this->deleteJson("/api/users/delete/{$d->id}", [], $this->headers)->assertStatus(422);
        $this->assertNotNull(User::find($d->id));
    }

    public function test_dropshipper_cannot_use_it(): void
    {
        $d = $this->dropshipper();
        $other = $this->dropshipper();
        $headers = ['Authorization' => 'Bearer ' . ApiTokenService::create($d, ['basic'])['plain']];

        $this->postJson("/api/users/dropshippers/{$other->id}/remove", ['confirm_text' => $other->phone, 'reason' => 'Not allowed'], $headers)->assertStatus(403);
        $this->assertNotNull(User::find($other->id));
    }
}
