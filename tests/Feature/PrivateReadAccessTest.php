<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Category;
use App\Models\DeliveryAddress;
use App\Models\Notice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSettlement;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ResellerProductPage;
use App\Models\ResellerTransaction;
use App\Models\Review;
use App\Models\SettlementInvoice;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\Upload;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WishList;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Orders, customers, accounts and money are read only by the account they belong to, the order's supplier or an admin. */
class PrivateReadAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $reseller;
    private User $supplier;
    private Vendor $shop;
    private Order $order;
    private SettlementInvoice $invoice;
    private Upload $upload;
    private ResellerProductPage $page;
    private Task $task;
    private Notice $notice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['error' => false, 'data' => []], 200)]);

        $this->reseller = $this->user('dropshipper', 0, ['name' => 'OWNERNAME', 'phone' => '01799999999', 'email' => 'owner@example.test']);
        $this->supplier = $this->user('vendor');
        $this->shop = Vendor::create(['user_id' => $this->supplier->id, 'shop_name' => 'Own Shop', 'emergency_contact' => '01555555555', 'is_active' => true]);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $product = Product::create(['name' => 'Cooker', 'slug' => 'cooker', 'vendor_id' => $this->shop->id, 'category_id' => $category->id,
            'unit_price' => 100, 'admin_price' => 120, 'approved' => 1, 'current_stock' => 5]);
        $this->order = Order::create(['user_id' => $this->reseller->id, 'vendor_id' => $this->shop->id, 'order_number' => 'ORD-OWN', 'status' => 9, 'payment_status' => 'unpaid',
            'customer_name' => 'BUYERNAME', 'customer_phone' => '01788888888', 'shipping_address' => 'D', 'subtotal' => 200, 'shipping_fee' => 0, 'discount' => 0,
            'total' => 200, 'remaining_cod' => 200]);
        OrderItem::create(['order_id' => $this->order->id, 'product_id' => $product->id, 'shop_id' => $this->shop->id, 'product_name' => 'Cooker',
            'qty' => 1, 'unit_price' => 100, 'admin_price' => 120, 'reseller_price' => 200, 'line_total' => 200]);
        OrderSettlement::create(['order_id' => $this->order->id, 'user_type' => 'vendor', 'vendor_id' => $this->shop->id, 'payable_user_id' => $this->supplier->id,
            'settlement_type' => 'vendor_payable', 'settleable_amount' => 100, 'net_payable_amount' => 100, 'status' => 'pending']);
        OrderSettlement::create(['order_id' => $this->order->id, 'user_type' => 'dropshipper', 'payable_user_id' => $this->reseller->id,
            'settlement_type' => 'reseller_profit', 'settleable_amount' => 80, 'net_payable_amount' => 80, 'status' => 'pending']);
        ResellerTransaction::create(['reseller_id' => $this->reseller->id, 'amount' => 500, 'trx_id' => 'OWNTRX', 'trx_type' => 'credit', 'type' => 'manual_seed', 'status' => 'completed']);
        $this->invoice = SettlementInvoice::create(['invoice_number' => 'INV-OWN', 'vendor_id' => $this->shop->id, 'type' => 'vendor_settlement', 'status' => 'pending', 'orders_count' => 1]);
        $this->upload = Upload::create(['file_original_name' => 'a.jpg', 'file_name' => 'all/a.jpg', 'user_id' => $this->supplier->id, 'file_size' => 1, 'extension' => 'jpg', 'type' => 'image']);
        $this->page = ResellerProductPage::create(['reseller_id' => $this->reseller->id, 'product_id' => $product->id, 'slug' => 'own-cooker', 'selling_price' => 200, 'published_status' => 'draft']);
        DeliveryAddress::create(['user_id' => $this->reseller->id, 'name' => 'Home', 'mobile' => '017', 'address' => 'A', 'district' => 'D', 'area' => 'A', 'status' => true]);
        Cart::create(['user_id' => $this->reseller->id, 'status' => 'active', 'total_items' => 0, 'subtotal' => 0]);
        WishList::create(['user_id' => $this->reseller->id, 'product_id' => $product->id, 'status' => true]);
        Review::create(['user_id' => $this->reseller->id, 'product_id' => $product->id, 'comment' => 'Good', 'star_count' => 5, 'status' => true, 'priority' => 0]);
        SupportTicket::create(['user_id' => $this->reseller->id, 'support_type' => 'order', 'title' => 'Help', 'description' => 'Late', 'status' => 'open', 'is_active' => true]);
        $this->task = Task::create(['task_title' => 'Call supplier', 'created_by' => $this->reseller->id]);
        $this->notice = Notice::create(['title' => 'Draft', 'message' => 'X', 'audience_type' => 'reseller', 'notice_type' => 'general', 'priority' => 'normal', 'status' => 'draft']);
    }

    private function user(string $type, int $banned = 0, array $extra = []): User
    {
        return User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => $banned] + $extra);
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    /** The dropshipper's own records. */
    private function ownerReads(): array
    {
        $me = $this->reseller->id;

        return ["orders/list/{$me}", "orders/completed/{$me}", "orders/details/{$this->order->id}", "users/details/{$me}", "users/getBalance/{$me}",
            "transactions/reseller?reseller_id={$me}", "support-tickets/user/{$me}", "addresses/user/{$me}", "carts/active/{$me}", "wishlists/list/{$me}",
            "reviews/user/{$me}", "reseller-product-pages/list?reseller_id={$me}", "uploads/list/{$me}"];
    }

    /** The supplier's own records. */
    private function supplierReads(): array
    {
        $shop = $this->shop->id;

        return ["orders/vendor/{$shop}", "orders/details/{$this->order->id}", "order-settlements/orders/{$this->order->id}/breakdown",
            "order-settlements/vendor-invoices?vendor_id={$shop}", "order-settlements/vendor-invoices/{$this->invoice->id}", 'order-settlements/vendor-invoices/INV-OWN',
            "uploads/list/{$this->supplier->id}", "uploads/{$this->upload->id}", "users/details/{$this->supplier->id}"];
    }

    /** Lists of everybody, for admins (superadmins) only. */
    private function adminReads(): array
    {
        $order = $this->order->id;

        return ['orders/all/orders', 'orders/completed', 'users/list', 'users/customers', 'users/vendors', 'users/delivery-men', 'users/dropshippers', 'users/dropshippers?all=1',
            'transactions/all', 'transactions/credit', 'transactions/debit', 'transactions/report',
            'order-settlements/list', "order-settlements/order/{$order}", "order-settlements/get-settlement-request-by-order/{$order}",
            "order-settlements/get-settlment-request-by-order/{$order}", 'order-settlements/admin-payment-accounts',
            'error-logs/report/overall', 'error-logs/product-create', 'error-logs/login-success', 'error-logs/login-success/report', 'error-logs/registration', 'error-logs/order',
            "delivery-companies/assigned-orders/{$this->shop->id}", "delivery-companies/carrybee/{$this->shop->id}/orders",
            'notices/list', "notices/details/{$this->notice->id}"];
    }

    /** Lists used on admin panel pages that product managers may open too. */
    private function staffReads(): array
    {
        return ['reports/dashboard', 'support-tickets/all', 'users/admin-list', 'tasks/list', 'tasks/status-list',
            'task-types/list', 'task-priorities/list', 'uploads/list'];
    }

    private function statuses(array $urls, ?User $user): array
    {
        $headers = $user ? $this->auth($user) : [];
        $out = [];
        foreach ($urls as $url) {
            $out[$url] = $this->getJson("/api/{$url}", $headers)->status();
        }

        return $out;
    }

    private function assertRefused(array $urls, ?User $user, string $who): void
    {
        $this->assertSame(array_fill_keys($urls, $user ? 403 : 401), $this->statuses($urls, $user), "Not refused for {$who}");
    }

    private function assertOpen(array $urls, User $user, string $who): void
    {
        $this->assertSame([], array_filter($this->statuses($urls, $user), fn ($s) => in_array($s, [401, 403], true)), "Lost by {$who}");
    }

    public function test_guests_and_unrelated_accounts_read_nothing(): void
    {
        $all = array_values(array_unique(array_merge($this->ownerReads(), $this->supplierReads(), $this->adminReads(), $this->staffReads())));
        $this->assertRefused($all, null, 'guest');
        $this->assertRefused($all, $this->user('dropshipper'), 'another dropshipper');
        $this->assertRefused($all, $this->user('admin', 1), 'banned admin');

        $rival = $this->user('vendor');
        Vendor::create(['user_id' => $rival->id, 'shop_name' => 'Rival', 'is_active' => true]);
        $this->assertRefused($all, $rival, 'another supplier');
        Http::assertNothingSent();
    }

    public function test_a_dropshipper_reads_only_its_own_records(): void
    {
        $this->assertSame(array_fill_keys($this->ownerReads(), 200), $this->statuses($this->ownerReads(), $this->reseller));
        $this->assertRefused(array_merge($this->adminReads(), $this->staffReads(), array_diff($this->supplierReads(), $this->ownerReads())), $this->reseller, 'dropshipper');
    }

    public function test_a_supplier_reads_only_its_own_records(): void
    {
        $this->assertSame(array_fill_keys($this->supplierReads(), 200), $this->statuses($this->supplierReads(), $this->supplier));
        $this->assertRefused(array_merge($this->adminReads(), $this->staffReads(), array_diff($this->ownerReads(), $this->supplierReads())), $this->supplier, 'supplier');
    }

    public function test_admins_keep_every_read(): void
    {
        $all = array_merge($this->ownerReads(), $this->supplierReads(), $this->adminReads(), $this->staffReads());
        $this->assertOpen($all, $this->user('admin'), 'admin');
        $this->assertOpen($all, $this->user('superadmin'), 'superadmin');
    }

    public function test_a_product_manager_keeps_its_pages_but_not_orders_or_money(): void
    {
        $manager = $this->user('product manager');
        $this->assertOpen(array_merge($this->staffReads(), ["users/details/{$manager->id}", "uploads/list/{$this->supplier->id}"]), $manager, 'product manager');
        $this->assertRefused(array_merge($this->adminReads(), ["orders/details/{$this->order->id}", "users/details/{$this->reseller->id}",
            "transactions/reseller?reseller_id={$this->reseller->id}"]), $manager, 'product manager');
    }

    public function test_lists_without_an_id_give_only_the_callers_own_rows(): void
    {
        $other = $this->user('dropshipper');
        foreach (['transactions/reseller', 'reseller-product-pages/list', 'reseller-product-pages/list?all=1'] as $url) {
            $body = $this->getJson("/api/{$url}", $this->auth($other))->assertOk()->getContent();
            $this->assertStringNotContainsString('OWNTRX', $body, $url);
            $this->assertStringNotContainsString('own-cooker', $body, $url);
        }
        $this->assertStringContainsString('OWNTRX', $this->getJson('/api/transactions/reseller', $this->auth($this->reseller))->assertOk()->getContent());
        $this->assertStringContainsString('own-cooker', $this->getJson('/api/reseller-product-pages/list', $this->auth($this->reseller))->assertOk()->getContent());

        $mine = $this->getJson('/api/order-settlements/vendor-invoices', $this->auth($this->supplier))->assertOk();
        $this->assertSame(['INV-OWN'], collect($mine->json('data.data'))->pluck('invoice_number')->all());
        $rival = $this->user('vendor');
        Vendor::create(['user_id' => $rival->id, 'shop_name' => 'Rival', 'is_active' => true]);
        $this->assertSame([], $this->getJson('/api/order-settlements/vendor-invoices', $this->auth($rival))->assertOk()->json('data.data'));
    }

    public function test_order_details_show_each_side_only_its_part(): void
    {
        $url = "/api/orders/details/{$this->order->id}";

        $supplier = $this->getJson($url, $this->auth($this->supplier))->assertOk()
            ->assertJsonPath('data.customer_phone', '01788888888')->assertJsonPath('data.user.name', 'OWNERNAME')->assertJsonPath('data.items.0.shop.shop_name', 'Own Shop');
        $this->assertStringNotContainsString('01799999999', $supplier->getContent());
        $this->assertStringNotContainsString('owner@example.test', $supplier->getContent());
        $this->assertSame(['vendor'], collect($supplier->json('data.settlements'))->pluck('user_type')->all());

        $owner = $this->getJson($url, $this->auth($this->reseller))->assertOk()->assertJsonPath('data.customer_phone', '01788888888')->assertJsonPath('data.items.0.shop.shop_name', 'Own Shop');
        $this->assertStringNotContainsString('01555555555', $owner->getContent());
        $this->assertSame(['dropshipper'], collect($owner->json('data.settlements'))->pluck('user_type')->all());

        $admin = $this->getJson($url, $this->auth($this->user('admin')))->assertOk()->assertJsonPath('data.user.phone', '01799999999')->assertJsonPath('data.vendor.emergency_contact', '01555555555');
        $this->assertCount(2, $admin->json('data.settlements'));
    }

    public function test_a_suppliers_breakdown_leaves_out_profit_and_the_dropshipper(): void
    {
        $url = "/api/order-settlements/orders/{$this->order->id}/breakdown";
        $mine = $this->getJson($url, $this->auth($this->supplier))->assertOk()
            ->assertJsonStructure(['data' => ['supplier' => ['vendor_price', 'supplier_owes_platform'], 'courier' => ['net_received_by_supplier']]]);
        $this->assertSame([], array_intersect(['dropshipper', 'platform', 'advance', 'balance', 'items', 'admin_base_price'], array_keys($mine->json('data'))));
        $this->getJson($url, $this->auth($this->user('admin')))->assertOk()->assertJsonStructure(['data' => ['dropshipper', 'platform', 'items']]);
    }

    public function test_status_names_are_open_but_the_order_counts_are_for_admins(): void
    {
        OrderStatus::query()->firstOrCreate(['name' => 'Completed'], ['type' => 'x']);
        $supplier = $this->getJson('/api/orders/status-summary', $this->auth($this->supplier))->assertOk();
        $this->assertNotEmpty($supplier->json('data.0.name'));
        $this->assertArrayNotHasKey('orders_count', $supplier->json('data.0'));
        $this->assertArrayHasKey('orders_count', $this->getJson('/api/orders/status-summary', $this->auth($this->user('admin')))->assertOk()->json('data.0'));
    }

    public function test_a_shared_task_link_shows_names_without_contact_details(): void
    {
        $url = "/api/tasks/details/{$this->task->id}";
        $body = $this->getJson($url)->assertOk()->assertJsonPath('data.creator.name', 'OWNERNAME')->getContent();
        $this->assertStringNotContainsString('01799999999', $body);
        $this->assertStringNotContainsString('owner@example.test', $body);
        $this->getJson($url, $this->auth($this->user('admin')))->assertOk()->assertJsonPath('data.creator.email', 'owner@example.test');
    }

    public function test_only_the_invoices_own_supplier_or_an_admin_can_pay_it(): void
    {
        $url = "/api/order-settlements/vendor-invoices/{$this->invoice->id}/pay";
        $payment = ['payment_method' => 'bkash', 'trx_id' => 'PAY1', 'paid_amount' => 10];
        $rival = $this->user('vendor');
        Vendor::create(['user_id' => $rival->id, 'shop_name' => 'Rival', 'is_active' => true]);
        foreach ([$this->reseller, $rival, $this->user('product manager'), $this->user('admin', 1)] as $user) {
            $this->postJson($url, $payment, $this->auth($user))->assertForbidden();
        }
        $this->assertSame('pending', $this->invoice->fresh()->status);

        $this->postJson($url, $payment, $this->auth($this->supplier))->assertOk();
        $this->assertSame('paid', $this->invoice->fresh()->status);
    }

    public function test_public_reviews_do_not_carry_contact_details(): void
    {
        $product = $this->page->product_id;
        foreach (['reviews/list', "reviews/product/{$product}"] as $url) {
            $body = $this->getJson("/api/{$url}")->assertOk()->assertJsonPath('items.0.user.name', 'OWNERNAME')->getContent();
            $this->assertStringNotContainsString('01799999999', $body, $url);
            $this->assertStringNotContainsString('owner@example.test', $body, $url);
        }
    }
}
