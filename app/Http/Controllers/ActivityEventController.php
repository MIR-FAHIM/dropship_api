<?php

namespace App\Http\Controllers;

use App\Service\ActivityEventService;
use App\Service\ProductEditAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Dropshipper-panel activity.
 *
 *   POST /activity/events                                   the panel sends a batch (logged-in users)
 *   GET  /reports/dropshipper-activity                      admin: every action, funnel, trend
 *   GET  /reports/dropshipper-activity/pages                admin: most visited pages
 *   GET  /reports/dropshipper-activity/{code}/users         admin: who did one action
 *   GET  /admin/dropshippers/{id}/activity                  admin: one dropshipper's timeline
 */
class ActivityEventController extends Controller
{
    public function __construct(private readonly ActivityEventService $events)
    {
    }

    private function ok($data, int $code = 200)
    {
        return response()->json(['status' => 'success', 'data' => $data], $code);
    }

    /** Never fails loudly: tracking must not bother the dropshipper. */
    public function store(Request $request)
    {
        $user = $request->attributes->get('api_user') ?? $request->user();
        // Admins / product managers looking at the dropshipper panel are not dropshipper activity.
        if (!$user || ProductEditAccess::isAdmin($user)) {
            return response()->json(['status' => 'ignored'], 202);
        }

        try {
            $data = $request->validate([
                'events' => ['required', 'array', 'max:' . ActivityEventService::MAX_BATCH],
                'device' => ['nullable', Rule::in(array_keys(ActivityEventService::DEVICES))],
            ]);
        } catch (ValidationException) {
            return response()->json(['status' => 'ignored'], 202);
        }

        return response()->json(['status' => 'success', 'saved' => $this->events->ingest($user, $data['events'], $data['device'] ?? null)], 202);
    }

    private function rangeFrom(Request $request): array
    {
        return $this->events->range(
            (string) $request->query('period', 'day'),
            $request->query('date'),
            $request->query('from'),
            $request->query('to')
        );
    }

    private function rangeMeta(array $range): array
    {
        return ['period' => $range['period'], 'from' => $range['from_day'], 'to' => $range['to_day'], 'timezone' => ActivityEventService::TZ];
    }

    public function index(Request $request)
    {
        $range = $this->rangeFrom($request);

        // Ranges that include today read a summary refreshed at most once a minute.
        $today = now(ActivityEventService::TZ)->toDateString();
        $updatedAt = $range['to_day'] >= $today && $range['from_day'] <= $today ? $this->events->refreshToday() : null;

        return $this->ok(array_merge($this->events->summary($range), [
            'range' => $this->rangeMeta($range),
            'funnel' => $this->events->funnel($range),
            'trend' => $this->events->trend($range, $request->query('code')),
            'updated_at' => $updatedAt,
        ]));
    }

    public function pages(Request $request)
    {
        $range = $this->rangeFrom($request);

        return $this->ok(['range' => $this->rangeMeta($range), 'pages' => $this->events->pages($range)]);
    }

    public function people(Request $request, string $code)
    {
        $range = $this->rangeFrom($request);

        return $this->ok(['range' => $this->rangeMeta($range), 'code' => $code, 'rows' => $this->events->people($range, $code)]);
    }

    public function timeline(Request $request, $id)
    {
        return $this->ok($this->events->timeline(
            (int) $id,
            $request->query('before_at'),
            $request->query('before_id') ? (int) $request->query('before_id') : null,
            min(200, max(20, (int) $request->query('limit', 100)))
        ));
    }
}
