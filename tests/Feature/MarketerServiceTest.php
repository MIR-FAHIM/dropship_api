<?php

namespace Tests\Feature;

use App\Models\FreelanceHire;
use App\Models\MarketerProfile;
use App\Models\MarketerService;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Partner panel → Services: add / edit / pause / delete services with mockup, proof and YouTube video.
class MarketerServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $partner;
    private User $other;
    private User $dropshipper;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->partner = User::factory()->create(['user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0, 'phone' => '01711111111']);
        MarketerProfile::create(['user_id' => $this->partner->id, 'application_status' => 'approved', 'whatsapp' => '01711111111'])
            ->forceFill(['skills' => ['ad_marketer'], 'freelance_listed' => true, 'freelance_verified_at' => now()])->save();
        $this->other = User::factory()->create(['user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0, 'phone' => '01733333333']);
        MarketerProfile::create(['user_id' => $this->other->id, 'application_status' => 'approved', 'whatsapp' => '01733333333']);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'phone' => '01822222222']);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    /** A real 1×1 PNG (no GD needed). */
    private function png(string $name = 'mockup.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'skill' => 'ad_marketer',
            'title' => 'Facebook purchase campaign setup',
            'short_description' => 'Pixel + purchase campaign for your page, ready in 3 days.',
            'description' => 'I set up the Pixel, build three ad sets with tested creatives and hand over a weekly report.',
            'cover_image' => $this->png(),
            'proof_image' => $this->png('proof.png'),
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'price_from' => 3000,
            'delivery_days' => 3,
        ];
    }

    public function test_partner_adds_a_service_with_images_and_youtube_video(): void
    {
        $res = $this->post('/api/marketer/freelance/services', $this->payload(), $this->h($this->partner))->assertCreated();
        $this->assertSame('dQw4w9WgXcQ', $res->json('data.youtube_id'));
        $this->assertSame('active', $res->json('data.status'));
        Storage::disk('public')->assertExists($res->json('data.cover_image'));
        Storage::disk('public')->assertExists($res->json('data.proof_image'));

        $list = $this->getJson('/api/marketer/freelance/services', $this->h($this->partner))->assertOk();
        $this->assertCount(1, $list->json('data.services'));
        $this->assertSame(0, $list->json('data.services.0.stats.completed'));
    }

    public function test_mockup_is_required_and_youtube_link_must_be_youtube(): void
    {
        $this->post('/api/marketer/freelance/services', $this->payload(['cover_image' => null]), $this->h($this->partner))
            ->assertStatus(422)->assertJsonValidationErrors('cover_image');
        $this->post('/api/marketer/freelance/services', $this->payload(['youtube_url' => 'https://vimeo.com/12345']), $this->h($this->partner))
            ->assertStatus(422)->assertJsonValidationErrors('youtube_url');
        $this->assertSame(0, MarketerService::count());

        foreach (['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10', 'https://youtube.com/shorts/dQw4w9WgXcQ', 'https://m.youtube.com/watch?v=dQw4w9WgXcQ'] as $url) {
            $this->assertSame('dQw4w9WgXcQ', MarketerService::youtubeId($url), $url);
        }
    }

    public function test_edit_keeps_images_unless_replaced_and_other_partners_cannot_touch_it(): void
    {
        $id = $this->post('/api/marketer/freelance/services', $this->payload(), $this->h($this->partner))->json('data.id');
        $cover = MarketerService::find($id)->cover_image;

        $edit = ['title' => 'Purchase campaign + weekly report', 'short_description' => 'Pixel + purchase campaign, weekly report.',
            'description' => str_repeat('Detailed long description. ', 3), 'youtube_url' => '', 'remove_proof_image' => '1'];
        $this->post("/api/marketer/freelance/services/{$id}", $edit, $this->h($this->partner))->assertOk()
            ->assertJsonPath('data.title', 'Purchase campaign + weekly report')
            ->assertJsonPath('data.cover_image', $cover)
            ->assertJsonPath('data.proof_image', null)
            ->assertJsonPath('data.youtube_id', null);

        $this->post("/api/marketer/freelance/services/{$id}", $edit, $this->h($this->other))->assertNotFound();
        $this->patchJson("/api/marketer/freelance/services/{$id}/status", ['status' => 'paused'], $this->h($this->other))->assertNotFound();
        $this->deleteJson("/api/marketer/freelance/services/{$id}", [], $this->h($this->other))->assertNotFound();
    }

    public function test_service_with_hires_can_be_paused_but_not_deleted_and_shows_its_stats(): void
    {
        $id = $this->post('/api/marketer/freelance/services', $this->payload(), $this->h($this->partner))->json('data.id');

        $this->postJson('/api/dropshipper/freelance/hires', [
            'freelancer_id' => $this->partner->id, 'service_id' => $id, 'skill' => 'ad_marketer',
            'title' => 'Ads for my smartwatch', 'brief' => 'Need 30 orders a day from Facebook.',
        ], $this->h($this->dropshipper))->assertCreated()->assertJsonPath('data.service_id', $id);
        FreelanceHire::query()->update(['status' => 'completed', 'completed_at' => now(), 'rating' => 5]);

        $s = $this->getJson('/api/marketer/freelance/services', $this->h($this->partner))->json('data.services.0.stats');
        $this->assertSame(['clients_served' => 1, 'completed' => 1, 'active' => 0, 'avg_rating' => 5, 'reviews' => 1], $s);

        $this->deleteJson("/api/marketer/freelance/services/{$id}", [], $this->h($this->partner))->assertStatus(422);
        $this->patchJson("/api/marketer/freelance/services/{$id}/status", ['status' => 'paused'], $this->h($this->partner))
            ->assertOk()->assertJsonPath('data.status', 'paused');

        // A paused service can't be hired for.
        $this->postJson('/api/dropshipper/freelance/hires', [
            'freelancer_id' => $this->partner->id, 'service_id' => $id, 'skill' => 'ad_marketer',
            'title' => 'Another job', 'brief' => 'Second request for the paused service.',
        ], $this->h($this->dropshipper))->assertStatus(422);
    }

    public function test_unused_service_can_be_deleted_and_files_are_removed(): void
    {
        $res = $this->post('/api/marketer/freelance/services', $this->payload(), $this->h($this->partner));
        $this->deleteJson('/api/marketer/freelance/services/' . $res->json('data.id'), [], $this->h($this->partner))->assertOk();
        $this->assertSame(0, MarketerService::count());
        Storage::disk('public')->assertMissing($res->json('data.cover_image'));
    }

    public function test_dropshipper_cannot_use_the_partner_services_endpoints(): void
    {
        $this->getJson('/api/marketer/freelance/services', $this->h($this->dropshipper))->assertStatus(403);
    }
}
