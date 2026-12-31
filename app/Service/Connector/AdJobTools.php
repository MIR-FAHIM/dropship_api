<?php

namespace App\Service\Connector;

use App\Models\AppSetting;
use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHireLog;
use App\Models\FreelanceHirePayment as Payment;
use App\Models\FreelanceHireReport as Report;
use App\Models\FreelanceHireSpend as Spend;
use App\Models\MarketerDocument;
use App\Models\MarketerProfile;
use App\Models\SafeAccessLog;
use App\Models\User;
use App\Models\WalletTopup;
use App\Service\DepositCharge;
use App\Service\ExpertPricing;
use App\Service\HireForm;
use App\Service\HireMoney;
use App\Service\HireProgress;
use App\Service\HireReports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Admin look-ups for ad jobs, from the guide to the report. The next step of a job comes from HireProgress and the money from
 * HireMoney, so Claude and the admin panel say the same. Never sent: papers, bank accounts, transaction numbers, page links, pictures.
 */
trait AdJobTools
{
    /** HireProgress key => what the admin does now, with the names of the buttons on the job page. */
    private static array $todo = [
        'assign' => 'Talk with the dropshipper, then press "Give to an expert".',
        'expert_declined' => 'The expert said no. Choose another expert.',
        'price_refused' => 'The dropshipper refused the price. Choose another expert or edit the budget or the rate.',
        'price' => 'Wait for the dropshipper to agree to the price. After a day without an answer, call them.',
        'answer' => 'Wait for the expert to accept. The admin can also press "Accept for the expert", or change the expert.',
        'agree_total' => 'Wait for the dropshipper to agree to the total. If the balance is too small they recharge, or pay outside and the admin records it with "They paid outside the website".',
        'start' => 'Press "Start the work".',
        'work' => 'Nothing to do now. The ads are running.',
        'check_spend' => 'Compare the ad spend with its screenshot, then approve or reject it.',
        'quiet' => 'No update for 3 days. Ask the expert.',
        'stop' => 'The dropshipper wants to stop. Check the last ad spend, then press "Stop the job". Only the approved ad cost is taken.',
        'budget_used' => 'The ad budget is used up. Ask for the final result, then press "Complete the job".',
        'finish' => 'The expert says it is finished. Ask the dropshipper if they are happy, then press "Complete the job".',
        'pay' => 'ResellerBrain will give the marketer money. Send it, then press "Record a payment".',
        'collect' => 'The marketer will give money back. Record it when it arrives.',
        'done' => 'Finished. Nothing left to do.', 'declined' => 'Declined.', 'cancelled' => 'Cancelled.',
    ];

