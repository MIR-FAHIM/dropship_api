<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Service\ActivityPoints;
use App\Service\ActivityReportService;
use App\Service\ApiTokenService;
use App\Service\MarketingSourceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class ActivityReportController extends Controller
{
    public function __construct(private ActivityReportService $service)
    {
    }

    /** GET /reports/activity?period=day|week|month&date=YYYY-MM-DD&hour=0-23 (hour: only with period=day) */
    public function index(Request $request)
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(ActivityReportService::PERIODS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'hour' => ['nullable', 'integer', 'between:0,23'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Activity report',
            'data' => $this->service->report($data['period'] ?? 'day', $data['date'] ?? null, isset($data['hour']) ? (int) $data['hour'] : null),
        ]);
    }

    /** GET /reports/activity/hours?date=YYYY-MM-DD : one day split into its 24 hours */
    public function hours(Request $request, ActivityPoints $points)
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $data['date'] ?? now(ActivityReportService::TZ)->toDateString();
        // About one query per activity: kept for a minute; other points = another key.
        $key = 'activity_hours:'.md5(json_encode([$date, $points->refresh()->all()]));

        return response()->json([
            'status' => 'success',
            'message' => 'Activity per hour',
            'data' => Cache::remember($key, 60, fn () => $this->service->hoursOfDay($date)),
        ]);
    }

    /** GET /reports/activity/points?from=YYYY-MM-DD&to=YYYY-MM-DD : total points of every day (default: last 30 days) */
    public function points(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $to = $data['to'] ?? now(ActivityReportService::TZ)->toDateString();
        $from = $data['from'] ?? \Illuminate\Support\Carbon::parse($to)->subDays(29)->toDateString();
        $table = $this->service->pointsTable();
        // About one query per activity: kept for a minute; other points = another key.
        $key = 'activity_points:'.md5(json_encode([$from, $to, array_column($table, 'points', 'key')]));

        return response()->json([
            'status' => 'success',
            'message' => 'Activity points',
            'data' => Cache::remember($key, 60, fn () => $this->service->pointsPerDay($from, $to)) + ['table' => $table],
        ]);
    }

    /** PUT /reports/activity/points  {points: {orders_placed: 5, ...}} : every day is counted again with these */
    public function savePoints(Request $request, ActivityPoints $points)
    {
        $data = $request->validate([
            'points' => ['required', 'array:'.implode(',', array_keys(ActivityPoints::DEFAULTS))],
            'points.*' => ['required', 'integer', 'min:0', 'max:'.ActivityPoints::MAX],
        ]);
        $admin = $request->attributes->get('api_user') ?? $request->user();

        return response()->json(['status' => 'success', 'message' => 'Points saved', 'data' => $points->save($data['points'], $admin?->id)]);
    }

    /** GET /reports/activity/{key}/users?period=&date=&hour=&user_type= */
    public function people(Request $request, string $key)
    {
        if (!array_key_exists($key, $this->service->definitions())) {
            return response()->json(['status' => 'failed', 'message' => 'Unknown activity', 'errors' => null], 404);
        }

        $data = $request->validate([
            'period' => ['nullable', Rule::in(ActivityReportService::PERIODS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'hour' => ['nullable', 'integer', 'between:0,23'],
            'user_type' => ['nullable', Rule::in(ActivityReportService::USER_TYPES)],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Activity users',
            'data' => $this->service->people($key, $data['period'] ?? 'day', $data['date'] ?? null, $data['user_type'] ?? null,
                hour: isset($data['hour']) ? (int) $data['hour'] : null),
        ]);
    }

    /**
     * POST /activity/track  {action: contact_click, channel: whatsapp|call|email|contact_form|messenger, page?}
     *                       {action: site_visit, visitor, page}   guest opened the website, once per day
     *                       {action: channel_visit, visitor, channel, campaign?, page?, referrer?}  guest, per marketing channel
     *                       {action: panel_page, page}            marketer / supplier panel, login needed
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
            if ($action === ActivityLog::SITE_VISIT) {
                return $this->trackSiteVisit($request);
            }
            if ($action === ActivityLog::CHANNEL_VISIT) {
                return $this->trackChannelVisit($request);
            }
            if ($action === ActivityLog::PANEL_PAGE) {
                $user = ApiTokenService::resolveUser($request->bearerToken());
                if ($user && in_array($user->user_type, ['marketer', 'vendor'], true)) {
                    ActivityLog::record($action, $user, $request, $this->pagePath($request));
                }

                return response()->noContent();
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

    /** Someone without a login on the website: once per browser per Dhaka day, search engines left out. */
    private function trackSiteVisit(Request $request)
    {
        $visitor = $request->input('visitor');
        if (!is_string($visitor) || !preg_match('/^[A-Za-z0-9-]{8,40}$/', $visitor)) {
            return response()->json(['status' => 'failed', 'message' => 'Unknown activity', 'errors' => null], 422);
        }
        $isBot = $this->isBot($request);
        $today = now(ActivityReportService::TZ);
        if (!$isBot && !ApiTokenService::resolveUser($request->bearerToken())
            && Cache::add('site_visit:'.$today->toDateString().":{$visitor}", 1, $today->copy()->endOfDay())) {
            ActivityLog::record(ActivityLog::SITE_VISIT, null, $request, $this->pagePath($request), ['visitor' => $visitor]);
        }

        return response()->noContent();
    }

    private function isBot(Request $request): bool
    {
        return preg_match('/bot|crawl|spider|slurp|headless|lighthouse|preview|externalhit|monitor/i', (string) $request->userAgent()) === 1;
    }

    /** Someone without a login, with the channel they came through (report: MarketingSourceService). */
    private function trackChannelVisit(Request $request)
    {
        $visitor = $request->input('visitor');
        $channel = MarketingSourceService::channel($request->input('channel'));
        if (!$channel || !MarketingSourceService::isVisitor($visitor)) {
            return response()->json(['status' => 'failed', 'message' => 'Unknown activity', 'errors' => null], 422);
        }
        if (!$this->isBot($request) && !ApiTokenService::resolveUser($request->bearerToken())) {
            app(MarketingSourceService::class)->recordVisit($visitor, $channel, $request->only(['campaign', 'page', 'referrer']));
        }

        return response()->noContent();
    }

    /** "/marketer/clients/12?x=1" -> "/marketer/clients/:id" */
    private function pagePath(Request $request): string
    {
        $path = parse_url((string) $request->input('page'), PHP_URL_PATH) ?: '/';

        return mb_substr((string) preg_replace('#/\d+(?=/|$)#', '/:id', $path), 0, 100);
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
        ActivityLog::record(ActivityLog::TAKE_CARE_LINK, $user, $request, $step, array_filter([
            'visitor' => $visitor,
            'guest' => $request->boolean('guest'),
            'channel' => MarketingSourceService::channel($request->input('channel')),
        ], fn ($v) => $v !== null));

        return response()->noContent();
    }
}
