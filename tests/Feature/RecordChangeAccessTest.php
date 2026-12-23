<?php

namespace Tests\Feature;

use App\Models\CarryBeeOrderCreateForm;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\DeliveryAddress;
use App\Models\DeliveryAssignedInfo;
use App\Models\DeliveryCompany;
use App\Models\DocumentKyc;
use App\Models\FeedPost;
use App\Models\FeedPostComment;
use App\Models\Notice;
use App\Models\Order;
use App\Models\Product;
use App\Models\ResellerProductPage;
use App\Models\ResellerTransaction;
use App\Models\Review;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\Upload;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WishList;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Orders' deposits, courier bookings, SMS, documents and personal records are changed only by their owner or an admin. */
class RecordChangeAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $reseller;
    private User $supplier;
    private Vendor $shop;
    private Product $product;
    private Order $order;
    private array $r = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        // Nothing leaves the machine: no courier booking, no SMS.
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['error' => false, 'data' => ['order' => [
            'consignment_id' => 'CB-NEW', 'recipient_name' => 'C', 'recipient_phone' => '01700000000', 'recipient_address' => 'Dhaka',
        ]]], 200)]);

        $this->reseller = $this->user('dropshipper');
        $this->supplier = $this->user('vendor');
        $this->shop = Vendor::create(['user_id' => $this->supplier->id, 'shop_name' => 'Own Shop', 'is_active' => true]);
        DeliveryCompany::forceCreate(['company_name' => 'CarryBee', 'api_key' => 'k', 'secret_key' => 's', 'client_context' => 'c', 'is_active' => true]);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->product = Product::create(['name' => 'Cooker', 'slug' => 'cooker', 'vendor_id' => $this->shop->id, 'category_id' => $category->id,
            'unit_price' => 100, 'admin_price' => 120, 'approved' => 1, 'current_stock' => 5]);
        $this->order = $this->order();
        ResellerTransaction::create(['reseller_id' => $this->reseller->id, 'amount' => 500, 'trx_id' => 'SEED', 'trx_type' => 'credit', 'type' => 'manual_seed', 'status' => 'completed']);

        $cart = Cart::create(['user_id' => $this->reseller->id, 'status' => 'active', 'total_items' => 1, 'subtotal' => 120]);
        Storage::disk('public')->put('all/mine.jpg', 'x');
        Storage::disk('public')->put('kyc-documents/nid.jpg', 'x');
        $post = FeedPost::create(['admin_id' => $this->user('admin')->id, 'content' => 'Hello', 'status' => 'published']);
        $this->r = [
            'cart' => $cart,
            'item' => CartItem::create(['cart_id' => $cart->id, 'product_id' => $this->product->id, 'qty' => 1, 'unit_price' => 100, 'admin_price' => 120, 'reseller_price' => 120, 'line_total' => 120, 'status' => 'active']),
            'address' => DeliveryAddress::create(['user_id' => $this->reseller->id, 'name' => 'Home', 'mobile' => '017', 'address' => 'A', 'district' => 'D', 'area' => 'A', 'status' => true]),
            'wish' => WishList::create(['user_id' => $this->reseller->id, 'product_id' => $this->product->id, 'status' => true]),
            'review' => Review::create(['user_id' => $this->reseller->id, 'product_id' => $this->product->id, 'comment' => 'Good', 'star_count' => 5, 'status' => true, 'priority' => 0]),
            'ticket' => SupportTicket::create(['user_id' => $this->reseller->id, 'support_type' => 'order', 'title' => 'Help', 'description' => 'Late', 'status' => 'open', 'is_active' => true]),
            'page' => ResellerProductPage::create(['reseller_id' => $this->reseller->id, 'product_id' => $this->product->id, 'slug' => 'my-cooker', 'selling_price' => 200, 'published_status' => 'published']),
            'upload' => Upload::create(['file_original_name' => 'a.jpg', 'file_name' => 'all/mine.jpg', 'user_id' => $this->reseller->id, 'file_size' => 1, 'extension' => 'jpg', 'type' => 'image/jpeg']),
            'kyc' => DocumentKyc::create(['user_id' => $this->supplier->id, 'type' => 'nid_front', 'document_name' => 'NID', 'status' => 'submitted', 'document_file_path' => 'kyc-documents/nid.jpg']),
            'draft' => CarryBeeOrderCreateForm::create($this->parcel($this->order)),
            'notice' => Notice::create(['title' => 'Eid', 'message' => 'Closed', 'audience_type' => 'reseller', 'notice_type' => 'general', 'priority' => 'normal', 'status' => 'published']),
            'task' => Task::create(['task_title' => 'Call supplier']),
            'post' => $post,
            'comment' => FeedPostComment::create(['feed_post_id' => $post->id, 'user_id' => $this->reseller->id, 'comment' => 'Nice', 'status' => 'active']),
        ];
    }

    private function user(string $type, int $banned = 0): User
    {
        return User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => $banned]);
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    private function order(): Order
    {
        return Order::create(['user_id' => $this->reseller->id, 'vendor_id' => $this->shop->id, 'order_number' => 'ORD-' . uniqid(), 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800, 'shipping_fee' => 130, 'discount' => 0,
            'total' => 930, 'remaining_cod' => 930, 'advance_amount' => 130, 'advance_status' => 'pending']);
    }

    private function parcel(Order $order): array
    {
        return ['order_id' => $order->id, 'store_id' => 'S1', 'merchant_order_id' => $order->order_number, 'delivery_type' => 1, 'product_type' => 1,
            'recipient_phone' => '01700000000', 'recipient_name' => 'C', 'recipient_address' => 'Dhaka Road', 'city_id' => 1, 'zone_id' => 1,
            'item_weight' => 1, 'item_quantity' => 1, 'collectable_amount' => 930];
    }

    /** The dropshipper's own records. */
    private function resellerRequests(): array
    {
        $r = $this->r;
        $me = $this->reseller->id;

        return [
            ['POST', "/api/orders/{$this->order->id}/pay-advance", ['pay_from_wallet' => true, 'amount' => 130]],
            ['POST', "/api/orders/{$this->order->id}/pay-advance", ['payment_method' => 'bkash', 'trx_id' => 'T1']],
            ['POST', '/api/carts/items/add', ['user_id' => $me, 'product_id' => $this->product->id, 'qty' => 1]],
            ['PUT', "/api/carts/items/update/{$r['item']->id}", ['qty' => 9]],
            ['PATCH', "/api/carts/items/note/{$r['item']->id}", ['note' => 'x']],
            ['DELETE', "/api/carts/items/delete/{$r['item']->id}", []],
            ['DELETE', "/api/carts/clear/{$me}", []],
            ['POST', '/api/addresses/add', ['user_id' => $me, 'name' => 'X', 'mobile' => '1', 'address' => 'X', 'district' => 'X', 'area' => 'X']],
            ['PUT', "/api/addresses/update/{$r['address']->id}", ['name' => 'X']],
            ['PATCH', "/api/addresses/inactive/{$r['address']->id}", []],
            ['DELETE', "/api/addresses/delete/{$r['address']->id}", []],
            ['POST', '/api/wishlists/add', ['user_id' => $me, 'product_id' => $this->product->id]],
            ['DELETE', "/api/wishlists/delete/{$r['wish']->id}", []],
            ['POST', '/api/reviews/add', ['user_id' => $me, 'product_id' => $this->product->id, 'comment' => 'Bad', 'star_count' => 1]],
            ['PUT', "/api/reviews/update-by-user/{$r['review']->id}", ['user_id' => $me, 'comment' => 'Bad']],
            ['DELETE', "/api/reviews/remove/{$r['review']->id}", []],
            ['POST', '/api/support-tickets/add', ['user_id' => $me, 'support_type' => 'order', 'title' => 'X', 'description' => 'X']],
            ['PUT', "/api/support-tickets/edit/{$r['ticket']->id}", ['title' => 'X']],
            ['POST', '/api/reseller-product-pages/add', ['reseller_id' => $me, 'product_id' => $this->product->id, 'selling_price' => 1]],
            ['PUT', "/api/reseller-product-pages/update/{$r['page']->id}", ['selling_price' => 999]],
            ['PUT', "/api/reseller-product-pages/design/{$r['page']->id}", ['template_id' => 'default']],
            ['DELETE', "/api/reseller-product-pages/remove/{$r['page']->id}", []],
            ['DELETE', "/api/uploads/{$r['upload']->id}", []],
        ];
    }

    /** The supplier's own records. */
    private function supplierRequests(): array
    {
        return [
            ['POST', "/api/delivery-companies/carrybee/{$this->shop->id}/orders", $this->parcel($this->order)],
            ['POST', "/api/delivery-companies/carrybee/{$this->shop->id}/orders/CB-1/cancel", ['cancellation_reason' => 'x']],
            ['POST', '/api/delivery-companies/carrybee/order-drafts', ['order_id' => $this->order->id, 'recipient_name' => 'Thief']],
            ['GET', "/api/documents-kyc/user/{$this->supplier->id}", []],
            ['GET', "/api/documents-kyc/details/{$this->r['kyc']->id}", []],
            ['POST', "/api/documents-kyc/update/{$this->r['kyc']->id}", ['note' => 'x']],
            ['POST', "/api/documents-kyc/prepare-default/{$this->supplier->id}", []],
        ];
    }

    private function staffRequests(): array
    {
        $r = $this->r;

        return [
            ['POST', '/api/notices/add', ['title' => 'X', 'message' => 'X']],
            ['PUT', "/api/notices/update/{$r['notice']->id}", ['title' => 'X']],
            ['DELETE', "/api/notices/delete/{$r['notice']->id}", []],
            ['POST', '/api/tasks/create', ['task_title' => 'X']],
            ['PUT', "/api/tasks/update/{$r['task']->id}", ['task_title' => 'X']],
            ['PATCH', "/api/tasks/update-status/{$r['task']->id}", ['status_id' => 1]],
            ['POST', '/api/tasks/assign', ['task_id' => $r['task']->id, 'assign_to' => $this->reseller->id]],
            ['POST', '/api/tasks/add-task-image', ['task_id' => $r['task']->id]],
            ['DELETE', "/api/tasks/delete/{$r['task']->id}", []],
            ['POST', '/api/task-types/create', []], ['PUT', '/api/task-types/update/1', []], ['DELETE', '/api/task-types/delete/1', []],
            ['POST', '/api/task-priorities/create', []], ['PUT', '/api/task-priorities/update/1', []], ['DELETE', '/api/task-priorities/delete/1', []],
            ['POST', '/api/feed-posts/create', ['content' => 'X']],
            ['PUT', "/api/feed-posts/update/{$r['post']->id}", ['content' => 'X']],
            ['DELETE', "/api/feed-posts/delete/{$r['post']->id}", []],
            ['POST', "/api/support-tickets/status-change/{$r['ticket']->id}", ['status' => 'closed']],
            ['GET', '/api/documents-kyc/list', []],
            ['DELETE', "/api/documents-kyc/delete/{$r['kyc']->id}", []],
            ['POST', '/api/sms/send-message', ['receiver' => '01700000000', 'message' => 'spam']],
            ['POST', "/api/delivery-companies/carrybee/{$this->shop->id}/stores", ['name' => 'S', 'contact_person_name' => 'S', 'contact_person_number' => '01', 'address' => 'S', 'city_id' => 1, 'zone_id' => 1, 'area_id' => 1]],
            ['GET', '/api/delivery-companies/carrybee/order-drafts', []],
            ['GET', "/api/delivery-companies/carrybee/order-drafts/{$r['draft']->id}", []],
            ['PUT', "/api/delivery-companies/carrybee/order-drafts/{$r['draft']->id}", ['recipient_name' => 'Thief']],
            ['DELETE', "/api/delivery-companies/carrybee/order-drafts/{$r['draft']->id}", []],
            ['POST', '/api/deliveries/assign', ['delivery_man_id' => $this->reseller->id, 'order_id' => $this->order->id]],
            ['POST', '/api/deliveries/unassign', ['order_id' => $this->order->id]],
        ];
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (['orders', 'reseller_transactions', 'cart_items', 'delivery_addresses', 'wish_lists', 'reviews', 'support_tickets', 'reseller_product_pages', 'uploads',
            'documents_kyc', 'notices', 'tasks', 'feed_posts', 'delivery_assigned_infos'] as $table) {
            if (\Schema::hasTable($table)) {
                $rows[$table] = \DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            }
        }
        $rows['draft'] = CarryBeeOrderCreateForm::orderBy('id')->get(['id', 'recipient_name'])->toArray();
        $rows['files'] = Storage::disk('public')->allFiles();

        return $rows;
    }

    private function assertAllRefused(array $requests, ?User $user, string $who): void
    {
        $before = $this->snapshot();
        $headers = $user ? $this->auth($user) : [];
        $wrong = [];
        foreach ($requests as [$method, $url, $data]) {
            $status = $this->json($method, $url, $data, $headers)->status();
            if ($status !== ($user ? 403 : 401)) {
                $wrong[] = "{$method} {$url} gave {$status}";
            }
        }
        $this->assertSame([], $wrong, "Not refused for {$who}");
        $this->assertSame($before, $this->snapshot(), "{$who} changed something");
        Http::assertNothingSent();
    }

    public function test_guests_and_unrelated_accounts_are_refused_everywhere(): void
    {
        $all = array_merge($this->resellerRequests(), $this->supplierRequests(), $this->staffRequests());
        $this->assertAllRefused($all, null, 'guest');
        $this->assertAllRefused($all, $this->user('dropshipper'), 'another dropshipper');
        $this->assertAllRefused($all, $this->user('admin', 1), 'banned admin');

        $rival = $this->user('vendor');
        $rivalShop = Vendor::create(['user_id' => $rival->id, 'shop_name' => 'Rival', 'is_active' => true]);
        $this->assertAllRefused($all, $rival, 'another supplier');
        // Its own shop id in the address does not open somebody else's order or parcel.
        DeliveryAssignedInfo::create(['order_id' => $this->order->id, 'consignment_id' => 'CB-1', 'delivery_company_id' => $this->shop->id, 'recipient_name' => 'C', 'recipient_phone' => '1', 'recipient_address' => 'D']);
        $this->assertAllRefused([
            ['POST', "/api/delivery-companies/carrybee/{$rivalShop->id}/orders", $this->parcel($this->order)],
            ['POST', "/api/delivery-companies/carrybee/{$rivalShop->id}/orders/CB-1/cancel", ['cancellation_reason' => 'x']],
        ], $rival, 'another supplier with its own shop id');
    }

    public function test_owners_do_not_get_the_admin_actions(): void
    {
        $this->assertAllRefused($this->staffRequests(), $this->reseller, 'dropshipper');
        $this->assertAllRefused($this->staffRequests(), $this->supplier, 'supplier');
        $this->assertAllRefused($this->supplierRequests(), $this->reseller, 'dropshipper on supplier records');
        $this->assertAllRefused($this->resellerRequests(), $this->supplier, 'supplier on dropshipper records');
    }

    public function test_a_dropshipper_keeps_every_action_on_its_own_records(): void
    {
        $headers = $this->auth($this->reseller);
        $requests = $this->resellerRequests();
        unset($requests[1]); // the deposit is already paid from the wallet by the first request
        foreach ($requests as [$method, $url, $data]) {
            $status = $this->json($method, $url, $data, $headers)->status();
            // A second page for the same product is a normal 422.
            $this->assertContains($status, str_ends_with($url, 'product-pages/add') ? [422] : [200, 201], "{$method} {$url}");
        }
        $this->assertSame('approved', $this->order->fresh()->advance_status);
    }

    public function test_the_wallet_deposit_is_the_orders_amount_not_the_one_sent(): void
    {
        $this->postJson("/api/orders/{$this->order->id}/pay-advance", ['pay_from_wallet' => true, 'amount' => 1], $this->auth($this->reseller))->assertOk();
        $this->assertSame(130.0, (float) $this->order->fresh()->advance_amount);
        $this->assertSame(130.0, (float) ResellerTransaction::where('order_id', $this->order->id)->where('trx_type', 'debit')->sum('amount'));
    }

    public function test_an_owner_can_not_set_the_admin_fields(): void
    {
        $headers = $this->auth($this->reseller);
        $this->putJson("/api/support-tickets/edit/{$this->r['ticket']->id}", ['description' => 'New', 'admin_note' => 'Refund approved'], $headers)->assertOk();
        $ticket = $this->r['ticket']->fresh();
        $this->assertSame(['New', null], [$ticket->description, $ticket->admin_note]);

        $this->putJson("/api/reviews/update-by-user/{$this->r['review']->id}", ['user_id' => $this->reseller->id, 'star_count' => 4, 'priority' => 99], $headers)->assertOk();
        $this->assertSame([4, 0], [(int) $this->r['review']->fresh()->star_count, (int) $this->r['review']->fresh()->priority]);

        // A shop page can not be handed to, or taken from, another dropshipper.
        $other = $this->user('dropshipper');
        $this->putJson("/api/reseller-product-pages/update/{$this->r['page']->id}", ['reseller_id' => $other->id], $headers)->assertForbidden();
        $this->assertSame($this->reseller->id, (int) $this->r['page']->fresh()->reseller_id);
    }

    public function test_a_supplier_books_its_own_parcels_and_saves_drafts(): void
    {
        $headers = $this->auth($this->supplier);
        $this->postJson('/api/delivery-companies/carrybee/order-drafts', ['order_id' => $this->order->id, 'recipient_name' => 'Edited'], $headers)->assertSuccessful();
        $this->assertSame('Edited', $this->r['draft']->fresh()->recipient_name);

        $this->postJson("/api/delivery-companies/carrybee/{$this->shop->id}/orders", $this->parcel($this->order), $headers)->assertCreated();
        $this->assertSame('CB-NEW', DeliveryAssignedInfo::where('order_id', $this->order->id)->value('consignment_id'));
        $this->postJson("/api/delivery-companies/carrybee/{$this->shop->id}/orders/CB-NEW/cancel", ['cancellation_reason' => 'Out of stock'], $headers)->assertOk();
    }

    public function test_a_supplier_uploads_its_documents_but_can_not_approve_them(): void
    {
        $headers = $this->auth($this->supplier) + ['Accept' => 'application/json'];
        $file = fn () => UploadedFile::fake()->create('nid.jpg', 10, 'image/jpeg');
        $this->getJson("/api/documents-kyc/user/{$this->supplier->id}", $headers); // sqlite has no FIELD(); only the access rule is tested above

        $this->post('/api/documents-kyc/add', ['user_id' => $this->supplier->id, 'type' => 'nid_back', 'document_file' => $file(), 'status' => 'approved'], $headers)->assertCreated();
        $this->assertSame('submitted', DocumentKyc::where('type', 'nid_back')->value('status'));

        // Same fields as the supplier panel, plus ones only an admin may set.
        $this->post("/api/documents-kyc/update/{$this->r['kyc']->id}", ['user_id' => $this->supplier->id, 'type' => 'nid_front', 'document_name' => 'NID Front', 'document_file' => $file(),
            'status' => 'approved', 'note' => 'ok', 'document_file_path' => 'all/mine.jpg'], $headers)->assertOk();
        $doc = $this->r['kyc']->fresh();
        $this->assertSame(['submitted', null], [$doc->status, $doc->note]);
        $this->assertStringStartsWith("kyc-documents/{$this->supplier->id}/", $doc->document_file_path);
        $this->assertTrue(Storage::disk('public')->exists('all/mine.jpg'));

        $this->postJson("/api/documents-kyc/update/{$doc->id}", ['status' => 'approved', 'note' => 'Checked'], $this->auth($this->user('admin')))->assertOk();
        $this->assertSame('approved', $doc->fresh()->status);
    }

    public function test_the_registration_page_can_add_documents_before_the_first_login_only(): void
    {
        $new = $this->user('vendor', 1);
        $send = fn (int $id, string $type) => $this->post('/api/documents-kyc/add', [
            'user_id' => $id, 'type' => $type, 'document_name' => 'NID', 'document_file' => UploadedFile::fake()->create('nid.jpg', 10, 'image/jpeg'), 'status' => 'approved',
        ], ['Accept' => 'application/json']);

        $send($new->id, 'nid_front')->assertCreated();
        $this->assertSame('submitted', DocumentKyc::where('user_id', $new->id)->value('status'));

        $new->forceFill(['created_at' => now()->subDay()])->save();
        $send($new->id, 'nid_back')->assertForbidden();
        $send($this->reseller->id, 'nid_back')->assertForbidden();
        $this->assertSame(1, DocumentKyc::where('user_id', $new->id)->count());
    }

    public function test_nobody_comments_reacts_or_deletes_a_comment_as_someone_else(): void
    {
        $other = $this->user('dropshipper');
        $headers = $this->auth($other);
        $post = $this->r['post']->id;

        $this->postJson("/api/feed-posts/{$post}/comments", ['user_id' => $this->reseller->id, 'comment' => 'Fake'], $headers)->assertCreated();
        $this->assertSame($other->id, (int) FeedPostComment::latest('id')->value('user_id'));
        $this->deleteJson("/api/feed-posts/comments/{$this->r['comment']->id}?user_id={$this->reseller->id}", [], $headers)->assertForbidden();
        $this->assertNotNull($this->r['comment']->fresh());
        $this->deleteJson("/api/feed-posts/comments/{$this->r['comment']->id}", [], $this->auth($this->reseller))->assertOk();
    }

    public function test_admins_keep_every_action(): void
    {
        $headers = $this->auth($this->user('admin'));
        foreach (array_merge($this->staffRequests(), $this->supplierRequests(), $this->resellerRequests()) as [$method, $url, $data]) {
            $this->assertNotContains($this->json($method, $url, $data, $headers)->status(), [401, 403], "{$method} {$url}");
        }
    }

    public function test_a_product_manager_deletes_media_but_not_money_or_courier_records(): void
    {
        $manager = $this->user('product manager');
        $this->deleteJson("/api/uploads/{$this->r['upload']->id}", [], $this->auth($manager))->assertOk();
        $this->assertAllRefused([
            $this->resellerRequests()[0], $this->supplierRequests()[0], $this->supplierRequests()[4],
            ['POST', '/api/sms/send-message', ['receiver' => '017', 'message' => 'x']],
        ], $manager, 'product manager');
    }
}