    private function adJobTools(array $page, array $pageRule, callable $dates, array $dateRules): array
    {
        $id = fn (string $what) => ['type' => 'integer', 'minimum' => 1, 'description' => $what];
        $whose = ['nullable', 'integer', 'min:1'];
        $steps = array_keys(self::$todo);

        return [
            'ad_jobs_guide' => [
                'method' => 'adJobsGuide',
                'title' => 'Ad jobs: guide for the admin',
                'description' => 'How marketers, NID checks, ad jobs, money, daily results, recharge charges, payouts and safe access work, step by step with the names of the pages and buttons, how to read the reports, the settings of today and what waits now. Read this first when the admin asks how to do something with marketers or ad campaigns, or wants to be guided.',
                'properties' => [],
                'rules' => [],
            ],
            'list_ad_jobs' => [
                'method' => 'listAdJobs',
                'title' => 'List ad jobs',
                'description' => 'Ad jobs and requests: which marketer runs ads for which dropshipper and product, budget, the next step, who has to do it and what the admin presses, and finished days without daily results. Newest first. Default: open jobs and closed jobs that still need something.',
                'properties' => [
                    'show' => ['type' => 'string', 'enum' => ['needs_admin', 'running', 'missing_results', 'closed', 'all'], 'description' => 'needs_admin: the admin has to do something. running: the ads are on. missing_results: a finished day of the last 7 has no daily results.'],
                    'next_step' => ['type' => 'string', 'enum' => $steps],
                    'marketer_id' => $id('id from list_marketers.'), 'dropshipper_id' => $id('id from list_dropshippers.'), 'product_id' => $id('id from list_products.'),
                    'search' => ['type' => 'string', 'description' => 'Name of the dropshipper, marketer or product, or the title of the job.'],
                    'page' => $page,
                ],
                'rules' => ['show' => ['nullable', 'in:needs_admin,running,missing_results,closed,all'], 'next_step' => ['nullable', 'in:' . implode(',', $steps)],
                    'marketer_id' => $whose, 'dropshipper_id' => $whose, 'product_id' => $whose, 'search' => ['nullable', 'string', 'max:100']] + $pageRule,
            ],
            'get_ad_job' => [
                'method' => 'getAdJob',
                'title' => 'Get one ad job',
                'description' => 'One ad job in full: the next step, the request, price, money locked, ad spend, what the marketer earned and received, daily results with cost per result, messages and what happened when.',
                'properties' => ['job_id' => $id('id from list_ad_jobs.')],
                'required' => ['job_id'],
                'rules' => ['job_id' => ['required', 'integer', 'min:1']],
            ],
            'ad_jobs_report' => [
                'method' => 'adJobsReport',
                'title' => 'Ad jobs: report',
                'description' => 'Report of the marketers and ad jobs. Now: what needs the admin, running jobs, money locked, checks that wait, results still missing. In the period: requests, finished and stopped jobs, approved ad spend, ResellerBrain\'s income, money given to marketers, recharges with their charge, and the daily ad results of each job and each marketer.',
                'properties' => ['marketer_id' => $id('Only this marketer.'), 'dropshipper_id' => $id('Only this dropshipper.')] + $dates('Default 6 days before the last day, so 7 days in all.'),
                'rules' => ['marketer_id' => $whose, 'dropshipper_id' => $whose] + $dateRules,
            ],
        ];
    }

    private function adJobsGuide(): array
    {
        $general = ExpertPricing::general();

        return [
            'guide' => file_get_contents(resource_path('guides/ad-jobs-admin.md')),
            'settings_today' => [
                'prices' => ['resellerbrain_taka_on_each_dollar' => $general['dollar_markup'], 'service_charge_of_a_job' => $general['service_charge'], 'note' => 'An expert or a job can have its own. The whole service charge is for ResellerBrain; the expert gets only their own dollar rate.'],
                'recharge_charges' => array_map(fn ($m) => ['method' => $m['name'], 'dropshippers_can_use_it' => $m['on'], 'charge' => $m['type'] === DepositCharge::FIXED ? "{$m['value']} taka" : "{$m['value']}%"], DepositCharge::all()),
                'charges_were_ever_set' => AppSetting::getValue(DepositCharge::KEY) !== null,
            ],
            'waiting_now' => $this->adWorkNow($this->adJobs()->get()),
            'how_to_guide' => 'Give one step at a time, with the page and button. Look the job up with list_ad_jobs or get_ad_job, so the step fits what is really there. Nothing can be pressed from here: the admin does it on the website. After the admin says it is done, look again.',
            'links' => ['jobs' => $this->website('admin-panel/freelance'), 'campaigns_and_daily_results' => $this->website('admin-panel/campaigns'), 'marketers' => $this->website('admin-panel/marketers'),
                'recharges' => $this->website('admin-panel/wallet-topups'), 'settings' => $this->website('admin-panel/settings')],
        ];
    }

