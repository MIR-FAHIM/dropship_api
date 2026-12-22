<?php

namespace Tests\Feature;

use App\Models\DeliveryAssignedInfo;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Models\Vendor;
use App\Service\FirebasePushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** CarryBee's order.paid webhook pushes to admin phones (and keeps the bell notification). */
class CarrybeePaidPushTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{user:int, title:string, body:string, data:array}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['carrybee.webhook.secret' => 'carrybee-test-secret']);
        foreach ([1 => 'Pending', 5 => 'Assigned for Delivery', 6 => 'Delivered', 7 => 'Cancelled', 8 => 'Returned', 9 => 'Completed', 10 => 'Carrybee Paid', 11 => 'Lost'] as $id => $name) {
            OrderStatus::updateOrCreate(['id' => $id], ['name' => $name, 'type' => 'delivery', 'is_active' => true]);
        }

        $pushes = &$this->pushes;
        $this->app->instance(FirebasePushNotificationService::class, new class($pushes) extends FirebasePushNotificationService {
            public function __construct(private array &$log) {}
            public function sendToUser(User $user, string $title, string $body, array $data = []): array
            {
                $this->log[] = ['user' => $user->id, 'title' => $title, 'body' => $body, 'data' => $data];
                return ['success' => true];
            }
        });
    }

    private function order(string $number, string $consignment, int $status): Order
    {
        $vendorUser = User::create(['name' => 'Vendor', 'email' => uniqid('v') . '@example.com', 'password' => bcrypt('x'), 'role' => 'vendor', 'user_type' => 'vendor', 'banned' => 0]);
        $vendor = Vendor::create(['user_id' => $vendorUser->id, 'shop_name' => 'Shop ' . uniqid(), 'has_own_delivery_account' => false, 'is_active' => true]);
        $order = Order::create(['order_number' => $number, 'vendor_id' => $vendor->id, 'total' => 1200, 'shipping_fee' => 100, 'status' => $status, 'payment_status' => 'unpaid', 'remaining_cod' => 1200]);
        DeliveryAssignedInfo::create([
            'order_id' => $order->id, 'consignment_id' => $consignment, 'merchant_order_id' => $number,
            'recipient_name' => 'Customer', 'recipient_phone' => '01711111111', 'recipient_address' => 'Dhaka',
            'collectable_amount' => 1200, 'delivery_fee' => 80, 'total_fee' => 92, 'transfer_status_id' => 5,
        ]);

        return $order;
    }

    private function paid(string $number, string $consignment, string $invoice, string $at = '2026-12-20T10:00:00+06:00')
    {
        return $this->postJson('/api/delivery-companies/carrybee/webhook', [
            'event' => 'order.paid', 'store_id' => 'store_1', 'consignment_id' => $consignment,
            'merchant_order_id' => $number, 'invoice_id' => $invoice, 'timestamptz' => $at,
        ], ['X-Carrybee-Webhook-Signature' => 'carrybee-test-secret']);
    }

    public function test_paid_webhook_pushes_to_every_admin_with_a_device(): void
    {
        $phoneAdmin = User::create(['name' => 'Admin A', 'email' => 'a@example.com', 'password' => bcrypt('x'), 'role' => 'admin', 'user_type' => 'admin', 'banned' => 0, 'device_token' => 'tok-a']);
        $webAdmin = User::create(['name' => 'Admin B', 'email' => 'b@example.com', 'password' => bcrypt('x'), 'role' => 'admin', 'user_type' => 'admin', 'banned' => 0]);
        User::create(['name' => 'Seller', 'email' => 's@example.com', 'password' => bcrypt('x'), 'user_type' => 'dropshipper', 'banned' => 0, 'device_token' => 'tok-s']);

        $order = $this->order('ORD-PUSH-1', 'FX900001', 6);
        $this->paid('ORD-PUSH-1', 'FX900001', 'INV-PUSH-1')->assertOk();

        $paidPushes = array_values(array_filter($this->pushes, fn ($p) => ($p['data']['type'] ?? '') === 'carrybee_paid'));
        $this->assertCount(1, $paidPushes, 'only the admin with a device gets the push');
        $this->assertSame($phoneAdmin->id, $paidPushes[0]['user']);
        $this->assertStringContainsString('ORD-PUSH-1', $paidPushes[0]['body']);
        $this->assertSame((string) $order->id, $paidPushes[0]['data']['order_id']);
        $this->assertSame('INV-PUSH-1', $paidPushes[0]['data']['invoice_id']);
        $this->assertSame('platform', $paidPushes[0]['data']['disbursed_to']);

        // Bell notification for both admins, as before.
        foreach ([$phoneAdmin, $webAdmin] as $admin) {
            $this->assertTrue(Notification::where('send_to', $admin->id)->where('type', 'carrybee_paid')->where('audience', 'admin')->exists());
        }

        // The same webhook again (duplicate), or the same payment reported later: no second push.
        $this->paid('ORD-PUSH-1', 'FX900001', 'INV-PUSH-1');
        $this->paid('ORD-PUSH-1', 'FX900001', 'INV-PUSH-1', '2026-12-20T11:30:00+06:00');
        $this->assertCount(1, array_filter($this->pushes, fn ($p) => ($p['data']['type'] ?? '') === 'carrybee_paid'));
    }

    public function test_payment_on_a_returned_order_pushes_a_review_alert(): void
    {
        User::create(['name' => 'Admin A', 'email' => 'a@example.com', 'password' => bcrypt('x'), 'role' => 'admin', 'user_type' => 'admin', 'banned' => 0, 'device_token' => 'tok-a']);
        $this->order('ORD-PUSH-2', 'FX900002', 8);

        $this->paid('ORD-PUSH-2', 'FX900002', 'INV-PUSH-2')->assertStatus(202);

        $paid = array_values(array_filter($this->pushes, fn ($p) => ($p['data']['type'] ?? '') === 'carrybee_paid'));
        $this->assertCount(1, $paid);
        $this->assertSame('review', $paid[0]['data']['disbursed_to']);
        $this->assertStringContainsString('cancelled/returned', $paid[0]['title']);
    }
}
