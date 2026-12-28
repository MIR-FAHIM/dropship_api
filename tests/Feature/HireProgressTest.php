<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\MarketerService;
use App\Models\Notification;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\ResellerTransaction;
use App\Service\ApiTokenService;
use App\Service\AdminTodoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

// Hire Experts: every page says what happens now and who has to do it; the expert reports the end of the work.
class HireProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $shihab;
    private User $rafi;
    private User $dropshipper;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->shihab = $this->expert('Shihab Karwan', 'Pixel Tiger Agency', 'Shihab', 140, 2000);
        $this->rafi = $this->expert('Rafi Uddin', 'Blue Ocean Ads', 'Rafi', 130, 1000);
        $this->dropshipper = User::factory()->create(['name' => 'Nabila Rahman', 'user_type' => 'dropshipper', 'banned' => 0, 'business_name' => 'Nabila Fashion House', 'phone' => '01822222222', 'email' => 'nabila@shop.example']);
        $vendor = Vendor::create(['user_id' => User::factory()->create(['user_type' => 'vendor', 'banned' => 0])->id, 'shop_name' => 'Secret Supplier', 'is_active' => 1]);
        $category = Category::create(['name' => 'Gadgets', 'slug' => 'gadgets']);
        $this->product = Product::create(['name' => 'Smart Watch', 'slug' => 'smart-watch', 'vendor_id' => $vendor->id, 'category_id' => $category->id,
            'added_by' => 'admin', 'unit_price' => 500, 'admin_price' => 550, 'published' => 1, 'approved' => 1, 'current_stock' => 5, 'description' => 'Round dial.']);
    }

    private function expert(string $name, string $business, string $first, float $dollar, float $fee): User
    {
        $u = User::factory()->create(['name' => $name, 'business_name' => $business, 'user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0]);
        MarketerProfile::create(['user_id' => $u->id, 'application_status' => 'approved', 'freelance_listed' => true, 'skills' => ['ad_marketer'], 'display_name' => $first,
            'platforms' => ['facebook'], 'fee_model' => 'flat', 'fee_flat' => $fee, 'base_dollar_rate' => $dollar, 'min_daily_budget_usd' => 2])
            ->forceFill(['freelance_verified_at' => now()])->save();

        return $u;
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function send(array $details = [], array $over = [])
    {
        return $this->postJson('/api/dropshipper/freelance/hires', $over + [
            'expert_id' => MarketerProfile::where('user_id', $this->shihab->id)->value('id'), 'brief' => 'I want 20 orders a day. Call 01822222222 or Nabila Fashion House.',
            'details' => $details + ['platform' => 'facebook', 'campaign' => 'purchase', 'page_link' => 'facebook.com/nabilafashion', 'website_url' => 'https://nabila.example',
                'category' => 'fashion_beauty', 'product_id' => $this->product->id, 'video' => 'link', 'video_link' => 'https://youtu.be/abc12345678', 'daily_budget_usd' => 5, 'days' => 10,
                'experience' => 'little', 'experience_note' => 'Boosted from fb.com/nabilafashion'],
        ], $this->h($this->dropshipper));
    }

    private function assign(int $id, ?User $to)
    {
        return $this->postJson("/api/admin/freelance/hires/{$id}/assign", ['expert_id' => $to?->id], $this->h($this->admin));
    }

    private function recharge(float $amount): void
    {
        ResellerTransaction::create(['reseller_id' => $this->dropshipper->id, 'amount' => $amount, 'trx_type' => 'credit', 'type' => 'wallet_topup', 'status' => 'completed', 'source' => 'wallet', 'trx_id' => 'TOP-' . uniqid()]);
    }

    private function agree(int $id, float $total)
    {
        return $this->postJson("/api/dropshipper/freelance/hires/{$id}/money", ['total' => $total], $this->h($this->dropshipper));
    }

    private function setStatus(int $id, string $status)
    {
        return $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => $status], $this->h($this->admin));
    }

    private function spend(int $id, float $usd, ?User $by = null, array $over = [])
    {
        return $this->post("/api/marketer/freelance/hires/{$id}/spends", $over + ['usd' => $usd, 'spent_on' => now('Asia/Dhaka')->toDateString(), 'image' => UploadedFile::fake()->image('spend.png')], $this->h($by ?? $this->shihab));
    }

    private function check(int $id, int $spendId, bool $ok = true, ?User $by = null)
    {
        return $this->patchJson("/api/admin/freelance/hires/{$id}/spends/{$spendId}", ['approve' => $ok, 'reason' => $ok ? null : 'Blurry screenshot'], $this->h($by ?? $this->admin));
    }

    private function pay(int $id, float $amount, array $over = [], ?User $by = null)
    {
        return $this->postJson("/api/admin/freelance/hires/{$id}/payments", $over + ['marketer_id' => $this->shihab->id, 'direction' => 'out', 'amount' => $amount, 'method' => 'bkash', 'trx_id' => 'T' . uniqid()], $this->h($by ?? $this->admin));
    }

    private function accepted(): int
    {
        $id = $this->send()->assertCreated()->json('data.id');
        $this->assign($id, $this->shihab)->assertOk();
        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->shihab))->assertOk();

        return $id;
    }

    /** $50 at 150 (marketer 140) = 7500 + service charge 2100 (marketer 2000) = 9600. */
    private function running(): int
    {
        $this->recharge(10000);
        $id = $this->accepted();
        $this->agree($id, 9600)->assertOk();
        $this->setStatus($id, 'active')->assertOk();

        return $id;
    }

    /** key and who of "next" on the dropshipper's, the expert's and the admin's page; null when the expert has no such job. */
    private function next(int $id, ?User $expert = null): array
    {
        $pages = ['dropshipper' => ['/api/dropshipper/freelance/hires', $this->dropshipper], 'expert' => ['/api/marketer/freelance/hires', $expert ?? $this->shihab], 'admin' => ['/api/admin/freelance/hires', $this->admin]];
        $out = [];
        foreach ($pages as $viewer => [$url, $user]) {
            $next = $this->getJson("{$url}/{$id}", $this->h($user))->json('data.next');
            $row = collect($this->getJson("{$url}?status=all", $this->h($user))->assertOk()->json('data.hires.data'))->firstWhere('id', $id);
            $this->assertEquals($next, $row['next'] ?? null, "The {$viewer}'s list and page say the same");
            $this->assertArrayNotHasKey('spends', $row ?? []);
            $out[] = $next ? "{$next['key']}:{$next['who']}" : null;
        }

        return $out;
    }

    private function done(int $id, string $note = '', ?User $by = null)
    {
        return $this->postJson("/api/marketer/freelance/hires/{$id}/done", ['note' => $note], $this->h($by ?? $this->shihab));
    }

    private function counts(User $admin, string $status = 'needs_you'): array
    {
        $d = $this->getJson("/api/admin/freelance/hires?status={$status}", $this->h($admin))->assertOk()->json('data');

        return [count($d['hires']['data']), $d['counts']['needs_you']];
    }

    public function test_everyone_sees_whose_turn_it_is_from_request_to_payment(): void
    {
        $this->recharge(20000);
        $id = $this->send()->assertCreated()->assertJsonPath('data.next.key', 'assign')->json('data.id');
        $this->assertSame(['assign:admin', null, 'assign:admin'], $this->next($id));
        $this->assertSame([1, 1], $this->counts($this->admin));

        $this->assign($id, $this->shihab)->assertOk();
        $this->assertSame(['answer:expert', 'answer:expert', 'answer:expert'], $this->next($id));
        $this->assertSame([0, 0], $this->counts($this->admin));
        $this->assertSame([1, 0], $this->counts($this->admin, 'others'));

        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->shihab))->assertOk();
        $this->assertSame(['agree_total:dropshipper', 'agree_total:dropshipper', 'agree_total:dropshipper'], $this->next($id));
        $this->agree($id, 9600)->assertOk()->assertJsonPath('data.next.steps', ['request', 'expert', 'money', 'work', 'finish']);
        $this->assertSame(['start:admin', 'start:admin', 'start:admin'], $this->next($id));
        $this->setStatus($id, 'active')->assertOk();
        $this->assertSame(['work:expert', 'work:expert', 'work:expert'], $this->next($id));

        $spendId = $this->spend($id, 30)->json('data.money.spends.0.id');
        $this->assertSame(['work:expert', 'work:expert', 'check_spend:admin'], $this->next($id));
        $this->check($id, $spendId)->assertOk();
        $this->assertSame(['work:expert', 'work:expert', 'work:expert'], $this->next($id));

        $this->done($id)->assertOk();
        $this->assertSame(['finish:admin', 'finish:admin', 'finish:admin'], $this->next($id));
        $this->setStatus($id, 'completed')->assertOk();
        $this->assertSame(['rate:dropshipper', 'pay:admin', 'pay:admin'], $this->next($id));
        $this->assertEquals(6200, $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->json('data.next.amount')); // 30 × 140 + 2000
        $this->assertNull($this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->json('data.next.amount'));
        $this->assertSame([1, 1], $this->counts($this->admin));

        $this->pay($id, 6200)->assertCreated();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/review", ['rating' => 5], $this->h($this->dropshipper))->assertOk();
        $this->assertSame(['done:', 'done:', 'done:'], $this->next($id));
        $this->assertSame([0, 0], $this->counts($this->admin));
        $this->assertSame([1, 0], $this->counts($this->admin, 'closed'));
    }

    public function test_the_expert_reports_the_end_and_the_admin_can_send_it_back(): void
    {
        $this->recharge(20000);
        $id = $this->accepted();
        $this->done($id)->assertUnprocessable(); // not started
        $this->agree($id, 9600)->assertOk();
        $this->setStatus($id, 'active')->assertOk();
        $this->done($id)->assertUnprocessable()->assertJsonPath('message', 'Add your ad spend with a screenshot first.');
        $this->check($id, $this->spend($id, 20)->json('data.money.spends.0.id'))->assertOk();
        $this->done($id, '', $this->rafi)->assertUnprocessable(); // someone else's job
        $this->postJson("/api/admin/freelance/hires/{$id}/not-done", ['reason' => 'Report?'], $this->h($this->admin))->assertUnprocessable(); // not reported yet

        $d = $this->done($id, 'All five ads ran, 41 orders.')->assertOk()->json('data');
        $this->assertSame('All five ads ran, 41 orders.', end($d['updates'])['body']);
        $this->done($id)->assertUnprocessable();
        $this->assertTrue(Notification::where('send_to', $this->dropshipper->id)->where('title', 'The work is finished')->exists());

        foreach ([[$this->dropshipper, '/app/my-hires'], [$this->shihab, '/marketer-panel/freelance'], [$this->admin, '/admin-panel/freelance']] as [$user, $page]) {
            $this->assertSame(["{$page}?open={$id}"], Notification::where('send_to', $user->id)->pluck('link')->unique()->values()->all());
        }

        $this->postJson("/api/admin/freelance/hires/{$id}/not-done", ['reason' => ' '], $this->h($this->admin))->assertUnprocessable();
        $this->postJson("/api/admin/freelance/hires/{$id}/not-done", ['reason' => 'Send the last report.'], $this->h($this->admin))->assertOk()->assertJsonPath('data.next.key', 'work');
        $this->assertStringContainsString('Send the last report.', $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->getContent());
        $forDropshipper = $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->getContent();
        $this->assertStringNotContainsString('Send the last report.', $forDropshipper);
        $this->assertStringNotContainsString('41 orders', $forDropshipper);

        // A job that goes to someone else starts again.
        $this->done($id)->assertOk();
        $this->assign($id, null)->assertOk();
        $this->assertNull(FreelanceHire::find($id)->work_done_at);
    }

    public function test_the_dropshipper_is_not_told_that_an_expert_said_no(): void
    {
        $id = $this->send()->json('data.id');
        $this->assign($id, $this->shihab)->assertOk();
        $this->postJson("/api/marketer/freelance/hires/{$id}/decline", ['reason' => 'No time'], $this->h($this->shihab))->assertOk();
        $this->assertSame(['assign:admin', null, 'expert_declined:admin'], $this->next($id));

        $this->assign($id, $this->rafi)->assertOk(); // another price
        $this->assertSame(['price:dropshipper', null, 'price:dropshipper'], $this->next($id, $this->rafi));
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/price", ['agree' => false], $this->h($this->dropshipper))->assertOk();
        $this->assertSame(['assign:admin', null, 'price_refused:admin'], $this->next($id, $this->rafi));
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", [], $this->h($this->dropshipper))->assertOk();
        $this->assertSame(['cancelled:', null, 'cancelled:'], $this->next($id));
    }

    public function test_a_changed_total_shows_to_the_dropshipper_while_the_admin_still_has_spend_to_check(): void
    {
        $id = $this->running();
        $this->spend($id, 10)->assertCreated();
        $hire = FreelanceHire::find($id);
        $hire->update(['details' => ['days' => 12] + $hire->details]);
        $this->assertSame(['agree_total:dropshipper', 'agree_total:dropshipper', 'check_spend:admin'], $this->next($id));
    }

    public function test_used_budget_silence_and_a_stop_request(): void
    {
        $id = $this->running();
        FreelanceHire::whereKey($id)->update(['accepted_at' => now()->subDays(4)]);
        $this->assertSame(['quiet:admin', 'quiet:expert', 'quiet:admin'], $this->next($id));
        $this->postJson("/api/marketer/freelance/hires/{$id}/updates", ['body' => 'Day 4: 12 orders'], $this->h($this->shihab))->assertCreated();
        $this->assertSame(['work:expert', 'work:expert', 'work:expert'], $this->next($id));

        $this->check($id, $this->spend($id, 49.5)->json('data.money.spends.0.id'))->assertOk();
        $this->assertSame(['finish:admin', 'budget_used:expert', 'budget_used:admin'], $this->next($id));

        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", ['reason' => 'Out of stock'], $this->h($this->dropshipper))->assertOk();
        $this->assertSame(['stop:admin', 'stop:expert', 'stop:admin'], $this->next($id));
        $this->done($id)->assertUnprocessable();
    }

    public function test_money_steps_are_only_for_accounts_admins(): void
    {
        $id = $this->running();
        $this->check($id, $this->spend($id, 20)->json('data.money.spends.0.id'))->assertOk();
        $this->done($id)->assertOk();
        $manager = User::factory()->create(['user_type' => 'product manager', 'role' => 'product manager', 'banned' => 0]);
        $this->assertFalse($this->getJson("/api/admin/freelance/hires/{$id}", $this->h($manager))->assertOk()->json('data.next.can'));
        $this->assertSame([0, 0], $this->counts($manager));
        $this->assertSame([1, 1], $this->counts($this->admin));

        $keys = fn (bool $accounts) => array_column(app(AdminTodoService::class)->list($accounts)['tasks'], 'key');
        $this->assertContains('hire_next', $keys(true));
        $this->assertNotContains('hire_next', $keys(false));
        $this->setStatus($id, 'completed')->assertOk();
        $this->assertContains('hire_money', $keys(true)); // the marketer waits for the payment
        $this->assertNotContains('hire_next', $keys(true));
    }

    public function test_where_to_pay_the_marketer_is_only_for_accounts_admins(): void
    {
        $id = $this->running();
        $manager = User::factory()->create(['user_type' => 'product manager', 'role' => 'product manager', 'banned' => 0]);
        $mine = fn () => $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertOk()->json('data.money.has_pay_account');
        $this->assertFalse($mine());
        $this->postJson('/api/marketer/payment-accounts', ['method' => 'bkash', 'account_no' => '01700000009'], $this->h($this->shihab))->assertCreated();
        $this->assertTrue($mine());

        $payTo = fn (User $u) => $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($u))->assertOk()->json('data.money.accounts.0.pay_to');
        $this->assertSame('01700000009', $payTo($this->admin)[0]['account_no']);
        $this->assertSame([], $payTo($manager));
        $this->assertStringNotContainsString('01700000009', $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->getContent());
    }

    public function test_a_service_job_has_no_money_step_and_ad_services_lead_to_the_ad_expert(): void
    {
        $service = fn (User $u, string $skill) => MarketerService::create(['user_id' => $u->id, 'skill' => $skill, 'title' => "{$skill} work", 'short_description' => 'Short', 'description' => 'Long text',
            'cover_image' => 'c.png', 'images_status' => 'approved', 'status' => 'active'])->id;
        [$ads, $design] = [$service($this->shihab, 'ad_marketer'), $service($this->shihab, 'graphic_designer')];
        $plain = $this->expert('Tania Akter', 'Leaf Media', 'Tania', 130, 1000);
        MarketerProfile::where('user_id', $plain->id)->update(['base_dollar_rate' => null]); // not finished as an ad expert
        $other = $service($plain, 'ad_marketer');
        $rows = collect($this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->assertOk()->json('data.services'))->pluck('expert_id', 'id');
        $this->assertSame([MarketerProfile::where('user_id', $this->shihab->id)->value('id'), null, null], [$rows[$ads], $rows[$design], $rows[$other]]);

        $id = $this->postJson('/api/dropshipper/freelance/hires', ['service_id' => $design, 'brief' => 'Five banners'], $this->h($this->dropshipper))->assertCreated()
            ->assertJsonPath('data.next.steps', ['request', 'expert', 'work', 'finish'])->json('data.id');
        $this->assign($id, $this->shihab)->assertOk();
        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->shihab))->assertOk();
        $this->assertSame(['start:admin', 'start:admin', 'start:admin'], $this->next($id));
        $this->setStatus($id, 'active')->assertOk();
        $this->done($id)->assertOk();
        $this->setStatus($id, 'completed')->assertOk();
        $this->assertSame(['rate:dropshipper', 'done:', 'done:'], $this->next($id));
    }
}
