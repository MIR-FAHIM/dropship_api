<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** WhatsApp CRM phase 1: webhook intake (incl. coexistence echoes / history), inbox, replies, notes. */
class WhatsAppCrmTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $reseller;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.enabled' => true,
            'services.whatsapp.access_token' => 'wa-test-token',
            'services.whatsapp.phone_number_id' => '111222333',
            'services.whatsapp.app_secret' => null,
        ]);
        Storage::fake('local');

        $this->admin = $this->user('admin', '01900000000');
        $this->reseller = $this->user('dropshipper', '01711111111');
    }

    private function user(string $type, string $phone): User
    {
        return User::create([
            'name' => ucfirst($type) . ' One', 'email' => $type . '_' . uniqid() . '@example.com', 'password' => bcrypt('password123'),
            'role' => $type, 'user_type' => $type, 'phone' => $phone, 'banned' => 0,
        ]);
    }

    private function auth(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function hook(string $field, array $value): void
    {
        $this->postJson('/api/webhooks/whatsapp', [
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => 'WABA', 'changes' => [['field' => $field, 'value' => $value]]]],
        ])->assertOk();
    }

    private function inbound(string $from, string $wamid, string $text, ?int $ts = null, string $name = 'Rahim'): void
    {
        $this->hook('messages', [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '8801800000000', 'phone_number_id' => '111222333'],
            'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string) ($ts ?? now()->timestamp), 'type' => 'text', 'text' => ['body' => $text]]],
        ]);
    }

    public function test_inbound_message_creates_a_matched_conversation_once(): void
    {
        $this->inbound('8801711111111', 'wamid.A1', 'Bhai payout kobe?');
        $this->inbound('8801711111111', 'wamid.A1', 'Bhai payout kobe?'); // Meta retry
        $this->inbound('8801711111111', 'wamid.A2', 'Ar ekta order');

        $conv = WaConversation::firstOrFail();
        $this->assertSame('8801711111111', $conv->phone);
        $this->assertSame($this->reseller->id, $conv->user_id);
        $this->assertSame('reseller', $conv->contact_type);
        $this->assertSame('Rahim', $conv->profile_name);
        $this->assertSame(2, $conv->unread_count);
        $this->assertSame('Ar ekta order', $conv->last_message_preview);
        $this->assertTrue($conv->window_open);
        $this->assertSame(2, WaMessage::count());

        // Unknown numbers still get a conversation.
        $this->inbound('8801555555555', 'wamid.B1', 'Hello', name: 'Stranger');
        $this->assertSame('unknown', WaConversation::where('phone', '8801555555555')->value('contact_type'));
    }

    public function test_phone_app_echo_history_and_contact_sync(): void
    {
        $this->inbound('8801711111111', 'wamid.C1', 'Assalamu alaikum');

        // Reply typed on the phone (coexistence echo).
        $this->hook('smb_message_echoes', [
            'metadata' => ['display_phone_number' => '8801800000000'],
            'message_echoes' => [['from' => '8801800000000', 'to' => '8801711111111', 'id' => 'wamid.C2', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Walaikum salam']]],
        ]);
        $conv = WaConversation::firstOrFail();
        $echo = WaMessage::where('wamid', 'wamid.C2')->firstOrFail();
        $this->assertSame(['out', 'phone_app'], [$echo->direction, $echo->source]);
        $this->assertSame(0, $conv->unread_count);
        $this->assertSame('Walaikum salam', $conv->last_message_preview);

        // Old chats imported: they keep their time and don't replace the newest preview.
        $old = now()->subDays(20)->timestamp;
        $this->hook('history', [
            'metadata' => ['display_phone_number' => '8801800000000'],
            'history' => [['metadata' => ['phase' => 0], 'threads' => [[
                'id' => '8801711111111',
                'messages' => [
                    ['from' => '8801711111111', 'id' => 'wamid.H1', 'timestamp' => (string) $old, 'type' => 'text', 'text' => ['body' => 'Old question'], 'history_context' => ['status' => 'READ']],
                    ['from' => '8801800000000', 'id' => 'wamid.H2', 'timestamp' => (string) ($old + 60), 'type' => 'text', 'text' => ['body' => 'Old answer'], 'history_context' => ['status' => 'DELIVERED']],
                ],
            ]]]],
        ]);
        $this->assertSame('in', WaMessage::where('wamid', 'wamid.H1')->value('direction'));
        $this->assertSame('out', WaMessage::where('wamid', 'wamid.H2')->value('direction'));
        $this->assertSame('Walaikum salam', $conv->fresh()->last_message_preview);
        $this->assertSame(0, $conv->fresh()->unread_count);

        $this->hook('smb_app_state_sync', [
            'state_sync' => [['type' => 'contact', 'action' => 'add', 'contact' => ['full_name' => 'Rahim Reseller', 'phone_number' => '8801711111111']]],
        ]);
        $this->assertSame('Rahim Reseller', $conv->fresh()->profile_name);
    }

    public function test_signed_webhooks_only_when_app_secret_is_set(): void
    {
        config(['services.whatsapp.app_secret' => 'shh']);
        $payload = ['entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [['from' => '8801711111111', 'id' => 'wamid.S1', 'type' => 'text', 'text' => ['body' => 'hi']]]]]]]]];

        $this->postJson('/api/webhooks/whatsapp', $payload)->assertStatus(401);
        $this->assertSame(0, WaMessage::count());

        $body = json_encode($payload);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'shh'),
        ], $body)->assertOk();
        $this->assertSame(1, WaMessage::count());
    }

    public function test_inbox_and_thread_are_admin_only_and_mark_read(): void
    {
        $this->inbound('8801711111111', 'wamid.D1', 'Need help');
        $conv = WaConversation::firstOrFail();

        $this->getJson('/api/admin/whatsapp/conversations', $this->auth($this->reseller))->assertStatus(403);

        $this->getJson('/api/admin/whatsapp/conversations?type=reseller', $this->auth($this->admin))
            ->assertOk()
            ->assertJsonPath('data.counts.unread', 1)
            ->assertJsonPath('data.conversations.data.0.id', $conv->id);

        $this->getJson('/api/admin/whatsapp/conversations?q=Rahim', $this->auth($this->admin))
            ->assertOk()->assertJsonPath('data.conversations.total', 1);

        $this->getJson("/api/admin/whatsapp/conversations/{$conv->id}", $this->auth($this->admin))
            ->assertOk()
            ->assertJsonPath('data.messages.0.body', 'Need help')
            ->assertJsonPath('data.contact.user_id', $this->reseller->id)
            ->assertJsonMissingPath('data.messages.0.raw');
        $this->assertSame(0, $conv->fresh()->unread_count);
    }

    public function test_reply_text_inside_the_window_and_status_updates(): void
    {
        Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.OUT1']]])]);
        $this->inbound('8801711111111', 'wamid.E1', 'Price?');
        $conv = WaConversation::firstOrFail();

        $this->postJson("/api/admin/whatsapp/conversations/{$conv->id}/messages", ['body' => 'Taka 1290'], $this->auth($this->admin))
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.sender.id', $this->admin->id);

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/111222333/messages')
            && $r['to'] === '8801711111111' && $r['text']['body'] === 'Taka 1290'
            && $r->hasHeader('Authorization', 'Bearer wa-test-token'));

        // Delivery receipts move forward only.
        $this->hook('messages', ['statuses' => [['id' => 'wamid.OUT1', 'status' => 'read']]]);
        $this->hook('messages', ['statuses' => [['id' => 'wamid.OUT1', 'status' => 'delivered']]]);
        $this->assertSame('read', WaMessage::where('wamid', 'wamid.OUT1')->value('status'));
    }

    public function test_reply_blocked_outside_24h_and_meta_errors_are_shown(): void
    {
        $this->inbound('8801711111111', 'wamid.F1', 'Old', now()->subHours(30)->timestamp);
        $conv = WaConversation::firstOrFail();
        $this->assertFalse($conv->window_open);

        $this->postJson("/api/admin/whatsapp/conversations/{$conv->id}/messages", ['body' => 'Hi'], $this->auth($this->admin))
            ->assertStatus(422);

        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Recipient phone number not in allowed list', 'code' => 131030]], 400)]);
        $this->inbound('8801711111111', 'wamid.F2', 'New');
        $this->postJson("/api/admin/whatsapp/conversations/{$conv->id}/messages", ['body' => 'Hi'], $this->auth($this->admin))
            ->assertStatus(422)
            ->assertJsonPath('errors.message.status', 'failed');
        $this->assertStringContainsString('not in allowed list', WaMessage::where('direction', 'out')->value('error'));
    }

    public function test_send_photo_and_read_inbound_media(): void
    {
        Http::fake([
            'graph.facebook.com/*/111222333/media' => Http::response(['id' => 'MEDIA-OUT']),
            'graph.facebook.com/*/111222333/messages' => Http::response(['messages' => [['id' => 'wamid.IMG']]]),
            'graph.facebook.com/*/MEDIA-IN' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp/abc', 'mime_type' => 'image/jpeg']),
            'lookaside.fbsbx.com/*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $this->inbound('8801711111111', 'wamid.G1', 'see');
        $conv = WaConversation::firstOrFail();

        $this->post("/api/admin/whatsapp/conversations/{$conv->id}/messages", [
            'body' => 'Product photo',
            // Raw JPEG header bytes (no GD needed): detected as image/jpeg.
            'file' => UploadedFile::fake()->createWithContent('cooker.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . str_repeat("\x00", 64) . "\xFF\xD9"),
        ], $this->auth($this->admin))->assertStatus(201)->assertJsonPath('data.type', 'image');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages') && ($r['image']['id'] ?? null) === 'MEDIA-OUT' && $r['image']['caption'] === 'Product photo');

        $this->hook('messages', [
            'messages' => [['from' => '8801711111111', 'id' => 'wamid.G2', 'timestamp' => (string) now()->timestamp, 'type' => 'image', 'image' => ['id' => 'MEDIA-IN', 'mime_type' => 'image/jpeg', 'caption' => 'Damaged box']]],
        ]);
        $m = WaMessage::where('wamid', 'wamid.G2')->firstOrFail();
        $this->assertSame('📷 Photo · Damaged box', $conv->fresh()->last_message_preview);

        $res = $this->get("/api/admin/whatsapp/messages/{$m->id}/media", $this->auth($this->admin));
        $res->assertOk();
        $this->assertSame('JPEGDATA', file_get_contents($res->baseResponse->getFile()->getPathname()));
        $this->get("/api/admin/whatsapp/messages/{$m->id}/media", $this->auth($this->reseller))->assertStatus(403);
    }

    public function test_close_reopen_and_notes(): void
    {
        $this->inbound('8801711111111', 'wamid.N1', 'Thanks');
        $conv = WaConversation::firstOrFail();

        $this->patchJson("/api/admin/whatsapp/conversations/{$conv->id}", ['status' => 'closed', 'contact_type' => 'supplier'], $this->auth($this->admin))
            ->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson("/api/admin/whatsapp/conversations/{$conv->id}/notes", ['body' => 'Asked about payout; told Thursday'], $this->auth($this->admin))
            ->assertStatus(201)->assertJsonPath('data.user.id', $this->admin->id);

        // A new message reopens it.
        $this->inbound('8801711111111', 'wamid.N2', 'One more thing');
        $this->assertSame('open', $conv->fresh()->status);
        $this->getJson("/api/admin/whatsapp/conversations/{$conv->id}", $this->auth($this->admin))
            ->assertJsonPath('data.notes.0.body', 'Asked about payout; told Thursday');
    }

    public function test_admin_links_and_unlinks_a_chat_and_auto_match_respects_it(): void
    {
        // Writes from a second SIM: no automatic match.
        $this->inbound('8801999999999', 'wamid.L1', 'Ami Rahim, onno number theke');
        $conv = WaConversation::firstOrFail();
        $this->assertNull($conv->user_id);

        // Search by name, phone tail or ID; non-admins cannot.
        $found = $this->getJson('/api/admin/whatsapp/users/search?q=711111', $this->auth($this->admin))->assertOk()->json('data');
        $this->assertSame($this->reseller->id, $found[0]['id']);
        $this->assertSame($this->reseller->id, $this->getJson('/api/admin/whatsapp/users/search?q=' . $this->reseller->id, $this->auth($this->admin))->json('data.0.id'));
        $this->getJson('/api/admin/whatsapp/users/search?q=Dropshipper', $this->auth($this->reseller))->assertStatus(403);
        $this->putJson("/api/admin/whatsapp/conversations/{$conv->id}/user", ['user_id' => $this->reseller->id], $this->auth($this->reseller))->assertStatus(403);

        // Link by hand → contact card + type.
        $d = $this->putJson("/api/admin/whatsapp/conversations/{$conv->id}/user", ['user_id' => $this->reseller->id], $this->auth($this->admin))->assertOk()->json('data');
        $this->assertSame($this->reseller->id, $d['contact']['user_id']);
        $this->assertSame('reseller', $d['conversation']['contact_type']);
        $this->assertTrue($d['conversation']['user_link_locked']);
        $this->putJson("/api/admin/whatsapp/conversations/{$conv->id}/user", ['user_id' => 999999], $this->auth($this->admin))->assertStatus(422);

        // A wrong automatic match: unlink stays unlinked even when the number matches on the next message.
        $this->inbound('8801711111111', 'wamid.L2', 'Hi');
        $auto = WaConversation::where('phone', '8801711111111')->firstOrFail();
        $this->assertSame($this->reseller->id, $auto->user_id);
        $this->putJson("/api/admin/whatsapp/conversations/{$auto->id}/user", ['user_id' => null], $this->auth($this->admin))->assertOk()
            ->assertJsonPath('data.contact', null);
        $this->inbound('8801711111111', 'wamid.L3', 'Abar');
        $this->assertNull($auto->fresh()->user_id);
        $this->assertSame('unknown', $auto->fresh()->contact_type);

        // Back to automatic matches by phone again.
        $this->putJson("/api/admin/whatsapp/conversations/{$auto->id}/user", ['user_id' => null, 'auto' => true], $this->auth($this->admin))->assertOk()
            ->assertJsonPath('data.conversation.user_id', $this->reseller->id)
            ->assertJsonPath('data.conversation.user_link_locked', false);
    }
}
