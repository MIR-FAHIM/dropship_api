<?php

namespace App\Http\Controllers;

use App\Models\MarketerProfile;
use App\Models\Order;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaConversationNote;
use App\Models\WaMessage;
use App\Service\WhatsAppCrmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Admin panel → WhatsApp CRM (phase 1): inbox, chat thread, replies (text / photo / file),
 * open-closed status, contact type and internal notes.
 */
class AdminWhatsAppCrmController extends Controller
{
    private const PAGE = 50;

    public function __construct(private readonly WhatsAppCrmService $crm)
    {
    }

    private function ok($data, string $message = 'OK', int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function fail(string $message, int $code = 422, $errors = null)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }

    private function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    /** Setup checklist shown at the top of the page. */
    public function status()
    {
        return $this->ok([
            'configured' => $this->crm->isConfigured(),
            'enabled' => (bool) config('services.whatsapp.enabled'),
            'has_token' => !empty(config('services.whatsapp.access_token')),
            'has_phone_number_id' => !empty(config('services.whatsapp.phone_number_id')),
            'has_verify_token' => !empty(config('services.whatsapp.webhook_verify_token')),
            'has_app_secret' => !empty(config('services.whatsapp.app_secret')),
            'webhook_url' => rtrim((string) config('app.url'), '/') . '/api/webhooks/whatsapp',
            'last_message_at' => WaMessage::max('created_at'),
        ]);
    }

    public function index(Request $request)
    {
        $status = $request->query('status', 'open');
        $type = $request->query('type');
        $q = trim((string) $request->query('q', ''));

        $query = WaConversation::query()->with('user:id,name,user_type,phone,email');
        if (in_array($status, WaConversation::STATUSES, true)) {
            $query->where('status', $status);
        }
        if (in_array($type, WaConversation::TYPES, true)) {
            $query->where('contact_type', $type);
        }
        if ($request->boolean('unread')) {
            $query->where('unread_count', '>', 0);
        }
        if ($q !== '') {
            $digits = preg_replace('/[^0-9]/', '', $q);
            $query->where(function ($w) use ($q, $digits) {
                $w->where('profile_name', 'like', "%{$q}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%"));
                if (strlen($digits) >= 4) {
                    $w->orWhere('phone', 'like', '%' . ltrim($digits, '0') . '%');
                }
            });
        }

        $rows = $query->orderByDesc('last_message_at')->orderByDesc('id')->paginate(min(100, max(10, (int) $request->query('per_page', 30))));

        $counts = WaConversation::query()
            ->selectRaw("SUM(status = 'open') AS open, SUM(status = 'closed') AS closed, SUM(unread_count > 0) AS unread, COUNT(*) AS total")
            ->first();
        $byType = WaConversation::where('status', 'open')
            ->selectRaw('contact_type, COUNT(*) AS c')
            ->groupBy('contact_type')
            ->pluck('c', 'contact_type')
            ->map(fn ($c) => (int) $c);

