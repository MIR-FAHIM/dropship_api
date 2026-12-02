<?php

namespace App\Http\Controllers;

use App\Models\NursingCase;
use App\Service\NursingService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Dropshipper side of the nursing funnel (reseller panel → Take Care).
 *  GET  /me/take-care          my case (or null), tasks, stage
 *  POST /me/take-care/form     submit the Take Care form (joins nursing if not in it yet)
 *  POST /me/take-care/tasks    page links / site link / "WhatsApp Business installed"
 * The score is for the team only and is not sent to the dropshipper.
 */
class TakeCareController extends Controller
{
    public function __construct(private readonly NursingService $nursing)
    {
    }

    private function payload(?NursingCase $case): array
    {
        if (!$case) {
            return ['case' => null];
        }

        return ['case' => [
            'stage' => $case->stage,
            'form_submitted' => (bool) $case->form_submitted_at,
            'answers' => $case->answers,
            'facebook_page_links' => $case->facebook_page_links ?? [],
            'ecommerce_link' => $case->ecommerce_link,
            'tasks' => collect($case->tasks ?? [])->map(fn ($t, $key) => [
                'key' => $key,
                'label' => NursingService::TASK_LABELS[$key] ?? $key,
                'done' => !empty($t['done_at']),
            ])->values()->all(),
            'stage_note' => in_array($case->stage, [NursingCase::STAGE_SETUP], true) ? $case->stage_note : null,
            'first_order_at' => $case->first_order_at?->toIso8601String(),
            'professional_at' => $case->professional_at?->toIso8601String(),
        ]];
    }

    private function user(Request $request)
    {
        $user = $request->user();
        if (!$user || $user->user_type !== 'dropshipper') {
            abort(response()->json(['status' => 'failed', 'message' => 'Only dropshippers can use Take Care.', 'errors' => null], 403));
        }

        return $user;
    }

    public function show(Request $request)
    {
        $user = $this->user($request);

        return response()->json(['status' => 'success', 'message' => 'Take Care', 'data' => $this->payload(NursingCase::where('user_id', $user->id)->first())]);
    }

    public function form(Request $request)
    {
        $user = $this->user($request);
        try {
            $case = $this->nursing->submitForm($user, $request->all());
        } catch (ValidationException $e) {
            return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['status' => 'success', 'message' => 'ধন্যবাদ! আমাদের টিম আপনার সাথে যোগাযোগ করবে।', 'data' => $this->payload($case)]);
    }

    public function tasks(Request $request)
    {
        $user = $this->user($request);
        try {
            $case = $this->nursing->updateTasks($user, $request->all());
        } catch (ValidationException $e) {
            return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['status' => 'success', 'message' => 'সেভ হয়েছে।', 'data' => $this->payload($case)]);
    }
}
