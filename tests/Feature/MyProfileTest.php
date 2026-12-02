<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserEditLog;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Reseller panel → Profile → Info and Contact tabs. */
class MyProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reseller = User::factory()->create([
            'user_type' => 'dropshipper', 'banned' => 0, 'name' => 'Fahim', 'phone' => '01782084390', 'role' => 'dropshipper',
        ]);
    }

    private function h(?User $u = null): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u ?? $this->reseller, ['basic'])['plain']];
    }

    public function test_dropshipper_edits_info_and_contact(): void
    {
        $this->putJson('/api/me/profile/info', ['name' => 'Fahim Main', 'business_name' => 'Fahim Shop', 'address' => 'Uttara 10'], $this->h())
            ->assertOk()->assertJsonPath('data.business_name', 'Fahim Shop');

        $this->putJson('/api/me/profile/contact', [
            'support_phone' => '+880 1711-223344', 'whatsapp_number' => '01811223344', 'show_support_on_invoice' => true,
        ], $this->h())->assertOk()
            ->assertJsonPath('data.support_phone', '01711223344')
            ->assertJsonPath('data.show_support_on_invoice', true);

        $this->getJson('/api/me/profile', $this->h())->assertOk()
            ->assertJsonPath('data.name', 'Fahim Main')
            ->assertJsonPath('data.whatsapp_number', '01811223344');
        $this->assertSame(2, UserEditLog::where('user_id', $this->reseller->id)->count());
    }

    public function test_validation_and_fields_that_cannot_be_changed_here(): void
    {
        // Shop / page name is required for a dropshipper.
        $this->putJson('/api/me/profile/info', ['name' => 'Fahim', 'business_name' => ''], $this->h())->assertStatus(422);
        // Bad number, and "show on invoice" without a number.
        $this->putJson('/api/me/profile/contact', ['support_phone' => '12345', 'show_support_on_invoice' => false], $this->h())->assertStatus(422);
        $this->putJson('/api/me/profile/contact', ['support_phone' => '', 'show_support_on_invoice' => true], $this->h())->assertStatus(422);

        // Login phone, email, role and ban are ignored.
        $this->putJson('/api/me/profile/info', [
            'name' => 'Fahim', 'business_name' => 'Shop', 'phone' => '01999999999', 'email' => 'x@y.com', 'role' => 'admin', 'banned' => 1, 'user_type' => 'admin',
        ], $this->h())->assertOk();
        $fresh = $this->reseller->fresh();
        $this->assertSame('01782084390', $fresh->phone);
        $this->assertSame('dropshipper', $fresh->user_type);
        $this->assertSame('dropshipper', $fresh->role);
        $this->assertSame(0, (int) $fresh->banned);
        $this->assertNotSame('x@y.com', $fresh->email);

        $this->getJson('/api/me/profile')->assertStatus(401);
    }
}
