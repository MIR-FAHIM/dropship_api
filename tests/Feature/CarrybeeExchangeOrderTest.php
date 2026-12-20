<?php

namespace Tests\Feature;

use App\Models\CarrybeeInvoiceLine;
use App\Models\Category;
use App\Models\DeliveryAssignedInfo;
use App\Models\Order;
use App\Models\OrderAccountingLedger;
use App\Models\OrderItem;
use App\Models\OrderSettlement;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Service\CarrybeeWebhookService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rebuilds order ORD-20261210-4O2NOO (audit 2026-12-20): delivered and paid ৳1,300, then an
 * exchange (E-parcel ৳80, collected ৳0) and the old item's return trip (৳60). The dropshipper
 * cut showed ৳0 because the newest "delivery" line (the exchange parcel) was used, and
 * marking it paid again after a reset never recreated the settlements. The platform carries
 * the extra ৳140 (decided 2026-12-20).
 */
class CarrybeeExchangeOrderTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;
    private User $reseller;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['carrybee.webhook.secret' => 'exchange-secret']);
        $names = [1 => 'Pending', 3 => 'Vendor Is Ready', 4 => 'Shipped', 5 => 'Out for Delivery', 6 => 'Delivered', 7 => 'Cancelled',
            8 => 'Returned', 9 => 'Completed', 10 => 'Carrybee Paid', 11 => 'Lost / Damaged', 12 => 'Return in Transit', 13 => 'Partially Delivered'];
        foreach ($names as $id => $name) {
            OrderStatus::updateOrCreate(['id' => $id], ['name' => $name, 'type' => 'order', 'is_active' => true]);
        }
        $this->reseller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'role' => 'vendor', 'banned' => 0]);
        $this->vendor = Vendor::create(['user_id' => $vendorUser->id, 'shop_name' => 'CW Bazar', 'has_own_delivery_account' => true, 'is_active' => true]);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen-' . uniqid(), 'is_active' => true]);
        $this->product = Product::create([
            'name' => 'Grinder', 'slug' => 'grinder-' . uniqid(), 'sku' => 'GV-1', 'unit_price' => 930, 'admin_price' => 980, 'price' => 1230,
            'current_stock' => 10, 'category_id' => $category->id, 'vendor_id' => $this->vendor->id, 'status' => 1,
        ]);
    }

    private function makeOrder(int $status = 5): Order
    {
        $order = Order::create([
            'user_id' => $this->reseller->id, 'order_number' => 'ORD-X-' . uniqid(), 'status' => $status, 'payment_status' => 'unpaid',
            'customer_name' => 'Rahim', 'customer_phone' => '01711111111', 'shipping_address' => 'House 1, Dhaka', 'zone' => 'Inside District',
            'subtotal' => 1230, 'reseller_price' => 1230, 'shipping_fee' => 70, 'discount' => 0, 'total' => 1300, 'remaining_cod' => 1300,
            'vendor_id' => $this->vendor->id, 'courier_account_owner' => 'vendor',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $this->product->id, 'shop_id' => $this->vendor->id, 'product_name' => 'Grinder', 'sku' => 'GV-1',
            'unit_price' => 930, 'admin_price' => 980, 'reseller_price' => 1230, 'qty' => 1, 'line_total' => 1230, 'status' => 1,
        ]);
        DeliveryAssignedInfo::create([
            'order_id' => $order->id, 'consignment_id' => 'F1210TEST', 'merchant_order_id' => $order->order_number, 'delivery_company_id' => 1,
            'recipient_name' => 'Rahim', 'recipient_phone' => '8801711111111', 'recipient_address' => 'House 1, Dhaka',
            'collectable_amount' => 1300, 'delivery_fee' => 60, 'total_fee' => 73,
        ]);

        return $order->fresh();
    }

    /** The three CarryBee invoice lines the real order got. */
    private function invoiceLines(Order $order): void
    {
        $rows = [
            ['I14', '2026-12-14', 'F1210TEST', CarrybeeInvoiceLine::TYPE_DELIVERY, 1300, 60, 13, 73, 'delivered'],
            ['I17', '2026-12-17', 'E1214TEST', CarrybeeInvoiceLine::TYPE_DELIVERY, 0, 80, 0, 80, 'exchange'],
            ['I19', '2026-12-19', 'C1210TEST', CarrybeeInvoiceLine::TYPE_RETURN, 0, 60, 0, 60, 'returned_to_merchant'],
        ];
        foreach ($rows as [$inv, $date, $cons, $type, $col, $del, $cod, $tot, $st]) {
            CarrybeeInvoiceLine::create([
                'account_key' => "vendor-{$this->vendor->id}", 'vendor_id' => $this->vendor->id, 'invoice_id' => $inv, 'invoiced_date' => $date,
                'consignment_id' => $cons, 'merchant_order_id' => $order->order_number, 'order_id' => $order->id, 'line_type' => $type,
                'collected' => $col, 'delivery_fee' => $del, 'cod_fee' => $cod, 'total_fee' => $tot, 'delivery_status' => $st,
            ]);
        }
    }

    private function fire(Order $order, string $event, array $extra = []): array
    {
        static $seq = 0;
        $payload = array_merge([
            'event' => $event, 'store_id' => 'store-1', 'consignment_id' => 'F1210TEST', 'merchant_order_id' => $order->order_number,
            'timestamptz' => now()->addSeconds(++$seq)->toIso8601String(),
        ], $extra);

        return app(CarrybeeWebhookService::class)->process($payload, json_encode($payload), 'exchange-secret');
    }

    private function settlement(Order $order, string $type): ?OrderSettlement
    {
        return OrderSettlement::where('order_id', $order->id)->where('settlement_type', $type)->first();
    }

    public function test_breakdown_uses_the_original_parcel_and_platform_carries_the_exchange(): void
    {
        $order = $this->makeOrder(10);
        $this->invoiceLines($order);

        $b = app(OrderAccountingService::class)->calculateOrderStakeBreakdown($order);

        $this->assertEquals(1300, $b['courier']['collectable_amount']);
        $this->assertEquals(60, $b['courier']['delivery_fee']);
        $this->assertEquals(13, $b['courier']['cod_fee']);
        $this->assertEquals(140, $b['courier']['extra_parcel_fee']);
        $this->assertEquals(213, $b['courier']['total_courier_fee']);
        $this->assertEquals(1087, $b['courier']['net_received_by_supplier']);
        $this->assertEquals(237, $b['dropshipper']['profit'], '1300 - 980 - 70 - 13');
        $this->assertEquals(157, $b['supplier']['supplier_owes_platform'], '1087 - 930');
        $this->assertEquals(140, $b['platform']['extra_parcel_cost']);
        $this->assertEquals(-80, $b['platform']['net_profit'], '50 + 10 - 140');
        $this->assertTrue($b['balance']['is_balanced']);
        $this->assertSame('F1210TEST', $b['carrybee']['main_consignment_id']);
    }

    public function test_main_line_falls_back_to_the_parcel_that_collected_cash(): void
    {
        $order = $this->makeOrder(10);
        $this->invoiceLines($order);
        $lines = CarrybeeInvoiceLine::where('order_id', $order->id)->get();

        $this->assertSame('F1210TEST', OrderAccountingService::mainCarrybeeLine($lines, null)->consignment_id);
        $this->assertSame('F1210TEST', OrderAccountingService::mainCarrybeeLine($lines, 'f1210test')->consignment_id);
    }

    public function test_paid_again_after_a_reset_recreates_the_settlements(): void
    {
        $order = $this->makeOrder(10);
        $this->invoiceLines($order);
        $accounting = app(OrderAccountingService::class);
        $webhooks = app(CarrybeeWebhookService::class);

        $webhooks->triggerDisbursementForPaidOrder($order->fresh());
        $this->assertSame(OrderSettlement::STATUS_PENDING, $this->settlement($order, OrderSettlement::TYPE_RESELLER_PROFIT)->status);

        // Admin "Reset CarryBee Paid".
        $accounting->processOrderReversal($order->fresh(), 'Reset CarryBee Paid');
        $this->assertSame(OrderSettlement::STATUS_CANCELLED, $this->settlement($order, OrderSettlement::TYPE_RESELLER_PROFIT)->status);

        // Admin "Mark CarryBee Paid" again: this used to do nothing.
        $webhooks->triggerDisbursementForPaidOrder($order->fresh());
        $reseller = $this->settlement($order, OrderSettlement::TYPE_RESELLER_PROFIT);
        $this->assertSame(OrderSettlement::STATUS_PENDING, $reseller->status);
        $this->assertEquals(237, (float) $reseller->settleable_amount);
        $this->assertEquals(157, (float) $this->settlement($order, OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE)->settleable_amount);
        $this->assertEquals(-130, (float) $this->settlement($order, OrderSettlement::TYPE_COMPANY_LOGISTIC_EARNING)->settleable_amount, '10 margin - 140 exchange');
        $this->assertEquals(237, (float) $order->fresh()->reseller_profit);

        // A second click does not run delivery twice.
        $runs = OrderAccountingLedger::where('order_id', $order->id)->where('entry_type', 'delivery_completed')->count();
        $webhooks->triggerDisbursementForPaidOrder($order->fresh());
        $this->assertSame($runs, OrderAccountingLedger::where('order_id', $order->id)->where('entry_type', 'delivery_completed')->count());

        // A second reset reverses only the second run, not the first one again.
        $accounting->processOrderReversal($order->fresh(), 'Reset again');
        $delivered = OrderAccountingLedger::where('order_id', $order->id)->where('entry_type', 'delivery_completed')->get();
        $reversed = OrderAccountingLedger::where('order_id', $order->id)->where('entry_type', 'reversal')->get();
        $this->assertSame($delivered->count(), $reversed->count());
        $this->assertEqualsWithDelta($delivered->sum('credit'), $reversed->sum('debit'), 0.01);
    }

    public function test_exchange_return_trip_keeps_a_paid_order_delivered(): void
    {
        $order = $this->makeOrder(5);

        $this->fire($order, 'order.delivered', ['collected_amount' => '1300']);
        $this->fire($order, 'order.paid', ['invoice_id' => 'I14']);
        $this->assertSame(10, (int) $order->fresh()->status);
        $this->assertGreaterThan(0, OrderSettlement::where('order_id', $order->id)->count());

        $this->fire($order, 'order.exchange', ['consignment_id' => 'E1214TEST', 'collected_amount' => '0']);
        $this->fire($order, 'order.returned-in-transit');
        $this->fire($order, 'order.returned-to-merchant');

        $this->assertSame(10, (int) $order->fresh()->status, 'still CarryBee paid, not Returned');
        $this->assertSame(0, OrderSettlement::where('order_id', $order->id)->where('status', OrderSettlement::STATUS_CANCELLED)->count());
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $order->id, 'status_id' => 10, 'source' => 'webhook']);
        $this->assertTrue(\App\Models\OrderStatusHistory::where('order_id', $order->id)->where('note', 'like', 'Exchange return trip%')->exists());
    }

    public function test_return_without_an_exchange_still_reverses(): void
    {
        $order = $this->makeOrder(5);

        $this->fire($order, 'order.returned');
        $this->fire($order, 'order.returned-to-merchant');

        $this->assertSame(8, (int) $order->fresh()->status);
    }
}
