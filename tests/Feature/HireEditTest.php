<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\Notification;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WalletTopup;
use App\Models\AppSetting;
use App\Models\MarketerService;
use App\Models\ResellerTransaction;
use App\Service\ApiTokenService;
use App\Service\ExpertPricing;
use App\Service\OrderAccountingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

// Admin edits a hire request: adds the ad budget to an old one, sets the dollar rate of the job, and the dropshipper agrees before money is locked.
class HireEditTest extends TestCase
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
        AppSetting::setValue(ExpertPricing::DOLLAR_KEY, '5'); // so the normal rate is 150
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->shihab = $this->expert('Shihab Karwan', 'Pixel Tiger Agency', 'Shihab', 145, 16);
        $this->rafi = $this->expert('Rafi Uddin', 'Blue Ocean Ads', 'Rafi', 160, 16);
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

    /** Like the real request 2: sent for an ad service before the big form and the prices existed. */
    private function oldRequest(): int
    {
        $service = MarketerService::create(['user_id' => $this->shihab->id, 'skill' => 'ad_marketer', 'title' => 'Ads expert', 'short_description' => 'Ads', 'description' => 'Ads',
            'cover_image' => 'c.png', 'images_status' => 'approved', 'status' => 'active']);

        return FreelanceHire::create(['dropshipper_id' => $this->dropshipper->id, 'freelancer_id' => $this->shihab->id, 'service_id' => $service->id, 'mode' => 'admin',
            'skill' => 'ad_marketer', 'title' => 'Ads expert', 'brief' => 'I want sales ads for my page', 'status' => 'requested'])->id;
    }

    /** The user's example: $2 a day, 2 days, ৳155 for a dollar. */
    private function edit(int $id, array $details = [], array $over = [])
    {
        return $this->putJson("/api/admin/freelance/hires/{$id}/form", $over + ['brief' => 'I want sales ads for my page', 'details' => $details
            + ['platform' => 'facebook', 'campaign' => 'message', 'daily_budget_usd' => 2, 'days' => 2, 'dollar_rate' => 155]], $this->h($this->admin));
    }

    private function change(int $id, array $details)
    {
        return $this->edit($id, $details + FreelanceHire::find($id)->details);
    }

    private function mine(int $id): array
    {
        return $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->assertOk()->json('data');
    }

    private function price(int $id, array $body)
    {
        return $this->postJson("/api/dropshipper/freelance/hires/{$id}/price", $body, $this->h($this->dropshipper));
    }

    private function accept(int $id): void
    {
        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->shihab))->assertOk();
    }

    /** Edited, given to the expert, accepted, agreed (620 + 16) and started. */
    private function running(): int
    {
        $this->recharge(1000);
        $id = $this->oldRequest();
        $this->edit($id)->assertOk();
        $this->assign($id, $this->shihab)->assertOk();
        $this->price($id, ['agree' => true])->assertOk();
        $this->accept($id);
        $this->agree($id, 636)->assertOk();
        $this->setStatus($id, 'active')->assertOk();

        return $id;
    }

    public function test_two_dollars_a_day_for_two_days_at_155_from_the_old_request_to_the_end(): void
    {
        $this->recharge(1000);
        $id = $this->oldRequest();
        $a = $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->json('data');
        $this->assertEquals([null, null, 150, ['request', 'expert', 'work', 'finish']], [$a['details'], $a['quote'], $a['job_price']['dollar_rate'], $a['next']['steps']]);

        MarketerProfile::where('user_id', $this->shihab->id)->update(['min_daily_budget_usd' => 5]); // does not stop the admin
        $a = $this->edit($id)->assertOk()->json('data');
        $this->assertEquals(['usd' => 4, 'ad_cost' => 620, 'fee' => 16, 'total' => 636], $a['estimate']);
        $this->assertContains('money', $a['next']['steps']);
        $this->assertSame('edited', $a['history'][0]['action']);
        $this->assertSame($this->admin->id, FreelanceHire::find($id)->logs()->first()->user_id);
        $this->assertEquals([[null, 2], [null, 2], [null, 155]], [$a['history'][0]['data']['daily_budget_usd'], $a['history'][0]['data']['days'], $a['history'][0]['data']['dollar_rate']]);
        $this->assertTrue($this->told($this->dropshipper, 'Your request was updated'));
        $this->assertEquals([155, 636], [$this->mine($id)['quote']['dollar_rate'], $this->mine($id)['estimate']['total']]);
        $this->setStatus($id, 'active')->assertUnprocessable(); // no expert and no money yet

        $c = collect($this->getJson("/api/admin/freelance/hires/{$id}/experts", $this->h($this->admin))->json('data.experts'))->keyBy('id');
        $this->assertNull($c[$this->shihab->id]['problem']);
        $this->assertStringContainsString('$5', $c[$this->shihab->id]['notice']);
        $this->assertStringContainsString('160', $c[$this->rafi->id]['problem']); // gets more per dollar than the job's rate
        $this->assign($id, $this->rafi)->assertUnprocessable();

        // The dropshipper never saw this price, so they answer before the expert gets the job.
        $this->assign($id, $this->shihab)->assertOk()->assertJsonPath('data.assign_status', 'price')->assertJsonPath('data.offer.same_expert', true);
        $offer = $this->mine($id)['price_offer'];
        $this->assertEquals([true, 155, 636], [$offer['same_expert'], $offer['quote']['dollar_rate'], $offer['estimate']['total']]);
        $this->price($id, ['agree' => true, 'total' => 636])->assertOk();
        $job = $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertOk();
        $this->assertEquals([145, 580], [$job->json('data.quote.dollar_rate'), $job->json('data.estimate.total')]);
        foreach (['155', 'markup', 'dollar_rate":150'] as $secret) {
            $this->assertStringNotContainsString($secret, $job->getContent());
        }
        $this->accept($id);
        $this->assertEquals(['usd' => 4, 'dollar_rate' => 155, 'ads' => 620, 'fee' => 16, 'total' => 636], $this->mine($id)['money']['to_agree']);
        $this->assertEquals(1000, $this->wallet()['available_balance']);
        $this->agree($id, 636)->assertOk();
        $this->assertEquals([1000, 364], [$this->wallet()['net_balance'], $this->wallet()['available_balance']]);
        $this->setStatus($id, 'active')->assertOk();

        $this->spend($id, 4.01)->assertUnprocessable();
        foreach ([2, 2] as $usd) {
            $this->check($id, $this->spend($id, $usd)->assertCreated()->json('data.money.spends.0.id'))->assertOk();
        }
        $m = $this->setStatus($id, 'completed')->assertOk()->json('data.money');
        $this->assertEquals([620, 16, 56], [$m['charged_ads'], $m['charged_fee'], $m['income']]); // 4 × 10 + 16
        $this->assertEquals(364, $this->wallet()['net_balance']);
        $this->change($id, ['days' => 3])->assertUnprocessable();
    }

    public function test_a_new_rate_after_the_lock_changes_nothing_until_the_dropshipper_says_yes(): void
    {
        $id = $this->running();
        $first = $this->spend($id, 2)->assertCreated()->json('data.money.spends.0.id'); // 310
        $this->check($id, $first)->assertOk();

        $m = $this->change($id, ['dollar_rate' => 160])->assertOk()->json('data.money');
        $this->assertEquals([620, 16, false, true], [$m['locked_ads'], $m['locked_fee'], $m['agreed'], $m['waiting_dropshipper']]);
        $this->assertEquals(364, $this->wallet()['available_balance']);
        $this->assertFalse($this->told($this->shihab, 'Job details changed')); // the rate is not for the expert
        $this->spend($id, 1)->assertUnprocessable();
        $this->agree($id, 636)->assertUnprocessable();
        $this->agree($id, 646)->assertOk(); // 310 already spent at 155 + 2 × 160 + 16
        $second = $this->spend($id, 2)->assertCreated()->json('data.money.spends.0.id');
        $this->check($id, $second)->assertOk();

        // Back to the normal rate, longer: 310 + 320 + 2 × 150 + 16. Then the admin changes it back: the last yes counts again.
        $this->change($id, ['dollar_rate' => null, 'days' => 3])->assertOk();
        $this->assertEquals([150, 946], [$this->mine($id)['money']['to_agree']['dollar_rate'], $this->mine($id)['money']['to_agree']['total']]);
        $this->change($id, ['dollar_rate' => 160, 'days' => 2])->assertOk()->assertJsonPath('data.money.agreed', true);
        $m = $this->setStatus($id, 'completed')->assertOk()->json('data.money');
        $this->assertEquals([630, 16], [$m['charged_ads'], $m['charged_fee']]);
    }

    public function test_the_price_offer_follows_an_edit_and_an_old_page_can_not_agree_to_the_new_price(): void
    {
        $id = $this->oldRequest();
        $this->edit($id, ['dollar_rate' => null])->assertOk()->assertJsonPath('data.estimate.total', 616);
        $this->assign($id, $this->shihab)->assertOk()->assertJsonPath('data.assign_status', 'price');
        $this->change($id, ['dollar_rate' => 140])->assertUnprocessable()->assertJsonValidationErrors('dollar_rate'); // under the expert's own 145
        $this->change($id, ['dollar_rate' => 155])->assertOk()->assertJsonPath('data.offer.estimate.total', 636);
        $this->price($id, ['agree' => true, 'total' => 616])->assertUnprocessable();
        $this->assertSame('price', FreelanceHire::find($id)->assign_status);
        $this->price($id, ['agree' => true, 'total' => 636])->assertOk();

        // Agreed once: taking the job back and giving it again does not ask again, another rate does.
        $this->assign($id, null)->assertOk();
        $this->assign($id, $this->shihab)->assertOk()->assertJsonPath('data.assign_status', 'offered');
        $this->assign($id, null)->assertOk();
        $this->change($id, ['dollar_rate' => 158])->assertOk();
        $this->assertEquals(155, FreelanceHire::find($id)->quote['dollar_rate']);
        $this->assign($id, $this->shihab)->assertOk()->assertJsonPath('data.assign_status', 'price');
    }

    public function test_only_the_budget_is_needed_and_only_from_an_admin(): void
    {
        $id = $this->oldRequest();
        foreach (['daily_budget_usd' => null, 'days' => 0, 'dollar_rate' => 'abc', 'page_link' => 'javascript:alert(1)', 'product_id' => 9999] as $field => $bad) {
            $this->edit($id, [$field => $bad])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->putJson("/api/admin/freelance/hires/{$id}/form", ['brief' => 'Only the text'], $this->h($this->admin))->assertOk()->assertJsonPath('data.details', null);
        $this->putJson("/api/admin/freelance/hires/{$id}/form", ['brief' => 'Hello there'], $this->h($this->dropshipper))->assertForbidden();
        $text = $this->edit($id, ['daily_budget_usd' => 0.5])->assertOk()->json('data.whatsapp_text');
        $this->assertStringContainsString('$0.5 × 2', $text);
        $this->assertStringNotContainsString('155', $text);

        // A dropshipper can not set the rate; ad work asked for through a service takes the full form too.
        FreelanceHire::whereKey($id)->update(['status' => 'cancelled']);
        $d = $this->send(['daily_budget_usd' => 2, 'days' => 2, 'dollar_rate' => 1])->assertCreated()->json('data');
        $this->assertArrayNotHasKey('dollar_rate', $d['details']);
        $this->assertEquals(616, $d['estimate']['total']);
        $service = MarketerService::value('id');
        $this->send(['daily_budget_usd' => 1], ['expert_id' => null, 'service_id' => $service])->assertUnprocessable()->assertJsonValidationErrors('daily_budget_usd');
        $this->send(['daily_budget_usd' => 2, 'days' => 2], ['expert_id' => null, 'service_id' => $service])->assertCreated()->assertJsonPath('data.estimate.total', 616);
        $this->assertEquals(['platforms' => ['facebook'], 'min_daily_budget_usd' => 2],
            $this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->json('data.services.0.ad_form'));
    }

    private function act(User $expert, string $method, string $path, array $body = [], ?User $by = null)
    {
        return $this->json($method, "/api/admin/freelance/experts/{$expert->id}/act/{$path}", $body, $this->h($by ?? $this->admin));
    }

    public function test_the_admin_sets_the_service_charge_of_one_job_also_to_zero(): void
    {
        $this->recharge(1000);
        $id = $this->oldRequest();
        $this->edit($id, ['service_charge' => -1])->assertUnprocessable()->assertJsonValidationErrors('service_charge');
        $this->edit($id)->assertOk()->assertJsonPath('data.estimate.total', 636);
        $a = $this->change($id, ['service_charge' => 0])->assertOk()->json('data');
        $this->assertEquals([620, 580, [null, 0]], [$a['estimate']['total'], $a['expert_estimate']['total'], $a['history'][0]['data']['service_charge']]); // empty to 0 is a change
        $this->change($id, ['service_charge' => null])->assertOk()->assertJsonPath('data.estimate.total', 636);
        $this->change($id, ['service_charge' => 0])->assertOk();

        $this->assign($id, $this->shihab)->assertOk();
        $this->price($id, ['agree' => true, 'total' => 620])->assertOk();
        $job = $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertOk();
        $this->assertEquals([0, 580], [$job->json('data.quote.fee'), $job->json('data.estimate.total')]);
        $this->assertStringNotContainsString('service_charge', $job->getContent());
        $this->assertStringNotContainsString('list_fee', $job->getContent());
        $this->assertStringNotContainsString('list_fee', json_encode($this->mine($id)));
        $this->accept($id);
        $this->agree($id, 620)->assertOk();
        $this->setStatus($id, 'active')->assertOk();
        $this->check($id, $this->spend($id, 4)->json('data.money.spends.0.id'))->assertOk();

        // A higher charge waits for the dropshipper's yes. It is all for ResellerBrain.
        $this->change($id, ['service_charge' => 50])->assertOk()->assertJsonPath('data.money.need.total', 670);
        $this->setStatus($id, 'completed')->assertUnprocessable();
        $this->agree($id, 670)->assertOk();
        // A lower one counts at once.
        $this->change($id, ['service_charge' => 10])->assertOk();
        $m = $this->setStatus($id, 'completed')->assertOk()->json('data.money');
        $this->assertEquals([620, 10, 580, 50], [$m['charged_ads'], $m['charged_fee'], $m['accounts'][0]['earned'], $m['income']]);
        $this->assertEquals(370, $this->wallet()['available_balance']);
    }

    public function test_the_service_charge_can_be_a_percent_of_the_ad_cost(): void
    {
        $this->recharge(2000);
        $id = $this->oldRequest();
        $this->edit($id)->assertOk();
        foreach ([-1, 101, 'x'] as $bad) {
            $this->edit($id, ['service_charge_percent' => $bad])->assertUnprocessable()->assertJsonValidationErrors('service_charge_percent');
        }
        // 10% of ৳620, all for ResellerBrain.
        $a = $this->change($id, ['service_charge_percent' => 10])->assertOk()->json('data');
        $this->assertEquals([62, 682, 580, [null, 10]], [$a['estimate']['fee'], $a['estimate']['total'], $a['expert_estimate']['total'], $a['history'][0]['data']['service_charge_percent']]);
        // It follows the budget and the rate; part of a taka is rounded up.
        $this->change($id, ['days' => 3])->assertOk()->assertJsonPath('data.estimate.fee', 93);
        $this->change($id, ['days' => 2, 'dollar_rate' => 156])->assertOk()->assertJsonPath('data.estimate.fee', 63); // 62.4
        $this->change($id, ['dollar_rate' => 155])->assertOk();

        $this->assign($id, $this->shihab)->assertOk();
        $this->price($id, ['agree' => true, 'total' => 682])->assertOk();
        $this->assertStringNotContainsString('service_charge', $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertOk()->getContent());
        $this->accept($id);
        $this->agree($id, 682)->assertOk();
        // More days after the lock: more charge too, so the dropshipper is asked again.
        $this->change($id, ['days' => 3])->assertOk()->assertJsonPath('data.money.need.total', 1023);
        $this->change($id, ['days' => 2])->assertOk()->assertJsonPath('data.money.agreed', true);

        // Taka in place of percent, percent in place of taka, and back to the normal charge.
        $this->edit($id, ['service_charge' => 50])->assertOk();
        $this->assertEquals([50, null], [FreelanceHire::find($id)->details['service_charge'], FreelanceHire::find($id)->details['service_charge_percent']]);
        $this->edit($id, ['service_charge_percent' => 0])->assertOk()->assertJsonPath('data.estimate.total', 620);
        $this->assertNull(FreelanceHire::find($id)->details['service_charge']);
        $this->change($id, ['service_charge_percent' => null])->assertOk()->assertJsonPath('data.estimate.total', 636);
    }

    /** Request 2 on the live site: agreed and started while the expert still got their own ৳15 of the charge. */
    public function test_a_job_locked_before_the_charge_was_ours_pays_the_expert_only_the_rate(): void
    {
        $this->recharge(1000);
        $id = $this->oldRequest();
        $this->edit($id, ['dollar_rate' => null])->assertOk();
        $quote = ['base_dollar_rate' => 145, 'dollar_markup' => 5, 'dollar_rate' => 150, 'fee_model' => 'flat', 'fee_markup_percent' => 5, 'base_fee' => 15, 'fee' => 16, 'slabs' => []];
        FreelanceHire::find($id)->forceFill(['status' => 'active', 'assign_status' => 'accepted', 'accepted_at' => now(), 'quote' => $quote,
            'money_status' => 'locked', 'locked_ads' => 600, 'locked_fee' => 16,
            'money' => ['usd' => 4, 'dollar_rate' => 150, 'agreed_at' => now()->toIso8601String()]])->save();
        $admin = fn () => $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->assertOk()->json('data');

        $a = $admin();
        $this->assertEquals([true, 616, 580, 580, 580], [$a['money']['agreed'], $a['estimate']['total'], $a['expert_estimate']['total'], $a['money']['accounts'][0]['expected'], $a['money']['accounts'][0]['can_pay']]);
        $this->assertNull($this->mine($id)['money']['to_agree']); // no second yes
        $this->assertEquals([16, 616], [$this->mine($id)['quote']['fee'], $this->mine($id)['estimate']['total']]);
        $this->assertEquals(384, $this->wallet()['available_balance']);
        $job = $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertOk();
        $this->assertEquals([145, 0, 580], [$job->json('data.quote.dollar_rate'), $job->json('data.quote.fee'), $job->json('data.estimate.total')]);
        foreach ([$job->getContent(), $this->getJson('/api/marketer/freelance/hires', $this->h($this->shihab))->getContent(), $a['whatsapp_text']] as $body) {
            foreach (['595', '616', '"fee":16', '"fee":15', 'locked_fee', 'base_fee', 'markup', 'সার্ভিস চার্জ', 'income'] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        }
        $this->assertStringContainsString('580', $a['whatsapp_text']);
        $pay = fn (float $amount) => $this->postJson("/api/admin/freelance/hires/{$id}/payments", ['marketer_id' => $this->shihab->id, 'direction' => 'out', 'amount' => $amount, 'method' => 'cash', 'paid_at' => now('Asia/Dhaka')->toDateString()], $this->h($this->admin));
        $pay(581)->assertUnprocessable();

        // Changing the charge of the expert or the general one does not touch a job that is agreed.
        $this->putJson('/api/admin/freelance/pricing', ['dollar_markup' => 9, 'service_charge' => 99], $this->h($this->admin))->assertOk();
        $this->assertEquals([true, 616], [$admin()['money']['agreed'], $admin()['estimate']['total']]);

        $this->check($id, $this->spend($id, 4)->assertCreated()->json('data.money.spends.0.id'))->assertOk();
        $m = $this->setStatus($id, 'completed')->assertOk()->json('data.money');
        $this->assertEquals([600, 16, 580, 580, 36], [$m['charged_ads'], $m['charged_fee'], $m['accounts'][0]['earned'], $m['accounts'][0]['due'], $m['income']]);
        $pay(580)->assertCreated()->assertJsonPath('data.money.accounts.0.due', 0);
        $this->assertEquals(384, $this->wallet()['net_balance']);
    }

    public function test_a_job_charge_replaces_the_steps_and_the_steps_come_back(): void
    {
        $full = ['fee_model' => 'slab', 'base_dollar_rate' => 145, 'dollar_rate' => 150, 'dollar_markup' => 5, 'fee' => null,
            'slabs' => [['up_to_usd' => 100, 'fee' => 210], ['up_to_usd' => null, 'fee' => 525]]];
        $d = ['daily_budget_usd' => 50, 'days' => 4, 'service_charge' => 300]; // $200: the second step
        $p = ExpertPricing::forJob($full, $d);
        $this->assertEquals(['flat', 300, []], [$p['fee_model'], $p['fee'], $p['slabs']]);
        $this->assertEquals(600, ExpertPricing::forJob($p, ['service_charge' => 600] + $d)['fee']);
        $this->assertEquals($full, ExpertPricing::forJob($p, ['service_charge' => null] + $d));
    }

    public function test_the_admin_does_the_steps_of_an_expert(): void
    {
        $this->recharge(1000);
        $id = $this->oldRequest();
        $this->edit($id)->assertOk();
        $this->assign($id, $this->shihab)->assertOk();
        $this->price($id, ['agree' => true])->assertOk();
        $this->act($this->rafi, 'POST', "hires/{$id}/accept")->assertNotFound(); // not his job
        $this->act($this->shihab, 'POST', "hires/{$id}/accept", [], $this->dropshipper)->assertForbidden();
        $this->act($this->shihab, 'POST', "hires/{$id}/accept", [], $this->shihab)->assertForbidden();
        $before = Notification::where('title', 'Expert accepted the job')->count();
        $this->act($this->shihab, 'POST', "hires/{$id}/accept")->assertOk();
        $this->assertSame($before, Notification::where('title', 'Expert accepted the job')->count()); // the admin knows
        $log = FreelanceHire::find($id)->logs()->latest('id')->first();
        $this->assertSame(['accepted', $this->admin->id, true], [$log->action, $log->user_id, $log->data['for_expert']]);
        $this->assertTrue($this->told($this->shihab, 'ResellerBrain updated your job'));
        $this->assertTrue($this->told($this->dropshipper, 'Your expert is ready'));

        $file = ['usd' => 4, 'spent_on' => now('Asia/Dhaka')->toDateString(), 'image' => UploadedFile::fake()->image('s.png')];
        $this->act($this->shihab, 'POST', "hires/{$id}/spends", $file)->assertUnprocessable(); // money is not locked yet
        $this->agree($id, 636)->assertOk();
        $this->setStatus($id, 'active')->assertOk();
        $this->act($this->shihab, 'POST', "hires/{$id}/spends", $file)->assertCreated();
        $spend = \App\Models\FreelanceHireSpend::firstOrFail();
        $this->assertSame([$this->shihab->id, 'pending'], [(int) $spend->user_id, $spend->status]);
        $this->assertSame($this->admin->id, FreelanceHire::find($id)->logs()->where('action', 'spend_added')->value('user_id'));
        $this->act($this->shihab, 'POST', "hires/{$id}/done")->assertOk();
        $this->check($id, $spend->id)->assertOk();
        $this->setStatus($id, 'completed')->assertOk();
    }

    public function test_the_admin_edits_the_profile_prices_and_services_of_an_expert(): void
    {
        $body = ['display_name' => 'Shihab', 'experience_years' => 3, 'platforms' => ['facebook'], 'tracking' => [], 'capabilities' => [], 'niche' => 'fashion_beauty', 'campaign_type' => MarketerProfile::CAMPAIGN_TYPES[0],
            'fee_model' => 'flat', 'fee_flat' => 0, 'base_dollar_rate' => 145, 'min_daily_budget_usd' => 2, 'launch_hours_min' => 24, 'launch_hours_max' => 48];
        $manager = User::factory()->create(['user_type' => 'admin', 'role' => 'product manager', 'banned' => 0]);
        $manager->forceFill(['user_type' => 'product manager'])->save();
        foreach ([$this->dropshipper, $this->shihab, $manager] as $other) {
            $this->act($this->shihab, 'PUT', 'ad-profile', $body, $other)->assertForbidden();
        }
        $this->act($this->dropshipper, 'PUT', 'ad-profile', $body)->assertNotFound(); // only experts
        $this->act($this->shihab, 'PUT', 'ad-profile', $body)->assertOk()->assertJsonMissingPath('data.profile.fee_flat'); // the charge is not in this form
        $this->assertTrue($this->told($this->shihab, 'ResellerBrain updated your profile'));
        $this->assertFalse(Notification::where('title', 'Ad expert changed the price')->exists());
        $this->assertEquals(16, ExpertPricing::full(MarketerProfile::where('user_id', $this->shihab->id)->first())['fee']);
        $this->assertEquals(145, MarketerProfile::where('user_id', $this->shihab->id)->value('base_dollar_rate'));

        $this->act($this->shihab, 'PUT', 'profile', ['headline' => 'Ads for small shops', 'bio' => 'Runs ads for small shops in Bangladesh.', 'skills' => ['ad_marketer'], 'freelance_listed' => false])
            ->assertOk()->assertJsonPath('data.freelance_listed', false);
        $this->act($this->shihab, 'POST', 'services', ['title' => 'Purchase ads', 'short_description' => 'Ads for shops', 'description' => 'We set up the ads and send a report.', 'skill' => 'ad_marketer', 'cover_image' => UploadedFile::fake()->image('c.png', 1280, 720)])->assertCreated();
        $service = MarketerService::firstOrFail();
        $this->assertSame([$this->shihab->id, 'pending'], [(int) $service->user_id, $service->images_status]);
        $this->act($this->rafi, 'DELETE', "services/{$service->id}")->assertNotFound();
        $this->act($this->shihab, 'PATCH', "services/{$service->id}/status", ['status' => 'paused'])->assertOk();
        $this->act($this->shihab, 'POST', 'proofs', ['kind' => 'spend', 'account_no' => 1, 'image' => UploadedFile::fake()->image('p.png')])->assertCreated();
        $proof = \App\Models\MarketerProof::firstOrFail();
        $this->assertSame($this->shihab->id, (int) $proof->user_id);
        $this->act($this->shihab, 'DELETE', "proofs/{$proof->id}")->assertOk();
    }

    /** An accepted job of ৳616 (the normal rate); the balance is 600, so 16 is missing. */
    private function short16(): int
    {
        $this->recharge(600);
        $id = $this->oldRequest();
        $this->edit($id, ['dollar_rate' => null])->assertOk();
        $this->assign($id, $this->shihab)->assertOk();
        $this->price($id, ['agree' => true])->assertOk();
        $this->accept($id);

        return $id;
    }

    private function outside(int $id, array $body, ?User $by = null)
    {
        return $this->postJson("/api/admin/freelance/hires/{$id}/outside-payments", $body, $this->h($by ?? $this->admin));
    }

    public function test_money_paid_outside_the_website_is_recorded_once_and_fills_the_balance(): void
    {
        $id = $this->short16();
        $this->agree($id, 616)->assertUnprocessable();
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();

        $m = $this->outside($id, ['amount' => 16, 'method' => 'cash', 'paid_on' => $yesterday, 'note' => 'Taken at the office'])->assertCreated()->json('data.money');
        $this->assertEquals([0, true, 16, 'cash', 'Taken at the office', false], [$m['short_by'], $m['waiting_dropshipper'],
            $m['outside_payments'][0]['amount'], $m['outside_payments'][0]['method'], $m['outside_payments'][0]['note'], $m['outside_payments'][0]['voided']]);
        $topup = WalletTopup::sole();
        $this->assertSame([true, $id, 'approved', "CASH-{$topup->id}", $this->admin->id], [$topup->collected_outside, $topup->hire_id, $topup->status, $topup->trx_id, $topup->approved_by]);
        $this->assertEquals(616, $this->wallet()['available_balance']);
        $this->assertStringContainsString('Paid outside the website', ResellerTransaction::where('ref_id', $topup->id)->sole()->note);
        $this->assertTrue($this->told($this->dropshipper, 'আপনার পেমেন্ট পাওয়া গেছে'));
        $this->assertSame('outside_payment', FreelanceHire::find($id)->logs()->latest('id')->first()->action);

        // In the cash book once, on the day the money came.
        foreach ([[$yesterday, 16], [now('Asia/Dhaka')->toDateString(), 0]] as [$day, $sum]) {
            $report = $this->getJson("/api/reports/cashflow-dashboard?date_from={$day}&date_to={$day}", $this->h($this->admin))->assertOk();
            $this->assertSame($sum > 0, str_contains($report->getContent(), 'paid outside the website'), $day);
        }

        // The dropshipper still says yes themself. After that the money is locked and the record can not be taken out.
        $this->assertNull(FreelanceHire::find($id)->money_status);
        $this->agree($id, 616)->assertOk();
        $this->deleteJson("/api/admin/freelance/hires/{$id}/outside-payments/{$topup->id}", [], $this->h($this->admin))->assertUnprocessable();
        $this->assertStringNotContainsString('outside', json_encode($this->mine($id)));
        $this->assertStringNotContainsString('outside', $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertOk()->getContent());
    }

    public function test_a_wrong_outside_payment_is_removed_and_bad_ones_are_refused(): void
    {
        $id = $this->short16();
        $this->outside($id, ['amount' => 16, 'method' => 'bkash'])->assertUnprocessable()->assertJsonValidationErrors('trx_id');
        $this->outside($id, ['amount' => 0, 'method' => 'cash'])->assertUnprocessable();
        $this->outside($id, ['amount' => 16, 'method' => 'cheque'])->assertUnprocessable();
        $this->outside($id, ['amount' => 16, 'method' => 'cash', 'paid_on' => now('Asia/Dhaka')->addDay()->toDateString()])->assertUnprocessable();
        $manager = User::factory()->create(['user_type' => 'product manager', 'role' => 'product manager', 'banned' => 0]);
        $this->outside($id, ['amount' => 16, 'method' => 'cash'], $manager)->assertForbidden();
        $this->outside($id, ['amount' => 16, 'method' => 'cash'], $this->dropshipper)->assertForbidden();
        $this->assertSame(0, WalletTopup::count());

        $this->outside($id, ['amount' => 16, 'method' => 'bkash', 'trx_id' => 'BK1'])->assertCreated();
        $this->outside($id, ['amount' => 16, 'method' => 'bkash', 'trx_id' => 'BK1'])->assertUnprocessable()->assertJsonValidationErrors('trx_id');
        $this->postJson('/api/wallet/topup', ['amount' => 50, 'payment_method' => 'bkash', 'trx_id' => 'BK1'], $this->h($this->dropshipper))->assertUnprocessable();
        $this->outside($id, ['amount' => 20, 'method' => 'cash'])->assertCreated();
        $this->outside($id, ['amount' => 20, 'method' => 'cash'])->assertUnprocessable(); // pressed twice
        $this->assertEquals(636, $this->wallet()['available_balance']);

        $first = WalletTopup::where('trx_id', 'BK1')->sole()->id;
        $url = "/api/admin/freelance/hires/{$id}/outside-payments/{$first}";
        $m = $this->deleteJson($url, [], $this->h($this->admin))->assertOk()->json('data.money');
        $this->assertSame([false, true], array_column($m['outside_payments'], 'voided'));
        $this->assertEquals(620, $this->wallet()['available_balance']);
        $this->deleteJson($url, [], $this->h($this->admin))->assertUnprocessable();
        // A recharge the dropshipper sent themself is not touched from here.
        $own = WalletTopup::create(['user_id' => $this->dropshipper->id, 'amount' => 50, 'payment_method' => 'bkash', 'trx_id' => 'OWN', 'status' => 'approved']);
        $this->deleteJson("/api/admin/freelance/hires/{$id}/outside-payments/{$own->id}", [], $this->h($this->admin))->assertUnprocessable();

        $this->postJson("/api/admin/freelance/hires/{$id}/cancel", ['reason' => 'x'], $this->h($this->admin))->assertOk();
        $this->outside($id, ['amount' => 5, 'method' => 'cash'])->assertUnprocessable(); // closed
    }
}
