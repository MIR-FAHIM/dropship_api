<?php

namespace App\Http\Controllers;

use App\Models\MarketerDocument as Document;
use App\Models\SafeAccessLog;
use App\Models\User;
use App\Service\NotificationService;
use App\Service\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Marketer papers: NID (needed before the account is approved) and optional proof of being an ad expert. */
class MarketerDocumentController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /* ---------- marketer ---------- */

    /** GET /marketer/documents */
    public function mine(Request $request): JsonResponse
    {
        return $this->ok('Documents', $this->sheet($request->user()->id));
    }

    /** POST /marketer/documents (multipart: type, file, value) */
    public function save(Request $request): JsonResponse
    {
        return $this->store($request, $request->user());
    }

    /** DELETE /marketer/documents/{id} — an optional paper. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $doc = Document::where('user_id', $request->user()->id)->find($id);
        if (!$doc || in_array($doc->type, Document::REQUIRED, true)) {
            return $this->failed($doc ? 'The NID can be replaced, not deleted.' : 'Document not found', $doc ? 422 : 404);
        }
        $doc->delete();
        PrivateFiles::delete($doc->file);

        return $this->ok('Deleted', $this->sheet($doc->user_id));
    }

    /** GET /marketer/documents/{id}/file */
    public function myFile(Request $request, int $id): Response
    {
        return PrivateFiles::show(Document::where('user_id', $request->user()->id)->find($id)?->file);
    }

    /* ---------- admin ---------- */

    /** GET /admin/marketers/{id}/documents */
    public function forAdmin(int $id): JsonResponse
    {
        return User::where('user_type', 'marketer')->whereKey($id)->exists() ? $this->ok('Documents', $this->sheet($id)) : $this->failed('Marketer not found', 404);
    }

    /** POST /admin/marketers/{id}/documents — a paper that came by WhatsApp, for example. */
    public function adminSave(Request $request, int $id): JsonResponse
    {
        $user = User::where('user_type', 'marketer')->find($id);

        return $user ? $this->store($request, $user, $this->admin($request)) : $this->failed('Marketer not found', 404);
    }

    /** GET /admin/marketers/documents/{docId}/file */
    public function adminFile(Request $request, int $docId): Response
    {
        $doc = Document::find($docId);
        if ($doc?->file) {
            SafeAccessLog::create(['admin_id' => $this->admin($request)?->id, 'user_id' => $doc->user_id, 'action' => 'document opened', 'data' => ['type' => $doc->type]]);
        }

        return PrivateFiles::show($doc?->file);
    }

    /** PATCH /admin/marketers/documents/{docId} {status: approved|rejected, reason} */
    public function review(Request $request, int $docId): JsonResponse
    {
        $doc = Document::find($docId);
        if (!$doc) {
            return $this->failed('Document not found', 404);
        }
        try {
            $data = $request->validate([
                'status' => ['required', Rule::in([Document::APPROVED, Document::REJECTED])],
                'reason' => ['nullable', 'required_if:status,rejected', 'string', 'max:300'],
            ], ['reason.required_if' => 'Write why, so the marketer can send a better one.']);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $rejected = $data['status'] === Document::REJECTED;
        $admin = $this->admin($request);
        $doc->update(['status' => $data['status'], 'reason' => $rejected ? trim($data['reason']) : null, 'reviewed_by' => $admin?->id, 'reviewed_at' => now()]);
        SafeAccessLog::create(['admin_id' => $admin?->id, 'user_id' => $doc->user_id, 'action' => "document {$data['status']}", 'data' => array_filter(['type' => $doc->type, 'reason' => $doc->reason])]);
        $name = Document::TYPES[$doc->type][0] ?? $doc->type;
        $this->tell($doc->user_id, $admin?->id, $rejected ? 'Document not accepted' : 'Document accepted', $name . ($rejected ? ": {$doc->reason}" : ''));

        return $this->ok('Saved', $this->sheet($doc->user_id));
    }

    /* ---------- shared ---------- */

    private function store(Request $request, User $user, ?User $admin = null): JsonResponse
    {
        try {
            $type = $request->validate(['type' => ['required', Rule::in(array_keys(Document::TYPES))]])['type'];
            [, $canFile, $canText] = Document::TYPES[$type];
            $data = $request->validate([
                'file' => $canFile ? [$canText ? 'required_without:value' : 'required', ...PrivateFiles::RULES] : ['prohibited'],
                'value' => $canText ? [$canFile ? 'required_without:file' : 'required', 'nullable', 'string', 'max:500'] : ['prohibited'],
            ], ['file.required' => 'Choose a photo or PDF.', 'file.required_without' => 'Choose a file, or write the number or link.', 'value.required' => 'Write the link.',
                'file.max' => 'The file must be 5 MB or smaller.', 'file.mimes' => 'Use a JPG, PNG, WEBP or PDF file.', 'file.uploaded' => 'The file is too large for our server. Choose a smaller one.']);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $doc = Document::firstOrNew(['user_id' => $user->id, 'type' => $type]);
        $old = $doc->file;
        $file = $request->file('file');
        $doc->fill(['file' => $file ? PrivateFiles::store($file, "marketer-documents/{$user->id}") : null, 'mime' => $file?->getMimeType(),
            'value' => trim((string) ($data['value'] ?? '')) ?: null, 'status' => Document::PENDING, 'reason' => null, 'reviewed_by' => null, 'reviewed_at' => null])->save();
        PrivateFiles::delete($old);
        if ($admin) {
            SafeAccessLog::create(['admin_id' => $admin->id, 'user_id' => $user->id, 'action' => 'document added', 'data' => ['type' => $type]]);
        } else {
            $this->notifications->createAdminNotifications(['title' => 'Marketer document to check', 'subtitle' => ($user->business_name ?: $user->name) . ': ' . Document::TYPES[$type][0],
                'created_by' => $user->id, 'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance', 'link' => "/admin-panel/marketers/{$user->id}?tab=documents"]);
        }

        return $this->ok('Document saved', $this->sheet($user->id), 201);
    }

    /** Every kind of paper, given or not. */
    private function sheet(int $userId): array
    {
        $docs = Document::where('user_id', $userId)->get()->keyBy('type');

        return [
            'documents' => collect(Document::TYPES)->map(fn ($t, $type) => [
                'type' => $type, 'name' => $t[0], 'required' => in_array($type, Document::REQUIRED, true), 'can_file' => $t[1], 'can_text' => $t[2],
                'document' => ($d = $docs->get($type)) ? $d->only(['id', 'mime', 'value', 'status', 'reason', 'reviewed_at', 'updated_at']) + ['has_file' => $d->file !== null] : null,
            ])->values(),
            'nid_checked' => Document::missingNid($userId) === [],
            'nid_given' => $docs->whereIn('type', Document::REQUIRED)->where('status', '!=', Document::REJECTED)->count() === count(Document::REQUIRED),
            'badges' => Document::badges([$userId])[$userId] ?? [],
        ];
    }

    private function admin(Request $request): ?User
    {
        return $request->attributes->get('api_user') ?? $request->user();
    }

    private function tell(int $to, ?int $from, string $title, string $text): void
    {
        $this->notifications->createNotificationSafely(['title' => $title, 'subtitle' => $text, 'created_by' => $from, 'send_to' => $to, 'link' => '/marketer-panel/profile',
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance']);
    }

    private function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
    }

    private function failed(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => null], $status);
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
