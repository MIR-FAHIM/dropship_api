<?php

namespace Tests\Feature;

use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\MarketerProof;
use App\Models\MarketerService;
use App\Models\Notification;
use App\Models\PartnerProductRequirement;
use App\Models\User;
use App\Service\ApiTokenService;
use App\Service\ExpertPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Hire Experts → ad experts: profile, checked screenshots, price with markup, and what each side may see.
class AdExpertTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $expert;
    private User $dropshipper;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->expert = User::factory()->create(['name' => 'Shihab Karwan', 'business_name' => 'Pixel Tiger Agency', 'email' => 'x@pixeltiger.example',
            'user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0, 'phone' => '01711111111']);
        MarketerProfile::create(['user_id' => $this->expert->id, 'application_status' => 'approved', 'whatsapp' => '01799999999', 'freelance_listed' => true,
            'level' => 'pro', 'level_source' => 'auto', 'ad_spend_usd' => 77777])->forceFill(['freelance_verified_at' => now()])->save();
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'phone' => '01822222222']);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    private function saveProfile(array $over = [])
    {
        return $this->putJson('/api/marketer/freelance/ad-profile', $over + [
            'display_name' => 'Shihab', 'experience_years' => 4, 'platforms' => ['facebook', 'tiktok'], 'tracking' => ['pixel'], 'capabilities' => ['funnel'],
            'niche' => 'gadgets_electronics', 'campaign_type' => 'mixed', 'fee_model' => 'flat', 'fee_flat' => 2010, 'base_dollar_rate' => 140,
            'min_daily_budget_usd' => 2, 'launch_hours_min' => 24, 'launch_hours_max' => 72, 'scaling_note' => 'Scale after 3 days. Call 01711111111',
        ], $this->h($this->expert));
    }

    private function addProof(array $over = [])
    {
        return $this->post('/api/marketer/freelance/proofs', $over + ['kind' => 'spend', 'account_no' => 1, 'image' => $this->png(),
            'metrics' => ['spend_usd' => 1200, 'roas' => ''], 'caption' => 'Account of Pixel Tiger'], $this->h($this->expert));
    }

    /** The full hire form, for a product that still has to be found. */
    private function form(): array
    {
        $s = PartnerProductRequirement::firstOrCreate(['partner_id' => $this->dropshipper->id, 'product_name' => 'Smart watch'], ['requester_type' => 'dropshipper',
            'product_image' => 'x.png', 'campaign_platform' => 'facebook_instagram', 'daily_budget_usd' => 5, 'campaign_status' => 'upcoming', 'confirmation_deadline' => '24h',
            'deadline_at' => now()->addDay(), 'status' => 'pending']);

        return ['platform' => 'facebook', 'campaign' => 'message', 'page_link' => 'facebook.com/myshop', 'category' => 'general', 'sourcing_id' => $s->id,
            'video' => 'needed', 'daily_budget_usd' => 5, 'days' => 10, 'experience' => 'none'];
    }

    private function experts(string $q = ''): array
    {
        return $this->getJson("/api/dropshipper/freelance/experts{$q}", $this->h($this->dropshipper))->assertOk()->json('data.experts');
    }

    private function profileId(): int
    {
        return MarketerProfile::where('user_id', $this->expert->id)->value('id');
    }

    public function test_profile_is_shown_only_when_complete_listed_verified_and_active(): void
    {
        $this->assertSame([], $this->experts());
        $this->assertSame(['details', 'price'], $this->getJson('/api/marketer/freelance/ad-profile', $this->h($this->expert))->json('data.missing'));
        $this->saveProfile()->assertOk()->assertJsonPath('data.missing', []);
        $this->assertCount(1, $this->experts());
        $this->assertCount(1, $this->experts('?platform=tiktok&niche=gadgets_electronics'));
        $this->assertCount(0, $this->experts('?platform=google'));

        $p = MarketerProfile::where('user_id', $this->expert->id)->first();
        $p->forceFill(['freelance_verified_at' => null])->save();
        $this->assertCount(0, $this->experts());
        $p->forceFill(['freelance_verified_at' => now()])->save();
        $this->expert->update(['banned' => 1]);
        $this->assertCount(0, $this->experts());
        $this->getJson("/api/dropshipper/freelance/experts/{$p->id}", $this->h($this->dropshipper))->assertNotFound();
    }

    public function test_only_a_first_name_is_accepted(): void
    {
        foreach (['Shihab Karwan', '01711111111', 'pixeltiger.com', '@shihab', 'S', ''] as $bad) {
            $this->saveProfile(['display_name' => $bad])->assertUnprocessable()->assertJsonValidationErrors('display_name');
        }
        $this->expert->update(['business_name' => 'Tigerads']);
        $this->saveProfile(['display_name' => 'tigerads'])->assertUnprocessable();
        $this->saveProfile(['display_name' => 'শিহাব'])->assertOk()->assertJsonPath('data.profile.display_name', 'শিহাব');
    }

    public function test_price_has_the_markup_and_the_dropshipper_sees_only_the_final_price(): void
    {
        $this->saveProfile()->assertOk();
        // General markup: ৳10 on a dollar, 5% on the charge: 2010 × 1.05 = 2110.5 → 2111
        $this->assertEquals(['dollar_rate' => 150, 'fee_model' => 'flat', 'fee' => 2111, 'slabs' => []], $this->experts()[0]['price']);

        $this->putJson('/api/admin/freelance/pricing', ['dollar_markup' => 8, 'fee_markup_percent' => 0], $this->h($this->admin))->assertOk();
        $this->assertEquals([148, 2010], [$this->experts()[0]['price']['dollar_rate'], $this->experts()[0]['price']['fee']]);

        // One expert with their own markup, also zero; null goes back to the general one.
        $own = fn (array $b) => $this->patchJson("/api/admin/freelance/experts/{$this->expert->id}", $b, $this->h($this->admin))->assertOk();
        $own(['dollar_markup' => 0, 'fee_markup_percent' => 10])->assertJsonPath('data.price.base_dollar_rate', 140);
        $this->assertEquals([140, 2211], [$this->experts()[0]['price']['dollar_rate'], $this->experts()[0]['price']['fee']]);
        $own(['dollar_markup' => null]);
        $this->assertEquals(148, $this->experts()[0]['price']['dollar_rate']);

        $own(['fee_markup_percent' => 5]);
        $this->saveProfile(['fee_model' => 'slab', 'fee_flat' => null, 'fee_slabs' => [['up_to_usd' => null, 'fee' => 5000], ['up_to_usd' => 500, 'fee' => 3000], ['up_to_usd' => 100, 'fee' => 1000]]])->assertOk();
        $this->assertEquals([['up_to_usd' => 100, 'fee' => 1050], ['up_to_usd' => 500, 'fee' => 3150], ['up_to_usd' => null, 'fee' => 5250]], $this->experts()[0]['price']['slabs']);
        $this->saveProfile(['fee_model' => 'slab', 'fee_slabs' => [['up_to_usd' => 100, 'fee' => 1], ['up_to_usd' => 100, 'fee' => 2]]])->assertUnprocessable();
        $this->saveProfile(['fee_flat' => null])->assertUnprocessable();
        $this->assertTrue(Notification::where('send_to', $this->admin->id)->where('title', 'Ad expert changed the price')->exists());
    }

    public function test_marketer_can_not_set_the_markup_or_the_checked_spend(): void
    {
        $this->saveProfile(['dollar_markup' => 0, 'fee_markup_percent' => 0, 'verified_spend_usd' => 900000, 'freelance_verified_at' => null, 'level' => 'mid'])->assertOk();
        $p = MarketerProfile::where('user_id', $this->expert->id)->first();
        $this->assertSame([null, null, null, 'pro'], [$p->dollar_markup, $p->fee_markup_percent, $p->verified_spend_usd, $p->level]);
        $this->assertNotNull($p->freelance_verified_at);

        $manager = User::factory()->create(['user_type' => 'product manager', 'role' => 'product manager', 'banned' => 0]);
        foreach ([$this->expert, $this->dropshipper, $manager] as $u) {
            $this->putJson('/api/admin/freelance/pricing', ['dollar_markup' => 1, 'fee_markup_percent' => 1], $this->h($u))->assertForbidden();
            $this->getJson("/api/admin/freelance/experts/{$this->expert->id}", $this->h($u))->assertForbidden();
        }
        $this->getJson('/api/dropshipper/freelance/experts', $this->h($this->expert))->assertForbidden();
    }

    public function test_dropshipper_sees_checked_screenshots_level_and_spend_but_not_who_the_expert_is(): void
    {
        $this->saveProfile()->assertOk();
        $a = $this->addProof()->assertCreated()->json('data');
        $b = $this->addProof(['kind' => 'result', 'account_no' => null, 'campaign_type' => 'purchase', 'metrics' => ['roas' => 4.2]])->assertCreated()->json('data.id');
        $this->assertSame(1, Notification::where('send_to', $this->admin->id)->where('title', 'Screenshots to check')->count(), 'one alert for a batch');
        $show = fn () => $this->getJson("/api/dropshipper/freelance/experts/{$this->profileId()}", $this->h($this->dropshipper))->assertOk()->json('data');
        $this->assertSame([], $show()['proofs']);
        $this->assertNull($show()['level'], 'a level from the expert\'s own numbers is not shown');
        $this->assertNull($show()['spend_badge']);
        $this->assertSame(2, $this->getJson('/api/admin/freelance/freelancers?status=pictures', $this->h($this->admin))->assertOk()->json('data.pictures_waiting'));

        $review = fn (int $id, array $body) => $this->patchJson("/api/admin/freelance/proofs/{$id}", $body, $this->h($this->admin));
        $review($a['id'], ['status' => 'approved'])->assertOk();
        $review($b, ['status' => 'rejected'])->assertUnprocessable();
        $review($b, ['status' => 'rejected', 'reason' => 'Your page name is visible'])->assertOk();
        $this->patchJson("/api/admin/marketers/{$this->expert->id}/level", ['level' => 'pro'], $this->h($this->admin))->assertOk();
        $this->patchJson("/api/admin/freelance/experts/{$this->expert->id}", ['verified_spend_usd' => 135000], $this->h($this->admin))->assertOk();

        $d = $show();
        $this->assertSame([$a['id']], array_column($d['proofs'], 'id'));
        $this->assertSame(['pro', '$100K+', 'Shihab', 'Scale after 3 days. Call •••'], [$d['level'], $d['spend_badge'], $d['display_name'], $d['scaling_note']]);
        $this->assertSame('Account of •••', $d['proofs'][0]['caption']);
        $this->assertEquals(['spend_usd' => 1200], $d['proofs'][0]['metrics']);
        foreach ([$d, $this->experts()] as $json) {
            $text = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach (['Karwan', 'Tiger', '01711111111', '01799999999', '77777', '135000', 'markup', 'base_', 'user_id', 'freelancer', '"140'] as $secret) {
                $this->assertStringNotContainsStringIgnoringCase($secret, $text, $secret);
            }
        }

        // The expert reads the reason and deletes the picture; nobody else can.
        $this->assertSame('Your page name is visible', collect($this->getJson('/api/marketer/freelance/ad-profile', $this->h($this->expert))->json('data.proofs'))->firstWhere('id', $b)['reject_reason']);
        $other = User::factory()->create(['user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0]);
        $this->deleteJson("/api/marketer/freelance/proofs/{$a['id']}", [], $this->h($other))->assertNotFound();
        $this->deleteJson("/api/marketer/freelance/proofs/{$a['id']}", [], $this->h($this->expert))->assertOk();
        Storage::disk('public')->assertMissing($a['image']);
        $this->assertSame(1, MarketerProof::count());
    }

    public function test_request_to_an_expert_goes_to_the_admin_and_keeps_the_rates_of_that_day(): void
    {
        $this->saveProfile()->assertOk();
        $send = fn () => $this->postJson('/api/dropshipper/freelance/hires', ['expert_id' => $this->profileId(), 'brief' => 'Ads for my watch.', 'details' => $this->form()], $this->h($this->dropshipper));
        $res = $send()->assertCreated();
        $id = $res->json('data.id');
        $this->assertSame('Ad expert: Shihab', $res->json('data.title'));
        $this->assertEquals(150, $res->json('data.quote.dollar_rate'));
        $this->assertStringNotContainsString('markup', $res->getContent());
        $send()->assertUnprocessable();
        $this->assertSame(['id' => $id, 'status' => 'requested'], $this->experts()[0]['open_request']);

        // A second expert is a different request, although neither has a service.
        $two = User::factory()->create(['user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0]);
        $p2 = MarketerProfile::create(['user_id' => $two->id, 'application_status' => 'approved', 'freelance_listed' => true, 'skills' => ['ad_marketer'],
            'display_name' => 'Rafi', 'fee_model' => 'flat', 'fee_flat' => 1000, 'base_dollar_rate' => 130]);
        $p2->forceFill(['freelance_verified_at' => now()])->save();
        $this->postJson('/api/dropshipper/freelance/hires', ['expert_id' => $p2->id, 'brief' => 'Ads please.', 'details' => $this->form()], $this->h($this->dropshipper))->assertCreated();

        $this->saveProfile(['base_dollar_rate' => 145])->assertOk();
        $this->putJson('/api/admin/freelance/pricing', ['dollar_markup' => 20, 'fee_markup_percent' => 20], $this->h($this->admin))->assertOk();
        $q = $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->assertOk()->json('data.quote');
        $this->assertEquals([140, 10, 150, 2111], [$q['base_dollar_rate'], $q['dollar_markup'], $q['dollar_rate'], $q['fee']]);
        foreach (['/api/dropshipper/freelance/hires', "/api/dropshipper/freelance/hires/{$id}"] as $url) {
            $body = $this->getJson($url, $this->h($this->dropshipper))->assertOk()->getContent();
            $this->assertStringNotContainsString('markup', $body);
            $this->assertStringNotContainsString('Karwan', $body);
        }
        $this->postJson('/api/dropshipper/freelance/hires', ['expert_id' => 99999, 'brief' => 'Hello there'], $this->h($this->dropshipper))->assertUnprocessable();
        $this->postJson('/api/dropshipper/freelance/hires', ['brief' => 'Hello there'], $this->h($this->dropshipper))->assertUnprocessable();
        $this->assertSame(2, FreelanceHire::count());
    }

    public function test_new_service_pictures_wait_for_the_admin(): void
    {
        $body = fn (array $more = []) => $more + ['skill' => 'video_editor', 'title' => 'Product reels video', 'short_description' => 'Reels for your product page.',
            'description' => 'I make short product videos with captions and music.'];
        $id = $this->post('/api/marketer/freelance/services', $body(['cover_image' => $this->png()]), $this->h($this->expert))->assertCreated()
            ->assertJsonPath('data.images_status', 'pending')->json('data.id');
        $seen = fn () => count($this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->assertOk()->json('data.services'));
        $review = fn (array $b) => $this->patchJson("/api/admin/freelance/services/{$id}/images", $b, $this->h($this->admin))->assertOk();
        $this->assertSame(0, $seen());
        $review(['status' => 'approved']);
        $this->assertSame(1, $seen());

        // Text can change freely; a new picture is checked again.
        $this->post("/api/marketer/freelance/services/{$id}", $body(['title' => 'Better reels video']), $this->h($this->expert))->assertOk();
        $this->assertSame(1, $seen());
        $this->post("/api/marketer/freelance/services/{$id}", $body(['cover_image' => $this->png()]), $this->h($this->expert))->assertOk();
        $this->assertSame(0, $seen());
        $review(['status' => 'rejected', 'reason' => 'Logo is visible']);
        $this->assertSame('Logo is visible', MarketerService::find($id)->images_reject_reason);
    }

    public function test_spend_badge_steps(): void
    {
        $this->assertSame([null, '$1K+', '$50K+', '$100K+', '$1M+'], array_map(ExpertPricing::spendBadge(...), [999.0, 1000.0, 99999.0, 100000.0, 5000000.0]));
    }
}
