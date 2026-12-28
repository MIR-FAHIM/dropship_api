<?php

namespace Tests\Feature;

use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

class AdminTodoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-28 06:00:00', 'UTC')); // 12:00 in Dhaka
        $this->admin = $this->user('admin');
        $this->seller = $this->user('dropshipper');
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $type, array $extra = []): User
    {
        $user = User::factory()->create(array_diff_key($extra, ['awaiting_approval' => 1]) + ['user_type' => $type, 'role' => $type, 'banned' => 0]);
        if (isset($extra['awaiting_approval'])) {
            $user->forceFill(['awaiting_approval' => true])->save();
        }

        return $user;
    }

    private function tasks(?User $as = null): array
    {
        $r = $this->withToken(ApiTokenService::create($as ?? $this->admin, ['basic'], 1, 'test')['plain'])->getJson('/api/reports/today-tasks')->assertOk();

        return collect($r->json('data.tasks'))->keyBy('key')->all();
    }

    private function row(string $table, array $values, string $at = '2026-12-28 05:00:00'): int
    {
        return DB::table($table)->insertGetId($values + ['created_at' => $at, 'updated_at' => $at]);
    }

    private function order(int $status, string $at, string $number): void
    {
        $this->row('orders', ['user_id' => $this->seller->id, 'order_number' => $number, 'status' => $status, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800, 'shipping_fee' => 70, 'discount' => 0,
            'total' => 870, 'remaining_cod' => 870], $at);
    }

    public function test_an_empty_day_has_no_tasks_and_every_count_runs(): void
    {
        Exceptions::fake(); // a count that throws is reported and left out: make sure none is

        $this->assertSame([], $this->tasks());
        Exceptions::assertNothingReported();
    }

    public function test_waiting_work_is_counted_with_orders_first(): void
    {
        $this->order(1, '2026-12-28 05:00:00', 'A');
        $this->order(1, '2026-12-26 05:00:00', 'B'); // waits two days
        $this->order(6, '2026-12-28 05:00:00', 'C'); // delivered
        foreach (['open', 'in progress', 'resolved', 'closed'] as $status) {
            $this->row('support_tickets', ['user_id' => $this->seller->id, 'support_type' => 'order', 'title' => 'T', 'description' => 'D', 'status' => $status]);
        }
        foreach (['pending', 'approved', 'transferred', 'rejected'] as $status) {
            $this->row('withdraw_requests', ['user_id' => $this->seller->id, 'amount' => 100, 'status' => $status, 'payment_method' => 'bkash']);
        }
        foreach (['submitted', 'submitted', 'pending', 'approved'] as $i => $status) { // two papers of one person
            $this->row('documents_kyc', ['user_id' => $this->seller->id, 'document_name' => "d{$i}", 'type' => "t{$i}", 'status' => $status]);
        }

        $tasks = $this->tasks();

        $this->assertSame(['orders', 'withdraws', 'support_tickets', 'kyc'], array_keys($tasks));
        $this->assertSame([2, 1], [$tasks['orders']['count'], $tasks['orders']['late']]);
        $this->assertStringStartsWith('2026-12-26T05:00:00', $tasks['orders']['oldest_at']);
        $this->assertSame(2, $tasks['support_tickets']['count']);
        $this->assertSame([2, 200], [$tasks['withdraws']['count'], (int) $tasks['withdraws']['amount']]);
        $this->assertSame(1, $tasks['kyc']['count']);
    }

    public function test_product_requests_new_products_sign_ups_and_login_trouble(): void
    {
        $request = fn (string $status, string $deadline) => $this->row('partner_product_requirements', ['partner_id' => $this->seller->id, 'requester_type' => 'dropshipper',
            'product_name' => 'Lamp', 'product_image' => 'lamp.jpg', 'daily_budget_usd' => 5, 'campaign_platform' => 'facebook_instagram', 'campaign_status' => 'active', 'confirmation_deadline' => '24h',
            'deadline_at' => $deadline, 'status' => $status]);
        $request('pending', '2026-12-29 05:00:00');
        $request('checking', '2026-12-28 04:00:00'); // deadline passed
        $request('confirmed', '2026-12-28 04:00:00');
        $this->user('dropshipper', ['banned' => 1, 'awaiting_approval' => 1]);
        $this->user('dropshipper', ['banned' => 1]); // switched off by an admin, not new
        DB::table('login_errors')->insert(['user_id' => $this->seller->id, 'level' => 'warning', 'message' => 'Incorrect password', 'created_at' => '2026-12-28 05:00:00']);

        $tasks = $this->tasks();

        $this->assertSame([2, 1], [$tasks['sourcing']['count'], $tasks['sourcing']['late']]);
        $this->assertSame(1, $tasks['new_dropshippers']['count']);
        $this->assertSame([1, 0], [$tasks['login_help']['count'], $tasks['login_help']['late']]);
    }

    public function test_a_campaign_help_request_names_its_product(): void
    {
        $this->row('product_campaign_dropshippers', ['product_id' => 676, 'user_id' => $this->seller->id, 'status' => 'invited', 'answer' => 'help', 'answered_at' => '2026-12-28 05:00:00']);
        $this->assertSame([1, 676], [$this->tasks()['campaign_help']['count'], $this->tasks()['campaign_help']['product_id']]);

        $this->row('product_campaign_dropshippers', ['product_id' => 677, 'user_id' => $this->seller->id, 'status' => 'invited', 'answer' => 'help', 'answered_at' => '2026-12-28 05:00:00']);
        $this->assertNull($this->tasks()['campaign_help']['product_id']);
    }

    public function test_product_managers_do_not_get_money_lines_and_others_get_nothing(): void
    {
        $this->order(1, '2026-12-28 05:00:00', 'A');
        $this->row('withdraw_requests', ['user_id' => $this->seller->id, 'amount' => 100, 'status' => 'pending', 'payment_method' => 'bkash']);

        $this->assertSame(['orders'], array_keys($this->tasks($this->user('dropshipper', ['role' => 'product manager']))));

        $this->withToken(ApiTokenService::create($this->seller, ['basic'], 1, 'test')['plain'])->getJson('/api/reports/today-tasks')->assertForbidden();
    }
}
