<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCampaignDropshipper;
use App\Models\ProductPotentialVendor;
use App\Models\ProductStockRequirement;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Product command center, phase 4: readiness score + weekly focus board.
class ProductFocusBoardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $seller;
    private Vendor $vendor;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->seller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->vendor = Vendor::create(['user_id' => User::factory()->create(['user_type' => 'vendor', 'banned' => 0])->id, 'shop_name' => 'Electric Ghor']);
        $this->category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function product(string $name, array $extra = []): Product
    {
        $p = Product::create($extra + ['name' => $name, 'slug' => str($name)->slug(), 'vendor_id' => $this->vendor->id, 'category_id' => $this->category->id,
            'unit_price' => 1000, 'admin_price' => 1050, 'current_stock' => 0]);
        $p->forceFill(['admin_fav' => true, 'admin_fav_at' => now(), 'admin_fav_by' => $this->admin->id])->saveQuietly();

        return $p;
    }

    private function order(Product $p, int $status, Carbon $at): void
    {
        $o = Order::create(['user_id' => $this->seller->id, 'status' => $status]);
        $o->forceFill(['created_at' => $at->copy()->utc()])->saveQuietly();
        OrderItem::create(['order_id' => $o->id, 'product_id' => $p->id, 'qty' => 2, 'product_name' => $p->name]);
    }

    public function test_score_grows_with_stock_supply_and_campaign(): void
    {
        $p = $this->product('Cooker', ['max_resell_price' => 1490]);
        $r = $this->getJson("/api/products/{$p->id}/focus", $this->h($this->admin))->assertOk()->json('data.readiness');
        // content: only pricing done (1/7 → 6 of 40) · stock 0 · supply 6 (vendor only) · campaign 0
        $this->assertSame(12, $r['score']);
        $this->assertSame('needs_work', $r['level']);
        $this->assertSame(['content', 'stock_empty', 'no_backup_vendor', 'add_dropshippers'], $r['next']);

        // stock for a 100 pcs requirement (50 now → 10 of 20), a backup supplier lead, a running dropshipper with an order
        $p->forceFill(['current_stock' => 50])->saveQuietly();
        ProductStockRequirement::create(['product_id' => $p->id, 'target_qty' => 100, 'status' => 'open']);
        $lead = Lead::create(['name' => 'Importer', 'phone' => '01711000000', 'phone_normalized' => '1711000000', 'role' => 'supplier', 'status' => 'new']);
        ProductPotentialVendor::create(['product_id' => $p->id, 'lead_id' => $lead->id, 'status' => 'quoted']);
        $c = ProductCampaignDropshipper::create(['product_id' => $p->id, 'user_id' => $this->seller->id, 'status' => 'running']);
        $c->forceFill(['created_at' => now()->subDay()])->saveQuietly();
        $this->order($p, 9, now());

        $r = $this->getJson("/api/products/{$p->id}/focus", $this->h($this->admin))->json('data.readiness');
        $this->assertSame(6 + 10 + 10 + 30, $r['score']);
        $this->assertSame(['content', 'stock_short'], $r['next']);
        $this->assertSame(50, $r['stock']['shortfall']);
        $this->assertSame(['dropshippers' => 1, 'running' => 1, 'orders' => 1], $r['campaign']);
    }

    public function test_board_lists_focus_products_lowest_score_first_with_weekly_orders(): void
    {
        $weak = $this->product('Weak one');
        $strong = $this->product('Strong one', ['current_stock' => 300, 'max_resell_price' => 1500, 'video_link' => 'https://youtu.be/x']);
        $notPinned = Product::create(['name' => 'Not pinned', 'slug' => 'not-pinned', 'vendor_id' => $this->vendor->id, 'category_id' => $this->category->id, 'unit_price' => 1, 'admin_price' => 2]);
        ProductCampaignDropshipper::create(['product_id' => $strong->id, 'user_id' => $this->seller->id, 'status' => 'running']);

        // week = Saturday 2026-12-12 … Friday 2026-12-18 (Dhaka)
        $this->travelTo(Carbon::parse('2026-12-14 12:00', 'Asia/Dhaka'));
        $this->order($strong, 9, Carbon::parse('2026-12-12 00:30', 'Asia/Dhaka'));  // this week (Saturday just after midnight Dhaka)
        $this->order($strong, 1, Carbon::parse('2026-12-14 10:00', 'Asia/Dhaka'));  // this week
        $this->order($strong, 7, Carbon::parse('2026-12-13 10:00', 'Asia/Dhaka'));  // cancelled → not counted
        $this->order($strong, 9, Carbon::parse('2026-12-11 23:30', 'Asia/Dhaka'));  // Friday → last week
        $this->order($notPinned, 9, Carbon::parse('2026-12-14 10:00', 'Asia/Dhaka'));

        $d = $this->getJson('/api/products/focus-board', $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(['from' => '2026-12-12', 'to' => '2026-12-18', 'is_current' => true], $d['week']);
        $this->assertSame(['Weak one', 'Strong one'], array_column($d['products'], 'name'));
        $s = $d['products'][1];
        $this->assertSame(2, $s['orders_this_week']);
        $this->assertSame(4, $s['qty_this_week']);
        $this->assertSame(1, $s['orders_last_week']);
        $this->assertGreaterThan($d['products'][0]['score'], $s['score']);
        $this->assertSame(2, $d['summary']['orders_this_week']);
        $this->assertSame(2, $d['summary']['products']);

        // an earlier week
        $prev = $this->getJson('/api/products/focus-board?date=2026-12-08', $this->h($this->admin))->json('data');
        $this->assertSame('2026-12-05', $prev['week']['from']);
        $this->assertFalse($prev['week']['is_current']);
        $this->assertSame(1, $prev['products'][1]['orders_this_week']);
        $this->travelBack();
    }

    public function test_board_is_admin_only(): void
    {
        $this->getJson('/api/products/focus-board', $this->h($this->seller))->assertStatus(403);
        $this->getJson('/api/products/focus-board?date=nope', $this->h($this->admin))->assertStatus(422);
    }
}
