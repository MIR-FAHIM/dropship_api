<?php

namespace App\Http\Middleware;

use App\Models\SafeAccessLog;
use App\Models\User;
use App\Service\NotificationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An admin does something in the marketer panel for an expert: /admin/freelance/experts/{expert}/act/...
 * The same controllers run with the expert as the user, so every rule of the expert's own panel counts.
 * Put it after the "admin" middleware. The history names the admin, and the expert gets a notification.
 */
class ActForExpert
{
    public const ADMIN = 'acting_admin';

    /** The admin behind this request, or null when it is the expert. */
    public static function admin(): ?User
    {
        return request()->attributes->get(self::ADMIN);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->attributes->get('api_user') ?? $request->user();
        $expert = User::where('user_type', 'marketer')->find((int) $request->route('expert'));
        if (!$expert) {
            return response()->json(['status' => 'failed', 'message' => 'Expert not found', 'errors' => null], 404);
        }
        $request->route()->forgetParameter('expert'); // the controllers do not know it
        $request->attributes->set(self::ADMIN, $admin);
        $request->setUserResolver(fn () => $expert);

        $response = $next($request);
        if (!$request->isMethod('GET') && $response->isSuccessful()) {
            SafeAccessLog::change($request, (int) $admin?->id, $expert->id);
            $hire = preg_match('~/hires/(\d+)/~', $request->path(), $m) ? $m[1] : null;
            app(NotificationService::class)->createNotificationSafely([
                'title' => $hire ? 'ResellerBrain updated your job' : 'ResellerBrain updated your profile',
                'subtitle' => $hire ? "ResellerBrain did a step of job #{$hire} for you. Please have a look." : 'Your freelance profile, price or services changed. Please have a look.',
                'created_by' => $admin?->id, 'send_to' => $expert->id, 'link' => '/marketer-panel/freelance' . ($hire ? "?open={$hire}" : ''),
                'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
            ]);
        }

        return $response;
    }
}
