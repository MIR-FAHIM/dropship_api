<?php

namespace Tests\Feature;

use App\Models\LoginError;
use App\Models\LoginSuccessLog;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoginHelpTest extends TestCase
{
    use RefreshDatabase;

    private function person(array $extra = []): User
    {
        return User::factory()->create($extra + [
            'user_type' => 'dropshipper', 'role' => 'dropshipper', 'banned' => 0, 'password' => Hash::make('right-pass'),
        ]);
    }

    private function login(array $identifier, string $password)
    {
        return $this->withHeaders(['Authorization' => ''])->postJson('/api/auth/login', $identifier + ['password' => $password]);
    }

    private function help(string $query = '')
    {
        $admin = User::where('user_type', 'admin')->first()
            ?? User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);

        return $this->withToken(ApiTokenService::create($admin, ['basic'], 1, 'test')['plain'])
            ->getJson('/api/support-tickets/login-help' . $query)->assertOk();
    }

    public function test_wrong_password_puts_a_person_on_the_list_and_signing_in_takes_them_off(): void
    {
        $user = $this->person(['phone' => '01711111111']);
        $this->login(['phone' => '01711111111'], 'wrong-1')->assertUnauthorized();
        $this->login(['email' => $user->email], 'wrong-2')->assertUnauthorized();
        $this->login(['phone' => '01999999999'], 'no-account')->assertUnauthorized();

        $this->help()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.people.0.user_id', $user->id)
            ->assertJsonPath('data.people.0.phone', '01711111111')
            ->assertJsonPath('data.people.0.attempts', 2)
            ->assertJsonPath('data.people.0.messaged_at', null);

        $this->login(['phone' => '01711111111'], 'right-pass')->assertOk();
        $this->help()->assertJsonPath('data.total', 0);

        // Trouble again later: back on the list, counting only the new attempts.
        $this->travel(5)->minutes();
        $this->login(['phone' => '01711111111'], 'wrong-3')->assertUnauthorized();
        $this->help()->assertJsonPath('data.total', 1)->assertJsonPath('data.people.0.attempts', 1);
    }

    public function test_an_admin_opening_the_account_does_not_take_the_person_off(): void
    {
        $user = $this->person();
        $this->login(['email' => $user->email], 'wrong-1');
        LoginSuccessLog::create(['user_id' => $user->id, 'login_type' => 'login_as_dropshipper', 'logged_in_at' => now()->addMinute()]);

        $this->help()->assertJsonPath('data.total', 1);
    }

    public function test_signing_in_to_another_account_on_the_same_phone_takes_the_person_off(): void
    {
        $this->person(['phone' => '01722222222']);
        $this->person(['phone' => '+8801722222222', 'password' => Hash::make('second-pass')]);

        $this->login(['phone' => '01722222222'], 'wrong-1')->assertUnauthorized();
        $this->help()->assertJsonPath('data.total', 1);

        $this->login(['phone' => '01722222222'], 'second-pass')->assertOk();
        $this->help()->assertJsonPath('data.total', 0);
    }

    public function test_whatsapp_message_and_password_reset_show_on_the_row(): void
    {
        $user = $this->person(['phone' => '01733333333']);
        $this->login(['phone' => '01733333333'], 'wrong-1');
        $this->help();

        $this->postJson('/api/admin/whatsapp/templates/use', [
            'target_type' => 'user', 'target_id' => $user->id, 'channel' => 'wa_link', 'body' => 'Do you need help?',
        ])->assertCreated();
        $this->postJson("/api/users/{$user->id}/reset-password", [
            'password' => 'fresh-pass', 'password_confirmation' => 'fresh-pass',
        ])->assertOk();

        $res = $this->help()->assertJsonPath('data.total', 1)->assertJsonPath('data.not_messaged', 0);
        $this->assertNotNull($res->json('data.people.0.messaged_at'));
        $this->assertNotNull($res->json('data.people.0.messaged_by'));
        $this->assertNotNull($res->json('data.people.0.password_reset_at'));

        $this->login(['phone' => '01733333333'], 'fresh-pass')->assertOk();
        $this->help()->assertJsonPath('data.total', 0);
    }

    public function test_period_staff_and_access(): void
    {
        $old = $this->person();
        LoginError::create(['user_id' => $old->id, 'level' => 'warning', 'message' => 'Incorrect password', 'created_at' => now()->subDays(10)]);
        $staff = $this->person(['user_type' => 'admin', 'role' => 'admin']);
        LoginError::create(['user_id' => $staff->id, 'level' => 'warning', 'message' => 'Incorrect password', 'created_at' => now()]);

        $this->help('?days=30')->assertJsonPath('data.total', 1);
        $this->help('?days=7')->assertJsonPath('data.total', 0);

        $this->withToken(ApiTokenService::create($old, ['basic'], 1, 'test')['plain'])
            ->getJson('/api/support-tickets/login-help')->assertForbidden();
    }
}