        return $this->ok([
            'conversations' => $rows,
            'counts' => [
                'open' => (int) $counts->open, 'closed' => (int) $counts->closed,
                'unread' => (int) $counts->unread, 'total' => (int) $counts->total,
                'by_type' => $byType,
            ],
            'configured' => $this->crm->isConfigured(),
        ]);
    }

    /** One chat: messages (newest page, or older with ?before_id=), contact card and notes. Marks it read. */
    public function show(Request $request, $id)
    {
        $conv = WaConversation::with('user:id,name,user_type,phone,email,created_at,banned')->find($id);
        if (!$conv) {
            return $this->fail('Conversation not found', 404);
        }

        $beforeId = (int) $request->query('before_id', 0);
        $messages = WaMessage::with('sender:id,name')
            ->where('conversation_id', $conv->id)
            ->when($beforeId > 0, fn ($q) => $q->where('id', '<', $beforeId))
            ->orderByDesc('id')
            ->limit(self::PAGE + 1)
            ->get();
        $hasMore = $messages->count() > self::PAGE;
        $messages = $messages->take(self::PAGE)->reverse()->values();

        if (!$beforeId && $conv->unread_count > 0) {
            $conv->update(['unread_count' => 0]);
        }

        return $this->ok([
            'conversation' => $conv,
            'messages' => $messages,
            'has_more' => $hasMore,
            'notes' => $beforeId ? [] : WaConversationNote::with('user:id,name')->where('conversation_id', $conv->id)->latest()->get(),
            'contact' => $beforeId ? null : $this->contactCard($conv),
            'configured' => $this->crm->isConfigured(),
        ]);
    }

    /** What the admin should know about this person in ResellerBrain. */
    private function contactCard(WaConversation $conv): ?array
    {
        $user = $conv->user;
        if (!$user) {
            return null;
        }

        $orders = Order::where('user_id', $user->id)
            ->selectRaw('COUNT(*) AS total, SUM(status IN (6, 9, 10, 13)) AS delivered, SUM(status = 8) AS returned, MAX(created_at) AS last_at')
            ->first();

        return [
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_type' => $user->user_type,
            'joined_at' => optional($user->created_at)->toIso8601String(),
            'banned' => (int) $user->banned === 1,
            'business_name' => $user->user_type === 'marketer' ? MarketerProfile::where('user_id', $user->id)->value('business_name') : null,
            'orders' => [
                'total' => (int) ($orders->total ?? 0),
                'delivered' => (int) ($orders->delivered ?? 0),
                'returned' => (int) ($orders->returned ?? 0),
                'last_at' => $orders->last_at,
            ],
        ];
    }

    /** Reply with text, or a photo / file (+ optional caption). */
    public function send(Request $request, $id)
    {
        $conv = WaConversation::find($id);
        if (!$conv) {
            return $this->fail('Conversation not found', 404);
        }
        if (!$this->crm->isConfigured()) {
            return $this->fail('WhatsApp is not connected yet. Add the WhatsApp settings in the server .env first.', 503);
        }
        if (!$conv->window_open) {
            return $this->fail('WhatsApp only allows a free reply within 24 hours of their last message. Wait for them to message, or reply from the phone app.', 422);
        }

        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4096'],
            'file' => ['nullable', 'file', 'max:16384', 'mimes:jpg,jpeg,png,pdf,doc,docx,xls,xlsx,csv,txt,ppt,pptx,zip'],
        ]);
        $body = trim((string) ($data['body'] ?? ''));
        if ($body === '' && !$request->hasFile('file')) {
            return $this->fail('Write a message or attach a file.');
        }

        $message = $request->hasFile('file')
            ? $this->crm->sendMedia($conv, $request->file('file'), $body !== '' ? mb_substr($body, 0, 1024) : null, $this->adminId($request))
            : $this->crm->sendText($conv, $body, $this->adminId($request));

        $message->load('sender:id,name');

        return $message->status === 'failed'
            ? $this->fail('WhatsApp did not accept the message: ' . $message->error, 422, ['message' => $message])
            : $this->ok($message, 'Sent', 201);
    }

    /** Open / close the chat, or correct the contact type. */
    public function update(Request $request, $id)
    {
        $conv = WaConversation::find($id);
        if (!$conv) {
            return $this->fail('Conversation not found', 404);
        }

        $data = $request->validate([
            'status' => ['sometimes', 'in:' . implode(',', WaConversation::STATUSES)],
            'contact_type' => ['sometimes', 'in:' . implode(',', WaConversation::TYPES)],
            'profile_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $conv->update($data);

        return $this->ok($conv->fresh('user:id,name,user_type,phone,email'), 'Updated');
    }

    /** GET /admin/whatsapp/users/search?q= — accounts to link a chat to (name, phone, email or ID). */
    public function searchUsers(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2 && !ctype_digit($q)) {
            return $this->ok([]);
        }
        $digits = preg_replace('/\D/', '', $q);
        $suffix = strlen($digits) >= 6 ? substr($digits, -10) : null;

        $users = User::query()
            ->where(function ($w) use ($q, $suffix) {
                $w->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%");
                if ($suffix) {
                    $w->orWhere('phone', 'like', "%{$suffix}%");
                }
                if (ctype_digit($q)) {
                    $w->orWhere('id', (int) $q);
                }
            })
            ->orderByRaw("CASE WHEN user_type IN ('dropshipper','marketer','vendor') THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(15)
            ->get(['id', 'name', 'phone', 'email', 'user_type', 'banned']);

        return $this->ok($users->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'phone' => $u->phone, 'email' => $u->email,
            'user_type' => $u->user_type, 'banned' => (int) $u->banned === 1,
        ])->values());
    }

    /**
     * PUT /admin/whatsapp/conversations/{id}/user {user_id: int|null}
     * Link the chat to an account by hand, or unlink a wrong match (null). Locked so the automatic
     * phone match does not change it again; {user_id: null, auto: true} hands it back to the automatic match.
     */
    public function linkUser(Request $request, $id)
    {
        $conv = WaConversation::find($id);
        if (!$conv) {
            return $this->fail('Conversation not found', 404);
        }
        $data = $request->validate([
            'user_id' => ['present', 'nullable', 'integer'],
            'auto' => ['sometimes', 'boolean'],
        ]);
        $admin = $request->attributes->get('api_user') ?? $request->user();

        if ($data['user_id']) {
            $user = User::find($data['user_id']);
            if (!$user) {
                return $this->fail('Account not found', 422);
            }
            $conv->forceFill([
                'user_id' => $user->id, 'contact_type' => WhatsAppCrmService::contactType($user),
                'user_link_locked' => true, 'user_linked_by' => $admin?->id, 'user_linked_at' => now(),
            ])->save();
        } elseif (!empty($data['auto'])) {
            // Back to automatic: match by phone right now.
            $match = $this->crm->matchUser($conv->phone);
            $conv->forceFill([
                'user_id' => $match?->id, 'contact_type' => $match ? WhatsAppCrmService::contactType($match) : 'unknown',
                'user_link_locked' => false, 'user_linked_by' => null, 'user_linked_at' => null,
            ])->save();
        } else {
            $conv->forceFill([
                'user_id' => null, 'contact_type' => 'unknown',
                'user_link_locked' => true, 'user_linked_by' => $admin?->id, 'user_linked_at' => now(),
            ])->save();
        }

        $conv = $conv->fresh('user:id,name,user_type,phone,email,created_at,banned');

        return $this->ok(['conversation' => $conv, 'contact' => $this->contactCard($conv)], $conv->user_id ? 'Chat linked to account' : 'Chat unlinked');
    }

    public function addNote(Request $request, $id)
    {
        $conv = WaConversation::find($id);
        if (!$conv) {
            return $this->fail('Conversation not found', 404);
        }
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:3000']]);

        $note = WaConversationNote::create([
            'conversation_id' => $conv->id,
            'user_id' => $this->adminId($request),
            'body' => trim($data['body']),
        ]);

        return $this->ok($note->load('user:id,name'), 'Note saved', 201);
    }

    /** A message's photo / file / voice note (admins only; files are kept on the private disk). */
    public function media($messageId)
    {
        $m = WaMessage::find($messageId);
        if (!$m || !$m->has_media) {
            return $this->fail('File not found', 404);
        }
        $path = $this->crm->mediaFile($m);
        if (!$path) {
            return $this->fail('This file is no longer available from WhatsApp.', 404);
        }

        $name = $m->media_filename ?: basename($path);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $m->media_mime ?: 'application/octet-stream',
            'Content-Disposition' => ($m->type === 'document' ? 'attachment' : 'inline') . '; filename="' . addcslashes($name, '"') . '"',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