    private function listAdJobs(array $input): array
    {
        $jobs = $this->adJobs($input)->latest('id')->get();
        $lines = $this->adJobLines($jobs);
        $show = $input['show'] ?? null;
        $found = $lines->filter(fn ($l) => match ($show) {
            'needs_admin' => $l['next']['who'] === HireProgress::ADMIN,
            'running' => $l['status'] === Hire::STATUS_ACTIVE,
            'missing_results' => $l['days_without_results'] !== [],
            'closed' => !in_array($l['status'], Hire::OPEN_STATUSES, true),
            'all' => true,
            // a closed job with money still to pay stays in the default list; someone looking for a step or a person gets all
            default => isset($input['next_step']) || in_array($l['status'], Hire::OPEN_STATUSES, true) || $l['next']['who'] === HireProgress::ADMIN,
        })
            ->when(isset($input['next_step']), fn ($c) => $c->filter(fn ($l) => $l['next']['step'] === $input['next_step']))
            ->when(isset($input['search']), fn ($c) => $c->filter(fn ($l) => mb_stripos(implode(' ', [$l['title'], $l['product'], $l['dropshipper']['name'] ?? '', $l['marketer']['name'] ?? '']), trim($input['search'])) !== false))
            ->values();
        $page = (int) ($input['page'] ?? 1);

        return [
            'total_found' => $found->count(), 'page' => $page, 'pages' => max(1, (int) ceil($found->count() / self::PAGE_SIZE)),
            'jobs' => $found->forPage($page, self::PAGE_SIZE)->values()->all(),
        ];
    }

    private function getAdJob(array $input): array|string
    {
        $job = $this->adJobs()->find($input['job_id']);
        if (!$job) {
            return 'There is no such ad job. Use list_ad_jobs to find it.';
        }
        $money = app(HireMoney::class)->forAdmin($job);
        $people = $this->adNames(collect([$job]));
        $reports = Report::where('hire_id', $job->id)->orderByDesc('report_date')->orderByDesc('id')->get();
        $d = $job->details ?? [];

        return $this->adJobLines(collect([$job]))->first() + [
            'request' => array_filter([
                'text' => PrivateText::clean($job->brief), 'good_time_to_talk' => PrivateText::clean($job->preferred_time),
                'expert_asked_for' => $people[$job->askedExpertId()] ?? null, 'expert_said_no_because' => $job->assign_status === Hire::ASSIGN_DECLINED ? PrivateText::clean($job->assign_note) : null,
                'dropshipper_wants_to_stop_because' => PrivateText::clean($job->stop_reason), 'cancelled_because' => PrivateText::clean($job->cancel_reason), 'declined_because' => PrivateText::clean($job->decline_reason),
            ]),
            'price' => $job->quote ? [
                'dropshipper_pays_per_dollar' => $job->quote['dollar_rate'] ?? null, 'expert_gets_per_dollar' => $job->quote['base_dollar_rate'] ?? null,
                'total_to_agree_to_now' => $money['to_agree'] ?? null, 'estimate' => ExpertPricing::estimate(ExpertPricing::forDropshipper($job->quote), HireForm::totalUsd($d)),
            ] : null,
            'money' => $money ? [
                'status' => $money['status'] ?? 'nothing locked', 'dropshipper_balance_is_short_by' => $money['short_by'],
                'locked_for_ads' => $money['locked_ads'], 'locked_service_charge' => $money['locked_fee'], 'agreed_at' => $this->time($money['agreed_at']),
                'approved_ad_spend_usd' => $money['spent_usd'], 'approved_ad_spend_taka' => $money['spent'], 'ad_budget_left_usd' => $money['left_usd'],
                'taken_from_wallet_for_ads' => $money['charged_ads'], 'taken_from_wallet_service_charge' => $money['charged_fee'], 'closed_at' => $this->time($money['settled_at']),
                'resellerbrain_income' => $money['income'],
                'paid_outside_the_website' => collect($money['outside_payments'])->where('voided', false)->map(fn ($p) => ['amount' => $p['amount'], 'method' => $p['method'], 'at' => $this->time($p['paid_at'])])->values()->all(),
                'marketers' => collect($money['accounts'])->map(fn ($a) => ['name' => PrivateText::clean($a['name']), 'earned_until_now' => $a['earned'], 'received' => $a['paid'],
                    'resellerbrain_will_give' => max(0, $a['due']), 'can_be_paid_now_at_most' => $a['can_pay'], 'marketer_will_give_back' => $a['open'] ? 0 : max(0, -$a['due'])])->all(),
                'payments_to_marketers' => collect($money['payments'])->whereNull('voided_at')->map(fn ($p) => ['amount' => $p['amount'], 'kind' => $p['direction'] === Payment::BACK ? 'given back' : 'paid', 'method' => $p['method'], 'at' => $this->time($p['paid_at']), 'slip_added' => $p['has_slip']])->values()->all(),
                'ad_spend' => collect($money['spends'])->take(self::LIST_LIMIT)->map(fn ($s) => array_filter(['day' => $s['spent_on'], 'usd' => $s['usd'], 'dropshipper_gives' => $s['charge'], 'expert_gets' => $s['cost'],
                    'status' => $s['status'], 'note' => PrivateText::clean($s['note']), 'rejected_because' => PrivateText::clean($s['reject_reason'])], fn ($v) => $v !== null))->values()->all(),
            ] : null,
            'daily_results' => $this->adResults($reports) + ['days' => $reports->take(self::LIST_LIMIT)->map(fn (Report $r) => array_filter(['day' => $r->report_date->toDateString()] + $r->only(Report::METRICS) + [
                'note' => PrivateText::clean($r->note), 'screenshots' => count($r->images ?? []), 'status' => $this->reportStatus($r->status), 'rejected_because' => PrivateText::clean($r->reject_reason)], fn ($v) => $v !== null))->values()->all()],
            'messages_latest_first' => $job->updates()->latest('id')->limit(20)->get()->map(fn ($u) => array_filter(['at' => $this->time($u->created_at), 'from' => $u->author_role, 'text' => PrivateText::clean($u->body)]))->all(),
            'what_happened_latest_first' => FreelanceHireLog::where('hire_id', $job->id)->latest('id')->limit(self::LIST_LIMIT)->get()->map(fn ($l) => ['at' => $this->time($l->created_at), 'what' => str_replace('_', ' ', $l->action)])->all(),
            'rating' => $job->rating, 'review' => PrivateText::clean($job->review),
        ];
    }

