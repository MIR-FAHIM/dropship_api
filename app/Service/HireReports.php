<?php

namespace App\Service;

use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHireReport as Report;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Daily ad results of running jobs. The marketer sends screenshots and numbers for each day; an admin looks at the picture
 * (it must not show how to reach the marketer) and then the dropshipper sees it too.
 */
class HireReports
{
    /** The marketer can send results: an ad job that runs. */
    public static function runs(Hire $hire): bool
    {
        return $hire->skill === 'ad_marketer' && $hire->isViaAdmin() && $hire->status === Hire::STATUS_ACTIVE && $hire->assign_status === Hire::ASSIGN_ACCEPTED;
    }

    /** First day a report can be for. */
    public static function firstDay(Hire $hire): string
    {
        return ($hire->accepted_at ?? $hire->created_at)->copy()->timezone('Asia/Dhaka')->toDateString();
    }

    /** 'dropshipper' | 'freelancer' | 'admin': the block of the job page. null: not an ad job. */
    public function block(Hire $hire, string $viewer): ?array
    {
        if ($hire->skill !== 'ad_marketer' || !$hire->isViaAdmin()) {
            return null;
        }
        $rows = Report::where('hire_id', $hire->id)
            ->when($viewer === 'dropshipper', fn ($q) => $q->where('status', Report::APPROVED))
            ->when($viewer === 'freelancer', fn ($q) => $q->where('user_id', $hire->freelancer_id))
            ->orderByDesc('report_date')->orderByDesc('id')->get();
        $state = $this->states(collect([$hire]))[$hire->id];

        return [
            'can_add' => $viewer !== 'dropshipper' && self::runs($hire),
            'first_day' => self::firstDay($hire),
            'max_images' => Report::MAX_IMAGES,
            // The dropshipper is not told about a report that waits or is missing.
            'state' => $viewer === 'dropshipper' ? null : $state,
            'rows' => $this->rows($rows, $viewer),
        ];
    }

    public function rows(Collection $reports, string $viewer): Collection
    {
        $names = $viewer === 'freelancer' ? collect() : User::with('marketerProfile')->whereIn('id', $reports->pluck('user_id')->unique())->get()->keyBy('id');
        $clean = $viewer === 'dropshipper' ? $names->map(fn (User $u) => new ExpertPublicText($u)) : collect();

        return $reports->map(fn (Report $r) => $r->only(['id', 'images', ...Report::METRICS]) + ['report_date' => $r->report_date->toDateString()]
            + ($viewer === 'dropshipper'
                ? ['note' => ($clean->get($r->user_id)?->clean($r->note)) ?: null]
                : $r->only(['hire_id', 'note', 'status', 'reject_reason', 'created_at']))
            + ($viewer === 'admin' ? ['by' => ($u = $names->get($r->user_id)) ? ($u->business_name ?: $u->name) : null, 'marketer_id' => $r->user_id] : []))->values();
    }

    /**
     * For each job: last day with a report, is there one for today, and which of the last 7 finished days have none.
     * A rejected report does not count. Today is never missing: the day is not over.
     */
    public function states(Collection $hires): array
    {
        $given = Report::whereIn('hire_id', $hires->pluck('id'))->where('status', '!=', Report::REJECTED)->distinct()->get(['hire_id', 'report_date'])->groupBy('hire_id');
        $waiting = Report::whereIn('hire_id', $hires->pluck('id'))->where('status', Report::PENDING)->selectRaw('hire_id, COUNT(*) AS n')->groupBy('hire_id')->pluck('n', 'hire_id');
        $today = now('Asia/Dhaka')->toDateString();
        $week = collect(range(7, 1))->map(fn (int $n) => Carbon::parse($today)->subDays($n)->toDateString());

        return $hires->mapWithKeys(function (Hire $h) use ($given, $waiting, $today, $week) {
            $days = $given->get($h->id, collect())->map(fn (Report $r) => $r->report_date->toDateString());
            $agreed = isset($h->money['agreed_at']) ? Carbon::parse($h->money['agreed_at'])->timezone('Asia/Dhaka')->toDateString() : ''; // the work can start after this
            $start = max(self::firstDay($h), $agreed);
            $missing = self::runs($h) && !$h->work_done_at ? $week->filter(fn (string $d) => $d > $start)->diff($days)->values()->all() : [];

            return [$h->id => ['last_day' => $days->max(), 'today_done' => $days->contains($today), 'missing_days' => count($missing), 'missing' => $missing, 'waiting' => (int) ($waiting[$h->id] ?? 0)]];
        })->all();
    }

    /** Running ad jobs. */
    public static function running()
    {
        return Hire::where('skill', 'ad_marketer')->where('mode', Hire::MODE_ADMIN)->where('status', Hire::STATUS_ACTIVE)->where('assign_status', Hire::ASSIGN_ACCEPTED);
    }

    /** Running jobs with at least one finished day without a report. */
    public function missingIds(?int $marketerId = null): array
    {
        $jobs = self::running()->whereNull('work_done_at')->when($marketerId, fn ($q) => $q->where('freelancer_id', $marketerId))->get();

        return array_keys(array_filter($this->states($jobs), fn ($s) => $s['missing_days'] > 0));
    }
}
