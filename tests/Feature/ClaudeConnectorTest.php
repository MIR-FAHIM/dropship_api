<?php

namespace Tests\Feature;

use App\Http\Controllers\PartnerApiController;
use App\Models\Category;
use App\Models\ConnectorGrant;
use App\Models\DeliveryAssignedInfo;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\PartnerStore;
use App\Models\Product;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WithdrawRequest;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Claude connector: sign-in, keys, and read-only tools that show each dropshipper only their own data. */
class ClaudeConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const VERIFIER = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJ-_.~';
    private const PASSWORD = 'test-pass-1';

    private User $me;
    private User $other;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach ([1 => 'Pending', 4 => 'Shipped', 9 => 'Completed'] as $id => $name) {
            OrderStatus::query()->whereKey($id)->exists() || OrderStatus::forceCreate(['id' => $id, 'name' => $name, 'type' => 'delivery', 'is_active' => true]);
        }

        $this->me = $this->user('dropshipper', ['phone' => '01711111111', 'email' => 'me@example.test']);
        $this->other = $this->user('dropshipper', ['phone' => '01722222222', 'email' => 'other@example.test']);
        $supplier = $this->user('vendor', ['name' => 'SUPPLIERNAME', 'phone' => '01733333333']);
        $shop = Vendor::create(['user_id' => $supplier->id, 'shop_name' => 'SUPPLIERSHOP', 'is_active' => true]);
        $kitchen = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $pots = Category::create(['name' => 'Pots', 'slug' => 'pots', 'parent_id' => $kitchen->id]);
        $this->product = $this->product('Rice Cooker', $shop, $pots, ['unit_price' => 333, 'admin_price' => 400, 'max_resell_price' => 900,
            'description' => '<p>Cooks <b>rice</b></p><script>x()</script>']);
        $this->product('Hidden Cooker', $shop, $pots, ['published' => 0]);
        $this->product('Waiting Cooker', $shop, $pots, ['approved' => 0]);
        $this->product('Empty Cooker', $shop, $pots, ['current_stock' => 0]);
        $off = Vendor::create(['user_id' => $this->user('vendor')->id, 'shop_name' => 'Off', 'is_active' => false]);
        $this->product('Closed Cooker', $off, $pots);

        $this->order($this->me, 'ORD-MINE', $shop, 4);
        $this->order($this->other, 'ORD-OTHER', $shop, 4);
        ResellerTransaction::create(['reseller_id' => $this->me->id, 'amount' => 500, 'trx_id' => 'T1', 'trx_type' => 'credit', 'type' => 'order_settlement', 'status' => 'completed', 'note' => 'STAFFNOTE']);
        ResellerTransaction::create(['reseller_id' => $this->other->id, 'amount' => 7777, 'trx_id' => 'T2', 'trx_type' => 'credit', 'type' => 'order_settlement', 'status' => 'completed']);
        WithdrawRequest::create(['user_id' => $this->me->id, 'amount' => 100, 'reserved_amount' => 100, 'status' => 'pending', 'payment_method' => 'bank']);
    }

    public function test_claude_finds_the_sign_in_page_from_the_first_refused_call(): void
    {
        $first = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])->assertUnauthorized();
        preg_match('/resource_metadata="([^"]+)"/', $first->headers->get('WWW-Authenticate'), $m);
        $resource = $this->getJson($m[1])->assertOk()->json();
        $this->assertSame(url('api/mcp'), $resource['resource']);

        $server = $this->getJson($resource['authorization_servers'][0] . '/.well-known/openid-configuration')->assertOk()->json();
        $this->assertSame($resource['authorization_servers'][0], $server['issuer']);
        $this->assertSame(['S256'], $server['code_challenge_methods_supported']);
        $this->getJson($server['jwks_uri'])->assertOk();
        $this->getJson('/api/mcp')->assertUnauthorized();
    }

    public function test_only_claude_can_register(): void
    {
        $this->postJson('/api/mcp/oauth/register', ['redirect_uris' => [self::CALLBACK]])->assertCreated()->assertJsonPath('client_id', 'claude');
        $this->postJson('/api/mcp/oauth/register', ['redirect_uris' => ['http://localhost:3118/callback']])->assertCreated();
        foreach ([['https://evil.test/cb'], [self::CALLBACK, 'https://evil.test/cb'], [], 'x', [self::CALLBACK . '/../x'], ['http://localhost.evil.test/callback']] as $bad) {
            $this->postJson('/api/mcp/oauth/register', ['redirect_uris' => $bad])->assertStatus(400);
        }
    }

    public function test_the_sign_in_page_opens_only_for_a_correct_link_and_cannot_be_framed(): void
    {
        $page = $this->get('/api/mcp/oauth/authorize?' . http_build_query($this->flow(['state' => '"><script>alert(1)</script>'])))->assertOk();
        $page->assertHeader('X-Frame-Options', 'DENY')->assertSee('claude.ai')->assertDontSee('<script>', false);

        foreach ([['redirect_uri' => 'https://evil.test/cb'], ['client_id' => 'x'], ['code_challenge_method' => 'plain'], ['code_challenge' => ''],
            ['response_type' => 'token'], ['resource' => 'https://evil.test/mcp'], ['state' => ['a']]] as $bad) {
            $this->get('/api/mcp/oauth/authorize?' . http_build_query($this->flow($bad)))->assertStatus(400)->assertDontSee('name="password"', false);
            $this->signIn('01711111111', self::PASSWORD, $bad)->assertStatus(400);
        }
        $this->assertSame(0, ConnectorGrant::count());
    }

    public function test_a_dropshipper_signs_in_with_phone_or_email_and_gets_a_code(): void
    {
        foreach (['01711111111', '+8801711111111', 'me@example.test'] as $login) {
            $answer = $this->signIn($login, self::PASSWORD)->assertRedirect();
            $this->assertStringStartsWith(self::CALLBACK . '?code=', $answer->headers->get('Location'));
            $this->assertStringContainsString('state=S1', $answer->headers->get('Location'));
        }
        $this->assertSame([$this->me->id], ConnectorGrant::distinct()->pluck('user_id')->all());
        $this->assertDatabaseHas('login_success_logs', ['user_id' => $this->me->id, 'login_type' => 'claude_connector']);

        $cancel = $this->signIn('', '', ['action' => 'cancel'])->assertRedirect();
        $this->assertStringContainsString('error=access_denied', $cancel->headers->get('Location'));
    }

    public function test_wrong_password_inactive_and_other_account_types_are_refused(): void
    {
        $this->signIn('01711111111', 'wrong')->assertStatus(401)->assertDontSee('wrong');
        $this->signIn('01700000000', self::PASSWORD)->assertStatus(401);
        $this->user('dropshipper', ['phone' => '01744444444', 'banned' => 1]);
        $this->signIn('01744444444', self::PASSWORD)->assertStatus(403);
        foreach (['vendor', 'marketer', 'admin', 'customer'] as $i => $type) {
            $this->user($type, ['phone' => "0175555555{$i}", 'role' => $type]);
            $this->signIn("0175555555{$i}", self::PASSWORD)->assertStatus(403);
        }
        $this->assertSame(0, ConnectorGrant::count());
    }

    public function test_too_many_wrong_passwords_lock_that_account_for_a_while(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->signIn('01711111111', 'wrong')->assertStatus(401);
        }
        $this->signIn('+880 1711-111111', self::PASSWORD)->assertStatus(429);
        $this->signIn('01722222222', self::PASSWORD)->assertRedirect();
        $this->travel(16)->minutes();
        $this->signIn('01711111111', self::PASSWORD)->assertRedirect();
    }

    public function test_a_code_works_once_and_only_with_its_secret_and_address(): void
    {
        $code = $this->code();
        $this->exchange($code, ['code_verifier' => str_repeat('z', 50)])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->exchange($code, ['redirect_uri' => 'https://claude.com/api/mcp/auth_callback'])->assertStatus(400);
        $this->exchange($code, ['client_id' => 'x'])->assertStatus(401);
        $this->exchange($code, ['resource' => 'https://evil.test'])->assertStatus(400);

        $keys = $this->exchange($code)->assertOk()->assertHeader('Cache-Control')->json();
        $this->rpc($keys['access_token'], 'ping')->assertOk();
        $this->exchange($code)->assertStatus(400);
        $this->rpc($keys['access_token'], 'ping')->assertUnauthorized(); // reused code: the connection is closed

        $late = $this->code();
        $this->travel(6)->minutes();
        $this->exchange($late)->assertStatus(400);
        $this->postJson('/api/mcp/oauth/token', ['grant_type' => 'password'])->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');
    }

    public function test_keys_are_renewed_and_a_stolen_old_key_closes_the_connection(): void
    {
        $first = $this->exchange($this->code())->json();
        $this->travel(61)->minutes();
        $this->rpc($first['access_token'], 'ping')->assertUnauthorized();

        $second = $this->renew($first['refresh_token'])->assertOk()->json();
        $this->rpc($second['access_token'], 'ping')->assertOk();
        $third = $this->renew($first['refresh_token'])->assertOk()->json(); // Claude lost the answer and asks again at once
        $this->rpc($third['access_token'], 'ping')->assertOk();

        $this->travel(5)->minutes();
        $this->renew($second['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->rpc($third['access_token'], 'ping')->assertUnauthorized();
        $this->renew($third['refresh_token'])->assertStatus(400);
    }

    public function test_new_password_switched_off_account_and_disconnect_stop_the_key(): void
    {
        $stops = [
            fn () => $this->me->forceFill(['password' => Hash::make('another-1')])->save(),
            fn () => $this->me->forceFill(['banned' => 1])->save(),
            fn () => $this->me->forceFill(['user_type' => 'vendor'])->save(),
        ];
        foreach ($stops as $stop) {
            $this->me->forceFill(['password' => Hash::make(self::PASSWORD), 'banned' => 0, 'user_type' => 'dropshipper'])->save();
            $keys = $this->exchange($this->code())->json();
            $this->rpc($keys['access_token'], 'ping')->assertOk();
            $stop();
            $this->rpc($keys['access_token'], 'ping')->assertUnauthorized();
            $this->renew($keys['refresh_token'])->assertStatus(400);
        }

        $keys = $this->exchange($this->code('01722222222'))->json();
        $this->postJson('/api/mcp/oauth/revoke', ['token' => $keys['refresh_token']])->assertOk();
        $this->rpc($keys['access_token'], 'ping')->assertUnauthorized();
    }

    public function test_claude_keys_and_website_logins_do_not_work_in_each_others_place(): void
    {
        $key = $this->key();
        $this->getJson("/api/users/details/{$this->me->id}", ['Authorization' => "Bearer {$key}"])->assertUnauthorized();
        $this->getJson("/api/orders/list/{$this->me->id}", ['Authorization' => "Bearer {$key}"])->assertUnauthorized();
        $login = ApiTokenService::create($this->me)['plain'];
        $this->rpc($login, 'tools/list')->assertUnauthorized();

        $stored = json_encode(ConnectorGrant::first()->getAttributes());
        $this->assertStringNotContainsString($key, $stored);
    }

    public function test_the_panel_page_shows_and_closes_only_my_own_connection(): void
    {
        $as = fn (User $user) => ['Authorization' => 'Bearer ' . ApiTokenService::create($user)['plain']];
        $mine = $as($this->me);
        $this->getJson('/api/connector/claude')->assertUnauthorized();
        $this->getJson('/api/connector/claude', $mine)->assertOk()->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.can_connect', true)->assertJsonPath('data.address', url('api/mcp'))->assertJsonPath('data.last_used_at', null);

        $code = $this->code(); // signed in, but Claude has not fetched its key yet
        $this->getJson('/api/connector/claude', $mine)->assertJsonPath('data.connected', false);
        $key = $this->exchange($code)->json('access_token');
        $otherKey = $this->exchange($this->code('01722222222'))->json('access_token');
        $this->rpc($key, 'ping')->assertOk();
        $seen = $this->getJson('/api/connector/claude', $mine)->assertJsonPath('data.connected', true);
        $this->assertNotNull($seen->json('data.connected_at'));
        $this->assertNotNull($seen->json('data.last_used_at'));
        $this->assertStringNotContainsString($key, $seen->getContent());
        $this->assertStringNotContainsString('hash', $seen->getContent());

        $half = $this->code();
        $this->deleteJson('/api/connector/claude', [], $mine)->assertOk()->assertJsonPath('data.connected', false);
        $this->rpc($key, 'ping')->assertUnauthorized();
        $this->exchange($half)->assertStatus(400);
        $this->rpc($otherKey, 'ping')->assertOk();
        $this->getJson('/api/connector/claude', ['Authorization' => "Bearer {$otherKey}"])->assertUnauthorized();

        $again = $this->key();
        $this->rpc($again, 'ping')->assertOk();
        $this->me->forceFill(['password' => Hash::make('another-1')])->save();
        $this->getJson('/api/connector/claude', $mine)->assertJsonPath('data.connected', false);
        $this->getJson('/api/connector/claude', $as($this->user('vendor')))->assertJsonPath('data.can_connect', false);
    }

    public function test_protocol_answers(): void
    {
        $key = $this->key();
        $this->rpc($key, 'initialize', ['protocolVersion' => '2025-06-18'])->assertOk()->assertJsonPath('result.protocolVersion', '2025-06-18')->assertJsonPath('result.serverInfo.name', 'resellerbrain');
        $this->rpc($key, 'initialize', ['protocolVersion' => '2099-01-01'])->assertJsonPath('result.protocolVersion', '2025-11-25');
        $auth = ['Authorization' => "Bearer {$key}"];
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $auth)->assertStatus(202);
        $this->getJson('/api/mcp', $auth)->assertStatus(405);
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $auth + ['Origin' => 'https://evil.test'])->assertForbidden();
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $auth + ['MCP-Protocol-Version' => '1999-01-01'])->assertStatus(400);
        $this->postJson('/api/mcp', [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']], $auth)->assertStatus(400);
        $this->rpc($key, 'resources/list')->assertJsonPath('error.code', -32601);
        $this->rpc($key, 'tools/call', ['name' => 'delete_everything'])->assertJsonPath('error.code', -32602);
    }

    public function test_every_tool_is_marked_read_only_with_a_title(): void
    {
        $tools = $this->rpc($this->key(), 'tools/list')->json('result.tools');
        $this->assertSame(['search_products', 'get_product', 'list_categories', 'list_my_orders', 'get_my_order', 'get_my_wallet', 'website_connection_guide', 'get_my_website'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $this->assertNotEmpty($tool['title']);
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertSame('object', $tool['inputSchema']['type']);
        }
        $this->assertStringContainsString('"properties":{}', $this->rpc($this->key(), 'tools/list')->getContent());
    }

    public function test_product_search_and_details(): void
    {
        $key = $this->key();
        $names = fn (array $args) => array_column($this->tool($key, 'search_products', $args)['products'], 'name');
        $this->assertSame(['Rice Cooker'], $names(['query' => 'cooker']));
        $this->assertSame(['Rice Cooker'], $names(['query' => "p{$this->product->id}v9"]));
        $this->assertSame(['Rice Cooker'], $names(['category_id' => Category::where('slug', 'kitchen')->value('id')]));
        $this->assertSame([], $names(['max_price' => 399]));
        $this->assertSame(['Rice Cooker'], $names(['min_price' => 400, 'max_price' => 400]));
        $this->assertSame(['Empty Cooker', 'Rice Cooker'], $names(['include_out_of_stock' => true]));

        $details = $this->tool($key, 'get_product', ['product' => (string) $this->product->id, 'customer_pays' => 1130]);
        $this->assertEquals(400, $details['your_price']);
        $this->assertEquals(900, $details['maximum_selling_price']);
        $this->assertStringContainsString('Cooks rice', $details['description']);
        $this->assertStringNotContainsString('<', $details['description']);
        $this->assertEquals(['inside_dhaka' => 649, 'outside_dhaka' => 589], $details['profit_estimate']['profit']); // 1130 − 400 − 70/130 − 11

        $raw = $this->rpc($key, 'tools/call', ['name' => 'get_product', 'arguments' => ['product' => $this->product->sku ?: "p{$this->product->id}v1"]])->getContent();
        foreach (['333', 'SUPPLIERSHOP', 'SUPPLIERNAME', '01733333333'] as $private) {
            $this->assertStringNotContainsString($private, $raw);
        }
        foreach (['Hidden Cooker', 'Waiting Cooker', 'Closed Cooker'] as $name) {
            $this->assertToolError($key, 'get_product', ['product' => (string) Product::where('name', $name)->value('id')]);
        }
        $this->assertSame([['id' => 1, 'name' => 'Kitchen', 'inside' => null], ['id' => 2, 'name' => 'Pots', 'inside' => 'Kitchen']], $this->tool($key, 'list_categories')['categories']);
    }

    public function test_orders_and_wallet_show_only_the_signed_in_dropshipper(): void
    {
        $key = $this->key();
        $list = $this->tool($key, 'list_my_orders');
        $this->assertSame(1, $list['total_found']);
        $this->assertSame('ORD-MINE', $list['orders'][0]['order_number']);
        $this->assertSame('Shipped', $list['orders'][0]['status']);
        $this->assertSame(0, $this->tool($key, 'list_my_orders', ['search' => 'ORD-OTHER'])['total_found']);
        $this->assertSame(0, $this->tool($key, 'list_my_orders', ['status' => 'pending'])['total_found']);
        $this->assertSame(1, $this->tool($key, 'list_my_orders', ['status' => 'shipped', 'search' => 'CB-ORD-MINE', 'from' => now('Asia/Dhaka')->toDateString(), 'to' => now('Asia/Dhaka')->toDateString()])['total_found']);
        $this->assertSame(0, $this->tool($key, 'list_my_orders', ['to' => '2020-01-01'])['total_found']);

        $this->assertToolError($key, 'get_my_order', ['order_number' => 'ORD-OTHER']);
        $order = $this->tool($key, 'get_my_order', ['order_number' => '#ORD-MINE']);
        $this->assertEquals(['customer_pays_in_total' => 1130, 'product_price' => 400, 'delivery_charge' => 130, 'cod_charge' => 11, 'profit' => 589], $order['profit_breakdown']);
        $this->assertSame('Out for delivery', $order['courier']['latest_update']);

        $wallet = $this->tool($key, 'get_my_wallet');
        $this->assertEquals([500, 400, 100], [$wallet['balance'], $wallet['can_withdraw_now'], $wallet['waiting_in_withdraw_requests']]);
        $this->assertCount(1, $wallet['latest_transactions']);

        $raw = '';
        foreach ([['list_my_orders', []], ['get_my_order', ['order_number' => 'ORD-MINE']], ['get_my_wallet', []]] as [$name, $args]) {
            $raw .= $this->rpc($key, 'tools/call', ['name' => $name, 'arguments' => $args + ['user_id' => $this->other->id, 'reseller_id' => $this->other->id]])->getContent();
        }
        foreach (['ORD-OTHER', '7777', '01788888888', 'HOUSE 5', 'SUPPLIERSHOP', 'STAFFNOTE'] as $private) {
            $this->assertStringNotContainsString($private, $raw);
        }
    }

    public function test_claude_can_explain_how_to_connect_a_website(): void
    {
        $key = $this->key();
        $start = $this->tool($key, 'website_connection_guide');
        $this->assertSame('start', $start['topic']);
        $this->assertStringEndsWith('/developers/partner-api', $start['page_to_share_with_a_developer']);

        $all = '';
        foreach (array_keys($start['topics']) as $topic) {
            $text = $this->tool($key, 'website_connection_guide', ['topic' => $topic])['guide'];
            $this->assertGreaterThan(200, strlen($text), $topic);
            $all .= $text;
        }
        // The guide is a text file: it must follow the real charges, addresses and error codes.
        $inside = (int) PartnerApiController::DELIVERY_INSIDE_DHAKA;
        $outside = (int) PartnerApiController::DELIVERY_OUTSIDE_DHAKA;
        foreach (["৳{$inside} inside Dhaka, ৳{$outside} elsewhere", (PartnerApiController::COD_RATE * 100) . '% of the total', 'WooCommerce', 'Shopify', 'external_order_id', '/orders/create', 'X-RB-API-SECRET', '422:'] as $needed) {
            $this->assertStringContainsString($needed, $all);
        }
        $this->assertToolError($key, 'website_connection_guide', ['topic' => 'nope']);
    }

    public function test_claude_sees_only_my_own_website_connection_and_never_its_keys(): void
    {
        $key = $this->key();
        $store = fn (User $user, array $more = []) => PartnerStore::create($more + ['user_id' => $user->id, 'store_name' => "Shop {$user->id}", 'api_key' => "PUBKEY{$user->id}",
            'api_secret' => 'SECRETKEY', 'webhook_secret' => 'HOOKKEY', 'webhook_url' => 'https://a.test/hook?token=HOOKTOKEN', 'is_active' => true]);
        $store($this->other);
        $this->assertFalse($this->tool($key, 'get_my_website')['connected']);

        $mine = $store($this->me);
        $this->assertStringContainsString('no request', $this->tool($key, 'get_my_website')['meaning']);
        Order::where('order_number', 'ORD-MINE')->update(['order_number' => "ORD-P{$mine->id}-20261227-ABCDE"]);
        $mine->update(['last_sync_at' => now()]);
        $answer = $this->tool($key, 'get_my_website');
        $this->assertSame([$mine->store_name, true, 1, true], [$answer['store_name'], $answer['switched_on'], $answer['orders_received_from_website'], $answer['webhook_address_saved']]);
        $this->assertStringContainsString('keys work', $answer['meaning']);

        $mine->update(['is_active' => false]);
        $raw = $this->rpc($key, 'tools/call', ['name' => 'get_my_website', 'arguments' => ['user_id' => $this->other->id]])->getContent();
        $this->assertStringContainsString('switched off', $raw);
        foreach (['PUBKEY', 'SECRETKEY', 'HOOKKEY', 'HOOKTOKEN', $this->other->id . '"'] as $private) {
            $this->assertStringNotContainsString($private, $raw);
        }
    }

    public function test_wrong_input_gets_a_helpful_answer_and_calls_are_limited(): void
    {
        $key = $this->key();
        $this->assertStringContainsString('Shipped', $this->assertToolError($key, 'list_my_orders', ['status' => 'nope']));
        $this->assertToolError($key, 'list_my_orders', ['from' => 'yesterday']);
        $this->assertToolError($key, 'get_my_order', []);
        $this->assertToolError($key, 'get_product', ['product' => ['a']]);
        $this->assertToolError($key, 'search_products', ['page' => 0]);
        for ($i = 0; $i < 55; $i++) {
            $this->tool($key, 'list_categories');
        }
        $this->assertStringContainsString('Too many', $this->assertToolError($key, 'list_categories', []));
    }

    public function test_connecting_and_reading_changes_no_business_data(): void
    {
        $count = fn () => [Order::count(), Product::count(), ResellerTransaction::count(), WithdrawRequest::count(), User::count()];
        $before = $count();
        $key = $this->key();
        foreach (['search_products', 'list_categories', 'list_my_orders', 'get_my_wallet'] as $name) {
            $this->tool($key, $name);
        }
        $this->assertSame($before, $count());
    }

    public function test_the_activity_report_shows_who_connected_failed_used_and_disconnected(): void
    {
        \DB::table('activity_event_types')->where('code', 'like', 'claude.%')->delete(); // as on a server before the nightly sync
        \Cache::flush();

        $this->signIn('01711111111', 'wrong-pass')->assertUnauthorized();
        $this->signIn('01799999999', 'wrong-pass')->assertUnauthorized(); // nobody's number
        $this->signIn('01733333333', self::PASSWORD)->assertForbidden();  // a supplier
        $this->assertSame([['claude.connect_failed', $this->me->id, 'পাসওয়ার্ড ভুল']], $this->activity());

        $code = $this->code();
        $this->assertCount(1, $this->activity(), 'signing in alone is not yet connected');
        $keys = $this->exchange($code)->assertOk()->json();
        $keys = $this->renew($keys['refresh_token'])->assertOk()->json(); // renewing is not a new connection
        $this->rpc($keys['access_token'], 'tools/list')->assertOk();      // Claude looking around is not use
        $this->assertSame(['claude.connected', $this->me->id, null], $this->activity()[1]);
        $this->assertCount(2, $this->activity());

        $this->tool($keys['access_token'], 'search_products');
        $this->tool($keys['access_token'], 'get_my_wallet');
        \Cache::flush();
        $this->tool($keys['access_token'], 'get_my_wallet');
        $this->assertSame(['claude.used', $this->me->id, null], $this->activity()[2]);
        $this->assertCount(3, $this->activity(), 'use counts once a day, also after the cache was cleared');

        foreach ([1, 2] as $_) {
            $this->post('/api/mcp/oauth/revoke', ['token' => $keys['refresh_token']])->assertOk();
        }
        $this->assertSame(['claude.disconnect', $this->me->id, 'Claude থেকে'], $this->activity()[3]);
        $this->assertCount(4, $this->activity());

        $this->travel(1)->days();
        $this->tool($this->key(), 'get_my_wallet');
        $this->assertSame(['claude.connected', 'claude.used'], array_column(array_slice($this->activity(), 4), 0));

        $events = app(\App\Service\ActivityEventService::class);
        $events->rollup(now('Asia/Dhaka')->toDateString());
        $this->assertSame([$this->me->id], array_column($events->people($events->range('day'), 'claude.connected'), 'user_id'));
        $this->assertCount(6, $events->timeline($this->me->id)['items']);
        $this->assertCount(0, $events->timeline($this->other->id)['items']);
    }

    public function test_a_broken_activity_log_does_not_stop_claude(): void
    {
        \Schema::drop('activity_events');
        $key = $this->key();
        $this->tool($key, 'get_my_wallet');
        $this->post('/api/mcp/oauth/revoke', ['token' => $key])->assertOk();
        $this->rpc($key, 'ping')->assertUnauthorized();
    }

    // --- helpers ---

    private function activity(): array
    {
        return \DB::table('activity_events as e')->join('activity_event_types as t', 't.id', '=', 'e.event_type_id')
            ->orderBy('e.id')->get(['t.code', 'e.user_id', 'e.value'])->map(fn ($r) => [$r->code, (int) $r->user_id, $r->value])->all();
    }

    private function user(string $type, array $extra = []): User
    {
        return User::factory()->create($extra + ['user_type' => $type, 'banned' => 0, 'password' => Hash::make(self::PASSWORD)]);
    }

    private function product(string $name, Vendor $shop, Category $category, array $extra = []): Product
    {
        return Product::create($extra + ['name' => $name, 'slug' => str($name)->slug(), 'vendor_id' => $shop->id, 'category_id' => $category->id,
            'unit_price' => 90, 'admin_price' => 100, 'approved' => 1, 'published' => 1, 'current_stock' => 5]);
    }

    private function order(User $user, string $number, Vendor $shop, int $status): void
    {
        $order = Order::create(['user_id' => $user->id, 'vendor_id' => $shop->id, 'order_number' => $number, 'status' => $status, 'payment_status' => 'unpaid',
            'customer_name' => 'Buyer', 'customer_phone' => '01788888888', 'shipping_address' => 'HOUSE 5', 'district' => 'Khulna', 'subtotal' => 1000,
            'shipping_fee' => 130, 'discount' => 0, 'total' => 1130, 'remaining_cod' => 1130, 'reseller_profit' => 589]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $this->product->id, 'shop_id' => $shop->id, 'product_name' => 'Rice Cooker',
            'qty' => 1, 'unit_price' => 333, 'admin_price' => 400, 'reseller_price' => 1000, 'line_total' => 1000]);
        DeliveryAssignedInfo::create(['order_id' => $order->id, 'recipient_name' => 'Buyer', 'recipient_phone' => '01788888888', 'recipient_address' => 'HOUSE 5', 'consignment_id' => "CB-{$number}", 'collectable_amount' => 1130, 'courier_stage' => 'order.assigned-for-delivery', 'courier_stage_at' => now()]);
    }

    private function flow(array $change = []): array
    {
        return array_merge(['client_id' => 'claude', 'redirect_uri' => self::CALLBACK, 'response_type' => 'code', 'code_challenge_method' => 'S256', 'state' => 'S1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='), 'resource' => url('api/mcp')], $change);
    }

    private function signIn(string $login, string $password, array $change = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.' . random_int(0, 255) . '.' . random_int(1, 254)])
            ->post('/api/mcp/oauth/authorize', $this->flow($change) + ['login' => $login, 'password' => $password]);
    }

    private function code(string $login = '01711111111'): string
    {
        parse_str(parse_url($this->signIn($login, self::PASSWORD)->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['code'];
    }

    private function exchange(string $code, array $change = []): TestResponse
    {
        return $this->post('/api/mcp/oauth/token', $change + ['grant_type' => 'authorization_code', 'client_id' => 'claude', 'code' => $code,
            'code_verifier' => self::VERIFIER, 'redirect_uri' => self::CALLBACK, 'resource' => url('api/mcp')]);
    }

    private function renew(string $token): TestResponse
    {
        return $this->post('/api/mcp/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => 'claude', 'refresh_token' => $token]);
    }

    private function key(): string
    {
        return $this->exchange($this->code())->assertOk()->json('access_token');
    }

    private function rpc(string $key, string $method, array $params = []): TestResponse
    {
        return $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params], ['Authorization' => "Bearer {$key}"]);
    }

    private function tool(string $key, string $name, array $args = []): array
    {
        $result = $this->rpc($key, 'tools/call', ['name' => $name, 'arguments' => $args])->assertOk()->json('result');
        $this->assertFalse($result['isError'], $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true);
    }

    private function assertToolError(string $key, string $name, array $args): string
    {
        $result = $this->rpc($key, 'tools/call', ['name' => $name, 'arguments' => $args])->assertOk()->json('result');
        $this->assertTrue($result['isError']);

        return $result['content'][0]['text'];
    }
}
