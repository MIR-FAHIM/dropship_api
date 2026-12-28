<?php

namespace App\Http\Controllers;

use App\Service\AdminTodoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminTodoController extends Controller
{
    /** GET /reports/today-tasks — product managers get it without the money and accounts lines. */
    public function __invoke(Request $request, AdminTodoService $service): JsonResponse
    {
        $user = $request->attributes->get('api_user') ?? $request->user();
        $roles = [strtolower((string) $user->user_type), strtolower((string) $user->role)];

        return response()->json([
            'status' => 'success',
            'message' => 'Tasks waiting now',
            'data' => $service->list((bool) array_intersect($roles, ['admin', 'superadmin'])),
        ]);
    }
}
