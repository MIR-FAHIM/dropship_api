<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ActForExpert;
use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHireReport as Report;
use App\Service\HireReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Hire Experts: the daily ad results of a running job. Rules: HireReports. */
class HireReportController extends FreelanceController
{
    /** POST /marketer/freelance/hires/{id}/reports (multipart: report_date, images[], note, numbers, masked) */
    public function store(Request $request, int $id): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);
        if (!$hire || !HireReports::runs($hire)) {
            return $this->failed('Daily results can be added only while the job is running.', $hire ? 422 : 404);
        }
        $number = fn (int $max) => ['nullable', 'numeric', 'min:0', "max:{$max}"];
        $whole = ['nullable', 'integer', 'min:0', 'max:4000000000'];
        try {
            $data = $request->validate([
                'report_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:' . HireReports::firstDay($hire), 'before_or_equal:' . now('Asia/Dhaka')->toDateString()],
                'images' => ['required', 'array', 'min:1', 'max:' . Report::MAX_IMAGES],
                'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
                'note' => ['nullable', 'string', 'max:500'],
                'spend_usd' => $number(1000000), 'reach' => $whole, 'clicks' => $whole, 'results' => $whole,
                'cost_per_result' => $number(1000000), 'roas' => $number(10000),
                'masked' => ['accepted'],
            ], ['images.required' => 'Add at least one screenshot.', 'images.max' => 'You can add up to ' . Report::MAX_IMAGES . ' screenshots at once.',
                'images.*.uploaded' => 'A screenshot is too large for our server. Choose a smaller one.', 'images.*.image' => 'Every file must be a picture.',
                'report_date.after_or_equal' => 'The job had not started on this day.', 'report_date.before_or_equal' => 'The date can not be in the future.',
                'masked.accepted' => 'Check that no phone number, email or account name is in the screenshots, and tick the box.']);
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        $admin = ActForExpert::admin();
        $report = Report::create(['hire_id' => $hire->id, 'user_id' => $request->user()->id, 'report_date' => $data['report_date'],
            'images' => array_map(fn ($f) => $f->store('hire-reports', 'public'), array_values($request->file('images'))),
            'note' => trim((string) ($data['note'] ?? '')) ?: null, 'status' => $admin ? Report::APPROVED : Report::PENDING, // an admin looked at it already
            'reviewed_by' => $admin?->id, 'reviewed_at' => $admin ? now() : null] + array_intersect_key($data, array_flip(Report::METRICS)));
        $hire->forceFill(['last_update_at' => now()])->save(); // the job is not quiet
        if ($admin) {
            $this->log($hire, $admin->id, 'report_added', ['day' => $data['report_date']]);
            $this->tellResult($hire, $admin->id, $report);
        } else {
            $me = $request->user();
            $this->notifyAdmins($me->id, 'Daily ad results to check', ($me->business_name ?: $me->name) . " sent the results of {$data['report_date']} for \"{$hire->title}\".", $hire);
        }

        return $this->ok($admin ? 'Results added' : 'Results sent. The dropshipper sees them after ResellerBrain checks the screenshots.', $this->hireDetail($hire->fresh(), 'freelancer'), 201);
    }

    /** DELETE /marketer/freelance/hires/{id}/reports/{reportId} — one that is not approved. */
    public function destroy(Request $request, int $id, int $reportId): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);
        $report = $hire ? Report::where('hire_id', $id)->where('user_id', $request->user()->id)->find($reportId) : null;
        if (!$report || !Report::whereKey($report->id)->where('status', '!=', Report::APPROVED)->delete()) {
            return $this->failed('Only results that are not approved yet can be deleted.', 422);
        }
        Storage::disk('public')->delete($report->images);

        return $this->ok('Deleted', $this->hireDetail($hire, 'freelancer'));
    }

    /** GET /admin/freelance/reports?status=pending|approved|rejected|all&marketer_id=&hire_id= — and the jobs with a missing day */
    public function index(Request $request, HireReports $reports): JsonResponse
    {
        $marketer = $request->integer('marketer_id') ?: null;
        $q = Report::when($marketer, fn ($w) => $w->where('user_id', $marketer))->when($request->integer('hire_id'), fn ($w, $id) => $w->where('hire_id', $id));
        $waiting = (clone $q)->where('status', Report::PENDING)->count();
        $status = (string) $request->input('status', 'pending');
        if (in_array($status, [Report::PENDING, Report::APPROVED, Report::REJECTED], true)) {
            $q->where('status', $status);
        }
        $page = $q->orderByDesc('report_date')->orderByDesc('id')->paginate(max(1, min(50, (int) $request->input('per_page', 20))));
        $jobs = Hire::with('dropshipper:id,name,business_name')->whereIn('id', $page->getCollection()->pluck('hire_id'))->get()->keyBy('id');
        $page->setCollection($reports->rows($page->getCollection(), 'admin')->map(fn ($r) => $r + ['job' => ($h = $jobs->get($r['hire_id'])) ? [
            'title' => $h->title, 'product_name' => $h->details['product_name'] ?? null, 'dropshipper' => $h->dropshipper?->business_name ?: $h->dropshipper?->name] : null]));

        $missing = Hire::with(['dropshipper:id,name,business_name', 'freelancer:id,name,business_name'])->whereIn('id', $reports->missingIds($marketer))->get();
        $states = $reports->states($missing);

        return $this->ok('Daily ad results', ['reports' => $page, 'waiting' => $waiting,
            'missing' => $missing->map(fn (Hire $h) => ['hire_id' => $h->id, 'title' => $h->title, 'product_name' => $h->details['product_name'] ?? null,
                'marketer_id' => $h->freelancer_id, 'marketer' => $h->freelancer?->business_name ?: $h->freelancer?->name,
                'dropshipper' => $h->dropshipper?->business_name ?: $h->dropshipper?->name] + $states[$h->id])->sortByDesc('missing_days')->values()]);
    }

    /** PATCH /admin/freelance/reports/{reportId} {approve, reason} */
    public function review(Request $request, int $reportId): JsonResponse
    {
        $report = Report::with('hire')->find($reportId);
        if (!$report?->hire) {
            return $this->failed('Results not found', 404);
        }
        $ok = $request->boolean('approve');
        $reason = mb_substr(trim((string) $request->input('reason', '')), 0, 300);
        if (!$ok && $reason === '') {
            return $this->failed('Write why, so the marketer can correct it.', 422, ['reason' => ['A reason is required.']]);
        }
        $first = $ok && $report->status !== Report::APPROVED;
        $report->update(['status' => $ok ? Report::APPROVED : Report::REJECTED, 'reject_reason' => $ok ? null : $reason, 'reviewed_by' => $this->adminId($request), 'reviewed_at' => now()]);
        if ($first) {
            $this->tellResult($report->hire, $this->adminId($request), $report);
        } elseif (!$ok) {
            $this->notify($report->user_id, $this->adminId($request), 'Daily results not accepted', "{$report->report_date->toDateString()}: {$reason}", $this->expertLink($report->hire_id));
        }

        return $this->ok('Saved', app(HireReports::class)->rows(collect([$report]), 'admin')->first());
    }

    private function tellResult(Hire $hire, ?int $by, Report $report): void
    {
        $this->notify($hire->dropshipper_id, $by, 'আজকের অ্যাডের রেজাল্ট এসেছে', "\"{$hire->title}\": {$report->report_date->toDateString()} তারিখের রেজাল্ট দেখুন।", "/app/my-hires?open={$hire->id}");
    }
}