    private function adJobsReport(array $input): array
    {
        $to = $this->day($input['to'] ?? null)->endOfDay();
        $from = isset($input['from']) ? $this->day($input['from']) : $to->copy()->startOfDay()->subDays(6);
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        $jobs = $this->adJobs($input)->get()->keyBy('id');
        $names = $this->adNames($jobs);
        $utc = $this->utc($from, $to);
        $days = [$from->toDateString(), $to->toDateString()];
        $in = fn ($at) => $at && $at->betweenIncluded(...$utc);
        $onDay = fn ($day) => $day && $day->toDateString() >= $days[0] && $day->toDateString() <= $days[1];
        $onlySome = isset($input['marketer_id']) || isset($input['dropshipper_id']);
        // A job can change marketer: spend, results and payments count for the one they belong to.
        $mine = fn (string $col) => fn ($row) => !isset($input['marketer_id']) || (int) $row->{$col} === $input['marketer_id'];

        $closed = $jobs->filter(fn (Hire $h) => $in($h->settled_at));
        $income = $closed->sum(fn (Hire $h) => $h->charged_ads + $h->charged_fee - app(HireMoney::class)->accounts($h)->sum('earned'));
        $spends = $jobs->flatMap->spends->filter($mine('user_id'))->filter(fn (Spend $s) => $s->status === Spend::APPROVED && $onDay($s->spent_on));
        $payments = $jobs->flatMap->payments->filter($mine('marketer_id'))->filter(fn (Payment $p) => !$p->voided_at && $in($p->paid_at));
        $reports = Report::whereIn('hire_id', $jobs->keys())->where('status', '!=', Report::REJECTED)->whereDate('report_date', '>=', $days[0])->whereDate('report_date', '<=', $days[1])->get()->filter($mine('user_id'));
        $topups = WalletTopup::where('status', 'approved')->whereBetween('approved_at', $utc)->when($onlySome, fn ($q) => $q->whereIn('hire_id', $jobs->keys()))->get();
        $sum = fn (Collection $rows, string $key) => round((float) $rows->sum($key), 2);

        return [
            'period' => $this->periodText($from, $to),
            'now' => $this->adWorkNow($jobs->values(), $input['marketer_id'] ?? null),
            'in_period' => [
                'new_requests' => $jobs->filter(fn (Hire $h) => $in($h->created_at))->count(),
                'accepted_by_an_expert' => $jobs->filter(fn (Hire $h) => $in($h->accepted_at))->count(),
                'completed' => $jobs->filter(fn (Hire $h) => $h->status === Hire::STATUS_COMPLETED && $in($h->completed_at))->count(),
                'cancelled_or_stopped' => $jobs->filter(fn (Hire $h) => $h->status === Hire::STATUS_CANCELLED && $in($h->cancelled_at))->count(),
                'approved_ad_spend' => ['usd' => $sum($spends, 'usd'), 'dropshippers_give' => $sum($spends, 'charge'), 'marketers_get' => $sum($spends, 'cost')],
                'jobs_closed_with_money' => ['jobs' => $closed->count(), 'taken_from_wallets_for_ads' => $sum($closed, 'charged_ads'), 'taken_from_wallets_service_charge' => $sum($closed, 'charged_fee'), 'resellerbrain_income' => round($income, 2)],
                'given_to_marketers' => round($payments->sum(fn (Payment $p) => $p->signed()), 2),
                'recharges' => [
                    'of' => $onlySome ? 'only recharges made for these jobs' : 'all wallet recharges, not only for ad jobs',
                    'into_wallets' => $sum($topups, 'amount'), 'charges_kept_by_resellerbrain' => $sum($topups, 'charge'), 'collected_outside_the_website' => $sum($topups->where('collected_outside', true), 'amount'),
                    'by_method' => $topups->groupBy('payment_method')->map(fn ($r) => ['times' => $r->count(), 'into_wallets' => $sum($r, 'amount'), 'charges' => $sum($r, 'charge')])->all(),
                ],
            ],
            'daily_results_by_job' => $reports->groupBy('hire_id')->map(fn ($rows, $hireId) => ['job_id' => $hireId, 'product' => $this->adProduct($jobs[$hireId]), 'campaign' => $jobs[$hireId]->details['campaign'] ?? null,
                'marketer' => $rows->pluck('user_id')->unique()->map(fn ($u) => $names[$u] ?? null)->filter()->implode(', '), 'dropshipper' => $names[$jobs[$hireId]->dropshipper_id] ?? null] + $this->adResults($rows))
                ->sortByDesc('spend_usd')->take(self::LIST_LIMIT)->values()->all(),
            'by_marketer' => collect($jobs->pluck('freelancer_id'))->merge($spends->pluck('user_id'))->merge($payments->pluck('marketer_id'))->merge($reports->pluck('user_id'))->filter()->unique()
                ->filter(fn ($m) => !isset($input['marketer_id']) || (int) $m === $input['marketer_id'])
                ->map(fn ($m) => ['id' => (int) $m, 'name' => $names[$m] ?? null,
                    'running_jobs' => $jobs->where('freelancer_id', $m)->where('status', Hire::STATUS_ACTIVE)->count(), 'days_with_results' => $reports->where('user_id', $m)->count(),
                    'approved_ad_spend_usd' => $sum($spends->where('user_id', $m), 'usd'), 'received' => round($payments->where('marketer_id', $m)->sum(fn (Payment $p) => $p->signed()), 2)])
                ->filter(fn ($r) => $r['running_jobs'] || $r['days_with_results'] || $r['approved_ad_spend_usd'] || $r['received'])->sortByDesc('approved_ad_spend_usd')->take(self::LIST_LIMIT)->values()->all(),
            'meaning' => 'Daily results were typed by the marketer; those with checked = false were not looked at by an admin yet. Never add or compare purchase results with message results. Wallet money and income count on the day a job closed. Approved ad spend counts on the day of the ads. Read ad_jobs_guide for how to read these numbers.',
            'link' => $this->website('admin-panel/campaigns'),
        ];
    }

