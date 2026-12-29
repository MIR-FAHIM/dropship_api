<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ActivityEventService;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PotentialDropshipperTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 06:00:00'); // 12:00 in Dhaka
        app(ActivityEventService::class)->syncTypes();
        $this->admin = $this->person('Admin', 'admin');
        $vendor = Vendor::create(['user_id' => $this->person('V', 'vendor')->id, 'shop_name' => 'S', 'is_active' => true]);
        $this->product = Product::create(['name' => 'Torch', 'vendor_id' => $vendor->id, 'category_id' => 1, 'sku' => 't', 'slug' => 't',
            'unit_price' => 100, 'admin_price' => 105, 'approved' => 1]);
    }

    private function person(string $name, string $role = 'dropshipper', int $banned = 0): User
    {
        return User::create(['name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'x', 'role' => $role, 'user_type' => $role, 'banned' => $banned]);
    }

    private function opens(User $u, int $times, string $at): void
    {
        for ($i = 0; $i < $times; $i++) {
            DB::table('product_clicks')->insert(['product_id' => $this->product->id, 'page' => 'product_details', 'clicked_by' => $u->id, 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    private function did(User $u, string $code, string $day = '2026-12-28', int $n = 1): void
    {
        DB::table('activity_daily_users')->insert(['day' => $day, 'user_id' => $u->id, 'count' => $n,
            'event_type_id' => DB::table('activity_event_types')->where('code', $code)->value('id')]);
    }

    private function order(User $u, string $at, int $status = 1): void
    {
        DB::table('order_statuses')->updateOrInsert(['id' => $status], ['name' => 'S' . $status, 'type' => 'order']);
        DB::table('orders')->insert(['user_id' => $u->id, 'order_number' => uniqid('O'), 'status' => $status, 'payment_status' => 'unpaid', 'created_at' => $at, 'updated_at' => $at]);
    }

    private function answered(User $u, ?string $answer, string $at = '2026-12-28 05:00:00'): void
    {
        DB::table('product_campaign_dropshippers')->insert(['product_id' => $this->product->id, 'user_id' => $u->id, 'status' => 'invited',
            'answer' => $answer, 'answered_at' => $answer ? $at : null, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function api(?User $as = null): self
    {
        return $this->withToken(ApiTokenService::create($as ?? $this->admin, ['basic'], 1, 'test')['plain']);
    }

    private function people(): array
    {
        return collect($this->api()->getJson('/api/potential-dropshippers')->assertOk()->json('data.people'))->keyBy('name')->all();
    }

    private function set(User $u, array $body)
    {
        return $this->api()->patchJson("/api/potential-dropshippers/{$u->id}", $body);
    }

    public function test_points_groups_and_who_stays_out(): void
    {
        $quick = $this->person('Quick');
        $this->opens($quick, 6, '2026-12-27 05:00:00');
        $this->did($quick, 'product.quick_order_open');

        $keen = $this->person('Keen'); // 30 opens on 3 days + material = 55
        foreach (['25', '26', '27'] as $d) {
            $this->opens($keen, 10, "2026-12-{$d} 05:00:00");
        }
        $this->did($keen, 'product.copy_title');
        $this->did($keen, 'product.video_play');

        $yes = $this->person('Yes');
        $this->answered($yes, 'help');
        $this->opens($yes, 5, '2026-12-28 05:00:00');

        $seller = $this->person('Seller');
        $this->order($seller, '2026-12-20 05:00:00', 10);
        $this->opens($seller, 15, '2026-12-27 05:00:00');
        $this->opens($seller, 1, '2026-12-28 05:00:00');
        $this->did($seller, 'product.quick_order_open'); // they ordered, so no points for it

        $again = $this->person('Again');
        $this->order($again, '2026-11-01 05:00:00');
        $this->opens($again, 5, '2026-12-27 05:00:00');
        $this->opens($again, 1, '2026-12-28 05:00:00');

        // Out: too few points, too long ago, said no, blocked, not a dropshipper.
        $this->opens($this->person('Little'), 6, '2026-12-27 05:00:00');
        $old = $this->person('Old');
        $this->opens($old, 40, '2026-12-15 17:59:00'); // 15 December 23:59 in Dhaka
        $this->did($old, 'product.quick_order_open', '2026-12-15');
        $no = $this->person('No');
        $this->answered($no, 'no');
        $this->opens($no, 6, '2026-12-27 05:00:00');
        foreach ([$this->person('Blocked', 'dropshipper', 1), $this->admin] as $u) {
            $this->opens($u, 40, '2026-12-27 05:00:00');
            $this->did($u, 'product.quick_order_open');
        }

        $p = $this->people();
        $this->assertEqualsCanonicalizing(['Quick', 'Keen', 'Yes', 'Seller', 'Again'], array_keys($p));
        $this->assertSame([35, 'warm', 'almost_ordered'], [$p['Quick']['score'], $p['Quick']['level'], $p['Quick']['group']]);
        $this->assertSame([55, 'hot', 'never_ordered'], [$p['Keen']['score'], $p['Keen']['level'], $p['Keen']['group']]);
        $this->assertSame([35, 'said_yes'], [$p['Yes']['score'], $p['Yes']['group']]);
        $this->assertSame([35, 'active_seller', 1], [$p['Seller']['score'], $p['Seller']['group'], $p['Seller']['orders_completed']]);
        $this->assertSame([30, 'looking_again'], [$p['Again']['score'], $p['Again']['group']]);
        $this->assertSame(['name' => 'Torch', 'opens' => 30, 'is_orderable' => true], array_intersect_key($p['Keen']['products'][0], ['name' => 1, 'opens' => 1, 'is_orderable' => 1]));
        $this->assertSame('Torch', $p['Yes']['recommended'][0]['name']);
        $this->assertSame($p['Keen']['score'], array_sum(array_column($p['Keen']['reasons'], 'points')));
    }

    public function test_actions_of_today_count_at_once_and_only_once(): void
    {
        $u = $this->person('Today');
        $type = DB::table('activity_event_types')->where('code', 'product.quick_order_open')->value('id');
        DB::table('activity_events')->insert(['created_at' => '2026-12-29 05:00:00', 'user_id' => $u->id, 'event_type_id' => $type]);
        $this->opens($u, 5, '2026-12-29 05:00:00');
        $this->did($u, 'product.quick_order_open', '2026-12-29'); // today's summary of the same event
        $reason = collect($this->people()['Today']['reasons'])->firstWhere('key', 'quick_order');
        $this->assertSame(1, $reason['value']);
    }

    public function test_opens_are_counted_on_dhaka_days(): void
    {
        $u = $this->person('Night');
        $this->did($u, 'product.quick_order_open');
        $this->opens($u, 1, '2026-12-26 17:30:00'); // 23:30 on the 26th
        $this->opens($u, 1, '2026-12-26 18:30:00'); // 00:30 on the 27th
        $this->assertSame(35, $this->people()['Night']['score']);
    }

    public function test_team_work_is_saved_and_an_order_after_contact_shows(): void
    {
        $u = $this->person('Quick');
        $this->did($u, 'product.quick_order_open');
        $this->answered($u, 'run');

        $this->set($u, ['status' => 'follow_up', 'follow_up_on' => '2026-12-29', 'note' => ' Call at 5 '])->assertOk();
        $row = $this->people()['Quick'];
        $this->assertSame(['follow_up', '2026-12-29', true, 'Call at 5', 'Admin'], [$row['status'], $row['follow_up_on'], $row['due'], $row['note'], $row['updated_by']]);

        // Weeks later the points are gone, but the person is still being worked with.
        Carbon::setTestNow('2027-01-20 06:00:00');
        $this->assertSame(['low', 'follow_up'], [$this->people()['Quick']['level'], $this->people()['Quick']['status']]);
        $this->order($u, '2027-01-20 05:00:00');
        $this->assertSame('ordered', $this->people()['Quick']['status']);
        // Contacted again after that order: the old order does not count for the new contact.
        $this->set($u, ['status' => 'contacted'])->assertOk();
        $this->assertSame('contacted', $this->people()['Quick']['status']);
        $this->assertNull($this->people()['Quick']['follow_up_on']);
    }

    public function test_not_interested_rests_sixty_days(): void
    {
        $u = $this->person('Rest');
        $this->set($u, ['status' => 'not_interested'])->assertOk();
        $this->assertSame('not_interested', $this->people()['Rest']['status']);

        Carbon::setTestNow('2027-03-01 06:00:00');
        $this->assertArrayNotHasKey('Rest', $this->people());
        $this->did($u, 'product.quick_order_open', '2027-02-28');
        $this->did($u, 'takecare.submit', '2027-02-28');
        $this->assertSame('new', $this->people()['Rest']['status']);
        $this->set($u, ['status' => 'not_interested'])->assertOk();
        $this->assertSame('not_interested', $this->people()['Rest']['status']);
    }

    private function hire(User $u, string $status): int
    {
        return DB::table('freelance_hires')->insertGetId(['dropshipper_id' => $u->id, 'freelancer_id' => $this->person('E', 'marketer')->id, 'mode' => 'admin',
            'skill' => 'ad_marketer', 'title' => 'Ads', 'brief' => 'Please', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_any_dropshipper_can_be_found_and_added(): void
    {
        $u = $this->person('Quiet Person');
        $this->person('Quiet Blocked', 'dropshipper', 1);
        $this->person('Quiet Vendor', 'vendor');
        $this->assertSame([$u->id], $this->api()->getJson('/api/potential-dropshippers/search?search=quiet')->assertOk()->json('data.*.id'));
        $this->assertSame([], $this->people());

        $this->set($u, ['added' => true])->assertOk();
        $row = $this->people()['Quiet Person'];
        $this->assertSame([true, 'new', 'low', 0], [$row['added'], $row['stage'], $row['level'], $row['score']]);
        $this->set($u, ['added' => false])->assertOk();
        $this->assertSame([], $this->people());
    }

    public function test_the_way_to_a_campaign(): void
    {
        $u = $this->person('C');
        $this->set($u, ['added' => true]);
        $this->answered($u, null);
        $this->assertSame(['invited', 'campaign'], [$this->people()['C']['stage'], $this->people()['C']['track']]);
        DB::table('product_campaign_dropshippers')->update(['answer' => 'help']);
        $this->assertSame('agreed', $this->people()['C']['stage']);
        DB::table('product_campaign_dropshippers')->update(['answer' => 'running']);
        $this->set($u, ['added' => false]); // running people stay without points
        $this->assertSame('running', $this->people()['C']['stage']);
        DB::table('product_campaign_dropshippers')->update(['status' => 'stopped']);
        $this->assertSame([], $this->people());
    }

    public function test_the_way_to_professional_marketing(): void
    {
        $pushes = [];
        $this->app->instance(\App\Service\FirebasePushNotificationService::class, new class($pushes) extends \App\Service\FirebasePushNotificationService {
            public function __construct(private array &$pushes)
            {
            }

            public function sendToUser(User $user, string $title, string $body, array $data = []): array
            {
                $this->pushes[] = [$user->id, $data['url']];

                return ['success' => true];
            }
        });
        $u = $this->person('M');
        $this->api()->postJson("/api/potential-dropshippers/{$u->id}/invite-marketing", [])->assertStatus(422);
        $this->api()->postJson("/api/potential-dropshippers/{$u->id}/invite-marketing", ['message' => 'Hello'])->assertOk();
        $this->assertCount(1, $pushes);
        $this->assertStringEndsWith('/app/hire-experts', $pushes[0][1]);
        $this->assertDatabaseHas('notifications', ['send_to' => $u->id, 'link' => '/app/hire-experts', 'subtitle' => 'Hello']);
        $row = $this->people()['M'];
        $this->assertSame(['invited', 'marketing', 'contacted'], [$row['stage'], $row['track'], $row['status']]);

        $id = $this->hire($u, 'requested');
        $this->assertSame(['agreed', 'marketing'], [$this->people()['M']['stage'], $this->people()['M']['track']]);
        DB::table('freelance_hires')->where('id', $id)->update(['status' => 'active']);
        $this->assertSame('running', $this->people()['M']['stage']);
        DB::table('freelance_hires')->where('id', $id)->update(['status' => 'completed']);
        $this->assertSame(['new', 'completed'], [$this->people()['M']['stage'], $this->people()['M']['hire']['status']]);

        $this->api($u)->postJson("/api/potential-dropshippers/{$u->id}/invite-marketing", ['message' => 'x'])->assertForbidden();
        $this->api()->postJson("/api/potential-dropshippers/{$this->admin->id}/invite-marketing", ['message' => 'x'])->assertNotFound();
    }

    public function test_only_the_admin_team_and_only_dropshippers(): void
    {
        $u = $this->person('D');
        $this->getJson('/api/potential-dropshippers')->assertUnauthorized();
        $this->api($u)->getJson('/api/potential-dropshippers')->assertForbidden();
        $this->api($u)->patchJson("/api/potential-dropshippers/{$u->id}", ['status' => 'hidden'])->assertForbidden();
        $this->set($this->admin, ['status' => 'hidden'])->assertNotFound();
        $this->set($u, ['status' => 'ordered'])->assertStatus(422);
    }
}
