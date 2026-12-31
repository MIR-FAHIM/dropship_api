<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\SafeAccessLog;
use App\Models\SafeAccessSession as Session;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** An admin opens a marketer's panel without a password: read only first, for two hours, and every change is written down. */
class SafeAccessController extends Controller
{
    /** POST /admin/marketers/{id}/safe-access */
    public function start(Request $request, int $id): JsonResponse
    {
        $admin = $request->attributes->get('api_user') ?? $request->user();
        $marketer = User::where('user_type', 'marketer')->find($id);
        if (!$marketer) {
            return $this->fail('Marketer not found', 404);
        }
        if ((int) $marketer->banned !== 0) {
            return $this->fail('This account is not active, so its panel can not be opened.', 422);
        }
        $made = ApiTokenService::create($marketer, ['basic'], 1, Session::TOKEN_NAME);
        $ends = now()->addHours(Session::HOURS);
        $made['token']->update(['expires_at' => $ends]);
        $session = Session::create(['admin_id' => $admin->id, 'user_id' => $marketer->id, 'api_token_id' => $made['token']->id, 'mode' => Session::READ, 'ip' => $request->ip(), 'expires_at' => $ends]);
        $this->log($session, 'opened the panel');

        return $this->ok('Panel opened', ['token' => $made['plain'], 'user' => $marketer->only(['id', 'name', 'business_name', 'email', 'phone', 'user_type', 'role', 'banned']), 'session' => $this->present($session)]);
    }

    /** GET /marketer/safe-access — null when this is the marketer's own login. */
    public function show(Request $request): JsonResponse
    {
        $session = $request->attributes->get('safe_access');

        return $this->ok('Safe access', $session ? $this->present($session) : null);
    }

    /** PATCH /marketer/safe-access {mode: read|full} */
    public function mode(Request $request): JsonResponse
    {
        $session = $request->attributes->get('safe_access');
        $mode = $request->input('mode');
        if (!$session || !in_array($mode, [Session::READ, Session::FULL], true)) {
            return $this->fail('Only an admin with safe access can do this.', 403);
        }
        if ($session->mode !== $mode) {
            $session->update(['mode' => $mode]);
            $this->log($session, $mode === Session::FULL ? 'turned on full action' : 'back to view only');
        }

        return $this->ok('Saved', $this->present($session));
    }

    /** DELETE /marketer/safe-access — back to the admin panel. */
    public function end(Request $request): JsonResponse
    {
        $session = $request->attributes->get('safe_access');
        if (!$session) {
            return $this->fail('Only an admin with safe access can do this.', 403);
        }
        $session->update(['ended_at' => now()]);
        ApiToken::whereKey($session->api_token_id)->update(['is_revoked' => true]);
        $this->log($session, 'closed the panel');

        return $this->ok('Closed', null);
    }

    /** GET /admin/marketers/{id}/audit */
    public function audit(Request $request, int $id): JsonResponse
    {
        $rows = SafeAccessLog::with('admin:id,name')->where('user_id', $id)->latest('id')->paginate(max(1, min(100, (int) $request->input('per_page', 30))));
        $rows->setCollection($rows->getCollection()->map(fn (SafeAccessLog $l) => $l->only(['id', 'session_id', 'action', 'hire_id', 'data', 'created_at']) + ['by' => $l->admin?->name]));

        return $this->ok('History', $rows);
    }

    private function log(Session $session, string $action): void
    {
        SafeAccessLog::create(['session_id' => $session->id, 'admin_id' => $session->admin_id, 'user_id' => $session->user_id, 'action' => $action]);
    }

    private function present(Session $s): array
    {
        return ['mode' => $s->mode, 'admin' => $s->admin?->name, 'expires_at' => $s->expires_at];
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => null], $status);
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
