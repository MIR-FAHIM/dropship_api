<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Service\ActivityReportService;
use App\Service\ApiTokenService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ActivityReportController extends Controller
{
    public function __construct(private ActivityReportService $service)
    {
    }

    /** GET /reports/activity?period=day|week|month&date=YYYY-MM-DD */
    public function index(Request $request)
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(ActivityReportService::PERIODS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Activity report',
            'data' => $this->service->report($data['period'] ?? 'day', $data['date'] ?? null),
        ]);
    }

    /** GET /reports/activity/{key}/users?period=&date=&user_type= */
    public function people(Request $request, string $key)
    {
        if (!array_key_exists($key, $this->service->definitions())) {
            return response()->json(['status' => 'failed', 'message' => 'Unknown activity', 'errors' => null], 404);
        }

        $data = $request->validate([
            'period' => ['nullable', Rule::in(ActivityReportService::PERIODS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'user_type' => ['nullable', Rule::in(ActivityReportService::USER_TYPES)],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Activity users',
            'data' => $this->service->people($key, $data['period'] ?? 'day', $data['date'] ?? null, $data['user_type'] ?? null),
        ]);
    }

    /**
     * POST /activity/track  {action: contact_click, channel: whatsapp|call|email|contact_form|messenger, page?}
     *                       {action: take_care_link, step: ActivityLog::TAKE_CARE_STEPS, visitor, guest?}
     * Public (guests can click "contact us" too); the user is taken from the
     * bearer token when one is sent. Answers 204 (422 for an unknown action) so a tracking problem
     * never shows up in the UI.
     */
    public function track(Request $request)
    {
        try {
            $action = (string) $request->input('action');
            if ($action === ActivityLog::TAKE_CARE_LINK) {
                return $this->trackTakeCareLink($request);
            }
            $channel = (string) $request->input('channel');
            if (!in_array($action, ActivityLog::TRACKABLE, true) || !in_array($channel, ActivityLog::CONTACT_CHANNELS, true)) {
                return response()->json(['status' => 'failed', 'message' => 'Unknown activity', 'errors' => null], 422);
            }

            $user = ApiTokenService::resolveUser($request->bearerToken());
            $page = $request->input('page');
            ActivityLog::record($action, $user, $request, $channel, is_string($page) && $page !== '' ? ['page' => mb_substr($page, 0, 150)] : []);
        } catch (\Throwable $e) {
            // never fail the click
        }

        return response()->noContent();
    }

    /** One step of a visit that came through the Take Care link (report: NursingService::linkFunnel). */
    private function trackTakeCareLink(Request $request)
    {
        $step = $request->input('step');
        $visitor = $request->input('visitor');
        if (!in_array($step, ActivityLog::TAKE_CARE_STEPS, true) || !is_string($visitor) || !preg_match('/^[A-Za-z0-9-]{8,40}$/', $visitor)) {
            return response()->json(['status' => 'failed', 'message' => 'Unknown activity', 'errors' => null], 422);
        }

        $user = ApiTokenService::resolveUser($request->bearerToken());
        ActivityLog::record(ActivityLog::TAKE_CARE_LINK, $user, $request, $step, ['visitor' => $visitor, 'guest' => $request->boolean('guest')]);

        return response()->noContent();
    }
}
