<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\NursingCase;
use App\Models\Order;
use App\Models\User;
use App\Service\NursingService;
use App\Service\OrderAccountingService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Admin side of the nursing funnel (Admin → Nursing). See NursingService for the rules.
 *  POST /leads/{id}/take-care                 tag a lead "Take Care"
 *  GET  /nursing                              board: cases + count per stage (filters)
 *  GET  /nursing/funnel                       report
 *  GET  /nursing/{id}                         one case with answers, tasks, timeline, order counts
 *  POST /nursing/{id}/stage    {stage, note}  move (first order / professional are automatic)
 *  POST /nursing/{id}/assign   {admin_id}
 *  POST /nursing/{id}/note     {note}
 *  PUT  /nursing/{id}/answers                 fill in the Take Care form for them
 */
class NursingController extends Controller
{
    private const TZ = 'Asia/Dhaka';

    public function __construct(private readonly NursingService $nursing)
    {
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }

    private function validationFailed(ValidationException $e)
    {
        return $this->failed(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors(), 422);
    }

    private function present(NursingCase $c, bool $full = false): array
    {
        $daysInStage = $c->stage_changed_at ? (int) floor($c->stage_changed_at->diffInHours(now()) / 24) : null;
        $tasks = collect($c->tasks ?? [])->map(fn ($t, $key) => [
            'key' => $key,
            'label' => NursingService::TASK_LABELS[$key] ?? $key,
            'required' => (bool) ($t['required'] ?? false),
            'done_at' => $t['done_at'] ?? null,
        ])->values();

        $row = [
            'id' => $c->id,
            'user' => $c->user ? [
                'id' => $c->user->id, 'name' => $c->user->name, 'phone' => $c->user->phone,
                'business_name' => $c->user->business_name, 'is_verified' => $c->user->is_verified,
            ] : null,
            'lead_id' => $c->lead_id,
            'stage' => $c->stage,
            'previous_stage' => $c->previous_stage,
            'stage_note' => $c->stage_note,
            'entered_via' => $c->entered_via,
            'assigned_to' => $c->assignee ? ['id' => $c->assignee->id, 'name' => $c->assignee->name] : null,
            'score' => $c->score,
            'score_band' => $c->score_band,
            'flags' => $c->flags ?? [],
            'has_facebook_page' => $c->answers['has_facebook_page'] ?? null,
            'form_submitted_at' => $c->form_submitted_at?->toIso8601String(),
            'tasks_done' => $tasks->where('required', true)->whereNotNull('done_at')->count(),
            'tasks_total' => $tasks->where('required', true)->count(),
            'stage_changed_at' => $c->stage_changed_at?->toIso8601String(),
            'days_in_stage' => $daysInStage,
            'stuck' => $daysInStage !== null && $daysInStage >= NursingService::STUCK_DAYS
                && in_array($c->stage, [NursingCase::STAGE_SETUP, NursingCase::STAGE_REVIEW, NursingCase::STAGE_INITIAL], true),
            'first_order_at' => $c->first_order_at?->toIso8601String(),
            'professional_at' => $c->professional_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
        ];

        if ($full) {
            $row += [
                'answers' => $c->answers,
                'facebook_page_links' => $c->facebook_page_links ?? [],
                'ecommerce_link' => $c->ecommerce_link,
                'tasks' => $tasks->all(),
                'orders' => [
                    'total' => Order::where('user_id', $c->user_id)->count(),
                    'delivered' => Order::where('user_id', $c->user_id)->whereIn('status', NursingService::DELIVERED_STATUSES)->count(),
                    'completed' => (int) app(OrderAccountingService::class)->checkAdvanceEligibility($c->user_id)['completed_orders_count'],
                ],
                'events' => $c->events()->with('actor:id,name')->limit(100)->get()->map(fn ($e) => [
                    'id' => $e->id,
                    'type' => $e->type,
                    'from_stage' => $e->from_stage,
                    'to_stage' => $e->to_stage,
                    'note' => $e->note,
                    'actor' => $e->actor ? ['id' => $e->actor->id, 'name' => $e->actor->name] : null,
                    'created_at' => $e->created_at?->toIso8601String(),
                ])->all(),
            ];
        }

        return $row;
    }

    public function takeCare(Request $request, $leadId)
    {
        try {
            $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
            $lead = Lead::find($leadId);
            if (!$lead) {
                return $this->failed('Lead not found', null, 404);
            }
            $case = $this->nursing->takeCareFromLead($lead, (int) $request->user()->id, $data['note'] ?? null);

            return $this->success('Moved to nursing (Take Care).', $this->present($case->load(['user', 'assignee'])), 201);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }
    }

