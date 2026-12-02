<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LoginSuccessLog;
use App\Models\NursingCase;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Service\ApiTokenService;
use App\Service\NursingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Inactive dropshipper → lead → Take Care → nursing stages. */
class NursingFunnelTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1 => 'Pending', 6 => 'Delivered', 9 => 'Completed'] as $id => $name) {
            OrderStatus::updateOrCreate(['id' => $id], ['name' => $name, 'type' => $id === 9 ? 'completed' : ($id === 6 ? 'delivered' : 'order'), 'is_active' => true]);
        }
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain']];
    }

    private function dropshipper(int $daysAgo, string $phone): User
    {
        $u = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'phone' => $phone]);
        $u->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $u->fresh();
    }

    private function order(User $u, int $status, int $daysAgo = 0): Order
    {
        $o = Order::create(['user_id' => $u->id, 'order_number' => 'ORD-N-' . (++$this->seq), 'status' => $status, 'payment_status' => 'unpaid',
            'customer_name' => 'C', 'customer_phone' => '017', 'shipping_address' => 'D', 'subtotal' => 800, 'reseller_price' => 800,
            'reseller_profit' => 200, 'shipping_fee' => 130, 'discount' => 0, 'total' => 930, 'remaining_cod' => 930]);
        $o->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();

        return $o;
    }

    private function answers(array $over = []): array
    {
        return $over + [
            'has_facebook_page' => false, 'facebook_page_count' => null, 'whatsapp_business' => false, 'instagram' => false, 'linkedin' => false,
            'understands_dropshipping' => true, 'sold_on_facebook' => false, 'has_ecommerce' => false, 'sales_experience' => false,
            'uses_ai' => false, 'can_talk_to_customers' => true, 'tried_reseller_platform' => false, 'age_range' => '25_34',
            'gender' => 'male', 'sales_rating' => 1, 'time_available' => '1_2h',
        ];
    }

    public function test_inactive_dropshippers_become_leads_and_reactivate_on_a_new_order(): void
    {
        $never = $this->dropshipper(10, '01711000001');      // registered 10 days ago, no orders
        $fresh = $this->dropshipper(3, '01711000002');       // too new
        $quiet = $this->dropshipper(90, '01711000003');      // last order 40 days ago, no login
        $this->order($quiet, 9, 40);
        $active = $this->dropshipper(90, '01711000004');     // old order but logged in recently
        $this->order($active, 9, 40);
        LoginSuccessLog::create(['user_id' => $active->id, 'user_type' => 'dropshipper', 'created_at' => now()->subDays(2)]);

        $stats = app(NursingService::class)->syncInactiveLeads();
        $this->assertSame(2, $stats['created']);
        $this->assertSame('never_started', Lead::where('user_id', $never->id)->value('inactive_reason'));
        $this->assertSame('went_quiet', Lead::where('user_id', $quiet->id)->value('inactive_reason'));
        $this->assertNull(Lead::where('user_id', $fresh->id)->first());
        $this->assertNull(Lead::where('user_id', $active->id)->first());
        $this->assertSame('auto_inactive', Lead::where('user_id', $never->id)->value('source'));

        // Running again doesn't duplicate.
        $this->assertSame(0, app(NursingService::class)->syncInactiveLeads()['created']);

        // They order again: the lead closes as reactivated.
        $this->order($never, 1);
        $this->assertSame(1, app(NursingService::class)->syncInactiveLeads()['reactivated']);
        $this->assertSame('reactivated', Lead::where('user_id', $never->id)->value('status'));

        // "Not interested" recently: not reopened.
        Lead::where('user_id', $quiet->id)->update(['status' => 'cancelled', 'followup_tag' => 'not_interested']);
        app(NursingService::class)->syncInactiveLeads();
        $this->assertSame('cancelled', Lead::where('user_id', $quiet->id)->value('status'));

        $this->artisan('leads:sync-inactive')->expectsOutputToContain('Inactive leads:')->assertExitCode(0);
    }

    public function test_score_is_out_of_ten_and_ignores_age_and_gender(): void
    {
        $max = NursingService::score($this->answers([
            'has_facebook_page' => true, 'facebook_page_count' => 3, 'whatsapp_business' => true, 'instagram' => true, 'linkedin' => true,
            'sold_on_facebook' => true, 'has_ecommerce' => true, 'sales_experience' => true, 'uses_ai' => true, 'tried_reseller_platform' => true,
            'sales_rating' => 5, 'time_available' => 'full_time',
        ]));
        $this->assertEquals(10.0, $max['score']);
        $this->assertSame('ready', $max['band']);

        $low = NursingService::score($this->answers(['can_talk_to_customers' => false, 'understands_dropshipping' => false, 'time_available' => 'lt_1h']));
        $this->assertEquals(0.0, $low['score']);
        $this->assertSame('beginner', $low['band']);
        $this->assertSame(['cannot_talk_to_customers', 'little_time'], $low['flags']);

        $a = NursingService::score($this->answers(['gender' => 'female', 'age_range' => '45_plus']));
        $b = NursingService::score($this->answers(['gender' => 'male', 'age_range' => '18_24']));
        $this->assertEquals($a['score'], $b['score']);
    }

    public function test_take_care_tag_then_form_tasks_review_and_automatic_order_stages(): void
    {
        $user = $this->dropshipper(10, '01711000009');
        app(NursingService::class)->syncInactiveLeads();
        $lead = Lead::where('user_id', $user->id)->firstOrFail();

        // Admin tags "Take Care".
        $this->postJson("/api/leads/{$lead->id}/take-care", ['note' => 'Agreed on the phone'], $this->h($this->admin))->assertCreated();
        $this->assertSame('converted', $lead->fresh()->status);
        $case = NursingCase::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('setup', $case->stage);
        $this->assertSame('admin_tag', $case->entered_via);

        // Dropshipper fills the form in their panel: no page, no WhatsApp Business.
        $this->postJson('/api/me/take-care/form', $this->answers(), $this->h($user))->assertOk()
            ->assertJsonMissingPath('data.case.score');
        $case->refresh();
        $this->assertEquals(3.0, $case->score); // 1.5 can talk + 1 understands dropshipping + 0.5 time (1-2h)
        $this->assertArrayHasKey('create_facebook_page', $case->tasks);
        $this->assertArrayHasKey('install_whatsapp_business', $case->tasks);
        $this->assertSame('setup', $case->stage);

        // Tasks: page link (bad, then good) and WhatsApp Business.
        $this->postJson('/api/me/take-care/tasks', ['facebook_page_links' => ['not a link']], $this->h($user))->assertStatus(422);
        $this->postJson('/api/me/take-care/tasks', ['facebook_page_links' => ['facebook.com/fahimshop'], 'whatsapp_business_done' => true], $this->h($user))->assertOk();
        $case->refresh();
        $this->assertSame('review', $case->stage); // all tasks done
        $this->assertSame(['https://facebook.com/fahimshop'], $case->facebook_page_links);

        // Admin approves; first order and professional are automatic only.
        $this->postJson("/api/nursing/{$case->id}/stage", ['stage' => 'first_order'], $this->h($this->admin))->assertStatus(422);
        $this->postJson("/api/nursing/{$case->id}/stage", ['stage' => 'initial_working'], $this->h($this->admin))->assertOk();
        $this->postJson("/api/nursing/{$case->id}/stage", ['stage' => 'paused'], $this->h($this->admin))->assertStatus(422); // reason needed

        // First delivered order.
        $order = $this->order($user, 1);
        $order->update(['status' => 6]);
        $this->assertSame('first_order', $case->fresh()->stage);

        // 5 completed orders.
        for ($i = 0; $i < 5; $i++) {
            $this->order($user, 1)->update(['status' => 9]);
        }
        $this->assertSame('professional', $case->fresh()->stage);
        $this->assertNotNull($case->fresh()->professional_at);

        // Board, detail and funnel.
        $board = $this->getJson('/api/nursing', $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(1, $board['counts']['professional']);
        $detail = $this->getJson("/api/nursing/{$case->id}", $this->h($this->admin))->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(5, count($detail['events']));
        $this->getJson('/api/nursing/funnel', $this->h($this->admin))->assertOk()->assertJsonPath('data.reached_professional', 1);

        // Dropshippers can't use the admin side.
        $this->getJson('/api/nursing', $this->h($user))->assertStatus(403);
    }

    public function test_self_form_joins_nursing_without_admin_and_lead_is_converted(): void
    {
        $user = $this->dropshipper(10, '01711000010');
        app(NursingService::class)->syncInactiveLeads();

        $this->getJson('/api/me/take-care', $this->h($user))->assertOk()->assertJsonPath('data.case', null);
        $this->postJson('/api/me/take-care/form', $this->answers(['has_facebook_page' => true, 'facebook_page_count' => 2,
            'facebook_page_links' => ['https://facebook.com/a'], 'whatsapp_business' => true]), $this->h($user))->assertOk();

        $case = NursingCase::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('self_form', $case->entered_via);
        $this->assertSame('review', $case->stage); // page link given + WhatsApp Business: nothing left to do
        $this->assertSame('converted', Lead::where('user_id', $user->id)->value('status'));

        // Admin can't tag a lead without an account.
        $noAccount = Lead::create(['name' => 'X', 'phone' => '01999999999', 'phone_normalized' => '1999999999', 'role' => 'dropshipper', 'status' => 'new', 'source' => 'manual']);
        $this->postJson("/api/leads/{$noAccount->id}/take-care", [], $this->h($this->admin))->assertStatus(422);
    }
}
