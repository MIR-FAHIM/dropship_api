<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\ProductClicks;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 8 Dec 2026, 12:00 in Dhaka (06:00 UTC). The week started Saturday 5 Dec.
        Carbon::setTestNow(Carbon::parse('2026-12-08 06:00:00', 'UTC'));
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function token(User $user): string
    {
        return ApiTokenService::create($user, ['basic'], 1, 'test')['plain'];
    }

    private function report(string $period = 'day', array $query = []): array
    {
        $response = $this->withToken($this->token($this->admin))
            ->getJson('/api/reports/activity?'.http_build_query(['period' => $period] + $query))
            ->assertOk();

        return collect($response->json('data.lines'))->keyBy('key')->all();
    }

    private function user(string $type, array $extra = []): User
    {
        return User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => 0] + $extra);
    }

    public function test_failed_logins_are_counted_by_user_type_and_unknown_accounts_show_the_identifier(): void
    {
        $dropshipper = $this->user('dropshipper');
        $vendor = $this->user('vendor');
        $marketer = $this->user('marketer');

        foreach ([$dropshipper, $dropshipper, $vendor, $marketer] as $u) {
            $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'wrong-pass'])->assertUnauthorized();
        }
        $this->postJson('/api/auth/login', ['phone' => '01799999999', 'password' => 'wrong-pass'])->assertUnauthorized();

        $lines = $this->report();
        $wrong = $lines['login_wrong_password'];
        $this->assertSame(3, $wrong['users']);
        $this->assertSame(4, $wrong['events']);
        $this->assertSame(['events' => 2, 'users' => 1], $wrong['by_type']['dropshipper']);
        $this->assertSame(1, $wrong['by_type']['vendor']['users']);
        $this->assertSame(1, $wrong['by_type']['marketer']['users']);
        $this->assertSame(1, $lines['login_unknown_account']['events']);

        $people = $this->withToken($this->token($this->admin))
            ->getJson('/api/reports/activity/login_unknown_account/users?period=day')
            ->assertOk()->json('data.rows');
        $this->assertSame('01799999999', $people[0]['detail']);
        $this->assertSame('guest', $people[0]['user_type']);

        $dropshippersOnly = $this->withToken($this->token($this->admin))
            ->getJson('/api/reports/activity/login_wrong_password/users?period=day&user_type=dropshipper')
            ->assertOk()->json('data.rows');
        $this->assertCount(1, $dropshippersOnly);
        $this->assertSame($dropshipper->id, $dropshippersOnly[0]['user_id']);
        $this->assertSame(2, $dropshippersOnly[0]['times']);
    }

    public function test_successful_login_and_daily_app_use_are_counted(): void
    {
        $dropshipper = $this->user('dropshipper', ['password' => bcrypt('secret-pass')]);

        $this->postJson('/api/auth/login', ['email' => $dropshipper->email, 'password' => 'secret-pass'])->assertOk();

        $token = $this->token($dropshipper);
        $this->withToken($token)->getJson('/api/notices/list');
        $this->withToken($token)->getJson('/api/notices/list');
        $this->assertSame(1, ActivityLog::where('action', ActivityLog::APP_ACTIVE)->where('user_id', $dropshipper->id)->count(), 'only the first request of the day is logged');

        // The next Dhaka day logs again.
        Carbon::setTestNow(Carbon::parse('2026-12-08 19:00:00', 'UTC')); // 01:00 on 9 Dec in Dhaka
        $this->withToken($token)->getJson('/api/notices/list');
        $this->assertSame(2, ActivityLog::where('action', ActivityLog::APP_ACTIVE)->where('user_id', $dropshipper->id)->count());

        Carbon::setTestNow(Carbon::parse('2026-12-08 06:00:00', 'UTC'));
        $lines = $this->report('day', ['date' => '2026-12-08']);
        $this->assertSame(1, $lines['logins']['by_type']['dropshipper']['users']);
        $this->assertSame(1, $lines['active_users']['by_type']['dropshipper']['users']);
    }

    public function test_counts_follow_the_dhaka_day_week_and_month(): void
    {
        $dropshipper = $this->user('dropshipper');
        $vendor = $this->user('vendor');

        $order = fn (string $utc, string $number) => Order::create([
            'user_id' => $dropshipper->id, 'order_number' => $number, 'status' => 1, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800,
            'shipping_fee' => 70, 'discount' => 0, 'total' => 870, 'remaining_cod' => 870,
        ])->forceFill(['created_at' => Carbon::parse($utc, 'UTC')])->save();

        $order('2026-12-07 20:00:00', 'O-1'); // 8 Dec 02:00 Dhaka: today
        $order('2026-12-07 17:00:00', 'O-2'); // 7 Dec 23:00 Dhaka: yesterday, same week
        $order('2026-12-04 10:00:00', 'O-3'); // Friday 4 Dec: last week, same month
        $order('2026-11-30 10:00:00', 'O-4'); // last month

        $cart = Cart::create(['user_id' => $dropshipper->id, 'status' => 'active', 'total_items' => 2, 'subtotal' => 0]);
        // cart_items has FKs to products/shops that this report does not care about.
        // SQLite: defer the FK check to commit, which RefreshDatabase never does.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        foreach ([1, 2] as $productId) {
            CartItem::create(['cart_id' => $cart->id, 'product_id' => $productId, 'shop_id' => 1, 'qty' => 1, 'unit_price' => 1, 'admin_price' => 1, 'reseller_price' => 1, 'line_total' => 1]);
        }

        ProductClicks::create(['product_id' => 1, 'page' => 'details', 'clicked_by' => $dropshipper->id, 'is_guest' => false]);
        ProductClicks::create(['product_id' => 1, 'page' => 'details', 'clicked_by' => $vendor->id, 'is_guest' => false]);
        ProductClicks::create(['product_id' => 1, 'page' => 'details', 'clicked_by' => null, 'is_guest' => true]);

        DB::table('password_change_logs')->insert([
            ['user_id' => $dropshipper->id, 'changed_by' => $dropshipper->id, 'change_type' => 'self_change', 'created_at' => now()],
            ['user_id' => $vendor->id, 'changed_by' => null, 'change_type' => 'otp_reset', 'created_at' => now()],
        ]);

        $day = $this->report('day');
        $this->assertSame(1, $day['orders_placed']['events']);
        $this->assertSame(2, $day['cart_adds']['events']);
        $this->assertSame(3, $day['product_clicks']['events']);
        $this->assertSame(1, $day['product_clicks']['by_type']['guest']['events']);
        $this->assertSame(1, $day['product_clicks']['by_type']['vendor']['events']);
        $this->assertSame(1, $day['password_changed']['by_type']['dropshipper']['users']);
        $this->assertSame(1, $day['password_reset']['by_type']['vendor']['users']);
        // admin + dropshipper + vendor were created today
        $this->assertSame(1, $day['registrations']['by_type']['dropshipper']['users']);
        $this->assertSame(1, $day['registrations']['by_type']['vendor']['users']);

        $this->assertSame(2, $this->report('week')['orders_placed']['events']);
        $this->assertSame(3, $this->report('month')['orders_placed']['events']);
        $this->assertSame(1, $this->report('month', ['date' => '2026-11-15'])['orders_placed']['events']);
    }

    public function test_failed_checkout_is_counted_per_dropshipper(): void
    {
        $dropshipper = $this->user('dropshipper');

        $this->withToken($this->token($dropshipper))
            ->postJson('/api/orders/checkout', ['user_id' => $dropshipper->id])
            ->assertStatus(422);

        $line = $this->report()['order_failed'];
        $this->assertSame(1, $line['by_type']['dropshipper']['users']);

        $rows = $this->withToken($this->token($this->admin))
            ->getJson('/api/reports/activity/order_failed/users?period=day')
            ->assertOk()->json('data.rows');
        $this->assertSame($dropshipper->id, $rows[0]['user_id']);
        $this->assertStringContainsString('Checkout validation failed', $rows[0]['detail']);
    }

    public function test_leads_are_split_by_role_and_listed_by_name_and_phone(): void
    {
        $lead = fn (string $role, ?string $deletedAt = null) => DB::table('leads')->insert([
            'name' => 'Lead '.$role, 'phone' => '0181234567'.($role === 'supplier' ? '1' : '2'), 'phone_normalized' => '0181234567',
            'role' => $role, 'status' => 'new', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $deletedAt,
        ]);
        $lead('dropshipper');
        $lead('dropshipper', now()); // deleted: not counted
        $lead('supplier');

        $lines = $this->report();
        $this->assertSame(1, $lines['dropshipper_leads']['events']);
        $this->assertSame(1, $lines['supplier_leads']['events']);

        $rows = $this->withToken($this->token($this->admin))
            ->getJson('/api/reports/activity/dropshipper_leads/users?period=day')
            ->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame('Lead dropshipper · 01812345672', $rows[0]['detail']);
    }

    public function test_contact_clicks_are_tracked_for_guests_and_users(): void
    {
        $dropshipper = $this->user('dropshipper');

        $this->postJson('/api/activity/track', ['action' => 'contact_click', 'channel' => 'whatsapp', 'page' => '/contact-us'])->assertNoContent();
        $this->withToken($this->token($dropshipper))
            ->postJson('/api/activity/track', ['action' => 'contact_click', 'channel' => 'call'])->assertNoContent();
        $this->postJson('/api/activity/track', ['action' => 'delete_everything', 'channel' => 'whatsapp'])->assertStatus(422);
        $this->postJson('/api/activity/track', ['action' => 'contact_click', 'channel' => 'pigeon'])->assertStatus(422);

        $this->assertDatabaseHas('activity_logs', ['action' => 'contact_click', 'user_id' => null, 'subject' => 'whatsapp']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'contact_click', 'user_id' => $dropshipper->id, 'user_type' => 'dropshipper', 'subject' => 'call']);

        $line = $this->report()['contact_clicks'];
        $this->assertSame(2, $line['events']);
        $this->assertSame(1, $line['by_type']['dropshipper']['users']);
        $this->assertSame(1, $line['by_type']['guest']['events']);
    }

    public function test_logging_failure_never_breaks_the_request(): void
    {
        $dropshipper = $this->user('dropshipper');
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->withToken($this->token($dropshipper))->getJson('/api/users/details/' . $dropshipper->id)->assertOk();
        $this->postJson('/api/activity/track', ['action' => 'contact_click', 'channel' => 'whatsapp'])->assertNoContent();
        // The report skips the missing table instead of failing.
        $lines = $this->report();
        $this->assertSame(0, $lines['contact_clicks']['events']);
    }

    public function test_only_admins_can_read_the_report_and_bad_input_is_rejected(): void
    {
        $dropshipper = $this->user('dropshipper');

        $this->withToken($this->token($dropshipper))->getJson('/api/reports/activity')->assertForbidden();
        $this->withToken($this->token($dropshipper))->getJson('/api/reports/activity/orders_placed/users')->assertForbidden();
        $this->flushHeaders()->getJson('/api/reports/activity')->assertUnauthorized();

        $this->withToken($this->token($this->admin))->getJson('/api/reports/activity?period=year')->assertStatus(422);
        $this->withToken($this->token($this->admin))->getJson('/api/reports/activity/not_a_thing/users')->assertNotFound();

        $data = $this->withToken($this->token($this->admin))->getJson('/api/reports/activity?period=week')->assertOk()->json('data');
        $this->assertSame('2026-12-05T00:00:00+06:00', $data['from']);
        $this->assertSame('2026-12-08T12:00:00+06:00', $data['to']);
    }
}
