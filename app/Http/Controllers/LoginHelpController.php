<?php

namespace App\Http\Controllers;

use App\Service\LoginHelpService;
use Illuminate\Http\Request;

class LoginHelpController extends Controller
{
    private const MAX_ROWS = 500;

    /**
     * GET /support-tickets/login-help?days=30  (admin:accounts)
     * People who could not sign in because of a wrong password and still have not.
     */
    public function index(Request $request, LoginHelpService $service)
    {
        $days = min(90, max(1, (int) $request->query('days', 30)));
        $rows = $service->waiting($days);

        return response()->json([
            'status' => 'success',
            'message' => 'Login help list fetched successfully',
            'data' => [
                'days' => $days,
                'total' => $rows->count(),
                'not_messaged' => $rows->whereNull('messaged_at')->count(),
                'people' => $rows->take(self::MAX_ROWS)->values(),
            ],
        ]);
    }
}