    /** What waits now. $jobs: with spends and payments loaded. */
    private function adWorkNow(Collection $jobs, ?int $marketerId = null): array
    {
        $lines = $this->adJobLines($jobs);
        $admin = $lines->filter(fn ($l) => $l['next']['who'] === HireProgress::ADMIN);
        $missing = $lines->filter(fn ($l) => $l['days_without_results'] !== []);
        $short = fn (Collection $rows, callable $more) => $rows->take(self::LIST_LIMIT)->map(fn ($l) => ['job_id' => $l['id'], 'product' => $l['product'], 'marketer' => $l['marketer']['name'] ?? null, 'dropshipper' => $l['dropshipper']['name'] ?? null] + $more($l))->values()->all();
        $papers = MarketerDocument::where('status', MarketerDocument::PENDING)->when($marketerId, fn ($q) => $q->where('user_id', $marketerId));

        return [
            'jobs_that_need_the_admin' => ['count' => $admin->count(), 'jobs' => $short($admin, fn ($l) => ['next_step' => $l['next']['step'], 'do' => $l['next']['do']])],
            'jobs_waiting_for_others' => $lines->filter(fn ($l) => in_array($l['status'], Hire::OPEN_STATUSES, true) && $l['next']['who'] !== HireProgress::ADMIN)->countBy(fn ($l) => $l['next']['step'])->all(),
            'running_jobs' => $jobs->where('status', Hire::STATUS_ACTIVE)->count(),
            'money_locked_in_wallets' => round($jobs->where('money_status', Hire::MONEY_LOCKED)->sum(fn (Hire $h) => $h->lockedTotal()), 2),
            'daily_results_to_check' => Report::whereIn('hire_id', $jobs->pluck('id'))->where('status', Report::PENDING)->count(),
            'results_missing' => ['jobs' => $missing->count(), 'list' => $short($missing, fn ($l) => ['days' => $l['days_without_results']])],
            'marketers_with_papers_to_check' => (clone $papers)->distinct()->count('user_id'),
            'marketer_applications_waiting' => $marketerId ? null : MarketerProfile::where('application_status', MarketerProfile::STATUS_PENDING)->count(),
        ];
    }

