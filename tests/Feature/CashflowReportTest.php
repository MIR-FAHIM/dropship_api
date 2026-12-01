<?php

namespace Tests\Feature;

use App\Models\CarrybeeInvoiceLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSettlement;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\SettlementInvoice;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WalletTopup;
use App\Service\ApiTokenService;
use App\Service\CashflowReportService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Admin cashflow report: cash in/out of the platform's own accounts, opening/closing
 * balance for a period, and who the money in hand belongs to.
 */
class CashflowReportTest extends TestCase
{
    use RefreshDatabase;

    private OrderAccountingService $accounting;
    private User $admin;
    private User $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->accounting = app(OrderAccountingService::class);

        foreach ([1 => 'Pending', 6 => 'Delivered', 9 => 'Completed', 10 => 'Carrybee Paid'] as $id => $name) {
            OrderStatus::updateOrCreate(['id' => $id], ['name' => $name, 'type' => 'other', 'is_active' => true]);
        }

        $this->admin = User::factory()->create(['email' => 'cf_admin@test.com', 'user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->reseller = User::factory()->create(['email' => 'cf_reseller@test.com', 'user_type' => 'dropshipper', 'banned' => 0]);
    }

    private function vendor(bool $ownAccount): Vendor
    {
        $user = User::factory()->create(['email' => 'cf_vendor_' . uniqid() . '@test.com', 'user_type' => 'vendor']);

        return Vendor::create(['user_id' => $user->id, 'shop_name' => $ownAccount ? 'Own Account Shop' : 'Platform Shop', 'is_active' => true, 'has_own_delivery_account' => $ownAccount]);
    }

    /** Delivered order (900 total, product 500/600) that CarryBee has paid. */
    private function deliveredPaidOrder(Vendor $vendor): Order
    {
        $product = Product::create([
            'name' => 'P', 'slug' => 'p-' . uniqid(), 'sku' => 'SKU-' . uniqid(),
            'unit_price' => 500.00, 'admin_price' => 600.00, 'price' => 800.00,
            'current_stock' => 50, 'category_id' => 1, 'vendor_id' => $vendor->id, 'status' => 1,
        ]);
        $order = Order::create([
            'user_id' => $this->reseller->id, 'order_number' => 'ORD-CF-' . uniqid(), 'status' => 6,
            'payment_status' => 'unpaid', 'customer_name' => 'John', 'customer_phone' => '017',
            'shipping_address' => 'addr', 'zone' => 'Dhaka',
            'subtotal' => 800, 'reseller_price' => 800, 'reseller_profit' => 200,
            'shipping_fee' => 100, 'discount' => 0, 'total' => 900, 'remaining_cod' => 900,
            'vendor_id' => $vendor->id, 'courier_account_owner' => $vendor->has_own_delivery_account ? 'vendor' : 'platform',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'shop_id' => $vendor->id,
            'product_name' => 'P', 'sku' => $product->sku,
            'unit_price' => 500, 'admin_price' => 600, 'reseller_price' => 800,
            'qty' => 1, 'line_total' => 800, 'line_total_reseller_profit' => 200, 'status' => 1,
        ]);
        $this->accounting->processOrderDelivery($order, ['actual_courier_fee' => 50.00, 'actual_cod_fee' => 9.00, 'confirmed' => true]);
        $order->refresh()->forceFill(['carrybee_paid_at' => now()])->save();

        return $order->refresh();
    }

    private function approvedTopup(float $amount): WalletTopup
    {
        $topup = WalletTopup::create(['user_id' => $this->reseller->id, 'amount' => $amount, 'payment_method' => 'bkash', 'trx_id' => 'TOP-' . uniqid(), 'status' => 'pending']);

        return $this->accounting->approveWalletTopup($topup, $this->admin->id);
    }

    private function report(?string $from = null, ?string $to = null): array
    {
        Cache::flush();

        return app(CashflowReportService::class)->build($from, $to);
    }

    private function category(array $report, string $key): array
    {
        return collect(array_merge($report['cash_in'], $report['cash_out']))->firstWhere('key', $key);
    }

    public function test_cash_book_counts_every_real_movement_once(): void
    {
        $order = $this->deliveredPaidOrder($this->vendor(false));

        // CarryBee paid but its invoice isn't synced: estimated from the order.
        $report = $this->report();
        $estimated = $this->category($report, 'carrybee_payout');
        $this->assertGreaterThan(0, $estimated['amount']);
        $this->assertEquals($estimated['amount'], $estimated['estimated_amount']);

        // CarryBee invoice synced: exact collected − fees.
        CarrybeeInvoiceLine::create([
            'account_key' => 'platform', 'vendor_id' => null, 'invoice_id' => 'CB-INV-1', 'invoiced_date' => now()->toDateString(),
            'receivable_status' => 'Paid', 'consignment_id' => 'C1', 'order_id' => $order->id, 'line_type' => 'delivery',
            'collected' => 900, 'delivery_fee' => 50, 'cod_fee' => 9, 'total_fee' => 59,
        ]);

        $this->approvedTopup(500);

        $balance = $this->accounting->calculateUserBalances($this->reseller->id);
        $this->assertEquals(500.00, $balance['available_balance']);
        $withdraw = $this->accounting->reserveWithdrawal($this->reseller->id, 300);
        $this->accounting->transferWithdrawal($withdraw, 'BKASH-OUT-1');

        // Admin pays the vendor the product price.
        OrderSettlement::where('order_id', $order->id)->where('settlement_type', OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE)
            ->update(['status' => OrderSettlement::STATUS_SETTLED, 'settled_trx_id' => 'BANK-V-1', 'settled_at' => now()]);

        $report = $this->report();

        $this->assertEquals(841.00, $this->category($report, 'carrybee_payout')['amount']);
        $this->assertEquals(0.00, $this->category($report, 'carrybee_payout')['estimated_amount']);
        $this->assertEquals(500.00, $this->category($report, 'wallet_topup')['amount']);
        $this->assertEquals(300.00, $this->category($report, 'dropshipper_withdraw')['amount']);
        $this->assertEquals(500.00, $this->category($report, 'vendor_payout')['amount']);

        $this->assertEquals(0.00, $report['summary']['opening_balance']);
        $this->assertEquals(1341.00, $report['summary']['cash_in']);
        $this->assertEquals(800.00, $report['summary']['cash_out']);
        $this->assertEquals(541.00, $report['summary']['closing_balance']);
        $this->assertEquals(541.00, $report['position']['cash_balance']);
        $this->assertCount(4, $report['entries']);
        $this->assertEquals(541.00, $report['entries'][0]['balance_after']); // newest first

        // The wallet still holds 200 of the dropshipper's money; it isn't the platform's.
        $wallet = collect($report['position']['belongs_to_others'])->firstWhere('key', 'dropshipper_wallets');
        $this->assertEquals(200.00, $wallet['amount']);
        $this->assertEquals(
            round(541.00 - $report['position']['belongs_to_others_total'], 2),
            $report['position']['platform_own']
        );
    }

    public function test_period_moves_older_cash_into_the_opening_balance(): void
    {
        $old = $this->approvedTopup(400);
        $old->forceFill(['approved_at' => now()->subDays(20)])->save();
        $this->approvedTopup(100);

        $from = now('Asia/Dhaka')->subDays(5)->toDateString();
        $to = now('Asia/Dhaka')->toDateString();
        $report = $this->report($from, $to);

        $this->assertEquals(400.00, $report['summary']['opening_balance']);
        $this->assertEquals(100.00, $report['summary']['cash_in']);
        $this->assertEquals(500.00, $report['summary']['closing_balance']);
        $this->assertCount(6, $report['daily']);
        $this->assertEquals(500.00, end($report['daily'])['balance']);
        $this->assertCount(1, $report['entries']);
    }

    public function test_vendor_invoice_from_own_account_vendor_is_cash_in_and_not_counted_twice(): void
    {
        $vendor = $this->vendor(true);
        $order = $this->deliveredPaidOrder($vendor);
        $owes = $this->accounting->calculateOrderStakeBreakdown($order)['supplier']['supplier_owes_platform'];
        $this->assertGreaterThan(0, $owes);

        $this->accounting->createVendorSettlementInvoice([
            'vendor_id' => $vendor->id, 'order_ids' => [$order->id], 'status' => SettlementInvoice::STATUS_PAID, 'trx_id' => 'V-PAY-1',
        ]);

        $report = $this->report();
        $this->assertEquals(round($owes, 2), $this->category($report, 'vendor_payment')['amount']);
        $this->assertEquals(0.00, $this->category($report, 'vendor_payout')['amount']);
        // CarryBee paid the vendor's own account, not the platform's.
        $this->assertEquals(0.00, $this->category($report, 'carrybee_payout')['amount']);
    }

    public function test_endpoint_is_for_admins_only(): void
    {
        $adminToken = ApiTokenService::create($this->admin, ['basic', 'admin'], 60, 'tok')['plain'];
        $resellerToken = ApiTokenService::create($this->reseller, ['basic'], 60, 'tok')['plain'];

        $this->withHeader('Authorization', 'Bearer ' . $resellerToken)
            ->getJson('/api/reports/cashflow-dashboard')->assertStatus(403);

        $response = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/reports/cashflow-dashboard?date_from=2026-11-01&date_to=2026-11-30');
        $response->assertStatus(200);
        $data = $response->json('data');
        foreach (['period', 'summary', 'cash_in', 'cash_out', 'income', 'position', 'daily', 'entries', 'checks'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
        $this->assertCount(30, $data['daily']);
    }
}
