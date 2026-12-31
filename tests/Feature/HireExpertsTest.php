<?php

namespace Tests\Feature;

use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\MarketerService;
use App\Models\Notification;
use App\Models\User;
use App\Service\ApiTokenService;
use App\Service\ExpertPublicText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Dropshipper → Hire Experts: they see the expert's work but not who the expert is, and the request goes to the admin.
class HireExpertsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $expert;
    private User $dropshipper;
    private MarketerService $service;

    /** Everything that would let a dropshipper find the expert without ResellerBrain. */
    private const SECRETS = ['Rahim', 'Karwan', 'PixelTiger', 'Pixel Tiger', 'pixeltiger', '01711111111', '1711-111111', '০১৭১১', '01799999999', 'hello@', 'rahim@',
        'facebook.com', 'youtu', 'dQw4w9WgXcQ', 'wa.me', 'avatar-secret', 'logo-secret', '4321'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->expert = User::factory()->create(['name' => 'Rahim Karwan', 'business_name' => 'Pixel Tiger Agency', 'email' => 'rahim@pixeltiger.example',
            'user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0, 'phone' => '01711111111']);
        MarketerProfile::create(['user_id' => $this->expert->id, 'application_status' => 'approved', 'whatsapp' => '01799999999',
            'facebook_page' => 'https://facebook.com/pixeltigerbd', 'portfolio_url' => 'https://pixeltiger.example', 'avatar' => 'avatar-secret.png', 'agency_logo' => 'logo-secret.png',
            'headline' => 'Rahim, ads expert', 'bio' => 'I am Rahim from Pixel Tiger.', 'skills' => ['ad_marketer'], 'freelance_listed' => true])
            ->forceFill(['freelance_verified_at' => now()])->save();
        $this->service = MarketerService::create([
            'user_id' => $this->expert->id, 'skill' => 'ad_marketer', 'title' => 'Purchase campaign by Pixel Tiger',
            'short_description' => 'Pixel setup in 3 days. WhatsApp 01711-111111',
            'description' => "আমি Rahim, ৩+ বছর ধরে কাজ করছি। 100K+ ad spend.\nCall ০১৭১১ ১১১ ১১১ or hello@pixeltiger.example\nSee facebook.com/pixeltigerbd or https://wa.me/8801711111111\nThree ad sets with tested creatives.",
            'cover_image' => 'marketer-services/x/cover.png', 'proof_image' => 'marketer-services/x/proof.png',
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ', 'price_from' => 4321, 'delivery_days' => 3, 'status' => 'active',
        ]);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'business_name' => 'Shop BD', 'phone' => '01822222222']);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function send(array $over = [], ?User $as = null)
    {
        return $this->postJson('/api/dropshipper/freelance/hires', $over + [
            'service_id' => $this->service->id, 'brief' => 'Ads for my smartwatch page.', 'budget_note' => '৳5,000 / month', 'preferred_time' => 'After 6 pm',
        ], $this->h($as ?? $this->dropshipper));
    }

    private function assertExpertStaysHidden($response, string $where): void
    {
        $json = json_encode($response->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $json, "{$where} shows \"{$secret}\"");
        }
        // Also when a new field is added later: no key that carries the expert's identity.
        foreach (['name', 'business_name', 'avatar', 'agency_logo', 'phone', 'whatsapp', 'email', 'facebook_page', 'portfolio_url', 'youtube_url', 'youtube_id',
            'user_id', 'freelancer_id', 'price_from', 'headline', 'bio'] as $key) {
            $this->assertStringNotContainsString("\"{$key}\":", $this->withoutDropshipper($response->json()), "{$where} has the field {$key}");
        }
    }

    /** The dropshipper's own name in their own request is fine. */
    private function withoutDropshipper(array $json): string
    {
        $strip = function (array $a) use (&$strip): array {
            unset($a['dropshipper']);

            return array_map(fn ($v) => is_array($v) ? $strip($v) : $v, $a);
        };

        return json_encode($strip($json), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function test_dropshipper_sees_the_work_but_not_who_the_expert_is(): void
    {
        $list = $this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->assertOk();
        $this->assertCount(1, $list->json('data.services'));
        $this->assertExpertStaysHidden($list, 'The list');

        $s = $list->json('data.services.0');
        $this->assertSame(['id', 'expert_id', 'skill', 'title', 'short_description', 'description', 'cover_image', 'proof_image', 'stats', 'open_request', 'ad_form'], array_keys($s));
        $this->assertSame('Purchase campaign by •••', $s['title']);
        $this->assertSame('marketer-services/x/cover.png', $s['cover_image']);
        $this->assertSame('marketer-services/x/proof.png', $s['proof_image']);
        $this->assertStringContainsString('৩+ বছর ধরে কাজ করছি। 100K+ ad spend.', $s['description']);
        $this->assertStringContainsString('Three ad sets with tested creatives.', $s['description']);
        $this->assertStringContainsString('Pixel setup in 3 days.', $s['short_description']);
    }

    public function test_the_old_profile_addresses_are_gone_and_search_does_not_find_hidden_words(): void
    {
        $this->getJson('/api/dropshipper/freelance/freelancers', $this->h($this->dropshipper))->assertNotFound();
        $this->getJson("/api/dropshipper/freelance/freelancers/{$this->expert->id}", $this->h($this->dropshipper))->assertNotFound();

        $found = fn (string $q) => count($this->getJson('/api/dropshipper/freelance/services?search=' . urlencode($q), $this->h($this->dropshipper))->json('data.services'));
        $this->assertSame(1, $found('purchase campaign'));
        $this->assertSame(0, $found('Rahim'));
        $this->assertSame(0, $found('Tiger'));
        $this->assertSame(0, $found('01711'));
    }

    public function test_request_goes_to_the_admin_and_not_to_the_expert(): void
    {
        $sent = $this->send()->assertCreated();
        $this->assertExpertStaysHidden($sent, 'The answer to the request');
        $id = $sent->json('data.id');
        $this->assertDatabaseHas('freelance_hires', ['id' => $id, 'mode' => 'admin', 'status' => 'requested', 'freelancer_id' => $this->expert->id,
            'service_id' => $this->service->id, 'preferred_time' => 'After 6 pm']);

        $this->assertTrue(Notification::where('send_to', $this->admin->id)->where('title', 'Expert hire request')->where('audience', 'admin')->exists());
        $this->assertFalse(Notification::where('send_to', $this->expert->id)->exists(), 'the expert is not told');
        $this->assertCount(0, $this->getJson('/api/marketer/freelance/hires', $this->h($this->expert))->assertOk()->json('data.hires.data'));
        $this->getJson("/api/marketer/freelance/hires/{$id}", $this->h($this->expert))->assertNotFound();
        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->expert))->assertNotFound();
        $this->postJson("/api/marketer/freelance/hires/{$id}/updates", ['body' => 'Call me'], $this->h($this->expert))->assertNotFound();

        // The admin sees both people, the service and the text.
        $this->assertSame(1, $this->getJson('/api/admin/freelance/hires?status=requested', $this->h($this->admin))->assertOk()->json('data.counts.requested'));
        $a = $this->getJson("/api/admin/freelance/hires/{$id}", $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame('01822222222', $a['dropshipper']['phone']);
        $this->assertSame('01711111111', $a['freelancer']['phone']);
        $this->assertSame('Pixel Tiger Agency', $a['freelancer']['business_name']);
        $this->assertSame('Purchase campaign by Pixel Tiger', $a['service']['title']);
        $this->assertEquals(4321, $a['service']['price_from']);
        $this->assertSame(['Ads for my smartwatch page.', '৳5,000 / month', 'After 6 pm'], [$a['brief'], $a['budget_note'], $a['preferred_time']]);
    }

    public function test_same_request_can_not_be_sent_twice_while_it_is_open(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');
        $this->send()->assertUnprocessable();
        $this->assertSame(1, FreelanceHire::count());
        $this->assertSame(['id' => $id, 'status' => 'requested'],
            $this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->json('data.services.0.open_request'));

        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'contacted'], $this->h($this->admin))->assertOk();
        $this->send()->assertUnprocessable();

        // Another dropshipper is free to ask; and the first one again after theirs is closed.
        $other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->assertNull($this->getJson('/api/dropshipper/freelance/services', $this->h($other))->json('data.services.0.open_request'));
        $this->send([], $other)->assertCreated();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", [], $this->h($this->dropshipper))->assertOk();
        $this->send()->assertCreated();
    }

    public function test_admin_changes_the_status_and_the_expert_stays_hidden_all_the_way(): void
    {
        $id = $this->send()->json('data.id');
        $status = fn (string $s, array $more = []) => $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => $s] + $more, $this->h($this->admin));
        $mine = fn () => $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->assertOk();

        foreach (['contacted', 'active'] as $s) {
            $status($s)->assertOk()->assertJsonPath('data.status', $s);
            $this->assertExpertStaysHidden($mine(), "My request ({$s})");
            $this->assertFalse($mine()->json('data.contact_unlocked'));
        }
        $this->assertExpertStaysHidden($this->getJson('/api/dropshipper/freelance/hires', $this->h($this->dropshipper))->assertOk(), 'My hires');
        $this->assertTrue(Notification::where('send_to', $this->dropshipper->id)->where('title', 'Expert hired')->exists());

        // Only direct jobs wait for the expert's progress updates.
        FreelanceHire::whereKey($id)->update(['accepted_at' => now()->subDays(9)]);
        $this->assertSame(0, $this->getJson('/api/admin/freelance/hires', $this->h($this->admin))->json('data.counts.quiet'));

        // Messages run between the dropshipper and the admin.
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/updates", ['body' => 'When does it start?'], $this->h($this->dropshipper))->assertCreated();
        $this->assertTrue(Notification::where('send_to', $this->admin->id)->where('title', 'New message')->exists());
        $this->postJson("/api/admin/freelance/hires/{$id}/updates", ['body' => 'Tomorrow.'], $this->h($this->admin))->assertCreated();

        $status('completed')->assertOk();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/review", ['rating' => 5], $this->h($this->dropshipper))->assertOk();
        $status('active')->assertUnprocessable(); // already rated
        $this->assertSame(['avg_rating' => 5, 'reviews' => 1, 'completed' => 1],
            $this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->json('data.services.0.stats'));
        $this->assertFalse(Notification::where('send_to', $this->expert->id)->exists());
    }

    public function test_declined_request_shows_the_reason_and_can_be_opened_again_unless_a_newer_one_is_open(): void
    {
        $id = $this->send()->json('data.id');
        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'declined', 'note' => 'Budget too low'], $this->h($this->admin))->assertOk();
        $this->assertSame('Budget too low', $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($this->dropshipper))->json('data.decline_reason'));
        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'contacted'], $this->h($this->admin))->assertOk()->assertJsonPath('data.decline_reason', null);

        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'declined'], $this->h($this->admin))->assertOk();
        $this->send()->assertCreated();
        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'contacted'], $this->h($this->admin))->assertUnprocessable();
    }

    public function test_who_can_use_it_and_what_is_needed(): void
    {
        $this->send(['brief' => ''])->assertUnprocessable()->assertJsonValidationErrors('brief');
        $this->send(['service_id' => 999999])->assertUnprocessable();
        $this->send(['budget_note' => null, 'preferred_time' => null])->assertCreated();
        $id = FreelanceHire::first()->id;
        foreach ([$this->dropshipper, $this->expert] as $u) {
            $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'active'], $this->h($u))->assertForbidden();
        }
        $this->patchJson("/api/admin/freelance/hires/{$id}/status", ['status' => 'cancelled'], $this->h($this->admin))->assertUnprocessable();

        $direct = FreelanceHire::create(['dropshipper_id' => $this->dropshipper->id, 'freelancer_id' => $this->expert->id, 'mode' => 'connect', 'skill' => 'ad_marketer',
            'title' => 'Old job', 'brief' => 'Direct', 'status' => 'requested']);
        $this->patchJson("/api/admin/freelance/hires/{$direct->id}/status", ['status' => 'active'], $this->h($this->admin))->assertUnprocessable();

        $this->expert->update(['banned' => 1]);
        $this->assertCount(0, $this->getJson('/api/dropshipper/freelance/services', $this->h($this->dropshipper))->json('data.services'));
    }

    public function test_contact_details_in_text_are_hidden_and_normal_text_stays(): void
    {
        $text = new ExpertPublicText($this->expert->load('marketerProfile'));
        $hidden = [
            '01711111111', '+880 1711-111111', '০১৭১১১১১১১১', '017 11 11 11 11', '8801711111111', "0171\u{200B}1111111", '+1 415 555 0100',
            'me@shop.com', 'rahim at gmail dot com', 'www.site.net/x', 'mysite.com', 'my-site.com.bd', 't.me/abc', 'bit.ly/x1', 'mysite dot com', '@pixel_tiger',
            'RAHIM', 'pixel-tiger', 'PixelTiger', 'Pixel Tiger Agency', 'pixeltigerbd',
        ];
        foreach ($hidden as $s) {
            $this->assertSame('Ask ••• now', $text->clean("Ask {$s} now"), $s);
        }
        $this->assertSame('Facebook page: •••, ৩ দিনে রেডি', $text->clean('Facebook page: Some Other Name, ৩ দিনে রেডি'));
        $this->assertSame('ফেসবুক পেজ: •••', $text->clean('ফেসবুক পেজ: অন্য নাম'));

        $kept = [
            'Facebook, Google ও TikTok Ads Expert | $100K+ Ad Spend Managed', 'প্রতিদিন মাত্র $2 Ad Spend থেকে শুরু। ৩+ বছরের অভিজ্ঞতা।',
            '৳3000 - 5000 / 8000 per month', '1,000,000 views in 2026', 'Pixel setup, 3 ad sets.In 3 days ready.', '16,000 campaigns, 235000 USD', 'Best agency for ads',
        ];
        foreach ($kept as $s) {
            $this->assertSame($s, $text->clean($s));
        }

        // A business name made only of common words is not hidden everywhere; a Bangla name is, also with an ending.
        $other = new ExpertPublicText(new User(['name' => 'রহিম উদ্দিন', 'business_name' => 'Digital Marketing Agency']));
        $this->assertSame('digital marketing by •••ের team', $other->clean('digital marketing by রহিমের team'));
    }
}
