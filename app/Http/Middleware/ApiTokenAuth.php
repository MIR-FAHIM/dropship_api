<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Models\ApiToken;
use App\Models\SafeAccessLog;
use App\Models\SafeAccessSession;
use Illuminate\Support\Facades\Log;


class ApiTokenAuth
{
public function handle(Request $request, Closure $next, $scope = null)
{
    $plainToken = $request->bearerToken();

    if (!$plainToken) {
        return response()->json([
            'status'=>'error',
            'message'=>'API token missing'], 401);
    }

    $tokenHash = hash('sha256', $plainToken);

    $apiToken = ApiToken::with('user')
        ->where('token_hash', $tokenHash)
        ->first();

    if (!$apiToken || !$apiToken->isValid()) {
        return response()->json(['message'=>'Invalid or expired API token'], 401);
    }

    if (!$apiToken->user) {
        return response()->json(['message'=>'Token user not found'], 401);
    }

    if ($scope && !$apiToken->hasScope($scope)) {
        return response()->json(['message'=>'Insufficient permission'], 403);
    }

    $isMarketer = $apiToken->user->user_type === 'marketer';
    $isMarketerPanel = $request->routeIs('marketer.panel.*');
    if (($isMarketerPanel && (!$isMarketer || $apiToken->user->banned !== 0))
        || ($isMarketer && !$isMarketerPanel && !$request->routeIs('auth.logout'))) {
        return response()->json(['message' => 'Insufficient permission'], 403);
    }

    $safe = $apiToken->name === SafeAccessSession::TOKEN_NAME ? SafeAccessSession::with('admin')->where('api_token_id', $apiToken->id)->whereNull('ended_at')->first() : null;
    if ($apiToken->name === SafeAccessSession::TOKEN_NAME) {
        if (!$safe?->admin || (int) $safe->admin->banned === 1 || !$safe->admin->canManagePlatformAccounts()) {
            return response()->json(['message' => 'Invalid or expired API token'], 401);
        }
        // The changes below are the admin's, and the history names them (ActForExpert::admin()).
        $request->attributes->set(ActForExpert::ADMIN, $safe->admin);
        $request->attributes->set('safe_access', $safe);
        if ($safe->mode !== SafeAccessSession::FULL && !$request->isMethodSafe() && !$request->routeIs('marketer.panel.safe-access.*', 'auth.logout')) {
            return response()->json(['status' => 'failed', 'message' => 'You are viewing only. Turn on "Full action" in the bar at the top to change something.', 'errors' => null], 403);
        }
    }

    // Attach user and token manually
    $request->attributes->set('api_user', $apiToken->user);
    $request->attributes->set('api_token', $apiToken);
    $request->setUserResolver(fn () => $apiToken->user);

    // Activity report: the first request of the day (Asia/Dhaka) on this token
    // counts as "used the app today". One cheap insert per token per day.
    try {
        $dayStart = now('Asia/Dhaka')->startOfDay();
        if (!$safe && (!$apiToken->last_used_at || $apiToken->last_used_at->lt($dayStart))) {
            \App\Models\ActivityLog::record(\App\Models\ActivityLog::APP_ACTIVE, $apiToken->user, $request);
        }
    } catch (\Throwable $e) {
        // never block the request
    }

    // Update last used info
    $apiToken->update([
        'last_used_at' => now(),
        'ip' => $request->ip(),
    ]);

    $response = $next($request);
    if ($safe && !$request->isMethodSafe() && !$request->routeIs('marketer.panel.safe-access.*') && $response->isSuccessful()) {
        SafeAccessLog::change($request, $safe->admin_id, $safe->user_id, $safe->id);
    }

    return $response;
}
}
