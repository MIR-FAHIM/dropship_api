<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderReturnPenalty;
use App\Models\OrderStatus;
use App\Models\ResellerTransaction;
use App\Models\ReturnChargeReceipt;
use App\Models\Transaction;
use App\Models\User;
use App\Service\ApiTokenService;
use App\Service\CashflowReportService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Return charges a dropshipper will give to the admin: mark received (cash or wallet), undo. */
class ReturnChargeReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/delivery-companies/carrybee/return-charges';

    private User $adminUser;
    private array $admin;
    private User $drop;
    private Order $a;
    private Order $b;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        OrderStatus::updateOrCreate(['id' => 8], ['name' => 'Returned', 'type' => 'delivery', 'is_active' => true]);
        $this->adminUser = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0, 'name' => 'Boss']);
        $this->admin = $this->headersFor($this->adminUser, ['basic', 'admin']);
        $this->drop = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'name' => 'Mahdi']);
        $this->a = $this->returned($this->drop, 100.8);
        $this->b = $this->returned($this->drop, 126.5);
    }

    private function headersFor(User $user, array $abilities = ['basic']): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, $abilities)['plain']];
    }

    private function returned(User $user, float $charge, ?string $payer = 'dropshipper'): Order
    {
        $order = Order::create(['order_number' => 'ORD-RC-' . uniqid(), 'user_id' => $user->id, 'customer_name' => 'C', 'customer_phone' => '017',
            'shipping_address' => 'A', 'total' => 990, 'subtotal' => 860, 'shipping_fee' => 130, 'status' => 8, 'payment_status' => 'unpaid']);
        OrderReturnPenalty::create(['order_id' => $order->id, 'amount' => $charge, 'payer' => $payer]);

        return $order;
    }

    private function body(array $extra = []): array
    {
        return $extra + ['dropshipper_id' => $this->drop->id, 'order_ids' => [$this->a->id, $this->b->id], 'amount' => 227.3, 'payment_method' => 'bkash', 'trx_id' => 'BK123'];
    }

    private function receive(array $extra = [])
    {
        return $this->postJson(self::URL . '/receive', $this->body($extra), $this->admin);
    }

    private function wallet(float $amount): void
    {
        ResellerTransaction::create(['reseller_id' => $this->drop->id, 'amount' => $amount, 'trx_id' => 'W' . uniqid(), 'trx_type' => 'credit', 'type' => 'wallet_topup', 'status' => 'completed', 'source' => 'bkash']);
    }

    private function balance(): float
    {
        return app(OrderAccountingService::class)->calculateUserBalances($this->drop->id)['net_balance'];
    }

    private function boardAmount(): float
    {
        // Not ?refresh=1: receiving and undoing must clear the cached board themselves.
        return (float) collect($this->getJson('/api/reports/money-board', $this->admin)->assertOk()->json('data.owes.dropshippers_owe_admin'))->sum('amount');
    }

    private function cashIn(): array
    {
        return collect(app(CashflowReportService::class)->build(Carbon::now('Asia/Dhaka')->subDays(10)->toDateString())['cash_in'])->firstWhere('key', 'return_charge');
    }

    public function test_list_shows_only_open_dropshipper_charges(): void
    {
        $this->returned($this->drop, 50, 'admin');
        $this->returned($this->drop, 60, null);
        // A deposit paid from the wallet is still held; one that was given back is not.
        foreach ([$this->a, $this->b] as $o) {
            ResellerTransaction::create(['reseller_id' => $this->drop->id, 'order_id' => $o->id, 'amount' => 130, 'trx_id' => "D{$o->id}", 'trx_type' => 'debit', 'type' => 'order_advance', 'status' => 'completed']);
        }
        ResellerTransaction::create(['reseller_id' => $this->drop->id, 'order_id' => $this->b->id, 'amount' => 130, 'trx_id' => 'R', 'trx_type' => 'credit', 'type' => 'advance_refund', 'status' => 'completed']);

        $d = $this->getJson(self::URL, $this->admin)->assertOk()->json('data');
        $this->assertEquals(227.3, $d['total']);
        $this->assertCount(1, $d['dropshippers']);
        $this->assertSame('Mahdi', $d['dropshippers'][0]['name']);
        $this->assertSame([$this->a->id, $this->b->id], array_column($d['dropshippers'][0]['orders'], 'order_id'));
        $this->assertEquals([130, 0], array_column($d['dropshippers'][0]['orders'], 'deposit_held'));
        $this->assertEquals(130, $d['dropshippers'][0]['deposit_held']);
        $this->assertSame([], $d['receipts']);
    }

    public function test_bkash_payment_clears_the_board_and_is_cash_in(): void
    {
        $this->assertEquals(227.3, $this->boardAmount());
        $day = Carbon::now('Asia/Dhaka')->subDays(2)->toDateString();

        $r = $this->receive(['order_ids' => [$this->a->id], 'amount' => 100.8, 'received_on' => $day])->assertOk()->json('data');
        $this->assertSame('Boss', $r['received_by']);
        $this->assertSame($day, Carbon::parse($r['received_at'])->timezone('Asia/Dhaka')->toDateString());

        $this->assertEquals(126.5, $this->boardAmount());
        $this->assertEquals(100.8, $this->cashIn()['amount']);
        $this->assertEquals(100.8, Transaction::where('type', 'return_charge')->where('status', 'completed')->where('trx_type', 'credit')->sum('amount'));
        $this->assertEquals(0, $this->balance());

        $d = $this->getJson(self::URL, $this->admin)->json('data');
        $this->assertSame([$this->b->id], array_column($d['dropshippers'][0]['orders'], 'order_id'));
        $this->assertCount(1, $d['receipts']);
    }

    public function test_wallet_payment_lowers_the_balance_and_is_not_cash(): void
    {
        $this->wallet(200);
        $this->receive(['payment_method' => 'wallet'])->assertStatus(422);
        $this->assertEquals(200, $this->balance());
        $this->assertEquals(227.3, $this->boardAmount());

        $this->wallet(100);
        $this->receive(['payment_method' => 'wallet'])->assertOk();
        $this->assertEquals(72.7, $this->balance());
        $this->assertEquals(0, $this->boardAmount());
        $this->assertEquals(0, $this->cashIn()['amount']);
        $this->assertSame(0, Transaction::where('type', 'return_charge')->count());
    }

    public function test_undo_opens_the_charges_again_and_they_can_be_received_again(): void
    {
        $this->wallet(300);
        $wallet = $this->receive(['payment_method' => 'wallet'])->assertOk()->json('data.id');
        $undo = self::URL . "/receipts/{$wallet}/undo";
        $this->postJson($undo, [], $this->admin)->assertStatus(422);
        $this->postJson($undo, ['reason' => 'Wrong person'], $this->admin)->assertOk()->assertJsonPath('data.undone_by', 'Boss');
        $this->postJson($undo, ['reason' => 'Again'], $this->admin)->assertStatus(422);
        $this->assertEquals(300, $this->balance());
        $this->assertEquals(227.3, $this->boardAmount());

        // Same orders from the wallet a second time, undone again, then by bKash.
        $second = $this->receive(['payment_method' => 'wallet'])->assertOk()->json('data.id');
        $this->postJson(self::URL . "/receipts/{$second}/undo", ['reason' => 'x'], $this->admin)->assertOk();
        $this->assertEquals(300, $this->balance());
        $cash = $this->receive()->assertOk()->json('data.id');
        $this->assertEquals(227.3, $this->cashIn()['amount']);
        $this->postJson(self::URL . "/receipts/{$cash}/undo", ['reason' => 'x'], $this->admin)->assertOk();
        $this->assertEquals(0, $this->cashIn()['amount']);
        $this->assertSame('reversed', Transaction::where('type', 'return_charge')->value('status'));
        $this->receive()->assertOk(); // the undone transaction ID can be used again
    }

    public function test_wrong_requests_change_nothing(): void
    {
        $other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $foreign = $this->returned($other, 90);
        $adminPays = $this->returned($this->drop, 70, 'admin');
        $tomorrow = Carbon::now('Asia/Dhaka')->addDay()->toDateString();
        foreach ([
            ['trx_id' => ''],
            ['amount' => 200],
            ['payment_method' => 'gold'],
            ['received_on' => $tomorrow],
            ['order_ids' => []],
            ['order_ids' => [$foreign->id], 'amount' => 90],
            ['order_ids' => [$adminPays->id], 'amount' => 70],
        ] as $bad) {
            $this->receive($bad)->assertStatus(422);
        }
        $this->assertSame(0, ReturnChargeReceipt::count());
        $this->assertEquals(0, OrderReturnPenalty::sum('received_amount'));

        $this->receive()->assertOk();
        $this->receive(['trx_id' => 'BK124'])->assertStatus(422); // pressed twice
        $third = $this->returned($this->drop, 40);
        $this->receive(['order_ids' => [$third->id], 'amount' => 40])->assertStatus(422); // same transaction ID
        $this->assertSame(1, ReturnChargeReceipt::count());
    }

    public function test_payer_can_not_change_after_the_money_came_and_a_higher_charge_leaves_the_rest_open(): void
    {
        $this->receive()->assertOk();
        $this->postJson("/api/delivery-companies/carrybee/reconcile/orders/{$this->a->id}/penalty", ['payer' => 'admin'], $this->admin)->assertStatus(422);
        $this->assertSame('dropshipper', OrderReturnPenalty::where('order_id', $this->a->id)->value('payer'));

        // CarryBee later corrects the charge upwards.
        OrderReturnPenalty::where('order_id', $this->a->id)->update(['amount' => 110.8]);
        Cache::flush();
        $this->assertEquals(10, $this->boardAmount());
        $this->receive(['order_ids' => [$this->a->id], 'amount' => 10, 'payment_method' => 'cash', 'trx_id' => null])->assertOk();
        $this->assertEquals(0, $this->boardAmount());
    }

    public function test_only_the_right_admins(): void
    {
        $drop = $this->headersFor($this->drop);
        $this->getJson(self::URL, $drop)->assertForbidden();
        $this->postJson(self::URL . '/receive', $this->body(), $drop)->assertForbidden();
        $this->postJson(self::URL . '/receipts/1/undo', ['reason' => 'x'], $drop)->assertForbidden();
        $this->getJson(self::URL)->assertUnauthorized();
    }
}
