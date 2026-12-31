<?php

namespace Tests\Feature;

use App\Models\EcommerceWebsiteLead;
use App\Models\Notification;
use App\Models\Order;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// GET /notifications/all-list: every card says which admin page it opens.
class AdminNotificationLinksTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $dropshipper;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'role' => 'dropshipper', 'banned' => 0]);
        $this->order = Order::create([
            'user_id' => $this->dropshipper->id, 'order_number' => 'ORD-20261231-ABC123', 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800,
            'shipping_fee' => 70, 'discount' => 0, 'total' => 870, 'remaining_cod' => 870,
        ]);
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    private function link(array $row): ?string
    {
        $n = Notification::create($row + ['title' => 'T', 'subtitle' => null, 'send_to' => $this->admin->id,
            'created_by' => $this->dropshipper->id, 'type' => 'x', 'module' => 'order', 'audience' => 'admin']);

        $found = collect($this->getJson('/api/notifications/all-list?per_page=100', $this->headers($this->admin))->assertOk()->json('data.data'))->firstWhere('id', $n->id);
        $this->assertArrayHasKey('admin_link', $found);

        return $found['admin_link'];
    }

    public function test_alerts_open_the_page_they_are_about(): void
    {
        $order = "/admin-panel/orders/{$this->order->id}";
        $person = "/admin-panel/dropshippers/{$this->dropshipper->id}";
        $cases = [
            [['subtitle' => 'Order ORD-20261231-ABC123 placed. Total 870 BDT.'], $order],
            [['subtitle' => 'Order ORD-20261231-ABC123: cancelled.', 'created_by' => null], $order],
            [['subtitle' => 'Landing order LP-9 passed as ORD-20261231-ABC123. Amount 870 BDT.', 'module' => 'landing_page_order'], $order],
            [['subtitle' => 'Order LP-9 received. Amount 870 BDT.', 'module' => 'landing_page_order'], $person],
            [['subtitle' => 'profit for order ORD-20261231-ABC123 is settled.', 'module' => 'settlement'], "/admin-panel/settlement-orders/{$this->order->id}"],
            [['title' => 'Recharge to verify', 'subtitle' => 'Rahim recharged ৳130 via BKASH for the reliability balance of ORD-20261231-ABC123. Trx TRX/12. Verify it in wallet recharges.'], '/admin-panel/wallet-topups?search=TRX%2F12'],
            [['subtitle' => 'Reseller submitted wallet recharge of 50.00 BDT via bkash (Trx: ABC9).', 'module' => 'wallet'], '/admin-panel/wallet-topups?search=ABC9'],
            [['subtitle' => 'Withdraw request #12 submitted. Amount 500.00 BDT.', 'module' => 'withdraw'], '/admin-panel/all-withdraw-requests?open=12'],
            [['title' => 'New dropshipper', 'module' => 'dropshipper'], $person],
            [['title' => 'Screenshots to check', 'module' => 'freelance'], "/admin-panel/freelance?tab=freelancers&expert={$this->dropshipper->id}"],
            [['module' => 'freelance', 'link' => '/admin-panel/freelance?open=5'], '/admin-panel/freelance?open=5'],
            [['subtitle' => 'nothing to go by', 'created_by' => null], null],
        ];
        foreach ($cases as [$row, $expected]) {
            $this->assertSame($expected, $this->link($row), json_encode($row));
        }
    }

    public function test_messages_to_users_open_the_admin_view_never_the_users_own_panel(): void
    {
        $to = ['send_to' => $this->dropshipper->id, 'audience' => 'user', 'created_by' => null];
        $this->assertSame('/admin-panel/products/7', $this->link($to + ['link' => '/app/productdetails/7']));
        $this->assertSame('/admin-panel/freelance?open=3', $this->link($to + ['link' => '/app/my-hires?open=3']));
        $this->assertSame("/admin-panel/orders/{$this->order->id}", $this->link($to + ['subtitle' => 'CarryBee updated order ORD-20261231-ABC123 to Delivered.']));
        $this->assertSame("/admin-panel/dropshippers/{$this->dropshipper->id}", $this->link($to + ['link' => '/app/hire-experts']));
    }

    public function test_real_ticket_and_lead_open_that_exact_record(): void
    {
        foreach (['First', 'Second'] as $title) {
            $this->postJson('/api/support-tickets/add', ['user_id' => $this->dropshipper->id, 'support_type' => 'order',
                'title' => $title, 'description' => 'Help'], $this->headers($this->dropshipper))->assertCreated();
            $this->travel(1)->hours();
        }
        $links = Notification::where('title', 'New support ticket')->orderBy('id')->get();
        app(\App\Service\AdminNotificationLinks::class)->attach($links);
        $this->assertSame(['/admin-panel/support-tickets?open=1', '/admin-panel/support-tickets?open=2'], $links->pluck('admin_link')->all());

        $lead = EcommerceWebsiteLead::create(['user_id' => $this->dropshipper->id, 'lead_type' => EcommerceWebsiteLead::TYPE_SHOW_PACKAGES, 'status' => 'new']);
        EcommerceWebsiteLead::create(['user_id' => $this->admin->id, 'lead_type' => EcommerceWebsiteLead::TYPE_SHOW_PACKAGES, 'status' => 'new']);
        $this->assertSame("/admin-panel/leads/ecommerce?open={$lead->id}", $this->link(['module' => 'ecommerce_website_lead']));
        $this->getJson("/api/ecommerce-website-leads?id={$lead->id}", $this->headers($this->admin))->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $lead->id);
        $this->getJson('/api/admin/sourcing-requests?status=all&id=999', $this->headers($this->admin))->assertOk()->assertJsonPath('data.requests.total', 0);
    }
}