    public function index(Request $request)
    {
        try {
            $v = $request->validate([
                'stage' => ['nullable', 'in:' . implode(',', NursingCase::STAGES)],
                'band' => ['nullable', 'in:beginner,growing,ready,none'],
                'has_page' => ['nullable', 'in:yes,no'],
                'assigned_to' => ['nullable', 'integer'],
                'flag' => ['nullable', 'string', 'max:40'],
                'stuck' => ['nullable', 'boolean'],
                'search' => ['nullable', 'string', 'max:100'],
                'min_score' => ['nullable', 'numeric', 'min:0', 'max:10'],
            ]);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }

        $query = NursingCase::with(['user:id,name,phone,business_name,verified_at', 'assignee:id,name'])
            ->when($v['band'] ?? null, fn ($q, $b) => $b === 'none' ? $q->whereNull('score_band') : $q->where('score_band', $b))
            ->when(isset($v['min_score']), fn ($q) => $q->where('score', '>=', (float) $v['min_score']))
            ->when($v['assigned_to'] ?? null, fn ($q, $id) => $q->where('assigned_to', $id))
            ->when(($v['has_page'] ?? null) === 'yes', fn ($q) => $q->where('answers->has_facebook_page', true))
            ->when(($v['has_page'] ?? null) === 'no', fn ($q) => $q->where('answers->has_facebook_page', false))
            ->when($v['flag'] ?? null, fn ($q, $f) => $q->whereJsonContains('flags', $f))
            ->when($v['search'] ?? null, function ($q, $s) {
                $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%"));
            });

        $counts = (clone $query)->selectRaw('stage, COUNT(*) as c')->groupBy('stage')->pluck('c', 'stage');
        $cases = $query
            ->when($v['stage'] ?? null, fn ($q, $s) => $q->where('stage', $s))
            ->orderByRaw('score IS NULL')->orderByDesc('score')->orderBy('stage_changed_at')
            ->limit(500)
            ->get()
            ->map(fn ($c) => $this->present($c))
            ->when(!empty($v['stuck']), fn ($rows) => $rows->where('stuck', true)->values());

        return $this->success('Nursing cases', [
            'counts' => collect(NursingCase::STAGES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'cases' => $cases->values()->all(),
            'admins' => User::where(fn ($q) => $q->whereIn('user_type', ['admin', 'superadmin'])->orWhereIn('role', ['admin', 'superadmin']))
                ->where('banned', 0)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show($id)
    {
        $case = NursingCase::with(['user', 'assignee'])->find($id);

        return $case ? $this->success('Nursing case', $this->present($case, true)) : $this->failed('Not found', null, 404);
    }

    public function stage(Request $request, $id)
    {
        try {
            $data = $request->validate([
                'stage' => ['required', 'in:' . implode(',', NursingCase::STAGES)],
                'note' => ['nullable', 'string', 'max:1000'],
            ]);
            $case = NursingCase::find($id);
            if (!$case) {
                return $this->failed('Not found', null, 404);
            }
            $case = $this->nursing->adminMove($case, $data['stage'], (int) $request->user()->id, $data['note'] ?? null);

            return $this->success('Stage updated', $this->present($case->load(['user', 'assignee']), true));
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }
    }

    public function assign(Request $request, $id)
    {
        try {
            $data = $request->validate(['admin_id' => ['nullable', 'integer', 'exists:users,id']]);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }
        $case = NursingCase::find($id);
        if (!$case) {
            return $this->failed('Not found', null, 404);
        }
        $case->update(['assigned_to' => $data['admin_id'] ?? null]);
        $name = $data['admin_id'] ?? null ? User::whereKey($data['admin_id'])->value('name') : null;
        $this->nursing->event($case, (int) $request->user()->id, 'assigned', null, null, $name ? "Assigned to {$name}." : 'Unassigned.');

        return $this->success('Assigned', $this->present($case->fresh(['user', 'assignee']), true));
    }

    public function note(Request $request, $id)
    {
        try {
            $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }
        $case = NursingCase::find($id);
        if (!$case) {
            return $this->failed('Not found', null, 404);
        }
        $this->nursing->event($case, (int) $request->user()->id, 'note', null, null, trim($data['note']));

        return $this->success('Note added', $this->present($case->fresh(['user', 'assignee']), true));
    }

    public function answers(Request $request, $id)
    {
        $case = NursingCase::with('user')->find($id);
        if (!$case || !$case->user) {
            return $this->failed('Not found', null, 404);
        }
        try {
            $case = $this->nursing->submitForm($case->user, $request->all(), (int) $request->user()->id);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }

        return $this->success('Take Care form saved', $this->present($case->load(['user', 'assignee']), true));
    }

    public function funnel(Request $request)
    {
        try {
            $v = $request->validate([
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d'],
            ]);
        } catch (ValidationException $e) {
            return $this->validationFailed($e);
        }
        $from = Carbon::parse($v['date_from'] ?? now(self::TZ)->subDays(29)->toDateString(), self::TZ)->startOfDay()->utc();
        $to = Carbon::parse($v['date_to'] ?? now(self::TZ)->toDateString(), self::TZ)->endOfDay()->utc();

        return $this->success('Nursing funnel', $this->nursing->funnel($from, $to));
    }
}
