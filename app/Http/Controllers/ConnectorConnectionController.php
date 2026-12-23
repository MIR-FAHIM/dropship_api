<?php

namespace App\Http\Controllers;

use App\Models\ConnectorAdminLog;
use App\Models\User;
use App\Service\Connector\ConnectorAudience;
use App\Service\Connector\ConnectorAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The "Claude AI" pages in the dropshipper and admin panels: is my account connected to Claude, and disconnect it. */
class ConnectorConnectionController extends Controller
{
    public function __construct(private ConnectorAuthService $auth)
    {
    }

    /** GET /connector/claude */
    public function show(Request $request): JsonResponse
    {
        return $this->answer($request, 'Claude connection', ConnectorAudience::Dropshipper);
    }

    /** DELETE /connector/claude */
    public function destroy(Request $request): JsonResponse
    {
        $this->auth->disconnect($request->attributes->get('api_user'), ConnectorAudience::Dropshipper);

        return $this->answer($request, 'Claude disconnected', ConnectorAudience::Dropshipper);
    }

    /** GET /connector/claude-admin (admin and superadmin): also the latest uses, of every admin */
    public function showAdmin(Request $request): JsonResponse
    {
        return $this->answer($request, 'Claude connection', ConnectorAudience::Admin, ['log' => ConnectorAdminLog::with('user:id,name')
            ->orderByDesc('id')->limit(50)->get()->map(fn (ConnectorAdminLog $row) => [
                'id' => $row->id, 'who' => $row->user?->name, 'event' => $row->event, 'detail' => $row->detail, 'at' => $row->created_at?->toIso8601String(),
            ])->all()]);
    }

    /** DELETE /connector/claude-admin */
    public function destroyAdmin(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->attributes->get('api_user');
        $this->auth->disconnect($user, ConnectorAudience::Admin);
        ConnectorAdminLog::note($user->id, 'disconnected', 'From the admin panel', $request->ip());

        return $this->showAdmin($request);
    }

    private function answer(Request $request, string $message, ConnectorAudience $audience, array $more = []): JsonResponse
    {
        $user = $request->attributes->get('api_user');
        $grants = $this->auth->activeGrants($user, $audience);

        return response()->json(['status' => 'success', 'message' => $message, 'data' => [
            'address' => $audience->resourceUrl(),
            'can_connect' => $audience->mayConnect($user),
            'connected' => $grants->isNotEmpty(),
            'connected_at' => $grants->min('code_used_at')?->toIso8601String(),
            'last_used_at' => $grants->max('last_used_at')?->toIso8601String(),
        ] + $more]);
    }
}
