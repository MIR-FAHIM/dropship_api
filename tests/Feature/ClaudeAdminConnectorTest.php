<?php

namespace Tests\Feature;

use App\Models\CarrybeeInvoiceLine;
use App\Models\CheckoutAttempt;
use App\Models\Category;
use App\Models\ConnectorAdmin;
use App\Models\ConnectorAdminLog;
use App\Models\ConnectorGrant;
use App\Models\DeliveryAssignedInfo;
use App\Models\DocumentKyc;
use App\Models\FreelanceHire;
use App\Models\FreelanceHirePayment;
use App\Models\FreelanceHireReport;
use App\Models\FreelanceHireSpend;
use App\Models\MarketerDocument;
use App\Models\WalletTopup;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\MarketerClient;
use App\Models\MarketerCommission;
use App\Models\MarketerProfile;
use App\Models\Order;
use App\Models\OrderErrorLog;
use App\Models\OrderItem;
use App\Models\OrderReturnPenalty;
use App\Models\OrderStatus;
use App\Models\Product;
use App\Models\ProductCampaignDropshipper;
use App\Models\ProductClicks;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WaConversation;
use App\Models\WaConversationNote;
use App\Models\WaMessage;
use App\Models\WithdrawRequest;
use App\Service\ActivityReportService;
use App\Service\ApiTokenService;
use App\Service\Connector\PrivateText;
use App\Service\Connector\Totp;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\Question;
use Tests\TestCase;

