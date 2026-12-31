<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Models\WalletTopup;
use App\Service\ApiTokenService;
use App\Service\FirebasePushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// A wallet recharge pushes to the admins; the admin's answer pushes to the dropshipper.
class WalletRechargePushTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{user_id:int, title:string, body:string, data:array}> */
    private array $pushes = [];
    private bool $down = false;
    private User $admin;
    private User $dropshipper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(FirebasePushNotificationService::class, new class($this->pushes, $this->down) extends FirebasePushNotificationService {
            public function __construct(private array &$log, private bool &$down) {}
            public function sendToUser(User $user, string $title, string $body, array $data = []): array
            {
                if ($this->down) {
                    throw new \RuntimeException('FCM down');
                }
                $this->log[] = ['user_id' => $user->id, 'title' => $title, 'body' => $body, 'data' => $data];
                return ['success' => true];
            }
        });

        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0, 'device_token' => 'admin-phone']);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'name' => 'Rahim', 'device_token' => 'rahim-phone']);
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    private function recharge(string $trx): WalletTopup
    {
        $this->postJson('/api/wallet/topup', ['amount' => 500, 'payment_method' => 'bkash', 'trx_id' => $trx], $this->headers($this->dropshipper))->assertCreated();

        return WalletTopup::where('trx_id', $trx)->firstOrFail();
    }

    public function test_a_recharge_pushes_to_admins_only(): void
    {
        $topup = $this->recharge('TRX1');

        $this->assertCount(1, $this->pushes);
        $this->assertSame($this->admin->id, $this->pushes[0]['user_id']);
        $this->assertSame('New Wallet Recharge Request', $this->pushes[0]['title']);
        $this->assertSame('Rahim submitted wallet recharge of 500.00 BDT via bkash (Trx: TRX1).', $this->pushes[0]['body']);
        $this->assertSame(['type' => 'wallet_recharge', 'topup_id' => (string) $topup->id, 'user_id' => (string) $this->dropshipper->id], $this->pushes[0]['data']);

        $bell = Notification::where('send_to', $this->admin->id)->sole();
        $this->assertSame(['admin', 'wallet', $this->dropshipper->id], [$bell->audience, $bell->module, (int) $bell->created_by]);
        $this->assertSame(1, Notification::where('send_to', $this->dropshipper->id)->where('title', 'Recharge Request Submitted')->count());
    }

    public function test_approving_and_rejecting_push_to_the_dropshipper(): void
    {
        $yes = $this->recharge('TRX1');
        $no = $this->recharge('TRX2');
        $this->pushes = [];

        $this->postJson("/api/wallet/topup/{$yes->id}/approve", [], $this->headers($this->admin))->assertOk();
        $this->postJson("/api/wallet/topup/{$no->id}/reject", ['reason' => 'Money not received'], $this->headers($this->admin))->assertOk();

        $this->assertSame([$this->dropshipper->id, $this->dropshipper->id], array_column($this->pushes, 'user_id'));
        $this->assertSame(['Wallet Recharge Approved', 'Wallet Recharge Rejected'], array_column($this->pushes, 'title'));
        $this->assertStringContainsString('Money not received', $this->pushes[1]['body']);
        $this->assertStringEndsWith('/app/billing/payments', $this->pushes[0]['data']['url']);
        $this->assertSame('/app/billing/payments', Notification::where('title', 'Wallet Recharge Approved')->sole()->link);

        // Refused a second time: nothing changes, so no second push.
        $this->postJson("/api/wallet/topup/{$yes->id}/approve", [], $this->headers($this->admin))->assertStatus(400);
        $this->assertCount(2, $this->pushes);
    }

    public function test_a_push_failure_stops_nothing(): void
    {
        $this->down = true;
        $topup = $this->recharge('TRX1');
        $this->postJson("/api/wallet/topup/{$topup->id}/approve", [], $this->headers($this->admin))->assertOk();

        $this->assertSame('approved', $topup->fresh()->status);
        $this->assertSame(1, Notification::where('title', 'Wallet Recharge Approved')->count());
    }
}
