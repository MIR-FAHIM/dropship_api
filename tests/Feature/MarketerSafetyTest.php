<?php

namespace Tests\Feature;

use App\Models\FreelanceHire;
use App\Models\FreelanceHirePayment;
use App\Models\FreelanceHireReport;
use App\Models\MarketerDocument;
use App\Models\MarketerProfile;
use App\Models\Notification;
use App\Models\SafeAccessLog;
use App\Models\SafeAccessSession;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletTopup;
use App\Service\ApiTokenService;
use App\Service\CashflowReportService;
use App\Service\OrderAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Marketer papers, daily ad results, payout slips, recharge charges, safe access and the campaign map.
class MarketerSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private User $shihab;
    private User $rafi;
    private User $dropshipper;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->admin = User::factory()->create(['name' => 'Boss', 'user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->manager = User::factory()->create(['user_type' => 'admin panel', 'role' => 'product manager', 'banned' => 0]);
        $this->shihab = $this->expert('Shihab Karwan', 'Pixel Tiger Agency', 'Shihab');
        $this->rafi = $this->expert('Rafi Uddin', 'Blue Ocean Ads', 'Rafi');
        $this->dropshipper = User::factory()->create(['name' => 'Nabila Rahman', 'user_type' => 'dropshipper', 'banned' => 0, 'business_name' => 'Nabila Fashion House', 'phone' => '01822222222']);
    }

    private function expert(string $name, string $business, string $first): User
    {
        $u = User::factory()->create(['name' => $name, 'business_name' => $business, 'user_type' => 'marketer', 'role' => 'marketer', 'banned' => 0]);
        MarketerProfile::create(['user_id' => $u->id, 'application_status' => 'approved', 'freelance_listed' => true, 'skills' => ['ad_marketer'], 'display_name' => $first,
            'platforms' => ['facebook'], 'fee_model' => 'flat', 'fee_flat' => 100, 'base_dollar_rate' => 145, 'min_daily_budget_usd' => 2])->forceFill(['freelance_verified_at' => now()])->save();

        return $u;
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function job(array $over = []): FreelanceHire
    {
        return FreelanceHire::create($over + ['dropshipper_id' => $this->dropshipper->id, 'freelancer_id' => $this->shihab->id, 'mode' => 'admin', 'skill' => 'ad_marketer', 'title' => 'Ads with Shihab',
            'brief' => 'Sales ads', 'status' => 'active', 'assign_status' => 'accepted', 'accepted_at' => now()->subDays(4),
            'details' => ['platform' => 'facebook', 'campaign' => 'purchase', 'daily_budget_usd' => 5, 'days' => 10, 'product_name' => 'Smart Watch', 'product_id' => null]]);
    }

    private function report(FreelanceHire $hire, array $over = [], ?User $by = null)
    {
        return $this->post("/api/marketer/freelance/hires/{$hire->id}/reports", $over + ['report_date' => now('Asia/Dhaka')->toDateString(), 'images' => [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.png')],
            'note' => 'Good day. Pixel Tiger Agency 01711111111', 'spend_usd' => 4.5, 'reach' => 12000, 'clicks' => 340, 'results' => 9, 'cost_per_result' => 0.5, 'roas' => 3.2, 'masked' => 1], $this->h($by ?? $this->shihab));
    }

    public function test_papers_are_private_and_checked_by_an_admin(): void
    {
        $h = $this->h($this->shihab);
        $give = fn (string $type, array $body = []) => $this->post('/api/marketer/documents', ['type' => $type] + ($body ?: ['file' => UploadedFile::fake()->image('nid.png')]), $h);
        $give('nid_front')->assertCreated()->assertJsonPath('data.nid_given', false);
        $give('nid_back')->assertCreated()->assertJsonPath('data.nid_given', true)->assertJsonPath('data.nid_checked', false);
        $give('portfolio', ['value' => 'linkedin.com/in/shihab'])->assertCreated();
        $give('portfolio')->assertUnprocessable();
        $give('etin', ['value' => '123'])->assertUnprocessable();
        $give('passport')->assertUnprocessable();
        $give('trade_license', ['file' => UploadedFile::fake()->create('x.html', 4, 'text/html')])->assertUnprocessable();

        $doc = MarketerDocument::where('type', 'nid_front')->first();
        Storage::disk('local')->assertExists($doc->file);
        Storage::disk('local')->assertExists("marketer-documents/{$this->shihab->id}/.htaccess");
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringNotContainsString($doc->file, $this->getJson('/api/marketer/documents', $h)->getContent());

        // Only the owner and an accounts admin can open it.
        $this->get("/api/marketer/documents/{$doc->id}/file", $h)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get("/api/marketer/documents/{$doc->id}/file", $this->h($this->rafi))->assertNotFound();
        $this->get("/api/admin/marketers/documents/{$doc->id}/file", $this->h($this->admin))->assertOk();
        foreach ([$this->dropshipper, $this->manager, $this->rafi] as $other) {
            $this->getJson("/api/admin/marketers/documents/{$doc->id}/file", $this->h($other))->assertForbidden();
            $this->getJson("/api/admin/marketers/{$this->shihab->id}/documents", $this->h($other))->assertForbidden();
        }
        $this->assertTrue(SafeAccessLog::where('admin_id', $this->admin->id)->where('action', 'document opened')->exists());

        // Verify and reject
        $this->patchJson("/api/admin/marketers/documents/{$doc->id}", ['status' => 'rejected'], $this->h($this->admin))->assertUnprocessable();
        $this->patchJson("/api/admin/marketers/documents/{$doc->id}", ['status' => 'rejected', 'reason' => 'Blurry'], $this->h($this->admin))->assertOk()->assertJsonPath('data.nid_given', false);
        $this->assertTrue(Notification::where('send_to', $this->shihab->id)->where('title', 'Document not accepted')->exists());
        $old = $doc->file;
        $give('nid_front')->assertCreated();
        Storage::disk('local')->assertMissing($old);
        foreach (MarketerDocument::whereIn('type', ['nid_front', 'nid_back'])->pluck('id') as $id) {
            $this->patchJson("/api/admin/marketers/documents/{$id}", ['status' => 'approved'], $this->h($this->admin))->assertOk();
        }
        $this->deleteJson("/api/marketer/documents/{$doc->id}", [], $h)->assertUnprocessable();
        $this->deleteJson('/api/marketer/documents/' . MarketerDocument::where('type', 'portfolio')->value('id'), [], $h)->assertOk();

        // The dropshipper sees only a badge, and the full name only when an admin turned masking off.
        $see = fn () => collect($this->getJson('/api/dropshipper/freelance/experts', $this->h($this->dropshipper))->assertOk()->json('data.experts'))->firstWhere('display_name', 'Shihab');
        $this->assertSame(['nid'], $see()['badges']);
        $this->assertNull($see()['full_name']);
        $this->patchJson("/api/admin/freelance/experts/{$this->shihab->id}", ['mask_identity' => false], $this->h($this->admin))->assertOk();
        $this->assertSame('Pixel Tiger Agency', $see()['full_name']);
    }

    public function test_daily_results_go_to_the_admin_first_and_then_to_the_dropshipper(): void
    {
        $hire = $this->job();
        $see = fn () => $this->getJson("/api/dropshipper/freelance/hires/{$hire->id}", $this->h($this->dropshipper))->assertOk()->json('data.reports');
        $this->report($hire, ['masked' => 0])->assertUnprocessable();
        $this->report($hire, ['images' => []])->assertUnprocessable();
        $this->report($hire, ['report_date' => now('Asia/Dhaka')->addDay()->toDateString()])->assertUnprocessable();
        $this->report($hire, ['report_date' => now('Asia/Dhaka')->subDays(9)->toDateString()])->assertUnprocessable();
        $this->report($hire, [], $this->rafi)->assertNotFound();

        $this->assertSame(3, $this->getJson('/api/admin/freelance/reports', $this->h($this->manager))->assertOk()->json('data.missing.0.missing_days'));
        $mine = $this->report($hire)->assertCreated()->json('data.reports');
        $this->assertSame('pending', $mine['rows'][0]['status']);
        $this->assertTrue($mine['state']['today_done']);
        $this->assertSame([], $see()['rows']);
        $this->assertArrayNotHasKey('waiting', $see());

        $list = $this->getJson('/api/admin/freelance/reports', $this->h($this->manager))->assertOk()->json('data');
        $this->assertSame([1, 3], [$list['waiting'], $list['missing'][0]['missing_days']]); // today's results do not hide the days before
        $this->assertSame('Pixel Tiger Agency', $list['reports']['data'][0]['by']);
        $id = $list['reports']['data'][0]['id'];
        foreach ($list['missing'][0]['missing'] as $day) {
            $this->report($hire, ['report_date' => $day])->assertCreated();
        }
        $this->assertSame([], $this->getJson('/api/admin/freelance/reports', $this->h($this->manager))->json('data.missing'));
        $this->patchJson("/api/admin/freelance/reports/{$id}", ['approve' => false], $this->h($this->manager))->assertUnprocessable();
        $this->patchJson("/api/admin/freelance/reports/{$id}", ['approve' => true], $this->h($this->manager))->assertOk();
        $this->assertTrue(Notification::where('send_to', $this->dropshipper->id)->where('link', "/app/my-hires?open={$hire->id}")->exists());

        $row = $see()['rows'][0];
        $this->assertCount(2, $row['images']);
        $this->assertEquals([4.5, 12000, 9], [$row['spend_usd'], $row['reach'], $row['results']]);
        $this->assertSame('Good day. •••', $row['note']);
        $this->assertStringNotContainsString('Pixel', json_encode($see()));
        $this->assertArrayNotHasKey('marketer_id', $row);
        $this->deleteJson("/api/marketer/freelance/hires/{$hire->id}/reports/{$id}", [], $this->h($this->shihab))->assertUnprocessable();

        // One that was not accepted can be deleted and sent again.
        $this->report($hire, ['report_date' => now('Asia/Dhaka')->subDay()->toDateString()])->assertCreated();
        $second = FreelanceHireReport::latest('id')->first();
        $this->patchJson("/api/admin/freelance/reports/{$second->id}", ['approve' => false, 'reason' => 'Your phone number is visible'], $this->h($this->admin))->assertOk();
        $this->assertCount(1, $see()['rows']);
        $this->deleteJson("/api/marketer/freelance/hires/{$hire->id}/reports/{$second->id}", [], $this->h($this->shihab))->assertOk();
        Storage::disk('public')->assertMissing($second->images[0]);

        // An admin can send them for the expert; they are checked already.
        $this->post("/api/admin/freelance/experts/{$this->shihab->id}/act/hires/{$hire->id}/reports", ['report_date' => now('Asia/Dhaka')->subDay()->toDateString(), 'images' => [UploadedFile::fake()->image('c.png')], 'masked' => 1], $this->h($this->manager))->assertCreated();
        $this->assertCount(2, $see()['rows']);

        $hire->update(['status' => 'completed']);
        $this->report($hire)->assertUnprocessable();
    }

    public function test_marketer_sees_one_payout_list_with_slips(): void
    {
        $hire = $this->job();
        $pay = FreelanceHirePayment::create(['hire_id' => $hire->id, 'marketer_id' => $this->shihab->id, 'direction' => 'out', 'amount' => 725, 'method' => 'bank', 'trx_id' => 'BNK1', 'paid_at' => now()]);
        FreelanceHirePayment::create(['hire_id' => $hire->id, 'marketer_id' => $this->shihab->id, 'direction' => 'out', 'amount' => 99, 'method' => 'bank', 'trx_id' => 'BNK2', 'paid_at' => now(), 'voided_at' => now()]);
        $h = $this->h($this->shihab);
        $this->post("/api/admin/marketers/payouts/job/{$pay->id}/slip", ['slip' => UploadedFile::fake()->create('slip.pdf', 30, 'application/pdf')], $this->h($this->admin))->assertOk();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $data = $this->getJson('/api/marketer/payouts', $h)->assertOk()->json('data');
        $this->assertCount(1, $data['payouts']);
        $this->assertEquals([725, 'paid', 'Smart Watch', 'BNK1', true, 725], [$data['payouts'][0]['amount'], $data['payouts'][0]['status'], $data['payouts'][0]['product_name'], $data['payouts'][0]['trx_id'], $data['payouts'][0]['has_slip'], $data['received']]);
        foreach (['Nabila', 'markup', 'charge', 'profit'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, json_encode($data));
        }
        $this->get("/api/marketer/payouts/job/{$pay->id}/slip", $h)->assertOk();
        $this->get("/api/marketer/payouts/job/{$pay->id}/slip", $this->h($this->rafi))->assertNotFound();
        $this->getJson("/api/admin/marketers/payouts/job/{$pay->id}/slip", $this->h($this->dropshipper))->assertForbidden();
        $this->assertCount(2, $this->getJson("/api/admin/marketers/{$this->shihab->id}/money", $this->h($this->admin))->assertOk()->json('data.payouts'));
    }

    public function test_charge_of_a_recharge_is_set_by_the_admin_and_stays_out_of_the_wallet(): void
    {
        $h = $this->h($this->dropshipper);
        $topup = fn (array $b) => $this->postJson('/api/wallet/topup', $b + ['amount' => 10000, 'payment_method' => 'bkash', 'trx_id' => uniqid('T')], $h);
        $methods = fn () => collect($this->getJson('/api/wallet/topup/methods', $h)->assertOk()->json('data'))->keyBy('method');
        $this->assertSame(['bkash', 'nagad', 'rocket'], $methods()->keys()->all());
        $topup(['charge' => 0])->assertCreated();

        $row = fn (string $m, array $o = []) => $o + ['method' => $m, 'on' => true, 'type' => 'percent', 'value' => 2, 'pay_to' => null];
        $save = fn (array $rows, ?User $by = null) => $this->putJson('/api/admin/settings/deposit-charges', ['methods' => $rows], $this->h($by ?? $this->admin));
        $save([$row('bkash')], $this->manager)->assertForbidden();
        $save([$row('bkash', ['value' => 50])])->assertUnprocessable();
        $save([$row('bank_npsb', ['type' => 'fixed', 'value' => 15])])->assertUnprocessable(); // no account to pay to
        $save([$row('bkash'), $row('bank_npsb', ['type' => 'fixed', 'value' => 15, 'pay_to' => 'City Bank 123'])])->assertOk();
        $this->assertSame(['bkash', 'nagad', 'rocket', 'bank_npsb'], $methods()->keys()->all());

        $topup(['charge' => 0])->assertUnprocessable(); // the page shows an old charge
        $topup(['payment_method' => 'bank_rtgs', 'charge' => 0])->assertUnprocessable(); // not on
        $hire = $this->job();
        $id = $topup(['charge' => 200, 'trx_id' => 'BK200', 'hire_id' => $hire->id])->assertCreated()->assertJsonPath('data.charge_rule', '2%')->json('data.id');
        $this->assertEquals(15, $topup(['payment_method' => 'bank_npsb', 'charge' => 15])->assertCreated()->json('data.charge'));
        $this->assertEquals(0, $topup([])->assertCreated()->json('data.charge')); // an older app that showed no charge

        $this->postJson("/api/wallet/topup/{$id}/approve", [], $this->h($this->admin))->assertOk();
        $wallet = fn () => app(OrderAccountingService::class)->calculateUserBalances($this->dropshipper->id)['available_balance'];
        $this->assertEquals(10000, $wallet());
        $this->assertSame(1, Transaction::where('type', 'topup_charge')->where('ref_id', $id)->where('amount', 200)->count());
        $cash = app(CashflowReportService::class)->build();
        $this->assertEquals([10200, 200], [$cash['summary']['cash_in'], collect($cash['cash_in'])->firstWhere('key', 'topup_charge')['amount']]);
        $this->assertEquals(200, $cash['position']['platform_own']);
        $money = $this->getJson("/api/admin/marketers/{$this->shihab->id}/money", $this->h($this->admin))->assertOk()->json('data');
        $this->assertEquals([10000, 200, 1], [$money['deposit_total'], $money['charge_total'], count($money['deposits'])]);

        // Taken back: the charge goes too. Approved without the charge when only the recharge came.
        $this->postJson("/api/wallet/topup/{$id}/reject", ['reason' => 'Not found'], $this->h($this->admin))->assertOk();
        $this->assertEquals([0, 0], [$wallet(), app(CashflowReportService::class)->build()['summary']['cash_in']]);
        $this->postJson("/api/wallet/topup/{$id}/approve", ['no_charge' => true], $this->h($this->admin))->assertOk();
        $this->assertEquals([10000, 0], [app(CashflowReportService::class)->build()['summary']['cash_in'], WalletTopup::find($id)->charge]);
        $this->assertSame('reversed', Transaction::where('type', 'topup_charge')->where('ref_id', $id)->value('status'));
    }

    public function test_safe_access_reads_first_and_writes_everything_down(): void
    {
        $hire = $this->job();
        foreach ([$this->manager, $this->dropshipper, $this->rafi] as $other) {
            $this->postJson("/api/admin/marketers/{$this->shihab->id}/safe-access", [], $this->h($other))->assertForbidden();
        }
        $this->postJson("/api/admin/marketers/{$this->dropshipper->id}/safe-access", [], $this->h($this->admin))->assertNotFound();
        $open = $this->postJson("/api/admin/marketers/{$this->shihab->id}/safe-access", [], $this->h($this->admin))->assertOk()->json('data');
        $h = ['Authorization' => "Bearer {$open['token']}", 'Accept' => 'application/json'];
        $write = fn () => $this->postJson("/api/marketer/freelance/hires/{$hire->id}/updates", ['body' => 'Campaign is live'], $h);

        $this->getJson('/api/marketer/safe-access', $h)->assertOk()->assertJsonPath('data.mode', 'read')->assertJsonPath('data.admin', 'Boss');
        $this->getJson('/api/marketer/freelance/hires', $h)->assertOk();
        $write()->assertForbidden();
        $this->assertSame(0, $hire->updates()->count());
        $this->patchJson('/api/marketer/safe-access', ['mode' => 'full'], $h)->assertOk()->assertJsonPath('data.mode', 'full');
        $write()->assertCreated();
        $this->postJson('/api/marketer/payment-accounts', ['method' => 'bkash', 'account_no' => '01711111111'], $h)->assertCreated();
        $this->getJson('/api/admin/marketers', $h)->assertForbidden(); // it is the marketer's panel, not the admin's

        $log = $this->getJson("/api/admin/marketers/{$this->shihab->id}/audit", $this->h($this->admin))->assertOk()->json('data.data');
        $this->assertSame(['POST payment-accounts', 'POST hires/updates', 'turned on full action', 'opened the panel'], array_column($log, 'action'));
        $this->assertSame(['Boss', $hire->id, 'Campaign is live'], [$log[1]['by'], $log[1]['hire_id'], $log[1]['data']['body']]);
        $this->assertStringNotContainsString('01711111111', json_encode($log));

        // The marketer's own login is not a safe access.
        $this->getJson('/api/marketer/safe-access', $this->h($this->shihab))->assertOk()->assertJsonPath('data', null);
        $this->patchJson('/api/marketer/safe-access', ['mode' => 'full'], $this->h($this->shihab))->assertForbidden();

        $this->deleteJson('/api/marketer/safe-access', [], $h)->assertOk();
        $this->getJson('/api/marketer/freelance/hires', $h)->assertUnauthorized();

        // An admin who lost the role loses the open panel too, and it closes by itself after two hours.
        $again = fn () => ['Authorization' => 'Bearer ' . $this->postJson("/api/admin/marketers/{$this->shihab->id}/safe-access", [], $this->h($this->admin))->json('data.token'), 'Accept' => 'application/json'];
        $h = $again();
        $this->travel(SafeAccessSession::HOURS)->hours();
        $this->travel(1)->minutes();
        $this->getJson('/api/marketer/freelance/hires', $h)->assertUnauthorized();
        $h = $again();
        $this->getJson('/api/marketer/freelance/hires', $h)->assertOk();
        $this->admin->update(['banned' => 1]);
        $this->getJson('/api/marketer/freelance/hires', $h)->assertUnauthorized();
    }

    public function test_campaign_map_filters_and_marketer_page(): void
    {
        $a = $this->job(['details' => ['platform' => 'facebook', 'campaign' => 'purchase', 'daily_budget_usd' => 5, 'days' => 10, 'product_name' => 'Smart Watch', 'product_id' => 77]]);
        $this->job(['freelancer_id' => $this->rafi->id, 'accepted_at' => now(), 'title' => 'Rafi job']);
        $this->job(['status' => 'completed', 'title' => 'Old']);
        $map = fn (string $q = '') => $this->getJson("/api/admin/freelance/campaigns?{$q}", $this->h($this->manager))->assertOk()->json('data');
        $this->assertCount(2, $map()['campaigns']['data']);
        $this->assertSame([2, 1], [$map()['active'], $map()['missing']]);
        $this->assertSame([$a->id], array_column($map('product_id=77')['campaigns']['data'], 'id'));
        $this->assertSame([$a->id], array_column($map("marketer_id={$this->shihab->id}")['campaigns']['data'], 'id'));
        $this->assertSame([$a->id], array_column($map('missing=1')['campaigns']['data'], 'id'));
        $this->assertCount(3, $map("status=all&dropshipper_id={$this->dropshipper->id}")['campaigns']['data']);
        $row = $map('product_id=77')['campaigns']['data'][0];
        $this->assertEquals(['Pixel Tiger Agency', 'Nabila Fashion House', 50, 3], [$row['marketer']['name'], $row['dropshipper']['name'], $row['total_usd'], $row['missing_days']]);
        $this->getJson('/api/admin/freelance/campaigns', $this->h($this->dropshipper))->assertForbidden();

        $this->getJson("/api/admin/marketers/{$this->shihab->id}/overview", $this->h($this->admin))->assertOk()
            ->assertJsonPath('data.counts.active', 1)->assertJsonPath('data.counts.reports_missing', 1)->assertJsonPath('data.mask_identity', true);
        $this->getJson("/api/admin/marketers/{$this->shihab->id}/overview", $this->h($this->manager))->assertForbidden();
    }
}
