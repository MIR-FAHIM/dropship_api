<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The Take Care link sent on WhatsApp: logging in with a phone number, and counting each step. */
class TakeCareLinkTest extends TestCase
{
    use RefreshDatabase;

    private function account(array $over): User
    {
        return User::factory()->create($over + ['user_type' => 'dropshipper', 'banned' => 0, 'phone' => '01712345678', 'password' => Hash::make('secret123')]);
    }

    private function phoneLogin(string $password, array $over = [])
    {
        return $this->postJson('/api/auth/login', $over + ['phone' => '01712345678', 'password' => $password]);
    }

    private function step(string $step, string $visitor, bool $guest = true, array $headers = [])
    {
        return $this->postJson('/api/activity/track', ['action' => 'take_care_link', 'step' => $step, 'visitor' => $visitor, 'guest' => $guest], $headers);
    }

    public function test_phone_login_finds_the_account_the_password_belongs_to(): void
    {
        $vendor = $this->account(['user_type' => 'vendor', 'password' => Hash::make('vendor-pass')]);
        $dropshipper = $this->account(['phone' => '+8801712345678']);

        $this->phoneLogin('secret123')->assertOk()->assertJsonPath('data.user.id', $dropshipper->id);
        $this->phoneLogin('vendor-pass')->assertOk()->assertJsonPath('data.user.id', $vendor->id);
        $this->phoneLogin('wrong-pass')->assertUnauthorized();
    }

    public function test_when_the_password_fits_several_accounts_an_active_one_of_the_right_type_wins(): void
    {
        $this->account(['banned' => 1]);
        $vendor = $this->account(['user_type' => 'vendor']);
        $dropshipper = $this->account([]);

        $this->phoneLogin('secret123')->assertOk()->assertJsonPath('data.user.id', $vendor->id);
        $this->phoneLogin('secret123', ['account_type' => 'dropshipper'])->assertOk()->assertJsonPath('data.user.id', $dropshipper->id);
    }

    public function test_an_inactive_account_still_gets_the_activation_answer_with_a_phone_number(): void
    {
        $this->account(['banned' => 1]);
        $this->phoneLogin('secret123')->assertForbidden()->assertJsonPath('message', 'You need to activate your account');
    }

    public function test_link_steps_are_counted_once_per_visitor(): void
    {
        $user = $this->account([]);
        $auth = ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];

        // Left at the login page.
        $this->step('opened', 'visitor-aaaa')->assertNoContent();
        $this->step('opened', 'visitor-aaaa')->assertNoContent();
        // Logged in and finished; the "logged_in" message was lost.
        $this->step('opened', 'visitor-bbbb');
        $this->step('form_started', 'visitor-bbbb', true, $auth);
        $this->step('submitted', 'visitor-bbbb', true, $auth);
        // Was logged in already and had sent the form before.
        $this->step('opened', 'visitor-cccc', false, $auth);
        $this->step('already_submitted', 'visitor-cccc', false, $auth);
        // Never opened the link: not part of the report.
        $this->step('submitted', 'visitor-dddd');

        $this->step('something', 'visitor-aaaa')->assertStatus(422);
        $this->step('opened', '<b>')->assertStatus(422);
        $this->assertSame(1, ActivityLog::where('user_id', $user->id)->where('subject', 'submitted')->count());

        $admin = $this->account(['user_type' => 'admin', 'role' => 'admin', 'phone' => '01799999999']);
        $this->getJson('/api/nursing/funnel', ['Authorization' => 'Bearer ' . ApiTokenService::create($admin, ['basic'])['plain']])->assertOk()
            ->assertJsonPath('data.link', ($all = [
                'opened' => 3, 'opened_logged_out' => 2, 'logged_in' => 2, 'logged_in_after_login_page' => 1,
                'already_submitted' => 1, 'form_started' => 1, 'submitted' => 1,
            ]) + ['by_channel' => [['channel' => 'whatsapp'] + $all]]);
    }
}
