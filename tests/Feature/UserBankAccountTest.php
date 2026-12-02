<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Models\UserBankAccount;
use App\Service\ApiTokenService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Profile → Withdrawal Bank/MFS: bank and MFS payout accounts. */
class UserBankAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $reseller;
    private User $other;
    private User $admin;
    private PaymentMethod $bkash;
    private PaymentMethod $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->bkash = PaymentMethod::create(['name' => 'Bkash', 'type' => 'MFS', 'is_active' => true]);
        $this->bank = PaymentMethod::create(['name' => 'Bank', 'type' => 'Bank', 'is_active' => true]);
    }

    private function h(?User $u = null): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u ?? $this->reseller, ['basic'])['plain']];
    }

    private function add(array $body, ?User $as = null)
    {
        return $this->postJson('/api/paymentmethods/add-user-bank-account', $body, $this->h($as));
    }

    public function test_bank_needs_bank_name_and_account_name_and_mfs_needs_a_mobile_number(): void
    {
        $this->add(['payment_method_id' => $this->bank->id, 'account_no' => '1234567890', 'acc_name' => 'Fahim'])->assertStatus(422)
            ->assertJsonPath('message', 'ব্যাংকের নাম দিন।');
        $this->add(['payment_method_id' => $this->bank->id, 'account_no' => '1234567890', 'bank_name' => 'DBBL'])->assertStatus(422);
        $this->add(['payment_method_id' => $this->bank->id, 'account_no' => '1234 5678 90', 'bank_name' => 'Dutch-Bangla Bank', 'acc_name' => 'Fahim Ahmed', 'branch' => 'Uttara', 'route' => '090264725'])
            ->assertCreated()
            ->assertJsonPath('data.bank_name', 'Dutch-Bangla Bank')
            ->assertJsonPath('data.acc_name', 'Fahim Ahmed')
            ->assertJsonPath('data.account_no', '1234567890');

        $this->add(['payment_method_id' => $this->bkash->id, 'account_no' => '12345'])->assertStatus(422);
        $this->add(['payment_method_id' => $this->bkash->id, 'account_no' => '+880 1711-223344'])->assertCreated()
            ->assertJsonPath('data.account_no', '01711223344')
            ->assertJsonPath('data.bank_name', 'Bkash');
        // Same account twice.
        $this->add(['payment_method_id' => $this->bkash->id, 'account_no' => '01711223344'])->assertStatus(422);
    }

    public function test_accounts_are_private_and_editable_and_removable_by_their_owner(): void
    {
        $id = $this->add(['payment_method_id' => $this->bkash->id, 'account_no' => '01711223344'])->json('data.id');

        // user_id in the body is ignored for non-admins: it is always your own account.
        $this->add(['user_id' => $this->other->id, 'payment_method_id' => $this->bkash->id, 'account_no' => '01811223344'])->assertCreated();
        $this->assertSame(0, UserBankAccount::where('user_id', $this->other->id)->count());

        $this->getJson("/api/paymentmethods/get-user-bank-accounts/{$this->other->id}", $this->h())->assertStatus(403);
        $this->getJson("/api/paymentmethods/get-user-bank-accounts/{$this->reseller->id}", $this->h($this->admin))->assertOk();

        $this->putJson("/api/paymentmethods/update-user-bank-account/{$id}", ['payment_method_id' => $this->bkash->id, 'account_no' => '01911223344', 'acc_name' => 'Fahim'], $this->h($this->other))->assertStatus(404);
        $this->putJson("/api/paymentmethods/update-user-bank-account/{$id}", ['payment_method_id' => $this->bkash->id, 'account_no' => '01911223344', 'acc_name' => 'Fahim'], $this->h())
            ->assertOk()->assertJsonPath('data.account_no', '01911223344');

        $this->deleteJson("/api/paymentmethods/delete-user-bank-account/{$id}", [], $this->h($this->other))->assertStatus(404);
        $this->deleteJson("/api/paymentmethods/delete-user-bank-account/{$id}", [], $this->h())->assertOk();
        $this->assertFalse((bool) UserBankAccount::find($id)->is_active);
        $this->assertCount(1, $this->getJson("/api/paymentmethods/get-user-bank-accounts/{$this->reseller->id}?active=1", $this->h())->json('data'));

        // Only admins add payment methods.
        $this->postJson('/api/paymentmethods/add-payment-method', ['name' => 'Fake'], $this->h())->assertStatus(403);
    }

    public function test_withdraw_only_to_your_own_active_account(): void
    {
        ResellerTransaction::create(['reseller_id' => $this->reseller->id, 'amount' => 500, 'trx_id' => 'SEED', 'trx_type' => 'credit', 'type' => 'manual_seed', 'status' => 'completed']);
        $theirs = UserBankAccount::create(['user_id' => $this->other->id, 'payment_method_id' => $this->bkash->id, 'bank_name' => 'Bkash', 'account_no' => '01999999999', 'is_active' => true]);
        $mine = UserBankAccount::create(['user_id' => $this->reseller->id, 'payment_method_id' => $this->bkash->id, 'bank_name' => 'Bkash', 'account_no' => '01711223344', 'is_active' => true]);
        $acc = app(OrderAccountingService::class);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            $acc->reserveWithdrawal($this->reseller->id, 100, null, $theirs->id);
        } finally {
            $this->assertNotNull($acc->reserveWithdrawal($this->reseller->id, 100, null, $mine->id));
        }
    }
}
