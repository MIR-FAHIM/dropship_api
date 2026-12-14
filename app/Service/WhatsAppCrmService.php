<?php

namespace App\Service;

use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * WhatsApp CRM (admin panel), phase 1.
 *
 * Webhook intake (all from POST /api/webhooks/whatsapp):
 *  - "messages"           : messages from contacts, their names, and delivery statuses of what we sent
 *  - "smb_message_echoes" : replies sent from the WhatsApp Business app on the phone (coexistence)
 *  - "history"            : past chats Meta imports when the Business app number is connected (coexistence)
 *  - "smb_app_state_sync" : contact names saved in the Business app (coexistence)
 *
 * Sending: text and image/document replies inside WhatsApp's 24-hour window.
 */
class WhatsAppCrmService
{
    private const STATUS_RANK = ['sending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private readonly WhatsAppCloudService $cloud)
    {
    }

    /* ------------------------------------------------------------------ intake */

    public function ingestPayload(array $payload): void
    {
        foreach (Arr::get($payload, 'entry', []) as $entry) {
            foreach (Arr::get($entry, 'changes', []) as $change) {
                $field = (string) Arr::get($change, 'field', 'messages');
                $value = (array) Arr::get($change, 'value', []);

                try {
                    match ($field) {
                        'smb_message_echoes' => $this->ingestEchoes($value),
                        'history' => $this->ingestHistory($value),
                        'smb_app_state_sync' => $this->ingestContactSync($value),
                        default => $this->ingestMessages($value),
                    };
                } catch (\Throwable $e) {
                    Log::warning("WhatsApp CRM intake failed ({$field}): " . $e->getMessage());
                }
            }
        }
    }

    private function ingestMessages(array $value): void
    {
        $names = [];
        foreach (Arr::get($value, 'contacts', []) as $c) {
            if ($wa = Arr::get($c, 'wa_id')) {
                $names[$this->cloud->normalizePhone($wa)] = Arr::get($c, 'profile.name');
            }
        }

        foreach (Arr::get($value, 'messages', []) as $msg) {
            $phone = $this->cloud->normalizePhone(Arr::get($msg, 'from'));
            if (!$phone || !Arr::get($msg, 'id')) {
                continue;
            }
            $conv = $this->conversationFor($phone, $names[$phone] ?? null);
            $this->store($conv, $msg, 'in', 'contact');
        }

        foreach (Arr::get($value, 'statuses', []) as $s) {
            $this->applyStatus($s);
        }
    }

    /** Replies typed in the WhatsApp Business app on the phone. */
    private function ingestEchoes(array $value): void
    {
        foreach (Arr::get($value, 'message_echoes', []) as $msg) {
            $phone = $this->cloud->normalizePhone(Arr::get($msg, 'to'));
            if (!$phone || !Arr::get($msg, 'id')) {
                continue;
            }
            $this->store($this->conversationFor($phone), $msg, 'out', 'phone_app');
        }
    }

    /** Past chats imported once when the Business app number is connected. */
    private function ingestHistory(array $value): void
    {
        $business = $this->cloud->normalizePhone(Arr::get($value, 'metadata.display_phone_number'));

        foreach (Arr::get($value, 'history', []) as $chunk) {
            foreach (Arr::get($chunk, 'threads', []) as $thread) {
                $phone = $this->cloud->normalizePhone(Arr::get($thread, 'id'));
                if (!$phone) {
                    continue;
                }
                $conv = $this->conversationFor($phone);
                $messages = Arr::get($thread, 'messages', []);
                usort($messages, fn ($a, $b) => (int) Arr::get($a, 'timestamp') <=> (int) Arr::get($b, 'timestamp'));

                foreach ($messages as $msg) {
                    $from = $this->cloud->normalizePhone(Arr::get($msg, 'from'));
                    $out = $from !== null && ($from === $business || $from !== $phone);
                    $this->store($conv, $msg, $out ? 'out' : 'in', 'history');
                }
            }
        }
    }

    /** Names saved in the Business app's contact list. */
    private function ingestContactSync(array $value): void
    {
        foreach (Arr::get($value, 'state_sync', []) as $item) {
            if (Arr::get($item, 'type') !== 'contact' || Arr::get($item, 'action') === 'remove') {
                continue;
            }
            $phone = $this->cloud->normalizePhone(Arr::get($item, 'contact.phone_number'));
            $name = Arr::get($item, 'contact.full_name') ?: Arr::get($item, 'contact.first_name');
            if ($phone && $name) {
                $conv = WaConversation::where('phone', $phone)->first();
                if ($conv) {
                    $conv->update(['profile_name' => $name]);
                }
            }
        }
    }

    /* ------------------------------------------------------------ conversations */

    public function conversationFor(string $phone, ?string $name = null): WaConversation
    {
        $conv = WaConversation::firstOrCreate(['phone' => $phone], ['status' => 'open']);

        $changes = [];
        if ($name && $conv->profile_name !== $name) {
            $changes['profile_name'] = mb_substr($name, 0, 255);
        }
        // An admin's manual link / unlink (user_link_locked) is never overwritten by the phone match.
        if (!$conv->user_id && !$conv->user_link_locked && ($user = $this->matchUser($phone))) {
            $changes['user_id'] = $user->id;
            $changes['contact_type'] = self::contactType($user);
        }
        if ($changes) {
            $conv->update($changes);
        }

        return $conv;
    }

    /** Find the ResellerBrain account behind a phone number (last 10 digits, like the activation flow). */
    public function matchUser(string $phone): ?User
    {
        $suffix = substr($phone, -10);
        if (strlen($suffix) < 10) {
            return null;
        }

        return User::where('phone', $phone)
            ->orWhere('phone', '0' . $suffix)
            ->orWhere('phone', 'like', "%{$suffix}")
            ->orderByRaw("CASE WHEN user_type IN ('dropshipper','marketer','vendor') THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
    }

    public static function contactType(?User $user): string
    {
        return match (strtolower((string) $user?->user_type)) {
            'dropshipper', 'seller' => 'reseller',
            'marketer' => 'marketer',
            'vendor' => 'supplier',
            'admin', 'superadmin' => 'team',
            default => 'unknown',
        };
    }

    /* ----------------------------------------------------------------- messages */

    /** Store one webhook message (deduped by wamid) and update the conversation. */
    private function store(WaConversation $conv, array $msg, string $direction, string $source): ?WaMessage
    {
        $wamid = (string) Arr::get($msg, 'id');
        if ($wamid !== '' && WaMessage::where('wamid', $wamid)->exists()) {
            return null;
        }

        $parsed = self::parse($msg);
        $sentAt = Arr::get($msg, 'timestamp') ? Carbon::createFromTimestamp((int) Arr::get($msg, 'timestamp')) : now();
        $status = $direction === 'in'
            ? 'received'
            : (Arr::get($msg, 'history_context.status') ? strtolower((string) Arr::get($msg, 'history_context.status')) : 'sent');

        $message = WaMessage::create($parsed + [
            'conversation_id' => $conv->id,
            'wamid' => $wamid ?: null,
            'direction' => $direction,
            'source' => $source,
            'status' => mb_substr($status, 0, 20),
            'sent_at' => $sentAt,
            'raw' => $msg,
        ]);

        $this->touchConversation($conv, $message, countUnread: $direction === 'in' && $source === 'contact');

        if ($message->has_media && $source !== 'history') {
            // Meta media links expire: keep a copy, after the webhook has been answered.
            dispatch(fn () => app(self::class)->mediaFile(WaMessage::find($message->id)))->afterResponse();
        }

        return $message;
    }

    private function touchConversation(WaConversation $conv, WaMessage $m, bool $countUnread): void
    {
        $at = $m->sent_at ?? now();
        if ($conv->last_message_at && $at->lt($conv->last_message_at)) {
            // An older (history) message: keep the newest preview, but the reply window may still move.
            if ($m->direction === 'in' && (!$conv->last_inbound_at || $at->gt($conv->last_inbound_at))) {
                $conv->update(['last_inbound_at' => $at]);
            }

            return;
        }

        $changes = [
            'last_message_preview' => mb_substr(self::preview($m), 0, 255),
            'last_direction' => $m->direction,
            'last_message_at' => $at,
        ];
        if ($m->direction === 'in') {
            $changes['last_inbound_at'] = $at;
        }
        if ($countUnread) {
            $changes['unread_count'] = $conv->unread_count + 1;
            $changes['status'] = 'open'; // a new message reopens a closed chat
        }
        if ($m->direction === 'out' && $m->source === 'phone_app') {
            $changes['unread_count'] = 0; // answered from the phone
        }
        $conv->update($changes);
    }

    private function applyStatus(array $s): void
    {
        $wamid = Arr::get($s, 'id');
        $status = Arr::get($s, 'status');
        if (!$wamid || !$status) {
            return;
        }
        $m = WaMessage::where('wamid', $wamid)->first();
        if (!$m) {
            return;
        }
        if ($status === 'failed') {
            $m->update(['status' => 'failed', 'error' => mb_substr((string) (Arr::get($s, 'errors.0.error_data.details') ?: Arr::get($s, 'errors.0.title', 'Delivery failed')), 0, 500)]);

            return;
        }
        if ((self::STATUS_RANK[$status] ?? -1) > (self::STATUS_RANK[$m->status] ?? -1)) {
            $m->update(['status' => $status]);
        }
    }

    /** Text / caption / media info from a WhatsApp message object. */
    public static function parse(array $msg): array
    {
        $type = (string) (Arr::get($msg, 'type') ?: 'text');
        $out = ['type' => mb_substr($type, 0, 30), 'body' => null, 'media_id' => null, 'media_mime' => null, 'media_filename' => null];

        switch ($type) {
            case 'text':
                $out['body'] = Arr::get($msg, 'text.body');
                break;
            case 'image':
            case 'video':
            case 'audio':
            case 'sticker':
            case 'document':
                $out['body'] = Arr::get($msg, "{$type}.caption");
                $out['media_id'] = Arr::get($msg, "{$type}.id");
                $out['media_mime'] = Arr::get($msg, "{$type}.mime_type");
                $out['media_filename'] = Arr::get($msg, "{$type}.filename");
                break;
            case 'button':
                $out['body'] = Arr::get($msg, 'button.text');
                break;
            case 'interactive':
                $out['body'] = Arr::get($msg, 'interactive.button_reply.title') ?: Arr::get($msg, 'interactive.list_reply.title');
                break;
            case 'location':
                $out['body'] = trim('📍 ' . Arr::get($msg, 'location.name', '') . ' ' . Arr::get($msg, 'location.latitude') . ',' . Arr::get($msg, 'location.longitude'));
                break;
            case 'reaction':
                $out['body'] = 'Reacted ' . Arr::get($msg, 'reaction.emoji', '');
                break;
            case 'contacts':
                $out['body'] = '👤 ' . Arr::get($msg, 'contacts.0.name.formatted_name', 'Contact card');
                break;
            default:
                $out['body'] = Arr::get($msg, 'text.body') ?: "[{$type} message]";
        }

        return $out;
    }

    public static function preview(WaMessage $m): string
    {
        $icon = ['image' => '📷 Photo', 'video' => '🎬 Video', 'audio' => '🎤 Voice', 'document' => '📄 ' . ($m->media_filename ?: 'Document'), 'sticker' => 'Sticker'][$m->type] ?? null;
        $text = trim((string) $m->body);

        return $icon ? trim($icon . ($text !== '' ? ' · ' . $text : '')) : ($text !== '' ? $text : "[{$m->type}]");
    }

    /* ------------------------------------------------------------------ sending */

    /** Send a text reply. Returns the stored message (status sent or failed). */
    public function sendText(WaConversation $conv, string $body, ?int $userId): WaMessage
    {
        $message = WaMessage::create([
            'conversation_id' => $conv->id, 'direction' => 'out', 'source' => 'crm', 'type' => 'text',
            'body' => $body, 'status' => 'sending', 'sent_by' => $userId, 'sent_at' => now(),
        ]);

        return $this->dispatchSend($conv, $message, [
            'type' => 'text',
            'text' => ['preview_url' => true, 'body' => $body],
        ]);
    }

    /** Upload a photo / file to Meta and send it. */
    public function sendMedia(WaConversation $conv, UploadedFile $file, ?string $caption, ?int $userId): WaMessage
    {
        $mime = (string) $file->getMimeType();
        $type = str_starts_with($mime, 'image/') && in_array($mime, ['image/jpeg', 'image/png'], true) ? 'image' : 'document';
        $path = $file->store('whatsapp/out/' . now()->format('Y/m'), 'local');

        $message = WaMessage::create([
            'conversation_id' => $conv->id, 'direction' => 'out', 'source' => 'crm', 'type' => $type,
            'body' => $caption, 'media_mime' => $mime, 'media_filename' => $file->getClientOriginalName(),
            'media_path' => $path, 'status' => 'sending', 'sent_by' => $userId, 'sent_at' => now(),
        ]);

        try {
            $upload = Http::timeout(30)->withToken($this->token())
                ->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName(), ['Content-Type' => $mime])
                ->post($this->graph($this->phoneNumberId() . '/media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);
            $mediaId = $upload->json('id');
            if (!$upload->successful() || !$mediaId) {
                return $this->fail($conv, $message, $upload->json('error.error_user_msg') ?: $upload->json('error.message') ?: 'Upload failed');
            }
            $message->update(['media_id' => $mediaId]);
        } catch (\Throwable $e) {
            return $this->fail($conv, $message, 'Could not reach WhatsApp: ' . $e->getMessage());
        }

        $media = array_filter(['id' => $mediaId, 'caption' => $caption ?: null, 'filename' => $type === 'document' ? $file->getClientOriginalName() : null]);

        return $this->dispatchSend($conv, $message, ['type' => $type, $type => $media]);
    }

    private function dispatchSend(WaConversation $conv, WaMessage $message, array $content): WaMessage
    {
        try {
            $res = Http::timeout(15)->withToken($this->token())->acceptJson()
                ->post($this->graph($this->phoneNumberId() . '/messages'), [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $conv->phone,
                ] + $content);
        } catch (\Throwable $e) {
            return $this->fail($conv, $message, 'Could not reach WhatsApp: ' . $e->getMessage());
        }

        $wamid = $res->json('messages.0.id');
        if (!$res->successful() || !$wamid) {
            return $this->fail($conv, $message, $res->json('error.error_user_msg') ?: $res->json('error.message') ?: ('HTTP ' . $res->status()));
        }

        $message->update(['wamid' => $wamid, 'status' => 'sent']);
        $this->touchConversation($conv->fresh(), $message, countUnread: false);
        $conv->update(['unread_count' => 0]);

        return $message->fresh();
    }

    private function fail(WaConversation $conv, WaMessage $message, string $error): WaMessage
    {
        $message->update(['status' => 'failed', 'error' => mb_substr($error, 0, 500)]);

        return $message->fresh();
    }

    /* -------------------------------------------------------------------- media */

    /** Local copy of a message's photo / file (downloaded from Meta the first time). */
    public function mediaFile(?WaMessage $m): ?string
    {
        if (!$m) {
            return null;
        }
        if ($m->media_path && Storage::disk('local')->exists($m->media_path)) {
            return $m->media_path;
        }
        if (!$m->media_id || !$this->cloud->isConfigured()) {
            return null;
        }

        try {
            $info = Http::timeout(15)->withToken($this->token())->get($this->graph($m->media_id));
            $url = $info->json('url');
            if (!$info->successful() || !$url) {
                return null;
            }
            $file = Http::timeout(60)->withToken($this->token())->get($url);
            if (!$file->successful()) {
                return null;
            }
            $mime = $m->media_mime ?: $info->json('mime_type');
            $ext = Str::of((string) $mime)->after('/')->before(';')->replace(['jpeg', 'mpeg', 'ogg'], ['jpg', 'mp3', 'ogg'])->value() ?: 'bin';
            $path = 'whatsapp/in/' . now()->format('Y/m') . '/' . $m->id . '_' . Str::random(8) . '.' . $ext;
            Storage::disk('local')->put($path, $file->body());
            $m->forceFill(['media_path' => $path, 'media_mime' => $mime])->saveQuietly();

            return $path;
        } catch (\Throwable $e) {
            Log::warning('WhatsApp media download failed: ' . $e->getMessage(), ['message_id' => $m->id]);

            return null;
        }
    }

    /* ------------------------------------------------------------------ helpers */

    public function isConfigured(): bool
    {
        return $this->cloud->isConfigured();
    }

    private function token(): string
    {
        return (string) config('services.whatsapp.access_token');
    }

    private function phoneNumberId(): string
    {
        return (string) config('services.whatsapp.phone_number_id');
    }

    private function graph(string $path): string
    {
        $v = rtrim((string) config('services.whatsapp.api_version', 'v22.0'), '/');

        return "https://graph.facebook.com/{$v}/" . ltrim($path, '/');
    }
}
