<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\Notification;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\FreelanceHirePayment;
use App\Models\FreelanceHireSpend;
use App\Models\ResellerTransaction;
use App\Models\WithdrawRequest;
use App\Service\ApiTokenService;
use App\Service\CashflowReportService;
use App\Service\HireMoney;
use App\Service\OrderAccountingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

// Hire Experts phase 3: agree and lock, ad spend with screenshots, pay the marketer, settle at the end or when stopped midway.
class HireMoneyTest extends TestCase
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
        $this->shihab = $this->expert('Shihab Karwan', 'Pixel Tiger Agency', 'Shihab', 140, 2100);
        $this->rafi = $this->expert('Rafi Uddin', 'Blue Ocean Ads', 'Rafi', 130, 1050);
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

    private function told(User $u, string $title): bool
    {
        return Notification::where('send_to', $u->id)->where('title', $title)->exists();
    }

    private function recharge(float $amount): void
    {
        ResellerTransaction::create(['reseller_id' => $this->dropshipper->id, 'amount' => $amount, 'trx_type' => 'credit', 'type' => 'wallet_topup', 'status' => 'completed', 'source' => 'wallet', 'trx_id' => 'TOP-' . uniqid()]);
    }

    private function wallet(): array
    {
        return app(OrderAccountingService::class)->calculateUserBalances($this->dropshipper->id);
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

    public function test_the_dropshipper_agrees_and_the_money_is_locked(): void
    {
        $id = $this->accepted();
        $this->assertTrue($this->told($this->dropshipper, 'Your expert is ready'));
        $this->setStatus($id, 'active')->assertUnprocessable();
        $this->agree($id, 9600)->assertUnprocessable()->assertJsonPath('message', 'Your available balance is ৳0.00. Recharge ৳9,600.00 more first.');

        $this->recharge(10000);
        $this->agree($id, 9000)->assertUnprocessable(); // not the total they saw
        $money = $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->assertOk()->json('data.money');
        $this->assertEquals([7500, 2100, 9600, 0], [$money['to_agree']['ads'], $money['to_agree']['fee'], $money['to_agree']['total'], $money['short_by']]);
        $d = $this->agree($id, 9600)->assertOk()->json('data.money');
        $this->assertEquals([null, 7500, 2100], [$d['to_agree'], $d['locked_ads'], $d['locked_fee']]);
        $this->agree($id, 9600)->assertUnprocessable();
        $this->assertEquals([10000, 9600, 400], [$this->wallet()['net_balance'], $this->wallet()['hire_locked'], $this->wallet()['available_balance']]);
        $this->setStatus($id, 'active')->assertOk();

        // Lists show it, and an approved withdrawal can not take the locked money.
        $row = collect($this->getJson('/api/users/dropshippers', $this->h($this->admin))->assertOk()->json('data.data'))->firstWhere('id', $this->dropshipper->id);
        $this->assertEquals([9600, 400], [$row['balance']['hire_locked'], $row['balance']['available_balance']]);
        $w = WithdrawRequest::create(['user_id' => $this->dropshipper->id, 'amount' => 500, 'status' => 'approved', 'type' => 'withdraw', 'payment_method' => 'bkash']);
        try {
            app(OrderAccountingService::class)->transferWithdrawal($w, "REF1");
            $this->fail('Locked money was withdrawn');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('400', $e->getMessage());
        }
    }

    public function test_only_the_right_people_touch_the_money(): void
    {
        $id = $this->accepted();
        $this->recharge(20000);
        $other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/money", ['total' => 9600], $this->h($other))->assertUnprocessable();
        $this->agree($id, 9600)->assertOk();
        $this->spend($id, 5, $this->rafi)->assertNotFound();
        $spendId = $this->spend($id, 5)->assertCreated()->json('data.money.spends.0.id');
        $pm = User::factory()->create(['user_type' => 'product manager', 'role' => 'product manager', 'banned' => 0]);
        $this->check($id, $spendId, true, $pm)->assertForbidden();
        $this->pay($id, 100, [], $pm)->assertForbidden();
        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'declined'], $this->h($pm))->assertForbidden();
        $this->check($id, $spendId, true, $this->shihab)->assertForbidden();

        // The marketer never sees the final price; the dropshipper never sees the marketer's price or screenshot.
        $mine = $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertOk();
        $this->assertStringNotContainsString('9600', $mine->getContent());
        $this->assertStringNotContainsString('"charge"', $mine->getContent());
        $theirs = $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->assertOk()->getContent();
        foreach (['hire-spends', 'base_rate', '"cost"', 'accounts', 'Pixel Tiger'] as $secret) {
            $this->assertStringNotContainsString($secret, $theirs);
        }
    }

    public function test_spend_needs_a_lock_a_screenshot_and_room_in_the_budget(): void
    {
        $id = $this->accepted();
        $this->spend($id, 5)->assertUnprocessable();
        $this->assertSame([], Storage::disk('public')->allFiles('hire-spends'));
        $this->recharge(10000);
        $this->agree($id, 9600)->assertOk();
        $this->spend($id, 5, null, ['image' => null])->assertUnprocessable();
        $this->spend($id, 5, null, ['spent_on' => now('Asia/Dhaka')->addDay()->toDateString()])->assertUnprocessable();
        $first = $this->spend($id, 30)->assertCreated()->json('data.money');
        $this->assertEquals([20, 4200], [$first['left_usd'], $first['spends'][0]['cost']]); // at the marketer's 140
        $this->spend($id, 20.01)->assertUnprocessable()->assertJsonValidationErrors('usd');
        $spendId = $first['spends'][0]['id'];
        $this->patchJson("/api/admin/freelance/hires/{$id}/spends/{$spendId}", ['approve' => false], $this->h($this->admin))->assertUnprocessable();
        $this->check($id, $spendId, false)->assertOk();
        $this->assertTrue($this->told($this->shihab, 'Ad spend not accepted'));
        $second = $this->spend($id, 50)->assertCreated()->json('data.money.spends.0.id');
        $this->check($id, $spendId)->assertUnprocessable(); // its room is used now
        $this->check($id, $second)->assertOk();
        $this->deleteJson("/api/marketer/freelance/hires/{$id}/spends/{$second}", [], $this->h($this->shihab))->assertUnprocessable();
        $this->assertEquals([10000, 400], [$this->wallet()['net_balance'], $this->wallet()['available_balance']]); // nothing leaves before the end
    }

    public function test_completed_takes_real_ad_cost_and_the_service_charge(): void
    {
        $id = $this->running();
        $this->setStatus($id, 'completed')->assertUnprocessable(); // no ad spend at all
        $spendId = $this->spend($id, 40)->json('data.money.spends.0.id');
        $this->setStatus($id, 'completed')->assertUnprocessable(); // spend not checked yet
        $this->check($id, $spendId)->assertOk();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/complete", [], $this->h($this->dropshipper))->assertUnprocessable();
        $d = $this->setStatus($id, 'completed')->assertOk()->json('data.money');

        // 40 × 150 + 2100; the marketer gets 40 × 140, the charge is ResellerBrain's
        $this->assertEquals([6000, 2100, 1500, 2500], [$d['charged_ads'], $d['charged_fee'], $d['unlocked'], $d['income']]);
        $this->assertEquals([5600, 5600], [$d['accounts'][0]['earned'], $d['accounts'][0]['due']]);
        $this->assertEquals([1900, 0, 1900], [$this->wallet()['net_balance'], $this->wallet()['hire_locked'], $this->wallet()['available_balance']]);
        $this->assertSame(['hire_ads', 'hire_fee'], ResellerTransaction::where('trx_type', 'debit')->orderBy('id')->pluck('type')->all());
        $this->setStatus($id, 'active')->assertUnprocessable();
        $this->setStatus($id, 'declined')->assertUnprocessable();
        $this->assertSame(2, ResellerTransaction::where('trx_type', 'debit')->count());

        $this->pay($id, 5601)->assertUnprocessable();
        $this->pay($id, 5600)->assertCreated()->assertJsonPath('data.money.accounts.0.due', 0);
        $this->pay($id, 1)->assertUnprocessable();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/review", ['rating' => 5], $this->h($this->dropshipper))->assertOk();
    }

    public function test_stopped_midway_takes_only_the_ad_cost_and_shows_what_the_marketer_gives_back(): void
    {
        $id = $this->running();
        $this->pay($id, 7001)->assertUnprocessable(); // 50 × 140 is the whole job
        $this->pay($id, 5000)->assertCreated();       // paid before the work
        $spendId = $this->spend($id, 10)->json('data.money.spends.0.id');

        // The dropshipper asks; the money moves only after the admin checked the last spend.
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", ['reason' => 'Out of stock'], $this->h($this->dropshipper))->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertTrue($this->told($this->shihab, 'Stop the ads'));
        $this->assertSame(1, $this->getJson('/api/admin/freelance/hires?status=money', $this->h($this->admin))->assertOk()->json('data.counts.money'));
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", ['reason' => 'Again'], $this->h($this->dropshipper))->assertUnprocessable();
        $stop = fn () => $this->postJson("/api/admin/freelance/hires/{$id}/cancel", ['reason' => 'Out of stock'], $this->h($this->admin));
        $stop()->assertUnprocessable();
        $this->check($id, $spendId)->assertOk();
        $d = $stop()->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancelled_by', 'dropshipper')->json('data.money');

        $this->assertEquals([1500, 0, 8100, 100], [$d['charged_ads'], $d['charged_fee'], $d['unlocked'], $d['income']]);
        $this->assertEquals([1400, 5000, -3600], [$d['accounts'][0]['earned'], $d['accounts'][0]['paid'], $d['accounts'][0]['due']]);
        $this->assertEquals([8500, 8500], [$this->wallet()['net_balance'], $this->wallet()['available_balance']]);
        $this->assertEquals(['due' => 0, 'back' => 3600, 'ahead' => 0], app(HireMoney::class)->position());

        $this->pay($id, 5001, ['direction' => 'back'])->assertUnprocessable();
        $this->pay($id, 3600, ['direction' => 'back'])->assertCreated()->assertJsonPath('data.money.accounts.0.due', 0);
        $this->assertStringNotContainsString('Out of stock', Notification::where('send_to', $this->shihab->id)->get()->toJson());
    }

    public function test_cancel_before_any_spend_frees_everything(): void
    {
        $this->recharge(10000);
        $id = $this->accepted();
        $this->agree($id, 9600)->assertOk();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", [], $this->h($this->dropshipper))->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertEquals([10000, 10000], [$this->wallet()['net_balance'], $this->wallet()['available_balance']]);
        $this->assertSame(0, ResellerTransaction::where('trx_type', 'debit')->count());
        $this->spend($id, 5)->assertUnprocessable();
    }

    public function test_a_changed_budget_needs_a_new_yes(): void
    {
        $id = $this->running();
        $this->recharge(5000);
        $details = $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->json('data.details');
        $this->putJson("/api/admin/freelance/hires/{$id}/form", ['brief' => 'Same work', 'details' => ['days' => 14] + $details], $this->h($this->admin))->assertOk()->assertJsonPath('data.money.agreed', false);
        $this->spend($id, 51)->assertUnprocessable();                    // the old agreement still counts
        $this->agree($id, 9600)->assertUnprocessable();
        $this->agree($id, 12600)->assertOk();                            // 70 × 150 + 2100
        $this->assertEquals([15000, 2400], [$this->wallet()['net_balance'], $this->wallet()['available_balance']]);
        $this->spend($id, 51)->assertCreated();
    }

    public function test_another_marketer_takes_over(): void
    {
        $id = $this->running();
        $spendId = $this->spend($id, 10)->json('data.money.spends.0.id');
        $this->check($id, $spendId)->assertOk();
        $this->postJson("/api/marketer/freelance/hires/{$id}/decline", ['reason' => 'Ill'], $this->h($this->shihab))->assertOk();
        $this->assign($id, $this->rafi)->assertOk()->assertJsonPath('data.assign_status', 'price');
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/price", ['agree' => true], $this->h($this->dropshipper))->assertOk();
        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->rafi))->assertOk();
        $this->spend($id, 5, $this->rafi)->assertUnprocessable(); // not locked at this price yet
        $this->setStatus($id, 'completed')->assertUnprocessable();
        $total = $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->json('data.money.to_agree');
        $this->assertEquals([1500 + 40 * 140, 1050], [$total['ads'], $total['fee']]); // old spend at 150, the rest at 140
        $this->agree($id, $total['total'])->assertOk();
        $this->setStatus($id, 'active')->assertOk();
        $second = $this->spend($id, 40, $this->rafi)->assertCreated()->json('data.money.spends');
        $this->assertCount(1, $second); // not the first marketer's spend
        $this->check($id, $second[0]['id'])->assertOk();
        $d = $this->setStatus($id, 'completed')->assertOk()->json('data.money');
        $this->assertEquals([7100, 1050], [$d['charged_ads'], $d['charged_fee']]);
        $by = collect($d['accounts'])->keyBy('marketer_id');
        $this->assertEquals([1400, 40 * 130], [$by[$this->shihab->id]['earned'], $by[$this->rafi->id]['earned']]);
        $this->assertEquals(7100 + 1050 - 1400 - 5200, $d['income']);
    }

    public function test_payments_reach_the_cashflow_report_and_a_wrong_one_can_be_removed(): void
    {
        $id = $this->running();
        $this->pay($id, 3000, ['trx_id' => 'ABC1'])->assertCreated();
        $this->pay($id, 10, ['trx_id' => 'ABC1'])->assertUnprocessable()->assertJsonValidationErrors('trx_id');
        $this->pay($id, 10, ['trx_id' => null])->assertUnprocessable();
        $wrong = $this->pay($id, 700, ['method' => 'cash', 'trx_id' => null])->assertCreated()->json('data.money.payments.0.id');
        $this->pay($id, 500, ['direction' => 'back'])->assertCreated();
        $this->deleteJson("/api/admin/freelance/hires/{$id}/payments/{$wrong}", [], $this->h($this->admin))->assertOk()->assertJsonPath('data.money.accounts.0.paid', 2500);
        $this->deleteJson("/api/admin/freelance/hires/{$id}/payments/{$wrong}", [], $this->h($this->admin))->assertUnprocessable();
        $this->assertSame(3, FreelanceHirePayment::count());

        $today = now('Asia/Dhaka')->toDateString();
        $report = $this->getJson("/api/reports/cashflow-dashboard?date_from={$today}&date_to={$today}", $this->h($this->admin))->assertOk();
        $rows = collect($report->json('data.transactions') ?? $report->json('data.entries') ?? [])->where('category', 'hire_payment');
        $this->assertEqualsCanonicalizing([3000, 500], $rows->pluck('amount')->all());
        $this->assertStringContainsString('hire_paid_ahead', $report->getContent());
        $this->assertEquals(2500, app(HireMoney::class)->position()['ahead']);
    }
}
