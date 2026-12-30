<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Service\ActivityEventCatalog;
use App\Service\ActivityEventService;
use App\Service\ActivityPoints;
use App\Service\ActivityReportService;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityPointsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 8 Dec 2026, 12:00 in Dhaka. The people were made last month, so they are not "registered" in these days.
        Carbon::setTestNow(Carbon::parse('2026-11-08 06:00:00', 'UTC'));
        $this->admin = $this->user('admin');
        $this->seller = $this->user('dropshipper');
        Carbon::setTestNow(Carbon::parse('2026-12-08 06:00:00', 'UTC'));
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $type, array $extra = []): User
    {
        return User::factory()->create($extra + ['user_type' => $type, 'role' => $type, 'banned' => 0]);
    }

    private function as(User $user): static
    {
        return $this->withToken(ApiTokenService::create($user, ['basic'], 1, 'test')['plain']);
    }

    private function clicks(?User $user, int $times, string $at = '2026-12-08 05:00:00'): void
    {
        DB::table('product_clicks')->insert(array_fill(0, $times, ['product_id' => 1, 'page' => 'details', 'clicked_by' => $user?->id,
            'is_guest' => false, 'created_at' => $at, 'updated_at' => $at]));
    }

    private function order(User $user, string $at, string $number): int
    {
        return DB::table('orders')->insertGetId(['user_id' => $user->id, 'order_number' => $number, 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800, 'shipping_fee' => 70, 'discount' => 0,
            'total' => 870, 'remaining_cod' => 870, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function days(string $from, string $to): array
    {
        return collect(app(ActivityReportService::class)->pointsPerDay($from, $to)['days'])
            ->map(fn ($d) => ['activities' => (array) $d['activities']] + $d)->keyBy('day')->all();
    }

    public function test_a_day_is_split_into_hours_that_add_up_to_the_day(): void
    {
        $this->clicks($this->seller, 20, '2026-12-07 18:10:00');               // 00:10 in Dhaka: first hour of 8 Dec
        $this->clicks($this->seller, 20, '2026-12-08 03:59:59');               // 09:59, only 10 more count (limit 30)
        $this->clicks($this->admin, 4, '2026-12-08 04:00:00');                 // 10:00, our own team
        $this->clicks($this->seller, 1, '2026-12-07 17:59:59');                // still 7 Dec
        $this->order($this->seller, '2026-12-08 04:30:00', 'H-1');             // 10:30

        $service = app(ActivityReportService::class);
        $data = $service->hoursOfDay('2026-12-08');
        $h = $data['hours'];
        $this->assertCount(24, $h);
        $this->assertSame([12, false], [$data['current_hour'], $data['panel_without_hour']]);
        $this->assertSame([20, 10, 5], [$h[0]['points'], $h[9]['points'], $h[10]['points']]);
        $this->assertSame([1, 1, 1, 1, 0], [$h[0]['people'], $h[9]['people'], $h[10]['people'], $h[10]['orders'], $h[11]['people']]);
        $this->assertSame(4, $h[10]['events']->product_clicks);

        // The same totals as the day itself, in points and in every line.
        $day = $service->report('day', '2026-12-08');
        $this->assertSame($day['points'], array_sum(array_column($h, 'points')));
        $this->assertSame($this->days('2026-12-08', '2026-12-08')['2026-12-08']['points'], $day['points']);
        foreach ($day['lines'] as $line) {
            $this->assertSame($line['events'], array_sum(array_map(fn ($x) => $x['events']->{$line['key']} ?? 0, $h)), $line['key']);
        }

        // One hour opened: its lines, its points and who did it.
        $res = $this->as($this->admin)->getJson('/api/reports/activity?date=2026-12-08&hour=9')->assertOk()->assertJsonPath('data.hour', 9);
        $line = collect($res->json('data.lines'))->firstWhere('key', 'product_clicks');
        $this->assertSame([20, 10], [$line['events'], $line['points']]);
        $rows = $this->getJson('/api/reports/activity/product_clicks/users?date=2026-12-08&hour=10')->assertOk()->json('data.rows');
        $this->assertSame([[$this->admin->id, 4]], array_map(fn ($r) => [$r['user_id'], $r['times']], $rows));
        $this->getJson('/api/reports/activity/hours?date=2026-12-08')->assertOk()->assertJsonPath('data.hours.9.points', 10);
        $this->getJson('/api/reports/activity?hour=24')->assertStatus(422);
        $this->as($this->seller)->getJson('/api/reports/activity/hours')->assertStatus(403);
    }

    public function test_panel_buttons_of_old_days_are_not_put_into_a_wrong_hour(): void
    {
        $data = app(ActivityReportService::class)->hoursOfDay('2026-08-01');
        $this->assertSame([null, true], [$data['current_hour'], $data['panel_without_hour']]);
        $this->assertSame(0, array_sum(array_column($data['hours'], 'points')));
    }

    public function test_every_day_gets_its_total_and_the_team_gives_no_points(): void
    {
        $this->clicks($this->seller, 3);
        $this->clicks(null, 2);
        $this->clicks($this->admin, 40);                                       // our own team
        $this->clicks($this->user('dropshipper', ['role' => 'product manager', 'created_at' => '2026-11-01 00:00:00']), 5);
        $this->order($this->seller, '2026-12-07 20:00:00', 'O-1');             // 8 Dec 02:00 in Dhaka
        $this->order($this->seller, '2026-12-07 17:59:59', 'O-2');             // last second of 7 Dec
        $new = $this->user('dropshipper');                                     // registered today

        $days = $this->days('2026-12-06', '2026-12-08');
        $this->assertSame(['2026-12-06', '2026-12-07', '2026-12-08'], array_keys($days));
        $this->assertSame(0, $days['2026-12-06']['points']);
        $this->assertSame([5, 1, ['orders_placed' => 5]], [$days['2026-12-07']['points'], $days['2026-12-07']['orders'], $days['2026-12-07']['activities']]);
        // 5 clicks x 1, one order x 5, one registration x 2
        $this->assertSame(['registrations' => 2, 'product_clicks' => 5, 'orders_placed' => 5], $days['2026-12-08']['activities']);
        $this->assertSame(12, $days['2026-12-08']['points']);

        $response = $this->as($this->admin)->getJson('/api/reports/activity/points?from=2026-12-06&to=2026-12-08')->assertOk();
        // The admin who opens the report used the app too: still no points for the team.
        $this->assertSame([0, 5, 12], array_column($response->json('data.days'), 'points'));

        $report = $this->as($this->admin)->getJson('/api/reports/activity?period=week')->assertOk()->json('data');
        $lines = collect($report['lines'])->keyBy('key');
        $this->assertSame(17, $report['points']);
        $this->assertSame([10, 5], [$lines['orders_placed']['points'], $lines['orders_placed']['points_each']]);
        $this->assertSame([50, 45], [$lines['product_clicks']['events'], $lines['product_clicks']['by_type']['admin']['events']]);
        $this->assertSame(5, $lines['product_clicks']['points']);
    }

    public function test_one_person_cannot_fill_a_day_with_clicks(): void
    {
        $this->clicks($this->seller, 70);
        $this->clicks($this->seller, 10, '2026-12-07 05:00:00');
        $this->clicks(null, 150);

        $days = $this->days('2026-12-07', '2026-12-08');
        $this->assertSame(10, $days['2026-12-07']['points']);
        $this->assertSame(30 + 100, $days['2026-12-08']['points']);
    }

    public function test_things_recorded_now_that_were_not_before(): void
    {
        $visit = ['action' => 'site_visit', 'visitor' => 'browser-0001', 'page' => '/products-home/12?x=1'];
        $browser = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/140'];
        $this->withHeaders($browser)->postJson('/api/activity/track', $visit)->assertNoContent();
        $this->withHeaders($browser)->postJson('/api/activity/track', $visit)->assertNoContent();           // same browser, same day
        $this->withHeaders($browser)->postJson('/api/activity/track', ['visitor' => 'browser-0002'] + $visit)->assertNoContent();
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->postJson('/api/activity/track', ['visitor' => 'browser-0003'] + $visit)->assertNoContent();
        $this->withHeaders($browser)->postJson('/api/activity/track', ['action' => 'site_visit', 'visitor' => '<x>'])->assertStatus(422);
        $this->assertSame(['/products-home/:id'], ActivityLog::where('action', 'site_visit')->distinct()->pluck('subject')->all());
        $this->assertSame(2, ActivityLog::where('action', 'site_visit')->count());

        // A panel page counts for marketers and suppliers only.
        $this->postJson('/api/activity/track', ['action' => 'panel_page', 'page' => '/marketer/clients/9'])->assertNoContent();
        $this->as($this->seller)->postJson('/api/activity/track', ['action' => 'panel_page', 'page' => '/marketer'])->assertNoContent();
        $this->as($this->user('marketer'))->postJson('/api/activity/track', ['action' => 'panel_page', 'page' => '/marketer/clients/9'])->assertNoContent();
        $this->assertSame(['/marketer/clients/:id'], ActivityLog::where('action', 'panel_page')->pluck('subject')->all());

        $lines = collect(app(ActivityReportService::class)->report('day')['lines'])->keyBy('key');
        $this->assertSame([2, 2], [$lines['site_visits']['events'], $lines['site_visits']['points']]);
        $this->assertSame([1, 0], [$lines['panel_pages']['events'], $lines['panel_pages']['points']]);
        $this->assertSame('2026-12-08', app(ActivityReportService::class)->pointsPerDay('2026-12-08', '2026-12-08')['visits_since']);
    }

    public function test_a_cart_add_still_counts_after_the_cart_is_emptied(): void
    {
        $vendorUser = $this->user('vendor');
        $vendor = DB::table('vendors')->insertGetId(['user_id' => $vendorUser->id, 'shop_name' => 'S', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $product = \App\Models\Product::create(['name' => 'Kettle', 'added_by' => (string) $vendorUser->id, 'vendor_id' => $vendor, 'category_id' => 1,
            'unit_price' => 100, 'admin_price' => 130, 'slug' => 'kettle', 'published' => 1, 'approved' => 1]);

        foreach ([1, 1] as $qty) {
            $this->as($this->seller)->postJson('/api/carts/items/add', ['user_id' => $this->seller->id, 'product_id' => $product->id, 'qty' => $qty, 'reseller_price' => 200])->assertCreated();
        }
        DB::table('cart_items')->delete(); // what checkout does

        $lines = collect(app(ActivityReportService::class)->report('day')['lines'])->keyBy('key');
        $this->assertSame([2, 1, 4], [$lines['cart_adds']['events'], $lines['cart_adds']['users'], $lines['cart_adds']['points']]);
        $this->assertSame([1, 1], [$lines['products_added']['events'], $lines['products_added']['by_type']['vendor']['users']]);
        $people = app(ActivityReportService::class)->people('cart_adds', 'day');
        $this->assertSame([$this->seller->id, 2, 'Kettle'], [$people['rows'][0]['user_id'], $people['rows'][0]['times'], $people['rows'][0]['detail']]);
    }

    public function test_panel_buttons_and_old_days_after_the_raw_rows_are_gone(): void
    {
        $events = app(ActivityEventService::class);
        $events->syncTypes();
        $events->ingest($this->seller, [
            ['e' => 'product.download_assets', 's' => 1], ['e' => 'product.copy_title', 's' => 1], ['e' => 'catalog.search', 'v' => 'kettle'],
            ['e' => 'page.view', 'p' => '/app/order'], ['e' => 'experts.hire_request'], ['e' => 'cart.qty_change'],
        ], 'mobile');
        $events->rollup('2026-12-08');

        $check = function () {
            $lines = collect(app(ActivityReportService::class)->report('day', '2026-12-08')['lines'])->keyBy('key');
            $this->assertSame([2, 4], [$lines['product_downloads']['events'], $lines['product_downloads']['points']]);
            $this->assertSame([1, 1], [$lines['product_searches']['events'], $lines['product_searches']['points']]);
            $this->assertSame([1, 0], [$lines['panel_pages']['events'], $lines['panel_pages']['points']]);
            // hire_request has its own line (from freelance_hires), so only the cart change is "other buttons"
            $this->assertSame(1, $lines['panel_actions']['events']);
            $this->assertSame(0, $lines['hire_requests']['events']);
            $this->assertSame(2, app(ActivityReportService::class)->people('product_downloads', 'day', '2026-12-08')['rows'][0]['times']);
        };
        $check();

        Carbon::setTestNow(Carbon::parse('2027-04-20 06:00:00', 'UTC'));
        $events->prune();
        $this->assertSame(0, DB::table('activity_events')->count());
        $check();
    }

    public function test_lines_read_their_own_tables(): void
    {
        $now = now();
        $stamp = ['created_at' => $now, 'updated_at' => $now];
        $marketer = $this->user('marketer', ['created_at' => '2026-11-01 00:00:00']);
        $supplier = $this->user('vendor', ['created_at' => '2026-11-01 00:00:00']);
        $status = DB::table('order_statuses')->value('id') ?? DB::table('order_statuses')->insertGetId(['name' => 'New'] + $stamp);
        $order = $this->order($this->seller, '2026-12-01 05:00:00', 'O-9');
        $history = fn ($by) => ['order_id' => $order, 'status_id' => $status, 'changed_by' => $by, 'source' => 'manual'] + $stamp;
        DB::table('order_status_histories')->insert([$history($this->seller->id), $history($supplier->id), $history($this->admin->id), $history(null)]);

        $lead = fn (?string $source, string $phone) => ['name' => 'L', 'phone' => $phone, 'phone_normalized' => $phone, 'role' => 'dropshipper', 'status' => 'new', 'source' => $source] + $stamp;
        DB::table('leads')->insert([$lead('manual', '1'), $lead('auto_inactive', '2'), $lead('auto_inactive', '3')]);

        $chat = DB::table('wa_conversations')->insertGetId(['phone' => '88017', 'user_id' => $this->seller->id, 'profile_name' => 'Seller'] + $stamp);
        $message = fn (string $dir, $at) => ['conversation_id' => $chat, 'direction' => $dir, 'body' => 'hi', 'sent_at' => $at] + $stamp;
        DB::table('wa_messages')->insert([$message('in', $now), $message('in', $now->copy()->subHour()), $message('out', $now), $message('in', $now->copy()->subDay())]);

        DB::table('users')->where('id', $marketer->id)->update(['referred_by' => $this->seller->id, 'referred_at' => $now]);
        DB::table('product_campaign_dropshippers')->insert(['product_id' => 1, 'user_id' => $this->seller->id, 'answer' => 'run', 'answered_at' => $now, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => $now]);
        DB::table('marketer_starred_products')->insert(['marketer_user_id' => $marketer->id, 'product_id' => 1] + $stamp);

        $points = fn () => collect(app(ActivityReportService::class)->report('day')['lines'])->map(fn ($l) => $l['points'])->filter()->all();
        $lines = collect(app(ActivityReportService::class)->report('day')['lines'])->keyBy('key');
        $this->assertSame([2, 1], [$lines['supplier_order_updates']['events'], $lines['supplier_order_updates']['points']]);
        $this->assertSame([1, 2, 0], [$lines['dropshipper_leads']['events'], $lines['went_quiet']['events'], $lines['went_quiet']['points']]);
        $this->assertSame([1, 2], [$lines['whatsapp_chats']['events'], $lines['whatsapp_chats']['points']]);
        $this->assertSame([1, 3], [$lines['team_joins']['events'], $lines['team_joins']['points']]);
        $this->assertSame(2, $lines['campaign_answers']['points']);
        $this->assertSame(1, $lines['favourites']['by_type']['marketer']['users']);
        $this->assertNotEmpty($points());

        // Every line runs on its own table, for the totals and for the list of people.
        foreach (array_keys(app(ActivityReportService::class)->definitions()) as $key) {
            $this->assertArrayHasKey('rows', app(ActivityReportService::class)->people($key, 'month'), $key);
        }
        $this->assertSame([], array_diff(array_keys(ActivityPoints::DEFAULTS), array_keys(app(ActivityReportService::class)->definitions())));
    }

    public function test_only_full_admins_change_the_points_and_old_days_follow(): void
    {
        $this->order($this->seller, '2026-12-07 06:00:00', 'O-1');
        $url = '/api/reports/activity/points';
        $day = fn () => $this->as($this->admin)->getJson("{$url}?from=2026-12-07&to=2026-12-07")->assertOk()->json('data');
        $this->assertSame(5, $day()['days'][0]['points']);

        $manager = $this->user('product manager');
        $this->as($manager)->getJson($url)->assertOk()->assertJsonCount(30, 'data.days');
        $this->as($manager)->putJson($url, ['points' => ['orders_placed' => 50]])->assertForbidden();
        $this->as($this->seller)->getJson($url)->assertForbidden();
        foreach ([['orders_placed' => 101], ['orders_placed' => -1], ['made_up' => 3], ['orders_placed' => 'x']] as $bad) {
            $this->as($this->admin)->putJson($url, ['points' => $bad])->assertStatus(422);
        }

        $this->as($this->admin)->putJson($url, ['points' => ['orders_placed' => 10, 'logins' => 0]])->assertOk()->assertJsonPath('data.orders_placed', 10);
        $this->as($this->admin)->putJson($url, ['points' => ['cart_adds' => 4]])->assertOk()->assertJsonPath('data.logins', 0);
        $data = $day();
        $this->assertSame(10, $data['days'][0]['points']);
        $row = collect($data['table'])->firstWhere('key', 'orders_placed');
        $this->assertSame([10, 5, null, true], [$row['points'], $row['default'], $row['daily_limit'], $row['editable']]);
        $this->as($this->admin)->putJson($url, ['points' => ['orders_placed' => 5]])->assertOk();
        $this->assertSame(5, $day()['days'][0]['points']);
    }
}
