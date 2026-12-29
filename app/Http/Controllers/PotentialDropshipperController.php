<?php

namespace App\Http\Controllers;

use App\Models\PotentialDropshipper;
use App\Models\User;
use App\Service\FirebasePushNotificationService;
use App\Service\NotificationService;
use App\Service\PotentialDropshipperService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Admin → Potential Dropshippers: the scored list and the team's work on it. */
class PotentialDropshipperController extends Controller
{
    public function __construct(private readonly PotentialDropshipperService $service)
    {
    }

    /** GET /potential-dropshippers: everyone on the list; the page filters. */
    public function index()
    {
        return response()->json(['status' => 'success', 'message' => 'Potential dropshippers', 'data' => $this->service->list()]);
    }

    /** GET /potential-dropshippers/search?search= : any dropshipper, to put on the list by hand. */
    public function search(Request $request)
    {
        $search = trim((string) $request->validate(['search' => ['required', 'string', 'min:2', 'max:80']])['search']);
        $people = User::where('user_type', 'dropshipper')->where('banned', 0)
            ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")->when(ctype_digit($search), fn ($w) => $w->orWhere('id', (int) $search)))
            ->orderBy('name')->limit(10)->get(['id', 'name', 'phone']);

        return response()->json(['status' => 'success', 'message' => 'Dropshippers', 'data' => $people]);
    }

    /**
     * POST /potential-dropshippers/{userId}/invite-marketing {message}
     * Invites them to Hire Experts: a notification and an app push. They send the hire request themselves,
     * because it asks them to agree to a price.
     */
    public function inviteMarketing(Request $request, NotificationService $notifications, FirebasePushNotificationService $push, int $userId)
    {
        $message = trim($request->validate(['message' => ['required', 'string', 'max:500']])['message']);
        $user = User::whereKey($userId)->where('user_type', 'dropshipper')->where('banned', 0)->first();
        if (!$user) {
            return response()->json(['status' => 'failed', 'message' => 'Dropshipper not found', 'errors' => null], 404);
        }
        $admin = ($request->attributes->get('api_user') ?? $request->user())?->id;
        $title = 'প্রফেশনাল মার্কেটিং';
        $sent = $notifications->createNotificationSafely([
            'title' => $title, 'subtitle' => Str::limit($message, 250, '…'), 'created_by' => $admin, 'send_to' => $user->id, 'link' => '/app/hire-experts',
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
        ]);
        if (!$sent) {
            return response()->json(['status' => 'failed', 'message' => 'The invitation could not be sent. Try again.', 'errors' => null], 500);
        }
        try {
            $push->sendToUser($user, $title, $message, ['type' => 'freelance', 'url' => rtrim((string) config('app.frontend_url', 'https://resellerbrain.com'), '/') . '/app/hire-experts']);
        } catch (\Throwable $e) {
            Log::warning('Marketing invite push failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }

        $row = PotentialDropshipper::firstOrNew(['user_id' => $user->id], ['status' => 'new']);
        $row->marketing_invited_at = now();
        if ($row->status !== 'follow_up') { // a planned follow-up keeps its date
            $row->fill(['status' => 'contacted', 'status_at' => now(), 'contacted_at' => now()]);
        }
        $row->updated_by = $admin;
        $row->save();

        return response()->json(['status' => 'success', 'message' => 'Invitation sent', 'data' => $row->only(['user_id', 'status', 'marketing_invited_at'])]);
    }

    /** PATCH /potential-dropshippers/{userId} {status?, note?, follow_up_on?, added?} */
    public function update(Request $request, int $userId)
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(PotentialDropshipper::STATUSES)],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'follow_up_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'added' => ['sometimes', 'boolean'],
        ]);
        if (!User::whereKey($userId)->where('user_type', 'dropshipper')->exists()) {
            return response()->json(['status' => 'failed', 'message' => 'Dropshipper not found', 'errors' => null], 404);
        }

        $row = PotentialDropshipper::firstOrNew(['user_id' => $userId], ['status' => 'new']);
        if (array_key_exists('note', $data)) {
            $row->note = trim((string) $data['note']) ?: null;
        }
        if (isset($data['status'])) {
            $row->status = $data['status'];
            $row->status_at = now();
            if ($row->status === 'new') {
                $row->contacted_at = null;
            } elseif (in_array($row->status, ['contacted', 'follow_up'], true)) {
                // Orders after this moment count as "ordered after contact".
                $row->contacted_at = now();
            }
        }
        if (array_key_exists('added', $data)) {
            $row->added_at = $data['added'] ? now() : null;
            if ($data['added'] && in_array($row->status, ['not_interested', 'hidden'], true)) {
                $row->fill(['status' => 'new', 'status_at' => now(), 'contacted_at' => null]);
            }
        }
        if (array_key_exists('follow_up_on', $data)) {
            $row->follow_up_on = $data['follow_up_on'];
        }
        if ($row->status !== 'follow_up') {
            $row->follow_up_on = null;
        }
        $row->updated_by = ($request->attributes->get('api_user') ?? $request->user())?->id;
        $row->save();

        return response()->json(['status' => 'success', 'message' => 'Saved', 'data' => $row->only(['user_id', 'status', 'note', 'follow_up_on', 'contacted_at'])]);
    }
}
