<?php

namespace App\Http\Controllers;

use App\Service\Connector\ConnectorAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The "Claude AI" page in the dropshipper panel: is my account connected to Claude, and disconnect it. */
class ConnectorConnectionController extends Controller
{
    public function __construct(private ConnectorAuthService $auth)
    {
    }

    /** GET /connector/claude */
    public function show(Request $request): JsonResponse
    {
        return $this->answer($request, 'Claude connection');
    }

    /** DELETE /connector/claude */
    public function destroy(Request $request): JsonResponse
    {
        $this->auth->disconnect($request->attributes->get('api_user'));

        return $this->answer($request, 'Claude disconnected');
    }

    private function answer(Request $request, string $message): JsonResponse
    {
        $user = $request->attributes->get('api_user');
        $grants = $this->auth->activeGrants($user);

        return response()->json(['status' => 'success', 'message' => $message, 'data' => [
            'address' => ConnectorAuthService::resourceUrl(),
            'can_connect' => ConnectorAuthService::mayConnect($user),
            'connected' => $grants->isNotEmpty(),
            'connected_at' => $grants->min('code_used_at')?->toIso8601String(),
            'last_used_at' => $grants->max('last_used_at')?->toIso8601String(),
        ]]);
    }
}