    /** Requests of the ad form and older ad requests that go through the admin. */
    private function adJobs(array $input = [])
    {
        return Hire::with(['spends', 'payments'])->where('mode', Hire::MODE_ADMIN)->where('skill', 'ad_marketer')
            ->when($input['marketer_id'] ?? null, fn ($q, $m) => $q->where(fn ($w) => $w->where('freelancer_id', $m)
                ->orWhereHas('spends', fn ($s) => $s->where('user_id', $m))->orWhereHas('payments', fn ($p) => $p->where('marketer_id', $m))))
            ->when($input['dropshipper_id'] ?? null, fn ($q, $d) => $q->where('dropshipper_id', $d))
            ->when($input['product_id'] ?? null, fn ($q, $p) => $q->where('details->product_id', (int) $p));
    }

    private function adJobLines(Collection $jobs): Collection
    {
        $names = $this->adNames($jobs);
        $states = app(HireReports::class)->states($jobs);
        $progress = app(HireProgress::class);

        return $jobs->values()->map(function (Hire $h) use ($names, $states, $progress) {
            $next = $progress->for($h, HireProgress::ADMIN);
            $d = $h->details ?? [];

            return [
                'id' => $h->id, 'title' => PrivateText::clean($h->title), 'status' => $h->status,
                'dropshipper' => ['id' => (int) $h->dropshipper_id, 'name' => $names[$h->dropshipper_id] ?? null],
                'marketer' => $h->freelancer_id ? ['id' => (int) $h->freelancer_id, 'name' => $names[$h->freelancer_id] ?? null, 'has_accepted' => $h->assign_status === Hire::ASSIGN_ACCEPTED] : null,
                'product' => $this->adProduct($h), 'product_id' => $d['product_id'] ?? null, 'platform' => $d['platform'] ?? null, 'campaign' => $d['campaign'] ?? null,
                'budget' => $d ? ['usd_a_day' => $d['daily_budget_usd'] ?? null, 'days' => $d['days'] ?? null, 'usd_in_all' => HireForm::totalUsd($d)] : null,
                'next' => ['step' => $next['key'], 'who' => $next['who'], 'do' => self::$todo[$next['key']] ?? null] + (isset($next['amount']) ? ['amount' => $next['amount']] : []),
                'last_day_with_results' => $states[$h->id]['last_day'], 'days_without_results' => $states[$h->id]['missing'], 'daily_results_to_check' => $states[$h->id]['waiting'],
                'requested_at' => $this->time($h->created_at), 'accepted_at' => $this->time($h->accepted_at),
                'link' => $this->website("admin-panel/freelance?open={$h->id}"),
            ];
        });
    }

