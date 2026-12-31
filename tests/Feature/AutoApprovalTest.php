<?php

namespace Tests\Feature;

use App\Models\MarketerProfile;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Admin → Settings → Auto approval: one switch each for marketers, dropshippers and suppliers.
class AutoApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
    }

    private function adminHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($this->admin, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function setSwitches(array $values): void
    {
        $this->putJson('/api/admin/settings/auto-approval', $values, $this->adminHeaders())->assertOk();
    }

    private function registerDropshipper(string $email = 'drop@example.com')
    {
        return $this->postJson('/api/users/dropshipper-register', [
            'name' => 'Drop Shipper', 'email' => $email, 'phone' => '01712345678', 'password' => 'secret123',
        ]);
    }

    private function registerSupplier(string $email = 'supplier@example.com')
    {
        return $this->postJson('/api/vendors/register', [
            'name' => 'Supplier', 'email' => $email, 'password' => 'secret123', 'shop_name' => 'Good Shop',
        ]);
    }

    private function applyMarketer(string $email = 'partner@example.com')
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $nid = fn () => \Illuminate\Http\UploadedFile::fake()->create('nid.pdf', 20, 'application/pdf');

        return $this->post('/api/partner/apply', [
            'name' => 'Partner', 'email' => $email, 'password' => 'secret123', 'whatsapp' => '+880 1711-000000',
            'facebook_page' => 'https://facebook.com/p', 'ad_spend_usd' => 100, 'campaigns_run' => 3,
            'niche' => MarketerProfile::NICHES[0], 'campaign_type' => MarketerProfile::CAMPAIGN_TYPES[0],
            'nid_front' => $nid(), 'nid_back' => $nid(),
        ], ['Accept' => 'application/json']);
    }

    private function login(string $email)
    {
        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'secret123']);
    }

    public function test_only_admins_can_read_or_change_the_switches_and_they_start_off(): void
    {
        $this->getJson('/api/admin/settings/auto-approval', $this->adminHeaders())->assertOk()
            ->assertJsonPath('data.marketer', false)->assertJsonPath('data.dropshipper', false)->assertJsonPath('data.supplier', false);

        $other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $h = ['Authorization' => 'Bearer ' . ApiTokenService::create($other, ['basic'])['plain'], 'Accept' => 'application/json'];
        $this->putJson('/api/admin/settings/auto-approval', ['dropshipper' => true], $h)->assertForbidden();

        $this->putJson('/api/admin/settings/auto-approval', ['supplier' => true], $this->adminHeaders())->assertOk()
            ->assertJsonPath('data.supplier', true)->assertJsonPath('data.dropshipper', false);
    }

    public function test_switches_off_new_accounts_wait_for_an_admin(): void
    {
        $this->registerDropshipper()->assertCreated()->assertJsonPath('data.approved', false);
        $this->registerSupplier()->assertCreated()->assertJsonPath('data.approved', false);
        $this->applyMarketer()->assertCreated()->assertJsonPath('data.approved', false);

        $this->login('drop@example.com')->assertStatus(403);
        $this->login('supplier@example.com')->assertStatus(403);
        $this->login('partner@example.com')->assertStatus(403)->assertJsonPath('errors.application_status', 'pending');

        $waiting = $this->getJson('/api/admin/settings/auto-approval', $this->adminHeaders())->json('data.waiting');
        $this->assertSame(['marketer' => 1, 'dropshipper' => 1, 'supplier' => 1], $waiting);
    }

    public function test_each_switch_approves_only_its_own_role_at_registration(): void
    {
        $this->setSwitches(['marketer' => true]);

        $this->applyMarketer()->assertCreated()->assertJsonPath('data.approved', true)
            ->assertJsonPath('data.application_status', MarketerProfile::STATUS_APPROVED);
        $this->login('partner@example.com')->assertOk();

        // Dropshipper and supplier switches are still off.
        $this->registerDropshipper()->assertJsonPath('data.approved', false);
        $this->login('drop@example.com')->assertStatus(403);

        $this->setSwitches(['dropshipper' => true, 'supplier' => true]);
        $this->registerDropshipper('drop2@example.com')->assertJsonPath('data.approved', true);
        $this->login('drop2@example.com')->assertOk();

        $this->registerSupplier()->assertJsonPath('data.approved', true);
        $this->login('supplier@example.com')->assertOk();
        $this->assertTrue((bool) Vendor::whereHas('user', fn ($q) => $q->where('email', 'supplier@example.com'))->value('is_active'));
    }

    public function test_switch_turned_on_later_lets_waiting_accounts_sign_in(): void
    {
        $this->registerDropshipper();
        $this->applyMarketer();
        $this->login('drop@example.com')->assertStatus(403);

        $this->setSwitches(['dropshipper' => true, 'marketer' => true]);

        $this->login('drop@example.com')->assertOk();
        $this->login('partner@example.com')->assertOk();
        $this->assertSame(MarketerProfile::STATUS_APPROVED, MarketerProfile::whereHas('user', fn ($q) => $q->where('email', 'partner@example.com'))->value('application_status'));
    }

    public function test_accounts_an_admin_closed_or_rejected_stay_closed(): void
    {
        // Approved by an admin, later deactivated: never reopened automatically.
        $this->registerDropshipper();
        $user = User::where('email', 'drop@example.com')->firstOrFail();
        $user->update(['banned' => 0]);
        $user->update(['banned' => 1]);

        // Partner application rejected by an admin.
        $this->applyMarketer();
        $partner = User::where('email', 'partner@example.com')->firstOrFail();
        $this->postJson("/api/admin/marketers/{$partner->id}/reject", ['reason' => 'Not a fit'], $this->adminHeaders())->assertOk();

        // Old inactive account from before this feature (never flagged as waiting).
        User::factory()->create(['email' => 'old@example.com', 'user_type' => 'dropshipper', 'banned' => 1, 'password' => bcrypt('secret123')]);

        $this->setSwitches(['dropshipper' => true, 'marketer' => true, 'supplier' => true]);

        $this->login('drop@example.com')->assertStatus(403);
        $this->login('partner@example.com')->assertStatus(403)->assertJsonPath('errors.application_status', 'rejected');
        $this->login('old@example.com')->assertStatus(403);
    }
}