/** Claude for admins: only listed admins with an authenticator code, own keys, read-only tools without private data. */
class ClaudeAdminConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const VERIFIER = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJ-_.~';
    private const PASSWORD = 'test-pass-1';
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private User $boss;
    private User $seller;
    private User $quiet;
    private Vendor $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-23 06:00:00'); // 12:00 in Dhaka
        foreach ([1 => 'Pending', 4 => 'Shipped', 7 => 'Cancelled', 8 => 'Returned', 9 => 'Completed', 10 => 'Delivered'] as $id => $name) {
            OrderStatus::query()->whereKey($id)->exists() || OrderStatus::forceCreate(['id' => $id, 'name' => $name, 'type' => 'delivery', 'is_active' => true]);
        }
        $this->boss = $this->user('admin', ['role' => 'admin', 'phone' => '01711111111', 'email' => 'boss@example.test']);
        ConnectorAdmin::create(['user_id' => $this->boss->id, 'totp_secret' => self::SECRET]);

        $this->seller = $this->user('dropshipper', ['name' => 'Seller One', 'phone' => '01722222222', 'email' => 'seller@example.test']);
        $this->quiet = $this->user('dropshipper', ['name' => 'Quiet Two', 'phone' => '01723232323', 'email' => 'quiet@example.test']);
        $this->user('dropshipper', ['name' => 'Never Three', 'phone' => '01724242424']);
        $this->shop = Vendor::create(['user_id' => $this->user('vendor', ['phone' => '01733333333'])->id, 'shop_name' => 'Pot Shop', 'whatsapp' => '01733333333', 'is_active' => true]);
        $cooker = $this->product('Rice Cooker', 3);
        $this->product('Old Lamp', 50);

        $this->order($this->seller, 'ORD-NEW', $cooker, 1, now());
        $this->order($this->seller, 'ORD-DONE', $cooker, 10, now()->subDay());
        $this->order($this->seller, 'ORD-CANCEL', $cooker, 7, now());
        $returned = $this->order($this->quiet, 'ORD-BACK', $cooker, 8, now()->subDays(45));
        OrderReturnPenalty::create(['order_id' => $returned->id, 'amount' => 60]);
        CarrybeeInvoiceLine::create(['account_key' => 'SECRETKEY', 'invoice_id' => 'INV1', 'consignment_id' => 'LOST1', 'line_type' => 'delivery', 'collected' => 500, 'total_fee' => 70, 'receivable_status' => 'pending']);
        WithdrawRequest::create(['user_id' => $this->seller->id, 'amount' => 100, 'reserved_amount' => 100, 'status' => 'pending', 'payment_method' => 'bank']);
    }

    public function test_authenticator_codes_match_the_standard(): void
    {
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 20000000000 => '353130'] as $time => $code) {
            $this->assertSame($code, Totp::code(self::SECRET, intdiv($time, 30)));
        }
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', Totp::newSecret());
        $this->assertNotSame(Totp::newSecret(), Totp::newSecret());
        $this->assertNotNull(Totp::matchingStep(self::SECRET, substr($this->otp(), 0, 3) . ' ' . substr($this->otp(), 3)));
        $this->assertNull(Totp::matchingStep(self::SECRET, $this->otp(-2)));
        $this->assertNull(Totp::matchingStep(self::SECRET, ''));
    }

    public function test_claude_finds_the_admin_sign_in_page(): void
    {
        $first = $this->postJson('/api/mcp-admin', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])->assertUnauthorized();
        preg_match('/resource_metadata="([^"]+)"/', $first->headers->get('WWW-Authenticate'), $m);
        $resource = $this->getJson($m[1])->assertOk()->json();
        $this->assertSame(url('api/mcp-admin'), $resource['resource']);
        $server = $this->getJson($resource['authorization_servers'][0] . '/.well-known/openid-configuration')->assertOk()->json();
        foreach (['authorization_endpoint', 'token_endpoint', 'registration_endpoint'] as $key) {
            $this->assertStringStartsWith(url('api/mcp-admin') . '/', $server[$key]);
        }
        $this->get('/api/mcp-admin/oauth/authorize?' . http_build_query($this->flow()))->assertOk()
            ->assertSee('name="otp"', false)->assertSee('action="' . url('api/mcp-admin/oauth/authorize') . '"', false);
        $this->get('/api/mcp/oauth/authorize?' . http_build_query($this->flow(['resource' => url('api/mcp')])))->assertOk()->assertDontSee('name="otp"', false);

        // Only Claude itself: no programs on a computer, and not the other address.
        $this->postJson('/api/mcp-admin/oauth/register', ['redirect_uris' => [self::CALLBACK]])->assertCreated();
        $this->postJson('/api/mcp-admin/oauth/register', ['redirect_uris' => ['http://localhost:3118/callback']])->assertStatus(400);
        $this->signIn('boss@example.test', $this->otp(), ['redirect_uri' => 'http://localhost:3118/callback'])->assertStatus(400);
        $this->signIn('boss@example.test', $this->otp(), ['resource' => url('api/mcp')])->assertStatus(400);
    }

    public function test_password_code_and_list_are_all_needed_and_the_answer_never_says_which_is_missing(): void
    {
        $this->user('admin', ['role' => 'admin', 'email' => 'unlisted@example.test']);
        $manager = $this->user('admin', ['user_type' => 'product manager', 'role' => 'product manager', 'email' => 'manager@example.test']);
        $off = $this->user('admin', ['role' => 'admin', 'email' => 'off@example.test', 'banned' => 1]);
        foreach ([$manager, $off, $this->seller] as $listed) {
            ConnectorAdmin::create(['user_id' => $listed->id, 'totp_secret' => self::SECRET]);
        }

        $answers = [
            $this->signIn('boss@example.test', $this->otp(), ['password' => 'wrong']),
            $this->signIn('boss@example.test', ''),
            $this->signIn('boss@example.test', '000000'),
            $this->signIn('boss@example.test', $this->otp(-2)),
            $this->signIn('nobody@example.test', $this->otp()),
            $this->signIn('unlisted@example.test', $this->otp()),
            $this->signIn('manager@example.test', $this->otp()),
            $this->signIn('off@example.test', $this->otp()),
            $this->signIn('seller@example.test', $this->otp()),
        ];
        $errors = array_map(function (TestResponse $r) {
            preg_match('/<[^>]*role="alert"[^>]*>(.*?)<\//s', $r->assertStatus(401)->getContent(), $m);

            return trim($m[1] ?? 'none');
        }, $answers);
        $this->assertCount(1, array_unique($errors));
        $this->assertNotSame('none', $errors[0]);
        $this->assertSame(0, ConnectorGrant::count());
        $this->assertSame(9, ConnectorAdminLog::where('event', 'sign-in refused')->count());
        $this->assertStringNotContainsString('wrong"', ConnectorAdminLog::pluck('detail')->implode(','));
    }

    public function test_a_code_works_once_and_too_many_tries_lock_the_login(): void
    {
        $otp = $this->otp();
        $this->signIn('boss@example.test', $otp)->assertRedirect();
        $this->signIn('boss@example.test', $otp)->assertStatus(401);
        $this->signIn('boss@example.test', $this->otp(-1))->assertStatus(401); // older than the one used

        for ($i = 0; $i < 6; $i++) {
            $this->signIn('boss@example.test', '000000')->assertStatus(401);
        }
        Carbon::setTestNow(now()->addMinute());
        $this->signIn('boss@example.test', $this->otp())->assertStatus(429);
        Carbon::setTestNow(now()->addMinutes(16));
        $this->signIn('boss@example.test', $this->otp())->assertRedirect();
        $this->assertDatabaseHas('login_success_logs', ['user_id' => $this->boss->id, 'login_type' => 'claude_admin_connector']);
    }

    public function test_keys_of_one_address_never_work_on_the_other(): void
    {
        $keys = $this->keys();
        $this->rpc($keys['access_token'], 'ping')->assertOk();
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => "Bearer {$keys['access_token']}"])->assertUnauthorized();
        $this->post('/api/mcp/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => 'claude', 'refresh_token' => $keys['refresh_token']])->assertStatus(400);
        $this->withHeader('Authorization', "Bearer {$keys['access_token']}")->getJson('/api/connector/claude-admin')->assertUnauthorized();

        // A dropshipper's key and sign-in code on the admin address.
        parse_str(parse_url($this->post('/api/mcp/oauth/authorize', $this->flow(['resource' => url('api/mcp')]) + ['login' => 'seller@example.test', 'password' => self::PASSWORD])
            ->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->exchange($query['code'])->assertStatus(400);
        $theirs = $this->post('/api/mcp/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => 'claude', 'code' => $query['code'], 'code_verifier' => self::VERIFIER,
            'redirect_uri' => self::CALLBACK, 'resource' => url('api/mcp')])->assertOk()->json();
        $this->rpc($theirs['access_token'], 'ping')->assertUnauthorized();
        $this->renew($theirs['refresh_token'])->assertStatus(400);
        $this->post('/api/mcp-admin/oauth/revoke', ['token' => $theirs['access_token']]);
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => "Bearer {$theirs['access_token']}"])->assertOk();
    }

    public function test_the_connection_ends_when_the_account_is_not_allowed_any_more(): void
    {
        $ends = function (\Closure $change, \Closure $undo) {
            $keys = $this->keys();
            $this->rpc($keys['access_token'], 'ping')->assertOk();
            $change();
            $this->rpc($keys['access_token'], 'ping')->assertUnauthorized();
            $this->renew($keys['refresh_token'])->assertStatus(400);
            $undo();
            Carbon::setTestNow(now()->addMinutes(2));
        };
        $ends(fn () => $this->boss->update(['role' => 'product manager', 'user_type' => 'product manager']), fn () => $this->boss->update(['role' => 'admin', 'user_type' => 'admin']));
        $ends(fn () => $this->boss->update(['banned' => 1]), fn () => $this->boss->update(['banned' => 0]));
        $ends(fn () => $this->boss->update(['password' => Hash::make('new-pass-9')]), fn () => $this->boss->update(['password' => Hash::make(self::PASSWORD)]));
        $ends(fn () => $this->artisan('connector:admin-remove', ['account' => 'boss@example.test'])->assertSuccessful(),
            fn () => ConnectorAdmin::create(['user_id' => $this->boss->id, 'totp_secret' => self::SECRET]));

        // Even with daily use a new sign-in is needed after 90 days, and after 14 days without use.
        $keys = $this->keys();
        for ($day = 0; $day < 88; $day += 11) {
            Carbon::setTestNow(now()->addDays(11));
            $keys = $this->renew($keys['refresh_token'])->assertOk()->json();
        }
        Carbon::setTestNow(now()->addDays(3));
        $this->renew($keys['refresh_token'])->assertStatus(400);
        $keys = $this->keys();
        Carbon::setTestNow(now()->addDays(15));
        $this->renew($keys['refresh_token'])->assertStatus(400);
    }

    public function test_the_server_command_adds_only_admins_and_only_after_a_right_code(): void
    {
        ConnectorAdmin::query()->delete();
        $this->signIn('boss@example.test', $this->otp())->assertStatus(401); // empty list = nobody
        $this->artisan('connector:admin-add', ['account' => 'seller@example.test'])->assertFailed();
        $this->artisan('connector:admin-add', ['account' => 'nobody@example.test'])->assertFailed();
        $this->artisan('connector:admin-add', ['account' => 'boss@example.test'])->expectsQuestion('3. Type the 6-digit code the app shows now', 'abc')->assertFailed();
        $this->assertSame(0, ConnectorAdmin::count());
        $this->artisan('connector:admin-remove', ['account' => 'boss@example.test'])->assertFailed();

        // The whole way: read the key from the screen, answer with its code.
        $old = ConnectorAdmin::create(['user_id' => $this->boss->id, 'totp_secret' => self::SECRET]);
        $key = $this->keys()['access_token'];
        $screen = new BufferedOutput();
        $console = new class(new ArrayInput([]), $screen) extends OutputStyle {
            public string $secret = '';

            public function __construct($input, private BufferedOutput $screen)
            {
                parent::__construct($input, $screen);
            }

            public function askQuestion(Question $question): mixed
            {
                preg_match('/Key: ([A-Z2-7 ]+)\./', $this->screen->fetch(), $m);
                $this->secret = str_replace(' ', '', $m[1]);

                return Totp::code($this->secret, Totp::currentStep());
            }
        };
        $this->assertSame(0, Artisan::call('connector:admin-add', ['account' => (string) $this->boss->id], $console));
        $this->assertStringContainsString(url('api/mcp-admin'), $screen->fetch());
        $this->assertSame($console->secret, $old->fresh()->totp_secret);
        $this->rpc($key, 'ping')->assertUnauthorized(); // a new authenticator key ends old connections
        $this->signIn('boss@example.test', $this->otp())->assertStatus(401);
        $this->signIn('boss@example.test', Totp::code($console->secret, Totp::currentStep()))->assertRedirect();
        $old->delete();

        // The secret is encrypted in the table and never part of a model's JSON.
        $row = ConnectorAdmin::create(['user_id' => $this->boss->id, 'totp_secret' => self::SECRET]);
        $this->assertStringNotContainsString(self::SECRET, DB::table('connector_admins')->value('totp_secret'));
        $this->assertStringNotContainsString(self::SECRET, $row->toJson());
    }

    public function test_every_tool_only_reads_and_shows_no_private_data(): void
    {
        [$chat, $lead, $marketer] = $this->people();
        $jobs = $this->adJobs($marketer);
        $key = $this->keys()['access_token'];
        $tools = $this->rpc($key, 'tools/list')->assertOk()->json('result.tools');
        $this->assertCount(25, $tools);
        \App\Models\PotentialDropshipper::create(['user_id' => $this->quiet->id, 'status' => 'follow_up', 'follow_up_on' => '2026-12-23', 'contacted_at' => now(), 'note' => 'Call 01722 222 222 after five', 'updated_by' => $this->boss->id]);
        $args = ['get_order' => ['order_number' => 'ORD-DONE'], 'cash_flow' => ['from' => '2026-10-01'], 'activity_report' => ['period' => 'month'],
            'read_whatsapp_chat' => ['chat_id' => $chat->id], 'get_lead' => ['lead_id' => $lead->id], 'get_marketer' => ['marketer_id' => $marketer->id], 'get_ad_job' => ['job_id' => $jobs[0]->id], 'list_ad_jobs' => ['show' => 'all']];
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (!preg_match('/^\s*(select|pragma)/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $text = json_encode($this->tool($key, $tool['name'], $args[$tool['name']] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach (['BUYERNAME', '01788888888', 'HOUSE 5', '0171111', '0172', '0173', '@example.test', 'SECRETKEY', 'TRX99', 'STAFFNOTE', 'owe', '018999', '1990123', 'hunter2', '23.78', 'nid-front', 'FILEPATH', '@mail.test', 'wa.me', 'secretpage', 'shotfile', '5544332211', 'RAWJSON', 'CHATNOTE', '০১৮'] as $private) {
                $this->assertStringNotContainsString($private, $text, "{$tool['name']} shows {$private}");
            }
        }
        // The only thing written is the log of uses (and when the key was last used).
        $this->assertSame([], array_values(array_filter($writes, fn ($sql) => !preg_match('/connector_admin_logs|connector_grants|"cache"|"cache_locks"/', $sql))));
    }

    public function test_private_text_is_cleaned_and_normal_text_stays(): void
    {
        foreach ([
            'Call 01711-222333 or +880 1711 222 333' => 'Call [number hidden] or [number hidden]',
            'আমার নম্বর ০১৭১১২২২৩৩৩' => 'আমার নম্বর [number hidden]',
            'NID 1990123456789 mail a.b@mail.test ok' => 'NID [number hidden] mail [email hidden] ok',
            'Password: hunter2 and OTP 4821' => 'Password: [hidden] and OTP [hidden]',
            'I forgot my password today' => 'I forgot my password today',
            'Order ORD-20261210-4O2NOO on 2026-12-10, 5 pcs 1250 taka' => 'Order ORD-20261210-4O2NOO on 2026-12-10, 5 pcs 1250 taka',
            '📍 Home 23.780573,90.279239' => '[location]',
        ] as $in => $out) {
            $this->assertSame($out, PrivateText::clean($in));
        }
        $this->assertNull(PrivateText::clean('  '));
        $this->assertSame(11, mb_strlen(PrivateText::clean(str_repeat('ক', 50), 10)));
    }

    public function test_chats_leads_tickets_kyc_and_marketers(): void
    {
        [$chat, $lead, $marketer] = $this->people();
        $key = $this->keys()['access_token'];

        $list = $this->tool($key, 'list_whatsapp_chats', ['waiting_for_reply' => true]);
        $this->assertSame([1, 1, 'Seller One', 'contact'], [$list['total_found'], $list['open_chats_waiting_for_reply'], $list['chats'][0]['name'], $list['chats'][0]['last_message_from']]);
        $this->assertSame(1, $this->tool($key, 'list_whatsapp_chats', ['search' => 'parcel is late'])['total_found']);
        $this->assertSame(0, $this->tool($key, 'list_whatsapp_chats', ['status' => 'closed'])['total_found']);
        $messages = $this->tool($key, 'read_whatsapp_chat', ['chat_id' => $chat->id])['messages_oldest_first'];
        $this->assertSame(['us', 'contact', 'contact'], array_column($messages, 'from'));
        $this->assertSame('My parcel is late, call [number hidden]', $messages[1]['text']);
        $this->assertSame(3, $chat->fresh()->unread_count, 'reading here must not mark it as read');
        $this->toolError($key, 'read_whatsapp_chat', ['chat_id' => 999]);
        $this->toolError($key, 'read_whatsapp_chat', []);

        $leads = $this->tool($key, 'list_leads', ['call_due' => true]);
        $this->assertSame(['Rahim Store'], array_column($leads['leads'], 'name'));
        $this->assertEquals(['new' => 1, 'cancelled' => 1], $leads['all_leads_by_status']);
        $this->assertSame('call', $this->tool($key, 'get_lead', ['lead_id' => $lead->id])['history_latest_first'][0]['what']);
        $this->toolError($key, 'get_lead', ['lead_id' => 999]);
        $this->toolError($key, 'list_leads', ['status' => 'nope']);

        $ticket = $this->tool($key, 'list_support_tickets', ['status' => 'Open'])['tickets'][0];
        $this->assertSame(['Wrong size', 'ORD-NEW', 'Seller One'], [$ticket['title'], $ticket['order_number'], $ticket['from']['name']]);
        $this->assertSame(0, $this->tool($key, 'list_support_tickets', ['status' => 'closed'])['total_found']);

        $kyc = $this->tool($key, 'list_kyc', ['status' => 'submitted']);
        $this->assertSame(['nid front', true, 'Seller One'], [$kyc['documents'][0]['kind'], $kyc['documents'][0]['file_uploaded'], $kyc['documents'][0]['person']['name']]);

        $row = $this->tool($key, 'list_marketers', ['status' => 'active'])['marketers'][0];
        $this->assertEquals([1, 15, 45, 30, 15], [$row['clients_now'], $row['commission_percent'], $row['commission_ever'], $row['commission_paid'], $row['admin_will_give']]);
        $this->assertSame(0, $this->tool($key, 'list_marketers', ['status' => 'pending'])['total_found']);
        $one = $this->tool($key, 'get_marketer', ['marketer_id' => $marketer->id]);
        $this->assertSame(['Seller One', 1, 1], [$one['clients'][0]['name'], $one['clients'][0]['orders_with_this_marketer'], $one['clients'][0]['delivered']]);
        $this->toolError($key, 'get_marketer', ['marketer_id' => $this->seller->id]);
    }

    public function test_ad_jobs_from_the_guide_to_the_report(): void
    {
        [, , $marketer] = $this->people();
        [$run, $closed, $new] = $this->adJobs($marketer);
        $key = $this->keys()['access_token'];

        $this->assertStringContainsString('ad_jobs_guide', $this->rpc($key, 'initialize')->json('result.instructions'));
        $guide = $this->tool($key, 'ad_jobs_guide');
        $this->assertStringContainsString('Give to an expert', $guide['guide']);
        $this->assertSame(['bKash', '0%'], [$guide['settings_today']['recharge_charges'][0]['method'], $guide['settings_today']['recharge_charges'][0]['charge']]);
        $this->assertSame(['check_spend', 'pay', 'assign'], array_column($guide['waiting_now']['jobs_that_need_the_admin']['jobs'], 'next_step'));

        // Lists: open jobs, and closed ones where the marketer still gets money.
        $list = $this->tool($key, 'list_ad_jobs');
        $this->assertSame([$new->id, $closed->id, $run->id], array_column($list['jobs'], 'id'));
        $this->assertEquals(['step' => 'pay', 'who' => 'admin', 'do' => $list['jobs'][1]['next']['do'], 'amount' => 1400], $list['jobs'][1]['next']);
        $this->assertSame(['2026-12-20'], $list['jobs'][2]['days_without_results']);
        foreach ([['show' => 'running'], ['show' => 'missing_results'], ['next_step' => 'check_spend'], ['search' => 'rice cook'], ['product_id' => 1, 'show' => 'running'], ['dropshipper_id' => $this->seller->id, 'show' => 'running']] as $filter) {
            $this->assertSame([$run->id], array_column($this->tool($key, 'list_ad_jobs', $filter)['jobs'], 'id'), json_encode($filter));
        }
        $this->assertSame([$closed->id], array_column($this->tool($key, 'list_ad_jobs', ['show' => 'closed'])['jobs'], 'id'));
        $this->assertSame(2, $this->tool($key, 'list_ad_jobs', ['show' => 'all', 'marketer_id' => $marketer->id])['total_found']);
        $this->toolError($key, 'list_ad_jobs', ['show' => 'nope']);

        $one = $this->tool($key, 'get_ad_job', ['job_id' => $run->id]);
        $this->assertEquals([150, 140, 7500, 2100, 20, 25], [$one['price']['dropshipper_pays_per_dollar'], $one['price']['expert_gets_per_dollar'], $one['money']['locked_for_ads'], $one['money']['locked_service_charge'], $one['money']['approved_ad_spend_usd'], $one['money']['ad_budget_left_usd']]);
        $this->assertEquals([2800, 1000, 1800, 0], [$one['money']['marketers'][0]['earned_until_now'], $one['money']['marketers'][0]['received'], $one['money']['marketers'][0]['resellerbrain_will_give'], $one['money']['marketers'][0]['marketer_will_give_back']]);
        $this->assertEquals([2, false, 30, 15, 2, 3], [$one['daily_results']['days_with_results'], $one['daily_results']['checked'], $one['daily_results']['spend_usd'], $one['daily_results']['results'], $one['daily_results']['usd_per_result'], $one['daily_results']['roas']]);
        $this->assertSame('Ready, call [number hidden]', $one['messages_latest_first'][0]['text']);
        $this->toolError($key, 'get_ad_job', ['job_id' => 999]);

        $report = $this->tool($key, 'ad_jobs_report');
        $this->assertSame(['from' => '2026-12-17', 'to' => '2026-12-23'], $report['period']);
        $in = $report['in_period'];
        $this->assertEquals(['usd' => 30, 'dropshippers_give' => 4500, 'marketers_get' => 4200], $in['approved_ad_spend']);
        $this->assertEquals(['jobs' => 1, 'taken_from_wallets_for_ads' => 1500, 'taken_from_wallets_service_charge' => 210, 'resellerbrain_income' => 310], $in['jobs_closed_with_money']);
        $this->assertEquals([1000, 10500, 200, 500], [$in['given_to_marketers'], $in['recharges']['into_wallets'], $in['recharges']['charges_kept_by_resellerbrain'], $in['recharges']['collected_outside_the_website']]);
        $this->assertEquals([$run->id, 30, 15], [$report['daily_results_by_job'][0]['job_id'], $report['daily_results_by_job'][0]['spend_usd'], $report['daily_results_by_job'][0]['results']]);
        $this->assertEquals([1, 9600, 1, 1], [$report['now']['running_jobs'], $report['now']['money_locked_in_wallets'], $report['now']['daily_results_to_check'], $report['now']['marketers_with_papers_to_check']]);
        $before = $this->tool($key, 'ad_jobs_report', ['from' => '2026-12-01', 'to' => '2026-12-10']);
        $this->assertEquals([0, 0, []], [$before['in_period']['approved_ad_spend']['usd'], $before['in_period']['recharges']['into_wallets'], $before['daily_results_by_job']]);
        $this->assertEquals(0, $this->tool($key, 'ad_jobs_report', ['dropshipper_id' => $this->quiet->id])['in_period']['given_to_marketers']);

        $one = $this->tool($key, 'get_marketer', ['marketer_id' => $marketer->id]);
        $this->assertSame([false, 'approved', 'pending', 'not given'], [$one['identity_checked'], $one['papers'][0]['status'], $one['papers'][1]['status'], $one['papers'][2]['status']]);
        $this->assertEquals(['active' => 1, 'completed' => 1], $one['ad_jobs_by_status']);
    }

    public function test_summary_orders_and_dropshippers(): void
    {
        $key = $this->keys()['access_token'];
        $today = $this->tool($key, 'business_summary');
        $this->assertSame(['from' => '2026-12-23', 'to' => '2026-12-23'], $today['period']);
        $this->assertEquals(['placed' => 2, 'cancelled' => 1, 'sales_without_cancelled' => 1130], $today['orders']);
        $this->assertEquals(['Pending' => 1, 'Cancelled' => 1], $today['current_status_of_these_orders']);
        $this->assertEquals(['from' => '2026-12-22', 'to' => '2026-12-22', 'placed' => 1, 'cancelled' => 0, 'sales_without_cancelled' => 1130], $today['period_before']);
        $this->assertSame(1, $today['waiting_for_the_admin_now']['withdraw_requests']);

        $orders = $this->tool($key, 'list_orders', ['from' => '2026-12-22', 'to' => '2026-12-22']);
        $this->assertSame(['ORD-DONE'], array_column($orders['orders'], 'order_number'));
        $this->assertSame('Pot Shop', $orders['orders'][0]['vendor']['name']);
        $this->assertSame(1, $this->tool($key, 'list_orders', ['status' => 'returned'])['total_found']);
        $this->assertSame(1, $this->tool($key, 'list_orders', ['dropshipper_id' => $this->quiet->id])['total_found']);
        $this->assertSame(4, $this->tool($key, 'list_orders', ['vendor_id' => $this->shop->id])['total_found']);
        $this->assertSame(0, $this->tool($key, 'list_orders', ['search' => '%'])['total_found']);
        $this->assertStringContainsString('Pending', $this->toolError($key, 'list_orders', ['status' => 'nope']));
        $this->toolError($key, 'list_orders', ['from' => 'yesterday']);
        $this->toolError($key, 'get_order', ['order_number' => 'ORD-X']);

        $money = $this->tool($key, 'get_order', ['order_number' => 'ORD-DONE'])['money'];
        $this->assertEquals(333, $money['admin_will_give_to_vendor']);
        $this->assertEquals(0, $money['vendor_will_give_to_admin']);

        $this->assertSame(['Quiet Two'], array_column($this->tool($key, 'list_dropshippers', ['group' => 'stopped_ordering'])['dropshippers'], 'name'));
        $this->assertSame(['Never Three'], array_column($this->tool($key, 'list_dropshippers', ['group' => 'never_ordered'])['dropshippers'], 'name'));
        $top = $this->tool($key, 'list_dropshippers', ['from' => '2026-12-22'])['dropshippers'][0];
        $this->assertSame(['Seller One', 2, 3], [$top['name'], $top['orders_in_period_without_cancelled'], $top['orders_ever']]);
    }

    public function test_product_clickers_match_the_activity_report(): void
    {
        $never = User::where('name', 'Never Three')->firstOrFail();
        $cooker = Product::where('name', 'Rice Cooker')->value('id');
        $lamp = Product::where('name', 'Old Lamp')->value('id');
        $this->clicks($never, [$cooker, $cooker, $lamp], '2026-11-10 05:00:00');
        $this->clicks($never, [99999], '2026-11-30 17:59:59');       // last second of November in Dhaka, product is gone
        $this->clicks($never, [$cooker], '2026-11-30 18:00:00');     // already December in Dhaka
        $this->clicks($this->seller, [$lamp, $lamp, $lamp, $lamp, $lamp], '2026-11-20 05:00:00');
        $this->clicks($this->quiet, [$lamp], '2026-11-25 05:00:00'); // ordered on 8 November only
        $this->clicks($this->boss, [$lamp, $lamp], '2026-11-12 05:00:00');
        $this->clicks(null, [$lamp, $cooker, $cooker], '2026-11-12 05:00:00');
        $error = fn (string $message, string $at) => OrderErrorLog::create(['user_id' => $never->id, 'level' => 'error', 'message' => $message, 'created_at' => $at]);
        $error('Checkout failed with server error | SQLSTATE[23000]: insert into orders (customer_name) values (BUYERNAME, HOUSE 5)', '2026-11-11 05:00:00');
        $error('Checkout failed with server error | SQLSTATE[23000]: another one', '2026-11-11 06:00:00');
        $error('Checkout validation failed | Errors: {"customer_phone":["The phone 01788888888 is wrong."]}', '2026-11-11 07:00:00');
        $error('Checkout failed: cart is empty', '2026-12-05 05:00:00');
        foreach (['blocked' => 'Choose a size', 'continued' => null] as $outcome => $reason) {
            $attempt = CheckoutAttempt::create(['uid' => str()->uuid(), 'user_id' => $never->id, 'outcome' => $outcome, 'block_reason' => $reason]);
            DB::table('checkout_attempts')->where('id', $attempt->id)->update(['created_at' => '2026-11-11 05:00:00']);
        }

        $key = $this->keys()['access_token'];
        $november = ['from' => '2026-11-01', 'to' => '2026-11-30'];
        $names = fn (array $input) => array_column($this->tool($key, 'list_product_clickers', $input)['dropshippers'], 'name');

        $all = $this->tool($key, 'list_product_clickers', $november + ['group' => 'all']);
        $report = collect(app(ActivityReportService::class)->report('month', '2026-11-15')['lines'])->firstWhere('key', 'product_clicks');
        $this->assertSame(['people' => $report['users'], 'clicks' => $report['events']], $all['clicks_of_everyone']['total_as_in_activity_report']);
        $this->assertSame(['people' => 4, 'clicks' => 15], $all['clicks_of_everyone']['total_as_in_activity_report']);
        $this->assertSame(['people' => 3, 'clicks' => 10], $all['clicks_of_everyone']['dropshippers']);
        $this->assertSame([1, 2], [$all['clicks_of_everyone']['other_accounts']['people'], $all['clicks_of_everyone']['other_accounts']['clicks']]);
        $this->assertSame(['clicks' => 3], $all['clicks_of_everyone']['visitors_not_signed_in']);
        $this->assertSame([3, 1, 1], [$all['total_found'], $all['page'], $all['pages']]);
        $this->assertSame(['Seller One', 'Never Three', 'Quiet Two'], array_column($all['dropshippers'], 'name'));
        $this->assertSame(10, array_sum(array_column($all['dropshippers'], 'clicks')));

        $this->assertSame(['Never Three', 'Quiet Two', 'Seller One'], $names($november + ['group' => 'all', 'sort' => 'latest_click']));
        $this->assertSame(['Never Three'], $names($november));
        // Seller One ordered in December only. Quiet Two ordered on 8 November.
        $this->assertSame(['Seller One', 'Never Three'], $names($november + ['group' => 'no_order_in_period']));
        $this->assertSame(['Never Three'], $names(['from' => '2026-11-24']));
        $this->assertSame(['Never Three', 'Quiet Two'], $names(['from' => '2026-11-24', 'group' => 'no_order_in_period']));
        $this->assertSame(['from' => '2026-11-24', 'to' => '2026-12-23'], $this->tool($key, 'list_product_clickers')['period']);

        $one = $this->tool($key, 'list_product_clickers', $november + ['dropshipper_id' => $never->id])['dropshippers'][0];
        $this->assertSame([4, 3, '2026-11-10 11:00', '2026-11-30 23:59', 0, 0, null], [$one['clicks'], $one['different_products'], $one['first_click'], $one['last_click'],
            $one['orders_in_period'], $one['orders_ever'], $one['last_order']]);
        $this->assertSame([$cooker, 'Rice Cooker', "p{$cooker}v{$this->shop->id}", 2], array_values($one['top_products'][0]));
        $this->assertContains('Deleted product', array_column($one['top_products'], 'name'));
        $this->assertSame(['times' => 3, 'reasons' => [
            ['reason' => 'Checkout failed with server error', 'times' => 2],
            ['reason' => 'Checkout validation failed: The phone [number hidden] is wrong.', 'times' => 1],
        ]], $one['failed_order_attempts']);
        $this->assertSame(['times' => 1, 'reasons' => [['reason' => 'Choose a size', 'times' => 1]]], $one['stopped_by_the_order_form']);

        // A person who ordered is still found by id, with cancelled orders counted and shown apart.
        $this->clicks($this->seller, [$cooker], '2026-12-22 05:00:00');
        $seller = $this->tool($key, 'list_product_clickers', ['dropshipper_id' => $this->seller->id, 'from' => '2026-12-01'])['dropshippers'][0];
        $this->assertSame([3, 1, 3, 1], [$seller['orders_in_period'], $seller['cancelled_in_period'], $seller['orders_ever'], $seller['cancelled_ever']]);

        foreach (range(1, 6) as $i) {
            $this->clicks($never, [$this->product("Extra {$i}", 5)->id], '2026-11-15 05:00:00');
        }
        $this->assertCount(5, $this->tool($key, 'list_product_clickers', $november)['dropshippers'][0]['top_products']);
        $this->toolError($key, 'list_product_clickers', ['group' => 'nope']);
        $this->toolError($key, 'list_product_clickers', ['from' => '1 Nov']);
    }

    public function test_product_recommendations_and_what_dropshippers_answered(): void
    {
        $never = User::where('name', 'Never Three')->firstOrFail();
        $cooker = Product::where('name', 'Rice Cooker')->firstOrFail();
        $heater = $this->product('Room Heater', 5);
        $add = function (Product $product, User $user, string $at, array $more = []) {
            $row = ProductCampaignDropshipper::create($more + ['product_id' => $product->id, 'user_id' => $user->id, 'status' => 'invited', 'note' => 'STAFFNOTE']);
            $row->forceFill(['created_at' => $at])->save();
        };
        $add($cooker, $this->seller, '2026-11-01 05:00:00', ['status' => 'running', 'sent_count' => 2, 'last_sent_at' => '2026-11-02 05:00:00', 'seen_at' => '2026-11-02 06:00:00', 'answer' => 'running', 'answered_at' => '2026-11-03 05:00:00']);
        $add($cooker, $this->quiet, '2026-12-20 05:00:00', ['sent_count' => 1, 'seen_at' => '2026-12-20 06:00:00', 'answer' => 'help', 'answered_at' => '2026-12-21 05:00:00']);
        $add($cooker, $never, '2026-12-20 05:00:00', ['seen_at' => '2026-12-20 06:00:00']);
        $add($heater, $never, '2026-12-20 05:00:00', ['status' => 'stopped', 'answer' => 'no', 'answered_at' => '2026-12-20 07:00:00']);

        $key = $this->keys()['access_token'];
        $ask = fn (array $input = []) => $this->tool($key, 'list_product_recommendations', $input);
        $all = $ask();

        $this->assertSame([4, 3, 2, 3, 3, 3], array_values(array_slice($all['totals'], 0, 6)));
        $this->assertEquals(75, $all['totals']['answered_percent']);
        $this->assertSame(['will_run_ads' => 0, 'needs_help' => 1, 'ad_is_running' => 1, 'not_interested_or_stopped' => 1, 'no_answer' => 1], $all['totals']['responses']);
        $this->assertSame([['Rice Cooker', 3, 2], ['Room Heater', 1, 1]], array_map(fn ($p) => [$p['name'], $p['recommended_to'], $p['answered']], $all['by_product']));
        $this->assertSame(['needs_help', 'not_interested_or_stopped', 'ad_is_running', 'no_answer'], array_column($all['recommendations'], 'response'));
        $this->assertStringNotContainsString('STAFFNOTE', json_encode($all));

        $names = fn (array $input) => array_map(fn ($r) => $r['dropshipper']['name'], $ask($input)['recommendations']);
        $this->assertSame(['Quiet Two', 'Never Three', 'Seller One'], $names(['response' => 'answered']));
        $this->assertSame(['Never Three'], $names(['response' => 'no_answer']));
        $this->assertSame(['Quiet Two'], $names(['response' => 'needs_help']));
        $december = $ask(['from' => '2026-12-01', 'response' => 'needs_help']);
        $this->assertSame([3, 1], [$december['totals']['recommendations'], $december['total_found']]); // totals do not follow the response filter
        $this->assertSame(1, $ask(['product_id' => $heater->id])['totals']['recommendations']);
        $this->assertSame(2, $ask(['dropshipper_id' => $never->id])['totals']['recommendations']);

        $expected = DB::table('orders')->join('order_items', 'order_items.order_id', '=', 'orders.id')->where('orders.user_id', $this->seller->id)
            ->where('order_items.product_id', $cooker->id)->where('orders.created_at', '>=', '2026-11-01 05:00:00')->where('orders.status', '!=', Order::STATUS_CANCELLED)->distinct()->count('orders.id');
        $this->assertGreaterThan(0, $expected);
        $this->assertSame($expected, $ask(['dropshipper_id' => $this->seller->id])['recommendations'][0]['orders_of_it_since_then']);

        $this->toolError($key, 'list_product_recommendations', ['response' => 'maybe']);
        $this->assertSame(0, $ask(['from' => '2026-12-22'])['totals']['recommendations']);
    }

    public function test_potential_dropshippers_and_the_update_report(): void
    {
        $never = User::where('name', 'Never Three')->firstOrFail();
        $cooker = Product::where('name', 'Rice Cooker')->firstOrFail();
        $test = $this->user('dropshipper', ['name' => 'Own Test']);
        $campaign = fn (User $u, string $at, array $more = []) => ProductCampaignDropshipper::create($more + ['product_id' => $cooker->id, 'user_id' => $u->id, 'status' => 'invited', 'added_by' => $this->boss->id])
            ->forceFill(['created_at' => $at])->save();
        $campaign($this->seller, '2026-12-20 05:00:00', ['answer' => 'help', 'answered_at' => '2026-12-21 05:00:00']);
        $campaign($never, '2026-11-01 05:00:00');
        $campaign($test, '2026-12-20 05:00:00', ['answer' => 'running', 'answered_at' => '2026-12-21 05:00:00']);
        $work = fn (User $u, array $more) => \App\Models\PotentialDropshipper::create($more + ['user_id' => $u->id, 'updated_by' => $this->boss->id]);
        $work($test, ['status' => 'hidden']);
        $work($this->quiet, ['status' => 'follow_up', 'follow_up_on' => '2026-12-23', 'contacted_at' => '2026-12-22 05:00:00', 'note' => 'Wants a fan']);
        $work($never, ['status' => 'contacted', 'contacted_at' => '2026-12-22 06:00:00', 'marketing_invited_at' => '2026-12-22 06:00:00']);
        DB::table('freelance_hires')->insert(['dropshipper_id' => $never->id, 'freelancer_id' => $this->boss->id, 'mode' => 'admin', 'skill' => 'ad_marketer',
            'title' => 'Ad expert', 'brief' => 'x', 'status' => 'requested', 'created_at' => '2026-12-22 08:00:00', 'updated_at' => now()]);

        $key = $this->keys()['access_token'];
        $list = fn (array $input = []) => $this->tool($key, 'list_potential_dropshippers', $input);
        $names = fn (array $input = []) => array_column($list($input)['people'], 'name');
        $all = $list();
        $this->assertSame('Quiet Two', $all['people'][0]['name']); // follow-up due comes first
        $this->assertSame(['Wants a fan', true], [$all['people'][0]['our_work']['note'], $all['people'][0]['our_work']['follow_up_due']]);
        $this->assertSame(3, $all['whole_list']['people']);
        $this->assertSame(['to_invite' => 1, 'invited' => 0, 'ready_to_start' => 2, 'running' => 0], $all['whole_list']['steps']);
        $this->assertEqualsCanonicalizing(['Seller One', 'Never Three'], $names(['step' => 'ready_to_start']));
        $this->assertSame(['Never Three'], $names(['path' => 'professional_marketing']));
        $this->assertSame(['Quiet Two'], $names(['follow_up_due' => true]));
        $this->assertSame(['Own Test'], $names(['team_status' => 'hidden']));
        $seller = $list(['dropshipper_id' => $this->seller->id])['people'][0];
        $this->assertSame(['needs_help', '2026-12-21 11:00'], [$seller['campaign_products'][0]['answer'], $seller['campaign_products'][0]['answered_at']]);
        // The same people as the admin page.
        $this->assertSame(app(\App\Service\PotentialDropshipperService::class)->list()['people']->where('status', '!=', 'hidden')->pluck('id')->all(), array_column($all['people'], 'id'));

        $report = $this->tool($key, 'potential_dropshippers_report');
        $this->assertSame(['from' => '2026-12-17', 'to' => '2026-12-23'], $report['period']);
        $this->assertSame(1, $report['now']['follow_up_due']);
        $this->assertSame(['Quiet Two'], array_column($report['now']['follow_up_due_people'], 'name'));
        $times = array_map(fn ($e) => $e['times'], $report['in_period']);
        ksort($times);
        // Two orders of the seller count, the cancelled one does not; the hidden test account shows nowhere.
        $this->assertSame(['answered_campaign' => 1, 'asked_for_an_expert' => 1, 'contacted' => 1, 'invited_to_campaign' => 1, 'invited_to_professional_marketing' => 1, 'ordered_after_contact' => 2], $times);
        $this->assertStringNotContainsString('Own Test', json_encode($report));
        $this->assertSame('Rice Cooker', collect($report['updates'])->firstWhere('what', 'answered_campaign')['product']);
        $this->assertSame($report['total_found'], count($report['updates']));
        $this->assertSame(0, $this->tool($key, 'potential_dropshippers_report', ['from' => '2026-10-01', 'to' => '2026-10-02'])['total_found']);
        $this->toolError($key, 'list_potential_dropshippers', ['step' => 'nope']);
    }

    public function test_products_money_and_carrybee(): void
    {
        $key = $this->keys()['access_token'];
        $products = $this->tool($key, 'list_products');
        $this->assertSame(['Rice Cooker', 'Old Lamp'], array_column($products['products'], 'name'));
        $this->assertSame([2, 0], array_column($products['products'], 'pieces_sold')); // cancelled and old ones left out
        $this->assertSame(['from' => '2026-11-24', 'to' => '2026-12-23'], $products['pieces_sold_in']);
        $this->assertSame(['Rice Cooker'], array_column($this->tool($key, 'list_products', ['stock_below' => 5])['products'], 'name'));

        $problems = $this->tool($key, 'carrybee_problems');
        $this->assertSame([['order_number' => 'ORD-BACK', 'amount' => 60]], $problems['return_charges_without_a_payer']['latest']);
        $this->assertSame('LOST1', $problems['invoice_lines_without_an_order']['latest'][0]['tracking_id']);

        // The same numbers as the admin panel's own pages.
        $board = app(\App\Service\AdminMoneyBoardService::class)->cached();
        $settle = $this->tool($key, 'money_to_settle');
        $this->assertEquals($board['owes']['admin_owes'], $settle['admin_will_give']);
        $this->assertSame(count($board['owes']['admin_owes_vendors']), $settle['admin_will_give_to_vendors']['count']);
        $cash = app(\App\Service\CashflowReportService::class)->build('2026-12-01', '2026-12-23');
        $flow = $this->tool($key, 'cash_flow');
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-23'], $flow['period']);
        $this->assertEquals($cash['summary']['cash_in'], $flow['cash_in']);
        $this->assertEquals($cash['summary']['closing_balance'], $flow['balance_at_end']);
    }

    public function test_the_panel_page_shows_the_log_and_disconnects_and_is_for_admins_only(): void
    {
        $key = $this->keys()['access_token'];
        $this->tool($key, 'list_orders', ['search' => 'cooker']);

        foreach ([$this->seller, $this->user('product manager', ['role' => 'product manager'])] as $no) {
            $this->panel($no)->getJson('/api/connector/claude-admin')->assertForbidden();
            $this->panel($no)->deleteJson('/api/connector/claude-admin')->assertForbidden();
        }
        $page = $this->panel($this->boss)->getJson('/api/connector/claude-admin')->assertOk()
            ->assertJsonPath('data.connected', true)->assertJsonPath('data.can_connect', true)->assertJsonPath('data.address', url('api/mcp-admin'));
        $this->assertSame(['looked up', 'connected', 'signed in'], array_column($page->json('data.log'), 'event'));
        $this->assertSame('list_orders {"search":"cooker"}', $page->json('data.log.0.detail'));
        $this->assertStringNotContainsString(self::SECRET, $page->getContent());

        $this->panel($this->boss)->deleteJson('/api/connector/claude-admin')->assertOk()->assertJsonPath('data.connected', false);
        $this->rpc($key, 'ping')->assertUnauthorized();
        $this->panel($this->user('admin', ['role' => 'admin']))->getJson('/api/connector/claude-admin')->assertOk()->assertJsonPath('data.can_connect', false);
    }

    // --- helpers ---

    private function user(string $type, array $extra = []): User
    {
        return User::factory()->create($extra + ['user_type' => $type, 'role' => $type, 'banned' => 0, 'password' => Hash::make(self::PASSWORD)]);
    }

    private function product(string $name, int $stock): Product
    {
        $category = Category::firstOrCreate(['slug' => 'home'], ['name' => 'Home']);

        return Product::create(['name' => $name, 'slug' => str($name)->slug(), 'vendor_id' => $this->shop->id, 'category_id' => $category->id,
            'unit_price' => 333, 'admin_price' => 400, 'approved' => 1, 'published' => 1, 'current_stock' => $stock]);
    }

    private function clicks(?User $user, array $productIds, string $at): void
    {
        ProductClicks::insert(array_map(fn ($id) => ['product_id' => $id, 'clicked_by' => $user?->id, 'created_at' => $at, 'updated_at' => $at], $productIds));
    }

    private function order(User $user, string $number, Product $product, int $status, $at): Order
    {
        $order = Order::create(['user_id' => $user->id, 'vendor_id' => $this->shop->id, 'order_number' => $number, 'status' => $status, 'payment_status' => 'unpaid',
            'customer_name' => 'BUYERNAME', 'customer_phone' => '01788888888', 'shipping_address' => 'HOUSE 5', 'district' => 'Khulna', 'subtotal' => 1000,
            'shipping_fee' => 130, 'discount' => 0, 'total' => 1130, 'remaining_cod' => 1130, 'reseller_profit' => 589, 'advance_trx_id' => 'TRX99', 'admin_note' => 'STAFFNOTE']);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'shop_id' => $this->shop->id, 'product_name' => $product->name,
            'qty' => 1, 'unit_price' => 333, 'admin_price' => 400, 'reseller_price' => 1000, 'line_total' => 1000]);
        DeliveryAssignedInfo::create(['order_id' => $order->id, 'recipient_name' => 'BUYERNAME', 'recipient_phone' => '01788888888', 'recipient_address' => 'HOUSE 5',
            'consignment_id' => "CB-{$number}", 'collectable_amount' => 1130, 'courier_stage' => 'order.assigned-for-delivery', 'courier_stage_at' => now()]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $at]);

        return $order;
    }

    /** @return array{0: WaConversation, 1: Lead, 2: User} one of each, full of private details */
    private function people(): array
    {
        $chat = WaConversation::create(['phone' => '8801722222222', 'profile_name' => 'Wa Name', 'user_id' => $this->seller->id, 'contact_type' => 'reseller', 'status' => 'open',
            'unread_count' => 3, 'last_message_preview' => 'call 01899999999', 'last_direction' => 'in', 'last_message_at' => now(), 'last_inbound_at' => now()]);
        foreach ([['out', 'text', 'Hello, your password: hunter2', 3], ['in', 'text', 'My parcel is late, call 01899999999', 2], ['in', 'location', '📍 Home 23.780573,90.279239', 1]] as [$way, $type, $body, $ago]) {
            WaMessage::create(['conversation_id' => $chat->id, 'direction' => $way, 'type' => $type, 'body' => $body, 'status' => 'received', 'sent_at' => now()->subMinutes($ago), 'media_filename' => 'nid-front.jpg', 'media_path' => 'FILEPATH', 'raw' => ['x' => 'RAWJSON']]);
        }
        WaConversationNote::create(['conversation_id' => $chat->id, 'user_id' => $this->boss->id, 'body' => 'CHATNOTE']);

        $lead = Lead::create(['name' => 'Rahim Store', 'phone' => '01899999999', 'phone_normalized' => '01899999999', 'status' => 'new', 'role' => 'dropshipper', 'note' => 'Second number ০১৮৯৯৯৯৯৯৯৯', 'page_link' => 'https://wa.me/8801899999999', 'next_call_at' => now()->subHour()]);
        Lead::create(['name' => 'Old', 'phone' => '01899999998', 'phone_normalized' => '01899999998', 'status' => 'cancelled', 'next_call_at' => now()->subDay()]);
        LeadActivity::create(['lead_id' => $lead->id, 'admin_id' => $this->boss->id, 'type' => 'call', 'note' => 'Said mail me at x@mail.test', 'created_at' => now()]);

        SupportTicket::create(['user_id' => $this->seller->id, 'order_id' => Order::where('order_number', 'ORD-NEW')->value('id'), 'title' => 'Wrong size', 'description' => 'bKash 01899999999', 'status' => 'open']);
        DocumentKyc::create(['user_id' => $this->seller->id, 'document_name' => 'nid-front 1990123456789', 'type' => 'nid_front', 'status' => 'submitted', 'note' => 'NID 1990123456789', 'document_file_path' => 'FILEPATH/x.jpg']);

        $marketer = $this->user('marketer', ['name' => 'Ad Person', 'phone' => '01899999997', 'email' => 'ad@mail.test']);
        MarketerProfile::create(['user_id' => $marketer->id, 'whatsapp' => '01899999997', 'level' => 'mid', 'application_status' => 'approved', 'bio' => 'Write to ad@mail.test']);
        $client = MarketerClient::create(['marketer_user_id' => $marketer->id, 'dropshipper_user_id' => $this->seller->id, 'active_dropshipper_user_id' => $this->seller->id, 'consent_version' => 'x', 'accepted_at' => now()]);
        DB::table('orders')->where('order_number', 'ORD-DONE')->update(['marketer_client_id' => $client->id]);
        foreach ([['ORD-DONE', 15, 'earned'], ['ORD-NEW', 30, 'paid']] as [$number, $amount, $status]) {
            MarketerCommission::create(['marketer_user_id' => $marketer->id, 'marketer_client_id' => $client->id, 'order_id' => Order::where('order_number', $number)->value('id'),
                'type' => 'commission', 'product_markup' => 1, 'delivery_margin' => 1, 'base_amount' => 100, 'rate' => 15, 'amount' => $amount, 'status' => $status, 'earned_at' => now()]);
        }

        return [$chat, $lead, $marketer];
    }

    private function otp(int $steps = 0): string
    {
        return Totp::code(self::SECRET, Totp::currentStep() + $steps);
    }

    private function flow(array $change = []): array
    {
        return array_merge(['client_id' => 'claude', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code', 'code_challenge_method' => 'S256', 'state' => 'S1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='), 'resource' => url('api/mcp-admin')], $change);
    }

    /** A running job ($50 at 150, the marketer gets 140), a finished one still to pay, and a new request. */
    private function adJobs(User $marketer): array
    {
        $quote = ['base_dollar_rate' => 140, 'dollar_markup' => 10, 'dollar_rate' => 150, 'fee_model' => 'flat', 'fee_markup_percent' => 5, 'base_fee' => 2000, 'fee' => 2100, 'slabs' => []];
        $details = ['platform' => 'facebook', 'campaign' => 'purchase', 'page_link' => 'https://fb.com/secretpage', 'product_id' => 1, 'product_name' => 'Rice Cooker', 'daily_budget_usd' => 5, 'days' => 10];
        $base = ['mode' => 'admin', 'skill' => 'ad_marketer', 'title' => 'Facebook ads', 'brief' => 'Call 01722222222', 'details' => $details, 'quote' => $quote, 'dropshipper_id' => $this->seller->id];
        $agreed = Carbon::parse('2026-12-19 06:00:00');
        $run = FreelanceHire::create($base + ['freelancer_id' => $marketer->id, 'status' => 'active', 'assign_status' => 'accepted', 'accepted_at' => $agreed, 'last_update_at' => now(),
            'money_status' => 'locked', 'locked_ads' => 7500, 'locked_fee' => 2100, 'money' => ['usd' => 50, 'dollar_rate' => 150, 'agreed_at' => $agreed->toIso8601String()]]);
        $closed = FreelanceHire::create(['details' => ['daily_budget_usd' => 10, 'days' => 1, 'product_name' => 'Old Lamp'] + $details, 'quote' => ['base_fee' => 200, 'fee' => 210] + $quote] + $base + ['freelancer_id' => $marketer->id, 'status' => 'completed', 'assign_status' => 'accepted',
            'accepted_at' => $agreed, 'completed_at' => now()->subDay(), 'settled_at' => now()->subDay(), 'money_status' => 'settled', 'locked_ads' => 1500, 'locked_fee' => 210, 'charged_ads' => 1500, 'charged_fee' => 210,
            'money' => ['usd' => 10, 'dollar_rate' => 150, 'agreed_at' => $agreed->toIso8601String()]]);
        $new = FreelanceHire::create(['dropshipper_id' => $this->quiet->id, 'details' => ['product_name' => 'Old Lamp'] + $details] + $base + ['freelancer_id' => $this->user('marketer', ['name' => 'Second Ads'])->id, 'status' => 'requested']);
        foreach ([[$run, 20, 'approved', '2026-12-21'], [$run, 5, 'pending', '2026-12-22'], [$closed, 10, 'approved', '2026-12-21']] as [$job, $usd, $status, $day]) {
            FreelanceHireSpend::create(['hire_id' => $job->id, 'user_id' => $marketer->id, 'usd' => $usd, 'dollar_rate' => 150, 'base_rate' => 140, 'charge' => $usd * 150, 'cost' => $usd * 140,
                'spent_on' => $day, 'image' => 'shotfile.png', 'note' => 'card 5544332211', 'status' => $status]);
        }
        foreach ([['2026-12-21', 20, 10, 2, 'approved'], ['2026-12-22', 10, 5, 5, 'pending'], ['2026-12-20', 99, 99, 9, 'rejected']] as [$day, $usd, $results, $roas, $status]) {
            FreelanceHireReport::create(['hire_id' => $run->id, 'user_id' => $marketer->id, 'report_date' => $day, 'images' => ['shotfile.png'], 'note' => 'mail ad@mail.test', 'spend_usd' => $usd, 'results' => $results, 'roas' => $roas, 'status' => $status]);
        }
        FreelanceHirePayment::create(['hire_id' => $run->id, 'marketer_id' => $marketer->id, 'direction' => 'out', 'amount' => 1000, 'method' => 'bank', 'trx_id' => 'TRX99A', 'slip' => 'shotfile.pdf', 'paid_at' => now()]);
        $run->updates()->create(['user_id' => $marketer->id, 'author_role' => 'freelancer', 'thread' => 'expert', 'body' => 'Ready, call 01899999997']);
        WalletTopup::create(['user_id' => $this->seller->id, 'amount' => 10000, 'charge' => 200, 'charge_rule' => '2%', 'payment_method' => 'bkash', 'trx_id' => 'TRX99B', 'status' => 'approved', 'approved_at' => now()]);
        WalletTopup::create(['user_id' => $this->seller->id, 'hire_id' => $run->id, 'amount' => 500, 'payment_method' => 'cash', 'collected_outside' => true, 'trx_id' => 'TRX99C', 'status' => 'approved', 'approved_at' => now()]);
        foreach (['nid_front' => 'approved', 'nid_back' => 'pending'] as $type => $status) {
            MarketerDocument::create(['user_id' => $marketer->id, 'type' => $type, 'file' => 'shotfile.jpg', 'status' => $status]);
        }

        return [$run, $closed, $new];
    }

    private function signIn(string $login, string $otp, array $change = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.' . random_int(0, 255) . '.' . random_int(1, 254)])
            ->post('/api/mcp-admin/oauth/authorize', $this->flow($change) + ['login' => $login, 'password' => self::PASSWORD, 'otp' => $otp]);
    }

    private function exchange(string $code): TestResponse
    {
        return $this->post('/api/mcp-admin/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => 'claude', 'code' => $code,
            'code_verifier' => self::VERIFIER, 'redirect_uri' => self::CALLBACK, 'resource' => url('api/mcp-admin')]);
    }

    private function renew(string $token): TestResponse
    {
        return $this->post('/api/mcp-admin/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => 'claude', 'refresh_token' => $token]);
    }

    private function keys(): array
    {
        parse_str(parse_url($this->signIn('boss@example.test', $this->otp())->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        return $this->exchange($query['code'])->assertOk()->json();
    }

    private function panel(User $user): static
    {
        return $this->withHeader('Authorization', 'Bearer ' . ApiTokenService::create($user)['plain']);
    }

    private function rpc(string $key, string $method, array $params = []): TestResponse
    {
        return $this->postJson('/api/mcp-admin', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params], ['Authorization' => "Bearer {$key}"]);
    }

    private function tool(string $key, string $name, array $args = []): array
    {
        $result = $this->rpc($key, 'tools/call', ['name' => $name, 'arguments' => $args])->assertOk()->json('result');
        $this->assertFalse($result['isError'], $name . ': ' . $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }

    private function toolError(string $key, string $name, array $args): string
    {
        $result = $this->rpc($key, 'tools/call', ['name' => $name, 'arguments' => $args])->assertOk()->json('result');
        $this->assertTrue($result['isError']);

        return $result['content'][0]['text'];
    }
}