    private function adProduct(Hire $h): ?string
    {
        return PrivateText::clean($h->details['product_name'] ?? null);
    }

    /** @return array<int, ?string> */
    private function adNames(Collection $jobs): array
    {
        $ids = $jobs->flatMap(fn (Hire $h) => [$h->dropshipper_id, $h->freelancer_id, $h->askedExpertId(), ...$h->spends->pluck('user_id'), ...$h->payments->pluck('marketer_id')])->filter()->unique();

        return User::whereIn('id', $ids)->get(['id', 'name', 'business_name'])->mapWithKeys(fn (User $u) => [$u->id => PrivateText::clean($u->business_name ?: $u->name)])->all();
    }

    /** Totals of daily results. A cost or ROAS uses only the days that have both numbers. */
    private function adResults(Collection $reports): array
    {
        $rows = $reports->where('status', '!=', Report::REJECTED);
        $both = $rows->filter(fn (Report $r) => $r->spend_usd !== null && $r->results !== null);
        $roas = $rows->filter(fn (Report $r) => $r->spend_usd > 0 && $r->roas !== null);
        $total = fn (string $key) => $rows->whereNotNull($key)->isEmpty() ? null : round((float) $rows->sum($key), 2);

        return [
            'days_with_results' => $rows->pluck('report_date')->map->toDateString()->unique()->count(), 'checked' => $rows->where('status', Report::PENDING)->isEmpty(),
            'spend_usd' => $total('spend_usd'), 'reach_added_up' => $total('reach'), 'clicks' => $total('clicks'), 'results' => $total('results'),
            'usd_per_result' => $both->sum('results') > 0 ? round($both->sum('spend_usd') / $both->sum('results'), 2) : null,
            'roas' => $roas->isEmpty() ? null : round($roas->sum(fn (Report $r) => $r->roas * $r->spend_usd) / $roas->sum('spend_usd'), 2),
        ];
    }

    private function reportStatus(string $status): string
    {
        return [Report::PENDING => 'waits for the check', Report::APPROVED => 'the dropshipper sees it', Report::REJECTED => 'rejected'][$status] ?? $status;
    }

    /** For get_marketer: papers by status only, price, ad jobs and what admins did in the account. */
    private function marketerSafety(User $user): array
    {
        $papers = MarketerDocument::where('user_id', $user->id)->get(['type', 'status', 'reason', 'updated_at'])->keyBy('type');
        $profile = $user->marketerProfile;

        return [
            'identity_checked' => MarketerDocument::missingNid($user->id) === [],
            'papers' => collect(MarketerDocument::TYPES)->map(fn ($t, $type) => array_filter(['paper' => $t[0], 'needed_for_approval' => in_array($type, MarketerDocument::REQUIRED, true),
                'status' => $papers->get($type)?->status ?? 'not given', 'rejected_because' => PrivateText::clean($papers->get($type)?->reason), 'last_change' => $this->time($papers->get($type)?->updated_at)], fn ($v) => $v !== null))->values()->all(),
            'badges_dropshippers_see' => MarketerDocument::badges([$user->id])[$user->id] ?? [],
            'dropshippers_see_only_the_first_name' => $profile?->mask_identity !== false,
            'verified_as_expert' => $profile?->freelance_verified_at !== null,
            'price' => $profile ? ExpertPricing::full($profile) : null,
            'ad_jobs_by_status' => $this->countBy(Hire::where('freelancer_id', $user->id)->where('skill', 'ad_marketer'), 'status'),
            'what_admins_did_in_this_account' => SafeAccessLog::with('admin:id,name')->where('user_id', $user->id)->latest('id')->limit(20)->get()
                ->map(fn ($l) => ['at' => $this->time($l->created_at), 'admin' => PrivateText::clean($l->admin?->name), 'did' => $l->action])->all(),
            'marketer_page' => $this->website("admin-panel/marketers/{$user->id}"),
        ];
    }
}
