<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Service\ApiTokenService;
use App\Service\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Reseller panel notifications: only your own, and never the admin alerts. */
class NotificationAudienceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $reseller;
    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->reseller = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->other = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain']];
    }

    private function note(User $to, string $title): Notification
    {
        return Notification::create(['title' => $title, 'subtitle' => '-', 'send_to' => $to->id, 'is_seen' => false, 'type' => 'order', 'is_active' => true, 'module' => 'order']);
    }

    public function test_admin_alerts_are_marked_admin_and_hidden_from_the_reseller_panel(): void
    {
        app(NotificationService::class)->createAdminNotifications(['title' => 'New Wallet Recharge Request', 'subtitle' => '-', 'is_seen' => false, 'type' => 'payment', 'is_active' => true, 'module' => 'wallet']);
        $this->note($this->admin, 'Your own order update');

        $this->assertSame('admin', Notification::where('title', 'New Wallet Recharge Request')->value('audience'));
        $this->assertSame('user', Notification::where('title', 'Your own order update')->value('audience'));

        // Reseller panel opened with the admin account: only the account's own updates.
        $data = $this->getJson("/api/notifications/user/{$this->admin->id}?audience=user", $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(['Your own order update'], collect($data['notifications']['data'])->pluck('title')->all());
        $this->assertSame(1, $data['summary']['total_count']);

        // Mark all as read in the reseller panel leaves the admin inbox alone.
        $this->patchJson("/api/notifications/mark-all-read/{$this->admin->id}?audience=user", [], $this->h($this->admin))->assertOk();
        $this->assertFalse((bool) Notification::where('title', 'New Wallet Recharge Request')->value('is_seen'));
    }

    public function test_users_only_read_and_change_their_own_notifications(): void
    {
        $mine = $this->note($this->reseller, 'Order shipped');
        $theirs = $this->note($this->other, 'Their order');

        $this->getJson("/api/notifications/user/{$this->reseller->id}", $this->h($this->reseller))->assertOk()
            ->assertJsonPath('data.summary.total_count', 1);
        $this->getJson("/api/notifications/user/{$this->other->id}", $this->h($this->reseller))->assertStatus(403);
        $this->patchJson("/api/notifications/mark-all-read/{$this->other->id}", [], $this->h($this->reseller))->assertStatus(403);
        $this->patchJson("/api/notifications/read-unread/{$theirs->id}", ['is_seen' => true], $this->h($this->reseller))->assertStatus(404);
        $this->assertFalse((bool) $theirs->fresh()->is_seen);

        $this->patchJson("/api/notifications/read-unread/{$mine->id}", ['is_seen' => true], $this->h($this->reseller))->assertOk();
        $this->assertTrue((bool) $mine->fresh()->is_seen);

        // Everyone's notifications: admins only.
        $this->getJson('/api/notifications/all-list', $this->h($this->reseller))->assertStatus(403);
        $this->getJson('/api/notifications/all-list', $this->h($this->admin))->assertOk();
        $this->getJson("/api/notifications/user/{$this->reseller->id}", $this->h($this->admin))->assertOk();
    }
}
