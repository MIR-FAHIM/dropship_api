<?php

namespace Tests\Feature;

use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\MarketerService;
use App\Models\Notification;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Partner listing + admin verification, and the older direct jobs (mode = connect): accept → updates → complete → review.
// New hire requests go to the admin: see HireExpertsTest.
class FreelanceMarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $partner;
    private User $dropshipper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->partner = User::factory()->create(['user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0, 'business_name' => 'AdPro', 'phone' => '01711111111']);
        MarketerProfile::create(['user_id' => $this->partner->id, 'application_status' => 'approved', 'whatsapp' => '01711111111']);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'business_name' => 'Shop BD', 'phone' => '01822222222']);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function listing(array $over = []): array
    {
        return $over + [
            'headline' => 'Facebook ads expert for gadget shops',
            'bio' => 'I run purchase campaigns for Bangladeshi dropshippers with a 4x average ROAS.',
            'skills' => ['ad_marketer', 'graphic_designer'],
            'services' => [['title' => 'Monthly ad management', 'price_from' => 5000, 'delivery_days' => 30]],
            'freelance_listed' => true,
        ];
    }

    private function listAndVerify(): void
    {
        $this->putJson('/api/marketer/freelance/profile', $this->listing(), $this->h($this->partner))->assertOk();
        $this->patchJson("/api/admin/freelance/freelancers/{$this->partner->id}/verify", ['verified' => true], $this->h($this->admin))->assertOk();
    }

    /** A direct job from before requests went to the admin. */
    private function directHire(): int
    {
        return FreelanceHire::create([
            'dropshipper_id' => $this->dropshipper->id, 'freelancer_id' => $this->partner->id, 'mode' => FreelanceHire::MODE_CONNECT,
            'skill' => 'ad_marketer', 'title' => 'Run ads for my smartwatch', 'brief' => 'Need 30 orders a day from Facebook, budget $10/day.',
            'budget_note' => '৳5,000 / month', 'status' => FreelanceHire::STATUS_REQUESTED,
        ])->id;
    }

    public function test_only_services_of_verified_listed_partners_are_visible_to_dropshippers(): void
    {
        MarketerService::create(['user_id' => $this->partner->id, 'skill' => 'ad_marketer', 'title' => 'Purchase campaign', 'short_description' => 'Pixel and campaign.',
            'description' => 'I set up the Pixel and three ad sets.', 'cover_image' => 'marketer-services/x/a.png', 'status' => 'active']);
        $seen = fn (string $query = '') => count($this->getJson("/api/dropshipper/freelance/services{$query}", $this->h($this->dropshipper))->assertOk()->json('data.services'));

        $this->putJson('/api/marketer/freelance/profile', $this->listing(), $this->h($this->partner))
            ->assertOk()->assertJsonPath('data.visible', false);
        $this->assertTrue(Notification::where('send_to', $this->admin->id)->where('title', 'Freelancer waiting for verification')->exists());
        $this->assertSame(0, $seen());
        $this->assertSame(1, $this->getJson('/api/admin/freelance/freelancers?status=waiting', $this->h($this->admin))->json('data.waiting'));

        $this->patchJson("/api/admin/freelance/freelancers/{$this->partner->id}/verify", ['verified' => true], $this->h($this->admin))->assertOk();
        $this->assertSame(1, $seen('?skill=ad_marketer'));
        $this->assertSame(0, $seen('?skill=video_editor'));

        // Partner hides the listing → gone again.
        $this->putJson('/api/marketer/freelance/profile', $this->listing(['freelance_listed' => false]), $this->h($this->partner))->assertOk();
        $this->assertSame(0, $seen());
    }

    public function test_older_direct_job_keeps_working_with_contact_unlock_updates_and_review(): void
    {
        $this->listAndVerify();
        $hire = $this->getJson('/api/dropshipper/freelance/hires/' . $this->directHire(), $this->h($this->dropshipper))->assertOk()->json('data');
        $this->assertSame('requested', $hire['status']);
        $this->assertFalse($hire['contact_unlocked']);
        $this->assertArrayNotHasKey('phone', $hire['freelancer']);

        // Partner can't post before accepting; then accepts → contacts unlock both ways.
        $this->postJson("/api/marketer/freelance/hires/{$hire['id']}/updates", ['body' => 'Started'], $this->h($this->partner))->assertUnprocessable();
        $accepted = $this->postJson("/api/marketer/freelance/hires/{$hire['id']}/accept", [], $this->h($this->partner))->assertOk()->json('data');
        $this->assertSame('01822222222', $accepted['dropshipper']['phone']);
        $mine = $this->getJson("/api/dropshipper/freelance/hires/{$hire['id']}", $this->h($this->dropshipper))->json('data');
        $this->assertSame('01711111111', $mine['freelancer']['whatsapp']);

        $this->postJson("/api/marketer/freelance/hires/{$hire['id']}/updates", ['body' => 'Campaign live, 12 orders today', 'link' => 'https://drive.google.com/x'], $this->h($this->partner))->assertCreated();
        $this->postJson("/api/dropshipper/freelance/hires/{$hire['id']}/updates", ['body' => 'Great, thanks!'], $this->h($this->dropshipper))->assertCreated();
        $this->assertNotNull(FreelanceHire::find($hire['id'])->last_update_at);
        $this->assertTrue(Notification::where('send_to', $this->dropshipper->id)->where('title', 'Progress update')->exists());

        $this->postJson("/api/dropshipper/freelance/hires/{$hire['id']}/review", ['rating' => 5], $this->h($this->dropshipper))->assertUnprocessable(); // not completed yet
        $this->postJson("/api/dropshipper/freelance/hires/{$hire['id']}/complete", [], $this->h($this->dropshipper))->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson("/api/dropshipper/freelance/hires/{$hire['id']}/review", ['rating' => 5, 'review' => 'Excellent'], $this->h($this->dropshipper))->assertOk();
        $this->postJson("/api/dropshipper/freelance/hires/{$hire['id']}/review", ['rating' => 1], $this->h($this->dropshipper))->assertUnprocessable();

        $stats = $this->getJson('/api/marketer/freelance/profile', $this->h($this->partner))->json('data.stats');
        $this->assertEquals(5, $stats['avg_rating']);
        $this->assertSame(1, $stats['completed']);

        $detail = $this->getJson("/api/admin/freelance/hires/{$hire['id']}", $this->h($this->admin))->assertOk()->json('data');
        $this->assertCount(2, $detail['updates']);
    }

    public function test_admin_flags_quiet_jobs_and_can_cancel_with_reason(): void
    {
        $this->listAndVerify();
        $id = $this->directHire();
        $this->postJson("/api/marketer/freelance/hires/{$id}/accept", [], $this->h($this->partner))->assertOk();
        FreelanceHire::whereKey($id)->update(['accepted_at' => now()->subDays(5)]);

        $quiet = $this->getJson('/api/admin/freelance/hires?status=quiet', $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(1, $quiet['counts']['quiet']);
        $this->assertTrue($quiet['hires']['data'][0]['is_quiet']);

        $this->postJson("/api/admin/freelance/hires/{$id}/updates", ['body' => 'Please share a progress report today.'], $this->h($this->admin))->assertCreated();
        $this->postJson("/api/dropshipper/freelance/hires/{$id}/cancel", [], $this->h($this->dropshipper))->assertUnprocessable(); // reason needed once active
        $this->postJson("/api/admin/freelance/hires/{$id}/cancel", ['reason' => 'No work delivered'], $this->h($this->admin))
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancelled_by', 'admin');
        $this->assertTrue(Notification::where('send_to', $this->partner->id)->where('title', 'Job cancelled')->exists());
    }

    public function test_access_rules(): void
    {
        $this->listAndVerify();
        $other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $id = $this->directHire();

        $this->getJson("/api/dropshipper/freelance/hires/{$id}", $this->h($other))->assertNotFound();
        $this->getJson('/api/dropshipper/freelance/services', $this->h($this->partner))->assertForbidden();
        $this->getJson('/api/marketer/freelance/hires', $this->h($this->dropshipper))->assertForbidden();
        $this->getJson('/api/admin/freelance/hires', $this->h($this->dropshipper))->assertForbidden();
    }
}
