<?php

namespace Tests\Feature;

use App\Models\MarketerDocument;
use App\Models\MarketerProfile;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Partner Portal F8: public partner sign-up → admin approval, level and the rate it sets.
class MarketerApplicationTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function apply(array $over = [])
    {
        return $this->post('/api/partner/apply', $over + [
            'name' => 'Tanvir Ahmed', 'business_name' => 'ScaleUp Growth Lab', 'email' => 'tanvir@example.com', 'password' => 'secret123',
            'whatsapp' => '+880 1711-000000', 'facebook_page' => 'https://facebook.com/scaleup', 'portfolio_url' => 'https://scaleupads.com',
            'ad_spend_usd' => 18500, 'campaigns_run' => 145, 'niche' => 'gadgets_electronics', 'campaign_type' => 'purchase_website',
            'avatar' => UploadedFile::fake()->createWithContent('me.png', base64_decode(self::PNG)),
            'agency_logo' => UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG)),
            'campaign_screenshot' => UploadedFile::fake()->createWithContent('ads.png', base64_decode(self::PNG)),
            'nid_front' => UploadedFile::fake()->createWithContent('front.png', base64_decode(self::PNG)),
            'nid_back' => UploadedFile::fake()->create('back.pdf', 40, 'application/pdf'),
        ], ['Accept' => 'application/json']);
    }

    private function checkNid(User $user): void
    {
        foreach (MarketerDocument::where('user_id', $user->id)->pluck('id') as $id) {
            $this->patchJson("/api/admin/marketers/documents/{$id}", ['status' => 'approved'], $this->h($this->admin))->assertOk();
        }
    }

    private function login(string $email = 'tanvir@example.com', string $password = 'secret123')
    {
        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_application_creates_a_pending_pro_partner_that_cannot_sign_in_yet(): void
    {
        $this->apply()->assertCreated()->assertJsonPath('data.level', 'pro')->assertJsonPath('data.application_status', 'pending');

        $user = User::where('email', 'tanvir@example.com')->first();
        $this->assertSame('marketer', $user->user_type);
        $this->assertSame(1, (int) $user->banned);
        $this->assertSame('01711000000', $user->marketerProfile->whatsapp);
        Storage::disk('public')->assertExists($user->marketerProfile->avatar);
        Storage::disk('public')->assertExists($user->marketerProfile->campaign_screenshot);

        $this->login()->assertForbidden()->assertJsonPath('message', 'Your partner application is under review. We will email you when it is approved.');
        // "Activate" can't skip approval.
        $this->patchJson("/api/admin/marketers/{$user->id}/suspension", ['suspended' => false], $this->h($this->admin))->assertStatus(422);
    }

    public function test_level_rule_and_validation(): void
    {
        // Many sign-ups in one minute: the 5/min limit is tested separately below.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->apply(['email' => 'mid@example.com', 'ad_spend_usd' => 9999, 'campaigns_run' => 99])->assertCreated()->assertJsonPath('data.level', 'mid');
        $this->apply(['email' => 'camps@example.com', 'ad_spend_usd' => 0, 'campaigns_run' => 100])->assertCreated()->assertJsonPath('data.level', 'pro');

        $this->apply(['email' => 'x1@example.com', 'whatsapp' => '12345'])->assertUnprocessable();
        $this->apply(['email' => 'x2@example.com', 'facebook_page' => 'not a link'])->assertUnprocessable();
        $this->apply(['email' => 'x3@example.com', 'niche' => 'weapons'])->assertUnprocessable();
        $this->apply(['email' => 'x4@example.com', 'password' => '123'])->assertUnprocessable();
        $this->apply(['email' => 'x5@example.com', 'nid_back' => null])->assertUnprocessable()->assertJsonPath('message', 'NID back side is needed: a clear photo or a PDF.');
        $this->apply(['email' => 'x6@example.com', 'nid_front' => UploadedFile::fake()->create('nid.html', 5, 'text/html')])->assertUnprocessable();
        $this->apply(['email' => 'mid@example.com'])->assertUnprocessable(); // email already used
    }

    public function test_admin_approves_and_the_partner_signs_in_with_the_level_rate(): void
    {
        $this->apply(['ad_spend_usd' => 500, 'campaigns_run' => 5]); // mid
        $user = User::where('email', 'tanvir@example.com')->first();

        $pending = $this->getJson('/api/admin/marketers?status=pending', $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(1, $pending['pending_count']);
        $this->assertSame($user->id, $pending['data'][0]['id']);

        // The NID comes first.
        $this->postJson("/api/admin/marketers/{$user->id}/approve", [], $this->h($this->admin))->assertUnprocessable()->assertJsonPath('errors.nid.0', 'The NID is not verified.');
        $this->checkNid($user);
        $this->postJson("/api/admin/marketers/{$user->id}/approve", [], $this->h($this->admin))->assertOk()
            ->assertJsonPath('data.application_status', 'approved')->assertJsonPath('data.commission_rate', 15);
        $this->login()->assertOk();

        // Admin raises the level → Pro rate; a custom rate still wins.
        $this->patchJson("/api/admin/marketers/{$user->id}/level", ['level' => 'pro'], $this->h($this->admin))->assertOk()->assertJsonPath('data.commission_rate', 20);
        $this->assertSame('admin', $user->marketerProfile()->value('level_source'));
        $this->patchJson("/api/admin/marketers/{$user->id}/commission-rate", ['rate' => 25], $this->h($this->admin))->assertOk();
        $this->getJson('/api/marketer/profile', $this->h($user->fresh()))->assertOk()->assertJsonPath('data.commission_rate', 25);
    }

    public function test_admin_rejects_with_a_reason(): void
    {
        $this->apply();
        $user = User::where('email', 'tanvir@example.com')->first();
        $this->postJson("/api/admin/marketers/{$user->id}/reject", [], $this->h($this->admin))->assertUnprocessable();
        $this->postJson("/api/admin/marketers/{$user->id}/reject", ['reason' => 'Portfolio could not be verified'], $this->h($this->admin))->assertOk();

        $this->login()->assertForbidden()->assertJsonPath('message', 'Your partner application was not approved. Reason: Portfolio could not be verified');
    }

    public function test_partner_edits_profile_and_auto_level_follows_unless_admin_set_it(): void
    {
        $this->apply(['ad_spend_usd' => 500, 'campaigns_run' => 5]);
        $user = User::where('email', 'tanvir@example.com')->first();
        $this->checkNid($user);
        $this->postJson("/api/admin/marketers/{$user->id}/approve", [], $this->h($this->admin))->assertOk();
        $h = $this->h($user->fresh());
        $details = ['name' => 'Tanvir A.', 'business_name' => 'ScaleUp', 'whatsapp' => '01811000000', 'facebook_page' => 'https://facebook.com/scaleup',
            'ad_spend_usd' => 12000, 'campaigns_run' => 20, 'niche' => 'gadgets_electronics', 'campaign_type' => 'mixed'];

        $this->post('/api/marketer/profile', $details, $h)->assertOk()->assertJsonPath('data.level', 'pro')->assertJsonPath('data.name', 'Tanvir A.');

        $this->patchJson("/api/admin/marketers/{$user->id}/level", ['level' => 'mid'], $this->h($this->admin));
        $this->post('/api/marketer/profile', $details + ['ad_spend_usd' => 50000], $h)->assertOk()->assertJsonPath('data.level', 'mid');
    }

    public function test_sign_up_is_rate_limited(): void
    {
        foreach (range(1, 5) as $i) {
            $this->apply(['email' => "spam{$i}@example.com"])->assertCreated();
        }
        $this->apply(['email' => 'spam6@example.com'])->assertStatus(429);
    }

    public function test_admin_created_marketers_keep_the_default_rate_and_others_cannot_review(): void
    {
        $old = User::factory()->create(['user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0]);
        $this->getJson('/api/marketer/profile', $this->h($old))->assertOk()
            ->assertJsonPath('data.application_status', 'approved')->assertJsonPath('data.level', null)->assertJsonPath('data.commission_rate', 20);

        $this->apply();
        $user = User::where('email', 'tanvir@example.com')->first();
        $this->postJson("/api/admin/marketers/{$user->id}/approve", [], $this->h($old))->assertForbidden();
        $this->assertSame(MarketerProfile::STATUS_PENDING, $user->marketerProfile()->value('application_status'));
    }

    public function test_rejected_form_is_saved_in_the_registration_error_log_without_the_password(): void
    {
        $this->apply(['email' => 'not-an-email', 'niche' => 'nope'])->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'niche']);

        $log = \App\Models\RegistrationErrorLog::latest('id')->firstOrFail();
        $this->assertSame('warning', $log->level);
        $this->assertStringContainsString('Partner registration', $log->message);
        $this->assertStringContainsString('niche', $log->message);
        $this->assertStringNotContainsString('secret123', (string) $log->request_data);
        // Images are recorded by name, not dumped.
        $this->assertStringContainsString('me.png', (string) $log->request_data);
    }

    public function test_server_failure_is_logged_and_the_applicant_gets_a_clear_message_with_a_reference(): void
    {
        MarketerProfile::creating(fn () => throw new \RuntimeException('Simulated database outage'));

        $res = $this->apply()->assertStatus(500)->assertJsonPath('status', 'failed');

        $log = \App\Models\RegistrationErrorLog::latest('id')->firstOrFail();
        $this->assertSame('error', $log->level);
        $this->assertStringContainsString('Simulated database outage', $log->message);
        $this->assertNotEmpty($log->stack_trace);

        // The applicant sees what happened and a code to quote, never the raw server error.
        $this->assertSame("ERR-{$log->id}", $res->json('reference'));
        $this->assertStringContainsString("ERR-{$log->id}", $res->json('message'));
        $this->assertStringNotContainsString('Simulated database outage', $res->json('message'));

        // Nothing half-saved: no account, no orphaned images.
        $this->assertFalse(User::where('email', 'tanvir@example.com')->exists());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_admin_alert_failure_does_not_fail_the_sign_up_but_is_logged(): void
    {
        $this->mock(\App\Service\NotificationService::class, fn ($m) => $m->shouldReceive('createAdminNotifications')
            ->andThrow(new \RuntimeException('Notification table locked')));

        $this->apply()->assertCreated();

        $this->assertTrue(User::where('email', 'tanvir@example.com')->exists());
        $log = \App\Models\RegistrationErrorLog::latest('id')->firstOrFail();
        $this->assertSame('warning', $log->level);
        $this->assertStringContainsString('notification failed', $log->message);
    }

    public function test_partner_sign_up_errors_show_in_the_admin_error_log_panel(): void
    {
        $this->apply(['email' => 'broken'])->assertStatus(422);

        $rows = $this->getJson('/api/error-logs/registration?search=Partner', $this->h($this->admin))->assertOk()->json('data.data');
        $this->assertNotEmpty($rows);
        $this->assertStringContainsString('Partner registration', $rows[0]['message']);
    }

    public function test_links_without_https_are_accepted_and_portfolio_is_optional(): void
    {
        $this->apply(['facebook_page' => 'facebook.com/nexomediabd', 'portfolio_url' => 'nexomedia.agency'])->assertCreated();
        $profile = User::where('email', 'tanvir@example.com')->firstOrFail()->marketerProfile;
        $this->assertSame('https://facebook.com/nexomediabd', $profile->facebook_page);
        $this->assertSame('https://nexomedia.agency', $profile->portfolio_url);

        // Empty portfolio is fine.
        $this->apply(['email' => 'second@example.com', 'portfolio_url' => ''])->assertCreated();
        $this->assertNull(User::where('email', 'second@example.com')->firstOrFail()->marketerProfile->portfolio_url);
    }

    public function test_an_image_over_the_server_limit_gets_a_clear_message(): void
    {
        $tooBig = new UploadedFile(tempnam(sys_get_temp_dir(), 'img'), 'FullSizeRender.jpeg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $res = $this->apply(['avatar' => $tooBig])->assertStatus(422);
        $this->assertStringContainsString('Marketer photo is too large', $res->json('errors.avatar.0'));
    }

    public function test_active_and_inactive_tabs_and_the_on_off_switch(): void
    {
        $on = User::factory()->create(['user_type' => 'marketer', 'banned' => 0, 'name' => 'On']);
        $off = User::factory()->create(['user_type' => 'marketer', 'banned' => 1, 'name' => 'Off']);
        $this->apply(); // a pending applicant (banned until approved): neither active nor inactive

        $active = $this->getJson('/api/admin/marketers?status=active', $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(['On'], array_column($active['data'], 'name'));
        $this->assertSame(1, $active['active_count']);
        $this->assertSame(1, $active['inactive_count']);
        $this->assertSame(['Off'], array_column($this->getJson('/api/admin/marketers?status=inactive', $this->h($this->admin))->json('data.data'), 'name'));

        // switch off / on; the older {banned} body works too
        $this->patchJson("/api/admin/marketers/{$on->id}/suspension", ['suspended' => true], $this->h($this->admin))->assertOk()->assertJsonPath('data.suspended', true);
        $this->patchJson("/api/admin/marketers/{$off->id}/suspension", ['banned' => 0], $this->h($this->admin))->assertOk()->assertJsonPath('data.suspended', false);
        $d = $this->getJson('/api/admin/marketers?status=inactive', $this->h($this->admin))->json('data');
        $this->assertSame(['On'], array_column($d['data'], 'name'));
        $this->assertSame(1, $d['active_count']);
    }
}
