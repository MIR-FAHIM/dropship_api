<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\Notification;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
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
        $this->shihab = $this->expert('Shihab Karwan', 'Pixel Tiger Agency', 'Shihab', 145, 15);
        $this->rafi = $this->expert('Rafi Uddin', 'Blue Ocean Ads', 'Rafi', 160, 15);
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
        $this->assertEquals([145, 595], [$job->json('data.quote.dollar_rate'), $job->json('data.estimate.total')]);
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
        $this->assertEquals([620, 16, 41], [$m['charged_ads'], $m['charged_fee'], $m['income']]); // 4 × 10 + 1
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
}
