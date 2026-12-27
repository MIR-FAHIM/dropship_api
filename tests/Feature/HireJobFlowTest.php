<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\MarketerService;
use App\Models\Notification;
use App\Models\PartnerProductRequirement;
use App\Models\Product;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

// Hire Experts phase 2: full form → admin corrects it and gives the job to an expert → price agreement → accept / decline → separate messages.
class HireJobFlowTest extends TestCase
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

    private function told(User $u, string $title): bool
    {
        return Notification::where('send_to', $u->id)->where('title', $title)->exists();
    }

    private function jobs(User $u, string $q = ''): array
    {
        return $this->getJson("/api/marketer/freelance/hires{$q}", $this->h($u))->assertOk()->json('data');
    }

    public function test_the_full_form_is_checked(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // more tries here than a person makes in a minute
        foreach ([
            ['website_url', ['website_url' => null]], ['page_link', ['page_link' => '']], ['page_link', ['page_link' => 'javascript:alert(1)']], ['platform', ['platform' => 'tiktok']],
            ['daily_budget_usd', ['daily_budget_usd' => 1]], ['product_id', ['product_id' => null]], ['product_id', ['product_id' => 99999]], ['video_link', ['video_link' => null]],
            ['video', ['video' => 'product']], ['days', ['days' => 0]], ['sourcing_id', ['product_id' => null, 'sourcing_id' => 5]],
        ] as [$field, $bad]) {
            $this->send($bad)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->send([], ['details' => null])->assertUnprocessable();
        $this->product->update(['published' => 0]);
        $this->send()->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->product->update(['published' => 1, 'video_link' => 'https://youtu.be/abc12345678']);
        $this->assertSame(0, FreelanceHire::count());

        // Message campaign: no website. The product has a video now. $50 × 150 + 2000 × 1.05
        $d = $this->send(['campaign' => 'message', 'website_url' => null, 'video' => 'product'])->assertCreated()->json('data');
        $this->assertSame('https://facebook.com/nabilafashion', $d['details']['page_link']);
        $this->assertEquals(['usd' => 50, 'ad_cost' => 7500, 'fee' => 2100, 'total' => 9600], $d['estimate']);
        $this->assertSame(['id' => $this->product->id, 'name' => 'Smart Watch', 'image' => null], $d['product']);
    }

    public function test_someone_elses_sourcing_request_can_not_be_used_and_product_search_works(): void
    {
        $make = fn (User $u, string $status) => PartnerProductRequirement::create(['partner_id' => $u->id, 'requester_type' => 'dropshipper', 'product_name' => 'Lamp', 'product_image' => 'x.png',
            'campaign_platform' => 'tiktok', 'daily_budget_usd' => 5, 'campaign_status' => 'upcoming', 'confirmation_deadline' => '24h', 'deadline_at' => now()->addDay(), 'status' => $status])->id;
        $other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $form = fn (int $id) => $this->send(['product_id' => null, 'sourcing_id' => $id, 'video' => 'needed']);
        $form($make($other, 'pending'))->assertUnprocessable();
        $form($make($this->dropshipper, 'rejected'))->assertUnprocessable();
        $form($make($this->dropshipper, 'pending'))->assertCreated()->assertJsonPath('data.details.product_name', 'Lamp');

        $find = fn (string $q) => $this->getJson("/api/dropshipper/freelance/products?search={$q}", $this->h($this->dropshipper))->assertOk();
        $this->assertCount(1, $find('watch')->json('data.products'));
        $this->assertStringNotContainsString('Supplier', $find('watch')->getContent());
        $this->assertCount(0, $find('fridge')->json('data.products'));
        $this->getJson('/api/dropshipper/freelance/products', $this->h($this->shihab))->assertForbidden();
    }

    public function test_the_asked_expert_gets_the_job_without_seeing_who_the_dropshipper_is(): void
    {
        $id = $this->send()->json('data.id');
        $this->assertCount(0, $this->jobs($this->shihab)['hires']['data']);
        $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->shihab))->assertNotFound();
        $list = $this->getJson('/api/admin/freelance/hires?status=to_assign', $this->h($this->admin))->assertOk();
        $this->assertSame([1, null], [$list->json('data.counts.to_assign'), $list->json('data.hires.data.0.assign_status')]);

        // The expert raises the price: this request keeps the old one, so nobody has to agree again.
        MarketerProfile::where('user_id', $this->shihab->id)->update(['base_dollar_rate' => 160]);
        $this->assign($id, $this->shihab)->assertOk()->assertJsonPath('data.assign_status', 'offered')->assertJsonPath('data.status', 'contacted');
        $this->assertTrue($this->told($this->shihab, 'New job from ResellerBrain'));
        $this->assign($id, $this->shihab)->assertUnprocessable();
        $this->assertSame(['requested', 1], [$this->jobs($this->shihab)['hires']['data'][0]['status'], $this->jobs($this->shihab, '?status=requested')['counts']['requested']]);

        $url = "/api/marketer/freelance/hires/{$id}";
        $offered = $this->getJson($url, $this->h($this->shihab))->assertOk();
        $this->assertArrayNotHasKey('page_link', $offered->json('data.details'));
        $this->assertArrayNotHasKey('video_link', $offered->json('data.details'));
        $this->assertTrue($offered->json('data.details.has_website'));
        $this->assertSame('Round dial.', $offered->json('data.product.description'));
        $this->assertEquals(['dollar_rate' => 140, 'fee_model' => 'flat', 'fee' => 2000, 'slabs' => []], $offered->json('data.quote'));
        $this->assertEquals(9000, $offered->json('data.estimate.total'));
        $secrets = ['01822222222', 'nabila', 'markup', 'Supplier', '2100'];
        foreach ([$offered->getContent(), json_encode($this->jobs($this->shihab)), json_encode($this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->json('data.whatsapp_text'))] as $body) {
            foreach ($secrets as $s) {
                $this->assertStringNotContainsStringIgnoringCase($s, $body);
            }
        }

        // Not in progress before the expert accepts; then the page link shows.
        $status = fn (string $s) => $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => $s], $this->h($this->admin));
        $status('active')->assertUnprocessable();
        $this->postJson("{$url}/accept", [], $this->h($this->rafi))->assertNotFound();
        $ok = $this->postJson("{$url}/accept", [], $this->h($this->shihab))->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertSame('https://facebook.com/nabilafashion', $ok->json('data.details.page_link'));
        foreach (['01822222222', 'Nabila Fashion House', 'nabila@shop', 'markup'] as $s) {
            $this->assertStringNotContainsString($s, $ok->getContent());
        }
        $this->postJson("{$url}/accept", [], $this->h($this->shihab))->assertUnprocessable();
        $this->assertTrue($this->told($this->admin, 'Expert accepted the job'));
        // The money is locked first (HireMoneyTest has the details).
        ResellerTransaction::create(['reseller_id' => $this->dropshipper->id, 'amount' => 9600, 'trx_type' => 'credit', 'type' => 'wallet_topup', 'status' => 'completed', 'source' => 'wallet']);
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/money", ['total' => 9600], $this->h($this->dropshipper))->assertOk();
        $status('active')->assertOk();
        $this->assertSame('active', $this->jobs($this->shihab)['hires']['data'][0]['status']);

        // Quiet for days: admins see it.
        FreelanceHire::whereKey($id)->update(['accepted_at' => now()->subDays(9)]);
        $this->assertSame(1, $this->getJson('/api/admin/freelance/hires?status=quiet', $this->h($this->admin))->json('data.counts.quiet'));

        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", ['reason' => 'Nabila Fashion House is closing'], $this->h($this->dropshipper))->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson("/api/admin/freelance/hires/{$id}/cancel", ['reason' => 'Nabila Fashion House is closing'], $this->h($this->admin))->assertOk();
        $this->assertFalse(Notification::where('send_to', $this->shihab->id)->where('subtitle', 'like', '%Nabila%')->exists());
        $this->assertTrue($this->told($this->shihab, 'Job cancelled'));
        $this->assertArrayNotHasKey('page_link', $this->getJson($url, $this->h($this->shihab))->json('data.details'));
    }

    public function test_messages_go_through_the_admin(): void
    {
        $id = $this->send()->json('data.id');
        $admin = fn (array $b) => $this->postJson("/api/admin/freelance/hires/{$id}/updates", $b, $this->h($this->admin));
        $admin(['body' => 'Hello expert', 'to' => 'expert'])->assertUnprocessable();
        $this->assign($id, $this->shihab)->assertOk();
        $this->postJson("/api/marketer/freelance/hires/{$id}/updates", ['body' => 'Secret from Shihab', 'to' => 'dropshipper'], $this->h($this->shihab))->assertCreated();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/updates", ['body' => 'Secret from Nabila', 'to' => 'expert'], $this->h($this->dropshipper))->assertCreated();
        $admin(['body' => 'Only for the expert', 'to' => 'expert'])->assertCreated();
        $admin(['body' => 'Only for the shop'])->assertCreated();

        $bodies = fn (string $url, User $u) => array_column($this->getJson($url, $this->h($u))->assertOk()->json('data.updates'), 'body');
        $this->assertSame(['Secret from Nabila', 'Only for the shop'], $bodies("/api/dropshipper/freelance/hires/{$id}", $this->dropshipper));
        $this->assertSame(['Secret from Shihab', 'Only for the expert'], $bodies("/api/marketer/freelance/hires/{$id}", $this->shihab));
        $this->assertCount(4, $bodies("/api/admin/freelance/hires/{$id}", $this->admin));
        $this->assertSame(2, $this->getJson('/api/dropshipper/freelance/hires', $this->h($this->dropshipper))->json('data.hires.data.0.updates_count'));
        $this->assertSame(2, $this->jobs($this->shihab)['hires']['data'][0]['updates_count']);
        $this->assertFalse(Notification::where('send_to', $this->dropshipper->id)->where('subtitle', 'like', '%Shihab%Secret%')->exists());
        $this->assertFalse(Notification::where('send_to', $this->shihab->id)->where('subtitle', 'like', '%Nabila%')->exists());

        // The next expert does not read the first one's messages.
        $this->postJson("/api/marketer/freelance/hires/{$id}/decline", ['reason' => 'Busy'], $this->h($this->shihab))->assertOk();
        $this->travel(5)->seconds();
        $this->assign($id, $this->rafi)->assertOk();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/price", ['agree' => true], $this->h($this->dropshipper))->assertOk();
        $this->assertSame([], $bodies("/api/marketer/freelance/hires/{$id}", $this->rafi));
    }

    public function test_another_expert_with_another_price_needs_the_dropshippers_yes(): void
    {
        $id = $this->send()->json('data.id');
        $this->assign($id, $this->shihab)->assertOk();
        $this->postJson("/api/marketer/freelance/hires/{$id}/decline", [], $this->h($this->shihab))->assertUnprocessable();
        $this->postJson("/api/marketer/freelance/hires/{$id}/decline", ['reason' => 'Too busy'], $this->h($this->shihab))->assertOk();
        $this->assertCount(0, $this->jobs($this->shihab)['hires']['data']);
        $a = $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->json('data');
        $this->assertSame(['declined', 'Too busy'], [$a['assign_status'], $a['assign_note']]);

        $c = collect($this->getJson("/api/admin/freelance/hires/{$id}/experts", $this->h($this->admin))->assertOk()->json('data.experts'))->keyBy('id');
        $this->assertSame([true, false], [$c[$this->shihab->id]['asked'], $c[$this->shihab->id]['needs_agreement']]);
        $this->assertTrue($c[$this->rafi->id]['needs_agreement']);

        $this->assign($id, $this->rafi)->assertOk()->assertJsonPath('data.assign_status', 'price')->assertJsonPath('data.title', 'Ad expert: Shihab');
        $this->assertCount(0, $this->jobs($this->rafi)['hires']['data']);
        $url = "/api/dropshipper/freelance/hires/{$id}";
        $mine = $this->getJson($url, $this->h($this->dropshipper));
        // $50 × (130 + 10) + 1000 × 1.05
        $this->assertEquals(['Ad expert: Rafi', 8050], [$mine->json('data.price_offer.title'), $mine->json('data.price_offer.estimate.total')]);
        $this->assertTrue($this->getJson('/api/dropshipper/freelance/hires', $this->h($this->dropshipper))->json('data.hires.data.0.needs_answer'));
        foreach (['base_', 'markup', 'Uddin', 'Blue Ocean', 'Too busy'] as $s) {
            $this->assertStringNotContainsString($s, $mine->getContent());
        }
        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'active'], $this->h($this->admin))->assertUnprocessable();

        $answer = fn (array $b, ?User $u = null) => $this->postJson("{$url}/price", $b, $this->h($u ?? $this->dropshipper));
        $answer([])->assertUnprocessable();
        $answer(['agree' => true], User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]))->assertUnprocessable();
        $answer(['agree' => false])->assertOk()->assertJsonPath('data.price_offer', null)->assertJsonPath('data.title', 'Ad expert: Shihab');
        $this->assertCount(0, $this->jobs($this->rafi)['hires']['data']);
        $answer(['agree' => true])->assertUnprocessable();

        $this->assign($id, $this->rafi)->assertOk();
        MarketerProfile::where('user_id', $this->rafi->id)->update(['base_dollar_rate' => 200]); // the offered price stays
        $answer(['agree' => true])->assertOk()->assertJsonPath('data.title', 'Ad expert: Rafi');
        $this->assertCount(1, $this->jobs($this->rafi)['hires']['data']);
        $this->assertDatabaseHas('freelance_hires', ['id' => $id, 'freelancer_id' => $this->rafi->id, 'requested_expert_id' => $this->shihab->id, 'assign_status' => 'offered']);
        $this->assertEquals(140, $this->getJson($url, $this->h($this->dropshipper))->json('data.quote.dollar_rate'));
        $this->send()->assertUnprocessable(); // the first request is still the one to Shihab

        $history = array_column($this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->json('data.history'), 'action');
        $this->assertSame(['assigned', 'price_agreed', 'price_sent', 'price_refused', 'price_sent', 'declined', 'assigned'], $history);

        // Taking it back: gone from the expert's page.
        $this->assign($id, null)->assertOk()->assertJsonPath('data.assign_status', null);
        $this->assertCount(0, $this->jobs($this->rafi)['hires']['data']);
        $this->assertTrue($this->told($this->rafi, 'Job taken back'));
    }

    public function test_same_price_needs_no_answer_and_unfit_experts_are_refused(): void
    {
        $id = $this->send()->json('data.id');
        $rafi = MarketerProfile::where('user_id', $this->rafi->id);
        $rafi->update(['min_daily_budget_usd' => 20]);
        $this->assign($id, $this->rafi)->assertUnprocessable();
        $rafi->update(['min_daily_budget_usd' => 1, 'platforms' => json_encode(['google'])]);
        $this->assign($id, $this->rafi)->assertUnprocessable();
        $rafi->update(['platforms' => json_encode(['facebook']), 'freelance_verified_at' => null]);
        $this->assign($id, $this->rafi)->assertUnprocessable();
        $rafi->update(['freelance_verified_at' => now(), 'base_dollar_rate' => 140, 'fee_flat' => 2000]);
        $this->assign($id, $this->rafi)->assertOk()->assertJsonPath('data.assign_status', 'offered');
        $this->assign($id, $this->rafi)->assertUnprocessable();
        $this->postJson("/api/admin/freelance/hires/{$id}/assign", ['expert_id' => $this->shihab->id], $this->h($this->rafi))->assertForbidden();
    }

    public function test_admin_corrects_the_form_and_the_history_keeps_old_and_new(): void
    {
        $id = $this->send()->json('data.id');
        $details = FreelanceHire::find($id)->details;
        $save = fn (array $d, string $brief = 'I want 20 orders a day.') => $this->putJson("/api/admin/freelance/hires/{$id}/form", ['brief' => $brief, 'details' => $d + $details], $this->h($this->admin));
        $save(['daily_budget_usd' => 1])->assertUnprocessable()->assertJsonValidationErrors('daily_budget_usd');
        $this->product->update(['published' => 0]); // gone off sale: the saved product may stay
        $save(['daily_budget_usd' => 8])->assertOk()->assertJsonPath('data.details.daily_budget_usd', 8)->assertJsonPath('data.estimate.usd', 80);
        $log = $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->json('data.history.0');
        $this->assertSame('edited', $log['action']);
        $this->assertEquals([5, 8], $log['data']['daily_budget_usd']);
        $this->assertSame(['brief', 'daily_budget_usd'], array_keys($log['data']));
        $save(['daily_budget_usd' => 8])->assertOk();
        $this->assertDatabaseCount('freelance_hire_logs', 1);
        $this->putJson("/api/admin/freelance/hires/{$id}/form", ['brief' => 'Hello there'], $this->h($this->dropshipper))->assertForbidden();
        $this->assertArrayNotHasKey('history', $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->json('data'));
    }

    public function test_a_service_request_can_also_be_given_to_an_expert(): void
    {
        MarketerProfile::where('user_id', $this->rafi->id)->update(['skills' => json_encode(['video_editor'])]);
        $service = MarketerService::create(['user_id' => $this->shihab->id, 'skill' => 'video_editor', 'title' => 'Product reels', 'short_description' => 'Reels', 'description' => 'Reels for you',
            'cover_image' => 'a.png', 'status' => 'active']);
        $id = $this->postJson('/api/dropshipper/freelance/hires', ['service_id' => $service->id, 'brief' => 'Two reels please'], $this->h($this->dropshipper))->assertCreated()->json('data.id');
        $this->assign($id, $this->rafi)->assertOk()->assertJsonPath('data.assign_status', 'offered')->assertJsonPath('data.title', 'Product reels');
        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->rafi))->assertOk();
        foreach (['active', 'completed'] as $s) {
            $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => $s], $this->h($this->admin))->assertOk();
        }
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/review", ['rating' => 1], $this->h($this->dropshipper))->assertOk();
        // Rafi did the work, so Shihab's service does not get the rating.
        $this->assertNull($this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->json('data.services.0.stats.avg_rating'));
    }
}
