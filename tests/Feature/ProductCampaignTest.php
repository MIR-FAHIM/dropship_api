<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductClicks;
use App\Models\ProductCampaignDropshipper;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Product command center, phase 3: campaign dropshippers, live order counts, "send to dropshipper".
class ProductCampaignTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $rahim;
    private User $karim;
    private Product $product;
    private Product $otherProduct;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->rahim = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'name' => 'Rahim', 'phone' => '01711111111']);
        $this->karim = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'name' => 'Karim', 'phone' => '01722222222']);
        $vendor = Vendor::create(['user_id' => User::factory()->create(['user_type' => 'vendor', 'banned' => 0])->id, 'shop_name' => 'Electric Ghor']);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->product = Product::create(['name' => 'Cooker', 'slug' => 'cooker', 'vendor_id' => $vendor->id, 'category_id' => $category->id,
            'unit_price' => 1000, 'admin_price' => 1050, 'max_resell_price' => 1490]);
        $this->otherProduct = Product::create(['name' => 'Kettle', 'slug' => 'kettle', 'vendor_id' => $vendor->id, 'category_id' => $category->id,
            'unit_price' => 500, 'admin_price' => 550]);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function url(string $tail = ''): string
    {
        return "/api/products/{$this->product->id}{$tail}";
    }

    private function order(User $u, Product $p, int $status, string $at, int $qty = 1): void
    {
        $o = Order::create(['user_id' => $u->id, 'status' => $status]);
        $o->forceFill(['created_at' => $at])->saveQuietly();
        OrderItem::create(['order_id' => $o->id, 'product_id' => $p->id, 'qty' => $qty, 'product_name' => $p->name]);
    }

    public function test_add_dropshippers_and_count_orders_since_added(): void
    {
        // Karim sold it last month (before the campaign) → suggested; Rahim never did.
        $this->order($this->karim, $this->product, 9, now()->subDays(20)->toDateTimeString());
        $d = $this->getJson($this->url('/campaign'), $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame([], $d['dropshippers']);
        $this->assertSame([$this->karim->id], array_column($d['suggested'], 'id'));
        $this->assertStringContainsString('/products-detail-home/' . $this->product->id, $d['message']);
        $this->assertStringContainsString('৳1050', $d['message']);

        $c = $this->getJson($this->url('/campaign/candidates?search=Rah'), $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(['Rahim'], array_column($c, 'name'));

        $this->travel(-1)->minutes();
        $d = $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->rahim->id, $this->karim->id], 'note' => 'Eid push'], $this->h($this->admin))
            ->assertCreated()->json('data');
        $this->travelBack();
        $this->assertCount(2, $d['dropshippers']);
        $this->assertSame([], $d['suggested']);

        // after being added: Rahim 2 orders of this product (1 delivered, 1 cancelled) + 1 order of another product
        $this->order($this->rahim, $this->product, 9, now()->toDateTimeString(), 3);
        $this->order($this->rahim, $this->product, 7, now()->toDateTimeString());
        $this->order($this->rahim, $this->otherProduct, 9, now()->toDateTimeString());

        $d = $this->getJson($this->url('/campaign'), $this->h($this->admin))->json('data');
        $rahim = collect($d['dropshippers'])->firstWhere('user_id', $this->rahim->id);
        $karim = collect($d['dropshippers'])->firstWhere('user_id', $this->karim->id);
        $this->assertSame(['since_added' => 2, 'qty' => 4, 'delivered' => 1, 'failed' => 1], array_intersect_key($rahim['orders'], array_flip(['since_added', 'qty', 'delivered', 'failed'])));
        $this->assertSame(0, $karim['orders']['since_added'], 'the old order is before the campaign');
        $this->assertSame(1, $karim['orders']['all_time']);
        $this->assertSame(1, $d['totals']['with_orders']);
        $this->assertSame(2, $d['totals']['orders']);

        // adding again is harmless; non-dropshippers are refused
        $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->rahim->id]], $this->h($this->admin))->assertCreated();
        $this->assertSame(2, ProductCampaignDropshipper::count());
        $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->admin->id]], $this->h($this->admin))->assertStatus(422);
    }

    public function test_status_update_sorts_running_first_and_remove(): void
    {
        $d = $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->rahim->id, $this->karim->id]], $this->h($this->admin))->json('data');
        $karimRow = collect($d['dropshippers'])->firstWhere('user_id', $this->karim->id);

        $d = $this->patchJson($this->url("/campaign-dropshippers/{$karimRow['id']}"), ['status' => 'running', 'note' => 'Boosting 500/day'], $this->h($this->admin))
            ->assertOk()->json('data');
        $this->assertSame('Karim', $d['dropshippers'][0]['name']);
        $this->assertSame('running', $d['dropshippers'][0]['status']);
        $this->assertSame(1, $d['totals']['running']);
        $this->patchJson($this->url("/campaign-dropshippers/{$karimRow['id']}"), ['status' => 'got_orders'], $this->h($this->admin))->assertStatus(422);

        // another product's URL cannot reach this row
        $this->patchJson("/api/products/{$this->otherProduct->id}/campaign-dropshippers/{$karimRow['id']}", ['status' => 'stopped'], $this->h($this->admin))->assertNotFound();

        $this->deleteJson($this->url("/campaign-dropshippers/{$karimRow['id']}"), [], $this->h($this->admin))->assertOk()->assertJsonCount(1, 'data.dropshippers');
    }

    public function test_send_creates_notifications_and_skips_stopped(): void
    {
        $d = $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->rahim->id, $this->karim->id]], $this->h($this->admin))->json('data');
        $karimRow = collect($d['dropshippers'])->firstWhere('user_id', $this->karim->id);
        $this->patchJson($this->url("/campaign-dropshippers/{$karimRow['id']}"), ['status' => 'stopped'], $this->h($this->admin));

        // default: everyone except stopped
        $d = $this->postJson($this->url('/campaign/send'), [], $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(1, $d['sent']);
        $n = Notification::where('send_to', $this->rahim->id)->first();
        $this->assertSame('product_campaign', $n->type);
        $this->assertSame("/app/productdetails/{$this->product->id}", $n->link);
        $this->assertStringContainsString('Cooker', $n->title);
        $this->assertSame(0, Notification::where('send_to', $this->karim->id)->count());
        $this->assertSame(1, collect($d['dropshippers'])->firstWhere('user_id', $this->rahim->id)['sent_count']);

        // chosen rows + custom message
        $d = $this->postJson($this->url('/campaign/send'), ['ids' => [$karimRow['id']], 'message' => 'Karim bhai, try this one'], $this->h($this->admin))
            ->assertOk()->json('data');
        $this->assertSame(1, $d['sent']);
        $this->assertSame('Karim bhai, try this one', Notification::where('send_to', $this->karim->id)->value('subtitle'));
    }

    public function test_candidates_start_with_the_most_interested(): void
    {
        $new = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'name' => 'New']);
        $off = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 1, 'name' => 'Off']);
        $click = fn (User $u, Product $p, int $times, int $daysAgo = 1) => collect(range(1, $times))->each(fn () => (new ProductClicks)
            ->forceFill(['product_id' => $p->id, 'clicked_by' => $u->id, 'created_at' => now()->subDays($daysAgo)])->save());
        $click($this->karim, $this->product, 2);
        $click($this->rahim, $this->otherProduct, 5);
        $click($this->rahim, $this->product, 9, 40); // too long ago
        $click($off, $this->product, 9);
        $this->order($this->karim, $this->otherProduct, 9, now()->toDateTimeString());

        $list = $this->getJson($this->url('/campaign/candidates'), $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(['Karim', 'Rahim', 'New'], array_column($list, 'name'));
        $this->assertSame([2, 2, 0, 1], [$list[0]['clicks_30d'], $list[0]['all_clicks_30d'], $list[0]['orders_all_time'], $list[0]['orders_any_product']]);
        $this->assertSame([0, 5], [$list[1]['clicks_30d'], $list[1]['all_clicks_30d']]);
        $this->assertSame(['Off'], array_column($this->getJson($this->url('/campaign/candidates?search=Off'), $this->h($this->admin))->json('data'), 'name'));
    }

    public function test_dropshipper_sees_the_product_on_the_dashboard_and_answers(): void
    {
        $this->product->forceFill(['published' => 1, 'approved' => 1, 'current_stock' => 5])->save();
        $this->product->vendor->forceFill(['is_active' => 1])->save();
        $mine = fn (User $u) => $this->getJson('/api/me/campaign-products', $this->h($u))->assertOk()->json('data');
        $this->assertSame([], $mine($this->rahim));

        $rows = $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->rahim->id, $this->karim->id]], $this->h($this->admin))->json('data.dropshippers');
        $rowId = collect($rows)->firstWhere('user_id', $this->rahim->id)['id'];
        $line = $mine($this->rahim)[0];
        $this->assertSame([$rowId, 'Cooker', 'invited', null, false, true], [$line['id'], $line['name'], $line['status'], $line['answer'], $line['seen'], $line['in_stock']]);
        $this->assertEquals([1050, 1490, 295, 355], [$line['your_price'], $line['selling_price'], $line['profit']['outside_dhaka'], $line['profit']['inside_dhaka']]); // 1490 − 1050 − 130/70 − 15

        $answer = fn (string $a, ?User $u = null) => $this->postJson("/api/me/campaign-products/{$rowId}/answer", ['answer' => $a], $this->h($u ?? $this->rahim));
        $row = fn () => ProductCampaignDropshipper::find($rowId);
        $alerts = fn () => Notification::where('send_to', $this->admin->id)->where('audience', 'admin')->count();
        $answer('seen')->assertOk();
        $this->assertNotNull($row()->seen_at);
        $this->assertSame([null, 0], [$row()->answer, $alerts()]);
        foreach ([['help', 'invited'], ['run', 'agreed'], ['running', 'running'], ['help', 'running']] as $i => [$a, $status]) {
            $answer($a)->assertOk()->assertJsonPath('data.status', $status);
            $answer($a); // pressing twice tells the admin once
            $this->assertSame([$a, $i + 1], [$row()->answer, $alerts()]);
        }
        $totals = $this->getJson($this->url('/campaign'), $this->h($this->admin))->json('data.totals');
        $this->assertSame([1, 1], [$totals['seen'], $totals['need_help']]);

        // "not interested" hides it; inviting again asks again
        $answer('no')->assertOk();
        $this->assertSame(['stopped', []], [$row()->status, $mine($this->rahim)]);
        $this->patchJson($this->url("/campaign-dropshippers/{$rowId}"), ['status' => 'invited'], $this->h($this->admin))->assertOk();
        $this->assertNull($mine($this->rahim)[0]['answer']);

        // someone else's row, wrong answers, other accounts, products not on sale
        $answer('run', $this->karim)->assertNotFound();
        $answer('delivered')->assertStatus(422);
        $this->getJson('/api/me/campaign-products', $this->h($this->admin))->assertStatus(403);
        $this->product->forceFill(['published' => 0])->save();
        $this->assertSame([], $mine($this->rahim));
    }

    public function test_dashboard_shows_their_own_recent_activity(): void
    {
        foreach ([$this->product, $this->otherProduct] as $p) {
            $p->forceFill(['published' => 1, 'approved' => 1, 'current_stock' => 5])->save();
        }
        $this->product->vendor->forceFill(['is_active' => 1])->save();
        $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->rahim->id, $this->karim->id]], $this->h($this->admin))->assertCreated();
        $click = fn (User $u, Product $p, $at) => (new ProductClicks)->forceFill(['product_id' => $p->id, 'clicked_by' => $u->id, 'created_at' => $at])->save();
        $noonUtc = now('UTC')->subDays(3)->setTime(6, 0);
        $click($this->rahim, $this->product, $noonUtc);
        $click($this->rahim, $this->product, $noonUtc->copy()->setTime(17, 0)); // 23:00 in Dhaka, same day
        $click($this->rahim, $this->otherProduct, $noonUtc->copy()->setTime(19, 0)); // 01:00 in Dhaka, next day
        $click($this->rahim, $this->product, now()->subDays(45));
        $click($this->karim, $this->product, now());
        $type = fn (string $code) => \DB::table('activity_event_types')->where('code', $code)->value('id');
        foreach ([['product.download_assets', 2, 10], ['social.copy_caption', 3, 10], ['page.view', 40, 11], ['product.download_assets', 9, 60]] as [$code, $count, $ago]) {
            \DB::table('activity_daily_users')->insert(['day' => now('Asia/Dhaka')->subDays($ago)->toDateString(), 'user_id' => $this->rahim->id, 'event_type_id' => $type($code), 'count' => $count]);
        }
        $this->order($this->rahim, $this->otherProduct, 9, now()->subDay()->toDateTimeString());
        $this->order($this->karim, $this->otherProduct, 9, now()->toDateTimeString());

        $r = $this->getJson('/api/me/campaign-products', $this->h($this->rahim))->assertOk()->json();
        $this->assertSame(['days' => 30, 'active_days' => 4, 'products_seen' => 2, 'content_taken' => 5, 'orders' => 1], $r['activity']);
        $this->assertSame(2, $r['data'][0]['your_views']);

        // almost no activity: no report
        $r = $this->getJson('/api/me/campaign-products', $this->h($this->karim))->assertOk()->json();
        $this->assertNull($r['activity']);
        $this->assertSame(1, $r['data'][0]['your_views']);
    }

    public function test_only_admins(): void
    {
        $this->getJson($this->url('/campaign'), $this->h($this->rahim))->assertStatus(403);
        $this->postJson($this->url('/campaign/send'), [], $this->h($this->rahim))->assertStatus(403);
        $this->postJson($this->url('/campaign-dropshippers'), ['user_ids' => [$this->rahim->id]], $this->h($this->rahim))->assertStatus(403);
        $this->postJson($this->url('/campaign/send'), [], $this->h($this->admin))->assertStatus(422);
    }
}
