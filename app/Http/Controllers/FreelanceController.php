<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ActForExpert;
use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHirePayment;
use App\Models\FreelanceHireSpend;
use App\Models\FreelanceHireUpdate;
use App\Models\MarketerProfile;
use App\Models\MarketerProof;
use App\Models\MarketerService;
use App\Models\User;
use App\Service\ExpertPricing;
use App\Service\ExpertPublicText;
use App\Service\HireForm;
use App\Service\HireMoney;
use App\Service\HireProgress;
use App\Service\HireReports;
use App\Service\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Freelance marketplace (Hire Experts).
 *  - Partners (marketer accounts: ad marketers + skilled people) add services; an admin verifies the partner.
 *  - Dropshippers see the services of verified partners: title, image, description, screenshot. Never who the
 *    expert is: no name, logo, link or contact, also not inside the text (ExpertPublicText).
 *  - A hire request goes to the admin (mode = admin). For an ad expert it has the full form (HireForm).
 *    The admin gives the job to an expert (HireAssignmentController). Nobody's contact is opened: the expert writes
 *    to the admin, the dropshipper writes to the admin, and neither sees the other's messages.
 *  - Older direct requests (mode = connect: expert accepts, contacts open) keep working, but no new ones are made.
 */
class FreelanceController extends Controller
{
    public function __construct(protected readonly NotificationService $notifications)
    {
    }

    /* ======================= Dropshipper ======================= */

    /** GET /dropshipper/freelance/services?skill=&search= — experts' services, without who the expert is. */
    public function services(Request $request): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $q = $this->visibleServices()->latest('id')->limit(300);
        if (in_array($request->input('skill'), MarketerProfile::SKILLS, true)) {
            $q->where('skill', $request->input('skill'));
        }
        $found = $q->get();
        $stats = MarketerServiceController::statsFor($found->pluck('id')->all());
        $open = Hire::where('dropshipper_id', $request->user()->id)->whereIn('service_id', $found->pluck('id'))
            ->whereIn('status', Hire::OPEN_STATUSES)->get(['id', 'service_id', 'status'])->keyBy('service_id');
        $rows = $found->map(fn (MarketerService $s) => $this->serviceForDropshipper($s, $stats[$s->id] ?? null, $open[$s->id] ?? null));

        // Search the cleaned text, so a search can not be used to find out a hidden name or number.
        $search = mb_strtolower(trim((string) $request->input('search')));
        if ($search !== '') {
            $rows = $rows->filter(fn (array $s) => str_contains(mb_strtolower("{$s['title']} {$s['short_description']} {$s['description']}"), $search));
        }

        return $this->ok('Services', ['services' => $rows->values(), 'skills' => MarketerProfile::SKILLS]);
    }

    /** GET /dropshipper/freelance/hires?status= */
    public function myHires(Request $request): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }

        return $this->hireList($request, Hire::where('dropshipper_id', $request->user()->id), 'dropshipper');
    }

    /** POST /dropshipper/freelance/hires {service_id or expert_id + details (HireForm), brief, budget_note, preferred_time} — a request to the admin, not to the expert. */
    public function requestHire(Request $request): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        try {
            $data = $request->validate([
                'service_id' => ['required_without:expert_id', 'integer'],
                'expert_id' => ['nullable', 'integer'], // an ad expert's profile (AdExpertController)
                'brief' => ['required', 'string', 'min:5', 'max:3000'],
                'budget_note' => ['nullable', 'string', 'max:160'],
                'preferred_time' => ['nullable', 'string', 'max:120'],
            ], [
                'brief.required' => 'Write what you need.',
                'brief.min' => 'Write a little more about what you need.',
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $service = $expert = $details = null;
        if (!empty($data['expert_id'])) {
            $expert = MarketerProfile::with('user')->visibleAdExpert()->find($data['expert_id']);
            if (!$expert || !ExpertPricing::isSet($expert)) {
                return $this->failed('This expert is not available now.', 422, ['expert_id' => ['Choose an expert from the list.']]);
            }
            try {
                $details = HireForm::validate((array) $request->input('details', []), $expert, $request->user()->id);
            } catch (ValidationException $e) {
                return $this->invalid($e);
            }
        } elseif (!$service = $this->visibleServices()->find($data['service_id'])) {
            return $this->failed('This service is not available.', 422, ['service_id' => ['Choose a service from the list.']]);
        }
        $partner = $expert?->user ?? $service->partner;
        $skill = $expert ? 'ad_marketer' : ($service->skill ?? $partner->marketerProfile->skills[0] ?? 'other');
        // Ad work asked for through a service: the website sends the full form too. The mobile app does not yet; the admin adds it then.
        if ($service && $skill === 'ad_marketer' && $request->filled('details')) {
            try {
                $details = HireForm::validate((array) $request->input('details'), $partner->marketerProfile, $request->user()->id);
            } catch (ValidationException $e) {
                return $this->invalid($e);
            }
        }
        $title = $expert ? "Ad expert: {$expert->display_name}" : $service->title;
        $me = $request->user();
        $hire = DB::transaction(function () use ($me, $service, $expert, $partner, $skill, $title, $data, $details) {
            // Two clicks at the same time: the second waits here, then finds the first request.
            User::whereKey($me->id)->lockForUpdate()->first(['id']);
            if ($this->openRequestExists($me->id, $partner->id, $service?->id)) {
                return null;
            }

            return Hire::create([
                'dropshipper_id' => $me->id, 'freelancer_id' => $partner->id, 'service_id' => $service?->id, 'mode' => Hire::MODE_ADMIN,
                'skill' => $skill,
                // The rates of today stay with this request when the expert or the admin changes them later.
                'quote' => $skill === 'ad_marketer' ? ExpertPricing::full($expert ?? $partner->marketerProfile) : null,
                'title' => $expert ? $title : $this->publicTitle($service), // the dropshipper sees this title later too
                'brief' => trim($data['brief']), 'details' => $details, 'budget_note' => trim((string) ($data['budget_note'] ?? '')) ?: null,
                'preferred_time' => trim((string) ($data['preferred_time'] ?? '')) ?: null, 'status' => Hire::STATUS_REQUESTED,
            ]);
        });
        if (!$hire) {
            return $this->failed('You already sent a request for this. ResellerBrain will contact you.', 422);
        }
        $who = $me->business_name ?: $me->name;
        $this->notifyAdmins($me->id, 'Expert hire request', "{$who} wants to hire " . ($partner->business_name ?: $partner->name) . ": {$title}", $hire);

        return $this->ok('Request sent to ResellerBrain', $this->hireDetail($hire->fresh(), 'dropshipper'), 201);
    }

    /** GET /dropshipper/freelance/hires/{id} */
    public function myHire(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $hire = Hire::where('dropshipper_id', $request->user()->id)->find($id);

        return $hire ? $this->ok('Hire', $this->hireDetail($hire, 'dropshipper')) : $this->failed('Hire not found', 404);
    }

    /** POST /dropshipper/freelance/hires/{id}/complete */
    public function complete(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $hire = Hire::where('dropshipper_id', $request->user()->id)->find($id);
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        if ($hire->status !== Hire::STATUS_ACTIVE) {
            return $this->failed('Only an active job can be marked as completed.', 422);
        }
        if (HireMoney::billable($hire)) {
            return $this->failed('ResellerBrain closes this job after checking the ad spend.', 422);
        }
        $hire->update(['status' => Hire::STATUS_COMPLETED, 'completed_at' => now()]);
        $this->notifyOtherSide($hire, $hire->dropshipper_id, 'Job completed', "\"{$hire->title}\" was marked as completed.");
        $this->notifyExpert($hire, $hire->dropshipper_id, 'Job completed', "\"{$hire->title}\" was marked as completed.");

        return $this->ok('Marked as completed', $this->hireDetail($hire->fresh(), 'dropshipper'));
    }

    /** POST /dropshipper/freelance/hires/{id}/review {rating, review} */
    public function review(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        try {
            $data = $request->validate([
                'rating' => ['required', 'integer', 'min:1', 'max:5'],
                'review' => ['nullable', 'string', 'max:1500'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $hire = Hire::where('dropshipper_id', $request->user()->id)->find($id);
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        if ($hire->status !== Hire::STATUS_COMPLETED) {
            return $this->failed('You can review a job after it is completed.', 422);
        }
        if ($hire->rating) {
            return $this->failed('You already reviewed this job.', 422);
        }
        $hire->update(['rating' => $data['rating'], 'review' => $data['review'] ?? null, 'reviewed_at' => now()]);
        $this->notifyOtherSide($hire, $hire->dropshipper_id, 'New review', "{$data['rating']}★ for \"{$hire->title}\".");
        $this->notifyExpert($hire, $hire->dropshipper_id, 'New review', "{$data['rating']}★ for \"{$hire->title}\".");

        return $this->ok('Thanks for the review', $this->hireDetail($hire->fresh(), 'dropshipper'));
    }

    /** POST /dropshipper/freelance/hires/{id}/cancel {reason} */
    public function dropshipperCancel(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $hire = Hire::where('dropshipper_id', $request->user()->id)->find($id);

        return $this->cancel($request, $hire, 'dropshipper');
    }

    /** POST /dropshipper/freelance/hires/{id}/updates {body, link} */
    public function dropshipperUpdate(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $hire = Hire::where('dropshipper_id', $request->user()->id)->find($id);

        return $this->postUpdate($request, $hire, 'dropshipper');
    }

    /* ======================= Freelancer (partner panel) ======================= */

    /** GET /marketer/freelance/profile */
    public function myListing(Request $request): JsonResponse
    {
        $profile = MarketerProfile::firstOrNew(['user_id' => $request->user()->id]);
        $stats = $this->statsFor([$request->user()->id]);

        return $this->ok('Freelance listing', [
            'headline' => $profile->headline, 'bio' => $profile->bio,
            'skills' => $profile->skills ?? [], 'services' => $profile->services ?? [],
            'freelance_listed' => (bool) $profile->freelance_listed,
            'verified' => $profile->freelance_verified_at !== null,
            'application_status' => $profile->exists ? $profile->application_status : MarketerProfile::STATUS_APPROVED,
            'visible' => $profile->freelance_listed && $profile->freelance_verified_at !== null,
            'stats' => $stats[$request->user()->id] ?? $this->emptyStats(),
            'all_skills' => MarketerProfile::SKILLS,
        ]);
    }

    /** PUT /marketer/freelance/profile */
    public function saveListing(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'headline' => ['required', 'string', 'min:5', 'max:120'],
                'bio' => ['required', 'string', 'min:20', 'max:3000'],
                'skills' => ['required', 'array', 'min:1', 'max:5'],
                'skills.*' => ['distinct', Rule::in(MarketerProfile::SKILLS)],
                'services' => ['nullable', 'array', 'max:8'],
                'services.*.title' => ['required', 'string', 'max:120'],
                'services.*.price_from' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
                'services.*.delivery_days' => ['nullable', 'integer', 'min:1', 'max:365'],
                'freelance_listed' => ['required', 'boolean'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $profile = MarketerProfile::firstOrNew(['user_id' => $request->user()->id]);
        $profile->fill([
            'headline' => trim($data['headline']), 'bio' => trim($data['bio']),
            'skills' => array_values($data['skills']),
            'services' => collect($data['services'] ?? [])->map(fn ($s) => [
                'title' => trim($s['title']),
                'price_from' => isset($s['price_from']) ? round((float) $s['price_from'], 2) : null,
                'delivery_days' => isset($s['delivery_days']) ? (int) $s['delivery_days'] : null,
            ])->values()->all(),
            'freelance_listed' => (bool) $data['freelance_listed'],
        ]);
        $firstListing = $profile->isDirty('freelance_listed') && $profile->freelance_listed && !$profile->freelance_verified_at;
        $profile->save();

        if ($firstListing && !ActForExpert::admin()) {
            $u = $request->user();
            $this->notifications->createAdminNotifications([
                'title' => 'Freelancer waiting for verification', 'subtitle' => ($u->business_name ?: $u->name) . ' wants to be listed for hire.',
                'created_by' => $u->id, 'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
            ]);
        }

        return $this->myListing($request);
    }

    /** GET /marketer/freelance/hires?status= */
    public function freelancerHires(Request $request): JsonResponse
    {
        return $this->hireList($request, $this->expertJobs($request), 'freelancer');
    }

    /** GET /marketer/freelance/hires/{id} */
    public function freelancerHire(Request $request, int $id): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);

        return $hire ? $this->ok('Hire', $this->hireDetail($hire, 'freelancer')) : $this->failed('Hire not found', 404);
    }

    /** POST /marketer/freelance/hires/{id}/accept */
    public function accept(Request $request, int $id): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        if ($hire->isViaAdmin()) {
            return $this->answerJob($request, $id, true);
        }
        if ($hire->status !== Hire::STATUS_REQUESTED) {
            return $this->failed('Only a new request can be accepted.', 422);
        }
        $hire->update(['status' => Hire::STATUS_ACTIVE, 'accepted_at' => now()]);
        $this->tellDropshipper($hire, $hire->freelancer_id, 'Hire accepted',
            "\"{$hire->title}\" was accepted. You can now see the freelancer's contact details.");

        return $this->ok('Request accepted', $this->hireDetail($hire->fresh(), 'freelancer'));
    }

    /** POST /marketer/freelance/hires/{id}/decline {reason} */
    public function decline(Request $request, int $id): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        if ($hire->isViaAdmin()) {
            return $this->answerJob($request, $id, false);
        }
        if ($hire->status !== Hire::STATUS_REQUESTED) {
            return $this->failed('Only a new request can be declined.', 422);
        }
        $reason = trim((string) $request->input('reason', '')) ?: null;
        $hire->update(['status' => Hire::STATUS_DECLINED, 'decline_reason' => $reason ? mb_substr($reason, 0, 1000) : null]);
        $this->tellDropshipper($hire, $hire->freelancer_id, 'Hire declined',
            "\"{$hire->title}\" was declined" . ($reason ? ": {$reason}" : '.'));

        return $this->ok('Request declined', $this->hireDetail($hire->fresh(), 'freelancer'));
    }

    /** The expert says yes or no to a job from the admin; after a yes they can still give it back with a reason. */
    protected function answerJob(Request $request, int $id, bool $yes): JsonResponse
    {
        $reason = trim((string) $request->input('reason', ''));
        if (!$yes && $reason === '') {
            return $this->failed('Write why, so ResellerBrain can find someone else.', 422, ['reason' => ['A reason is required.']]);
        }
        $error = DB::transaction(function () use ($request, $id, $yes, $reason) {
            $hire = $this->expertJobs($request)->lockForUpdate()->find($id); // the admin may give it to someone else at the same time
            if (!$hire || !in_array($hire->status, Hire::OPEN_STATUSES, true) || ($yes && $hire->assign_status !== Hire::ASSIGN_OFFERED)) {
                return 'This job is no longer open.';
            }
            $hire->update($yes ? ['assign_status' => Hire::ASSIGN_ACCEPTED, 'assign_note' => null, 'accepted_at' => now(), 'last_update_at' => null] : [
                'assign_status' => Hire::ASSIGN_DECLINED, 'assign_note' => mb_substr($reason, 0, 1000), 'accepted_at' => null, 'work_done_at' => null,
                'status' => $hire->status === Hire::STATUS_ACTIVE ? Hire::STATUS_CONTACTED : $hire->status,
            ]);
            $this->log($hire, $request->user()->id, $yes ? 'accepted' : 'declined', $yes ? [] : ['reason' => mb_substr($reason, 0, 1000)]);

            return null;
        });
        if ($error) {
            return $this->failed($error, 422);
        }
        $me = $request->user();
        $hire = Hire::find($id);
        $this->notifyAdmins($me->id, $yes ? 'Expert accepted the job' : 'Expert declined the job',
            ($me->business_name ?: $me->name) . ": \"{$hire->title}\"" . ($yes ? '' : " — {$reason}"), $hire);

        if ($yes && $this->money()->waitsForDropshipper($hire)) {
            $this->tellDropshipper($hire, $me->id, 'Your expert is ready', "Please look at the total for \"{$hire->title}\" and agree, so the work can start.");
        }

        return $this->ok($yes ? 'Job accepted' : 'Job declined', $yes ? $this->hireDetail($hire, 'freelancer') : null);
    }

    /** POST /marketer/freelance/hires/{id}/cancel {reason} */
    public function freelancerCancel(Request $request, int $id): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);

        return $hire?->isViaAdmin() ? $this->answerJob($request, $id, false) : $this->cancel($request, $hire, 'freelancer');
    }

    /** POST /marketer/freelance/hires/{id}/updates {body, link} */
    public function freelancerUpdate(Request $request, int $id): JsonResponse
    {
        return $this->postUpdate($request, $this->expertJobs($request)->find($id), 'freelancer');
    }

    /* ======================= Admin ======================= */

    /** GET /admin/freelance/freelancers?status=waiting|pictures|verified|all&search= */
    public function adminFreelancers(Request $request): JsonResponse
    {
        $q = User::with('marketerProfile')->where('user_type', 'marketer')
            ->whereHas('marketerProfile', fn ($p) => $p->where('application_status', MarketerProfile::STATUS_APPROVED)
                ->where(fn ($w) => $w->where('freelance_listed', true)->orWhereNotNull('freelance_verified_at')));
        match ((string) $request->input('status', 'all')) {
            'waiting' => $q->whereHas('marketerProfile', fn ($p) => $p->where('freelance_listed', true)->whereNull('freelance_verified_at')),
            'pictures' => $q->where(fn ($w) => $w->whereIn('id', $this->partnersWithPictures())),
            'verified' => $q->whereHas('marketerProfile', fn ($p) => $p->whereNotNull('freelance_verified_at')),
            default => null,
        };
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
        }
        $rows = $q->latest('id')->paginate(max(1, min(100, (int) $request->input('per_page', 30))));
        $stats = $this->statsFor($rows->getCollection()->pluck('id')->all());
        $pictures = $this->waitingPictures($rows->getCollection()->pluck('id')->all());
        $rows->setCollection($rows->getCollection()->map(fn (User $u) => $this->card($u, $stats[$u->id] ?? null) + [
            'freelance_listed' => (bool) $u->marketerProfile?->freelance_listed,
            'banned' => (int) $u->banned,
            'display_name' => $u->marketerProfile?->display_name,
            'pictures_waiting' => $pictures[$u->id] ?? 0,
        ]));
        $waiting = MarketerProfile::where('application_status', MarketerProfile::STATUS_APPROVED)
            ->where('freelance_listed', true)->whereNull('freelance_verified_at')->count();

        return $this->ok('Freelancers', ['freelancers' => $rows, 'waiting' => $waiting, 'pictures_waiting' => array_sum($this->waitingPictures())]);
    }

    /** Screenshots and service pictures an admin has not checked yet, per partner. */
    protected function waitingPictures(?array $ids = null): array
    {
        $count = fn ($q) => $q->when($ids !== null, fn ($w) => $w->whereIn('user_id', $ids))->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id')->pluck('n', 'user_id')->all();
        $sum = $count(MarketerProof::where('status', MarketerProof::PENDING));
        foreach ($count(MarketerService::where('images_status', 'pending')) as $id => $n) {
            $sum[$id] = ($sum[$id] ?? 0) + $n;
        }

        return array_map('intval', $sum);
    }

    protected function partnersWithPictures(): array
    {
        return array_keys($this->waitingPictures());
    }

    /** PATCH /admin/freelance/freelancers/{id}/verify {verified} */
    public function adminVerify(Request $request, int $id): JsonResponse
    {
        $profile = MarketerProfile::where('user_id', $id)->first();
        if (!$profile) {
            return $this->failed('Freelancer not found', 404);
        }
        $verified = $request->boolean('verified');
        if ($verified && $profile->application_status !== MarketerProfile::STATUS_APPROVED) {
            return $this->failed('Approve the partner application first.', 422);
        }
        $profile->forceFill([
            'freelance_verified_at' => $verified ? ($profile->freelance_verified_at ?? now()) : null,
            'freelance_verified_by' => $verified ? $this->adminId($request) : null,
        ])->save();
        $this->notify($id, $this->adminId($request), $verified ? 'You are verified' : 'Verification removed',
            $verified ? 'You are verified. Dropshippers can now see your services and ask ResellerBrain to hire you.' : 'Your freelance profile is no longer listed. Contact ResellerBrain for details.');

        return $this->ok($verified ? 'Freelancer verified' : 'Verification removed', ['verified' => $verified]);
    }

    /** GET /admin/freelance/hires?status=needs_you|others|open|closed|requested|contacted|active|quiet|completed|declined|cancelled|all&search= */
    public function adminHires(Request $request): JsonResponse
    {
        $q = Hire::query();
        $status = (string) $request->input('status', 'open');
        $accounts = $this->isAccountsAdmin($request);
        $needsYou = $this->progress()->waitingForAdmin($accounts);
        $quietBefore = now()->subDays(Hire::QUIET_DAYS);
        match ($status) {
            'needs_you' => $q->whereIn('id', $needsYou),
            'others' => $q->whereIn('status', Hire::OPEN_STATUSES)->whereNotIn('id', $needsYou),
            'open' => $q->whereIn('status', Hire::OPEN_STATUSES),
            'closed' => $q->whereNotIn('status', Hire::OPEN_STATUSES),
            'quiet' => $this->whereQuiet($q, $quietBefore),
            'to_assign' => $this->whereToAssign($q),
            'money' => $this->whereMoneyWork($q),
            'requested', 'contacted', 'active', 'completed', 'declined', 'cancelled' => $q->where('status', $status),
            default => null,
        };
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $q->where(fn ($w) => $w->where('title', 'like', "%{$s}%")
                ->orWhereHas('dropshipper', fn ($u) => $u->where('name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%"))
                ->orWhereHas('freelancer', fn ($u) => $u->where('name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%")));
        }
        $rows = $q->with(['dropshipper:id,name,business_name,phone', 'freelancer:id,name,business_name,phone', 'spends', 'payments'])
            ->withCount('updates')->latest('id')->paginate(max(1, min(100, (int) $request->input('per_page', 20))));
        $rows->getCollection()->each(fn (Hire $h) => $h->makeVisible(['details', 'assign_status', 'assign_note', 'money_status', 'stop_requested_at'])
            ->setAttribute('next', $this->progress()->for($h, 'admin', $accounts))->unsetRelation('spends')->unsetRelation('payments'));

        $all = Hire::selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $counts = [
            'all' => (int) $all->sum(),
            'open' => $this->openCount($all),
            'needs_you' => count($needsYou),
            'quiet' => $this->whereQuiet(Hire::query(), $quietBefore)->count(),
            'to_assign' => $this->whereToAssign(Hire::query())->count(),
            'money' => $this->whereMoneyWork(Hire::query())->count(),
            'avg_rating' => round((float) Hire::whereNotNull('rating')->avg('rating'), 2),
        ];
        foreach (['requested', 'contacted', 'active', 'completed', 'declined', 'cancelled'] as $s) {
            $counts[$s] = (int) ($all[$s] ?? 0);
        }

        return $this->ok('Freelance hires', ['hires' => $rows, 'counts' => $counts, 'quiet_days' => Hire::QUIET_DAYS]);
    }

    /** GET /admin/freelance/hires/{id} */
    public function adminHire(int $id): JsonResponse
    {
        $hire = Hire::find($id);

        return $hire ? $this->ok('Hire', $this->hireDetail($hire, 'admin')) : $this->failed('Hire not found', 404);
    }

    /**
     * PATCH /admin/freelance/hires/{id}/status {status, note} — a request that came to the admin.
     * The dropshipper gets a notification; with "declined" the note is the reason they see.
     */
    public function adminSetStatus(Request $request, int $id): JsonResponse
    {
        $hire = Hire::find($id);
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        try {
            $data = $request->validate([
                'status' => ['required', Rule::in(Hire::ADMIN_STATUSES)],
                'note' => ['nullable', 'string', 'max:1000'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        if (!$hire->isViaAdmin()) {
            return $this->failed('This is an older direct job. The expert accepts or declines it.', 422);
        }
        if ($hire->status === Hire::STATUS_CANCELLED || $hire->rating) {
            return $this->failed($hire->rating ? 'The dropshipper already rated this job.' : 'This request was cancelled.', 422);
        }
        $status = $data['status'];
        if ($status === $hire->status) {
            return $this->ok('Status saved', $this->hireDetail($hire, 'admin'));
        }
        if (in_array($status, [Hire::STATUS_ACTIVE, Hire::STATUS_COMPLETED], true) && in_array($hire->assign_status, [Hire::ASSIGN_PRICE, Hire::ASSIGN_OFFERED], true)) {
            return $this->failed($hire->assign_status === Hire::ASSIGN_PRICE ? 'The dropshipper has not agreed to the new price yet.' : 'The expert has not accepted the job yet.', 422);
        }
        if ($hire->money_status === Hire::MONEY_SETTLED) {
            return $this->failed('The money of this job is settled, so its status stays.', 422);
        }
        if ($hire->details && (($status === Hire::STATUS_ACTIVE && !$this->money()->agreed($hire)) || ($status === Hire::STATUS_COMPLETED && !$this->money()->canSpend($hire)))) {
            return $this->failed($hire->assign_status === Hire::ASSIGN_ACCEPTED ? 'The dropshipper has not agreed to the total yet.' : 'Give the job to an expert first.', 422);
        }
        $closes = in_array($status, [Hire::STATUS_COMPLETED, Hire::STATUS_DECLINED], true);
        if ($closes && $hire->money_status && !$this->isAccountsAdmin($request)) {
            return $this->failed('Only an accounts admin can close a job with money.', 403);
        }
        $wasOpen = in_array($hire->status, Hire::OPEN_STATUSES, true);
        if (!$wasOpen && in_array($status, Hire::OPEN_STATUSES, true) && $this->openRequestExists($hire->dropshipper_id, $hire->askedExpertId(), $hire->service_id)) {
            return $this->failed('The dropshipper has a newer open request for this service. Use that one.', 422);
        }
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        try {
            [$hire, $settled] = $this->closeOrUpdate($hire, $closes ? $status === Hire::STATUS_COMPLETED : null, $this->adminId($request), [
                'status' => $status,
                'accepted_at' => in_array($status, [Hire::STATUS_ACTIVE, Hire::STATUS_COMPLETED], true) || $hire->money_status ? ($hire->accepted_at ?? now()) : null,
                'completed_at' => $status === Hire::STATUS_COMPLETED ? now() : null,
                'work_done_at' => $status === Hire::STATUS_COMPLETED ? $hire->work_done_at : null,
                'decline_reason' => $status === Hire::STATUS_DECLINED ? $note : null,
            ]);
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        [$title, $text] = match ($status) {
            Hire::STATUS_CONTACTED => ['We are working on your request', "ResellerBrain is arranging the expert for \"{$hire->title}\"."],
            Hire::STATUS_ACTIVE => ['Expert hired', "The work for \"{$hire->title}\" has started."],
            Hire::STATUS_COMPLETED => ['Job completed', "\"{$hire->title}\" is completed. You can rate the work."],
            Hire::STATUS_DECLINED => ['Hire request not possible', "\"{$hire->title}\" could not be arranged" . ($note ? ": {$note}" : '.')],
            default => [null, null],
        };
        if ($title) {
            $this->tellDropshipper($hire, $this->adminId($request), $title, $text . $this->settledText($settled));
        }
        $this->notifyExpert($hire, $this->adminId($request), 'Job status changed', match ($status) {
            Hire::STATUS_ACTIVE => "You can start \"{$hire->title}\" now.",
            Hire::STATUS_COMPLETED => "\"{$hire->title}\" is completed.",
            Hire::STATUS_DECLINED => "\"{$hire->title}\" will not go on.",
            default => "\"{$hire->title}\" is waiting. ResellerBrain will tell you when to go on.",
        });

        return $this->ok('Status saved', $this->hireDetail($hire->fresh(), 'admin'));
    }

    /** POST /admin/freelance/hires/{id}/updates {body, link, to: dropshipper|expert} — in an older direct job both sides see it. */
    public function adminUpdate(Request $request, int $id): JsonResponse
    {
        return $this->postUpdate($request, Hire::find($id), 'admin');
    }

    /** POST /admin/freelance/hires/{id}/cancel {reason} */
    public function adminCancel(Request $request, int $id): JsonResponse
    {
        return $this->cancel($request, Hire::find($id), 'admin');
    }

    /* ======================= shared ======================= */

    protected function cancel(Request $request, ?Hire $hire, string $by): JsonResponse
    {
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        if (!in_array($hire->status, Hire::OPEN_STATUSES, true)) {
            return $this->failed('This job is already closed.', 422);
        }
        $reason = trim((string) $request->input('reason', ''));
        if ($hire->status === Hire::STATUS_ACTIVE && $reason === '') {
            return $this->failed('Tell the other side why you are cancelling.', 422, ['reason' => ['A reason is required.']]);
        }
        $actor = $by === 'admin' ? $this->adminId($request) : $request->user()->id;
        if ($by === 'dropshipper' && $this->moneyInUse($hire)) {
            return $this->askToStop($hire, $actor, $reason);
        }
        if ($by === 'admin' && $hire->money_status && !$this->isAccountsAdmin($request)) {
            return $this->failed('Only an accounts admin can close a job with money.', 403);
        }
        if ($by === 'admin' && $hire->stop_requested_at) { // the dropshipper asked for it
            $by = 'dropshipper';
            $reason = $reason !== '' ? $reason : (string) $hire->stop_reason;
            $byAdmin = true;
        }
        try {
            [$hire, $settled] = $this->closeOrUpdate($hire, false, $actor, [
                'status' => Hire::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $by,
                'cancel_reason' => $reason !== '' ? mb_substr($reason, 0, 1000) : null,
            ]);
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        if (!empty($byAdmin)) {
            $by = 'admin';
        }
        $text = "\"{$hire->title}\" was cancelled" . ($reason !== '' ? ": {$reason}" : '.');
        if ($by !== 'dropshipper') {
            $this->tellDropshipper($hire, $actor, 'Job cancelled', $text . $this->settledText($settled));
        }
        if ($by === 'dropshipper' || ($by === 'admin' && !$hire->isViaAdmin())) {
            $this->notifyOtherSide($hire, $actor, 'Job cancelled', $text);
        }
        $this->notifyExpert($hire, $actor, 'Job cancelled', "\"{$hire->title}\" was cancelled."); // the reason may name the dropshipper

        return $this->ok('Cancelled', $this->hireDetail($hire->fresh(), $by));
    }

    /** Saves the change; when the job closes ($completed true or false) the locked money is settled in the same step. */
    protected function closeOrUpdate(Hire $hire, ?bool $completed, ?int $by, array $change): array
    {
        return DB::transaction(function () use ($hire, $completed, $by, $change) {
            $fresh = Hire::lockForUpdate()->findOrFail($hire->id);
            if ($fresh->status !== $hire->status || $fresh->money_status !== $hire->money_status || $fresh->assign_status !== $hire->assign_status) {
                throw ValidationException::withMessages(['status' => ['This job has just changed. Look at it again.']]);
            }
            $settled = $completed === null ? null : $this->money()->settle($fresh, $completed, $by);
            $fresh->update($change);

            return [$fresh, $settled];
        });
    }

    /** Ads may be running or paid already: the admin first checks the last ad spend, then stops the job. */
    protected function moneyInUse(Hire $hire): bool
    {
        return $hire->money_status === Hire::MONEY_LOCKED && ($hire->status === Hire::STATUS_ACTIVE
            || FreelanceHireSpend::where('hire_id', $hire->id)->where('status', '!=', FreelanceHireSpend::REJECTED)->exists()
            || FreelanceHirePayment::where('hire_id', $hire->id)->whereNull('voided_at')->exists());
    }

    protected function askToStop(Hire $hire, int $userId, string $reason): JsonResponse
    {
        if ($hire->stop_requested_at) {
            return $this->failed('You already asked to stop this job. ResellerBrain is checking the ad spend.', 422);
        }
        $hire->update(['stop_requested_at' => now(), 'stop_reason' => $reason !== '' ? mb_substr($reason, 0, 1000) : null]);
        $this->log($hire, $userId, 'stop_requested', ['reason' => $reason]);
        $this->notifyAdmins($userId, 'Dropshipper wants to stop a job', "\"{$hire->title}\"" . ($reason !== '' ? ": {$reason}" : '') . ' — check the last ad spend, then stop the job.', $hire);
        $this->notifyExpert($hire, $userId, 'Stop the ads', "Stop the ads of \"{$hire->title}\" now and add your last ad spend.");

        return $this->ok('ResellerBrain will check the ad spend and stop the job', $this->hireDetail($hire->fresh(), 'dropshipper'));
    }

    protected function settledText(?array $settled): string
    {
        return $settled ? ' ৳' . number_format($settled['charged'], 2) . ' was deducted from your wallet and ৳' . number_format($settled['unlocked'], 2) . ' was unlocked.' : '';
    }

    protected function money(): HireMoney
    {
        return app(HireMoney::class);
    }

    protected function progress(): HireProgress
    {
        return app(HireProgress::class);
    }

    protected function isAccountsAdmin(Request $request): bool
    {
        $u = $request->attributes->get('api_user') ?? $request->user();

        return (bool) array_intersect([strtolower((string) $u?->user_type), strtolower((string) $u?->role)], ['admin', 'superadmin']);
    }

    /** A money rule said no: its text is the message. */
    protected function refused(ValidationException $e): JsonResponse
    {
        return $this->failed(collect($e->errors())->flatten()->first(), 422, $e->errors());
    }

    protected function postUpdate(Request $request, ?Hire $hire, string $role): JsonResponse
    {
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        try {
            $data = $request->validate([
                'body' => ['required', 'string', 'min:2', 'max:3000'],
                'link' => ['nullable', 'url', 'max:500'],
                'to' => ['nullable', Rule::in([FreelanceHireUpdate::THREAD_DROPSHIPPER, FreelanceHireUpdate::THREAD_EXPERT])], // admin only
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        if ($role !== 'admin' && !in_array($hire->status, Hire::OPEN_STATUSES, true)) {
            return $this->failed('This job is closed. Updates are no longer possible.', 422);
        }
        $viaAdmin = $hire->isViaAdmin();
        $thread = $viaAdmin && ($role === 'freelancer' || ($role === 'admin' && ($data['to'] ?? '') === FreelanceHireUpdate::THREAD_EXPERT))
            ? FreelanceHireUpdate::THREAD_EXPERT : FreelanceHireUpdate::THREAD_DROPSHIPPER;
        if ($role === 'admin' && $thread === FreelanceHireUpdate::THREAD_EXPERT && !$hire->isWithExpert()) {
            return $this->failed('Give the job to an expert first.', 422);
        }
        if ($role === 'freelancer' && ($viaAdmin ? !$hire->isWithExpert() : $hire->status !== Hire::STATUS_ACTIVE)) {
            return $this->failed('Accept the request before posting updates.', 422);
        }
        $userId = $role === 'admin' ? $this->adminId($request) : $request->user()->id;

        DB::transaction(function () use ($hire, $userId, $role, $thread, $data) {
            FreelanceHireUpdate::create(['hire_id' => $hire->id, 'user_id' => $userId, 'author_role' => $role, 'thread' => $thread,
                'body' => trim($data['body']), 'link' => $data['link'] ?? null]);
            if ($role === 'freelancer') {
                $hire->update(['last_update_at' => now()]);
            }
        });

        $title = match ($role) { 'freelancer' => 'Progress update', 'admin' => 'Note from ResellerBrain', default => 'New message' };
        $snippet = mb_strimwidth(trim($data['body']), 0, 90, '…');
        if ($thread === FreelanceHireUpdate::THREAD_EXPERT) { // between the expert and the admin
            $role === 'admin' ? $this->notifyExpert($hire, $userId, $title, "\"{$hire->title}\": {$snippet}")
                : $this->notifyAdmins($userId, 'Message from the expert', "\"{$hire->title}\": {$snippet}", $hire);

            return $this->ok('Update posted', $this->hireDetail($hire->fresh(), $role), 201);
        }
        if ($role !== 'dropshipper') {
            $this->tellDropshipper($hire, $userId, $title, "\"{$hire->title}\": {$snippet}");
        }
        if ($role === 'dropshipper' || ($role === 'admin' && !$hire->isViaAdmin())) {
            $this->notifyOtherSide($hire, $userId, $title, "\"{$hire->title}\": {$snippet}");
        }

        return $this->ok('Update posted', $this->hireDetail($hire->fresh(), $role), 201);
    }

    protected function hireList(Request $request, Builder $base, string $viewer): JsonResponse
    {
        $q = (clone $base)->with(['dropshipper:id,name,business_name,avatar', 'freelancer:id,name,business_name', 'freelancer.marketerProfile:id,user_id,avatar', 'spends', 'payments'])
            ->withCount(['updates' => fn ($u) => $viewer === 'dropshipper' ? $u->where('thread', FreelanceHireUpdate::THREAD_DROPSHIPPER)
                : $u->where(fn ($w) => $w->where('thread', FreelanceHireUpdate::THREAD_EXPERT)->orWhere('freelance_hires.mode', '!=', Hire::MODE_ADMIN))])->latest('id');
        $status = (string) $request->input('status', 'all');
        // New for an expert: a job from the admin to answer, or an older direct request.
        $newForExpert = fn (Builder $b) => $b->where(fn ($w) => $w
            ->where(fn ($d) => $d->where('mode', '!=', Hire::MODE_ADMIN)->where('status', Hire::STATUS_REQUESTED))
            ->orWhere(fn ($a) => $a->where('assign_status', Hire::ASSIGN_OFFERED)->whereIn('status', Hire::OPEN_STATUSES)));
        match ($viewer === 'freelancer' && $status === 'requested' ? 'new' : $status) {
            'new' => $newForExpert($q),
            'open' => $q->whereIn('status', Hire::OPEN_STATUSES),
            'requested', 'contacted', 'active', 'completed', 'declined', 'cancelled' => $q->where('status', $status),
            default => null,
        };
        $all = (clone $base)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        $page = $q->paginate(max(1, min(50, (int) $request->input('per_page', 20))));
        if ($viewer === 'dropshipper') {
            // A request sent to the admin never says who the expert is.
            $page->setCollection($page->getCollection()->map(fn (Hire $h) => $h->isViaAdmin()
                ? $h->unsetRelation('freelancer')->makeHidden('freelancer_id')->setAttribute('needs_answer', $this->needsPriceAnswer($h) || $this->money()->waitsForDropshipper($h))
                    ->setAttribute('next', $this->progress()->for($h, 'dropshipper')) : $h)
                ->each(fn (Hire $h) => $h->unsetRelation('spends')->unsetRelation('payments')));
        } else {
            // An expert never sees who the dropshipper of an admin's job is.
            $page->setCollection($page->getCollection()->map(fn (Hire $h) => $h->isViaAdmin() ? $h->only(['id', 'mode', 'skill', 'title', 'accepted_at', 'last_update_at', 'created_at', 'is_quiet', 'updates_count', 'rating'])
                + ['status' => $this->expertStatus($h), 'product_name' => $h->details['product_name'] ?? null, 'next' => $this->progress()->for($h, 'expert')]
                : $h->unsetRelation('spends')->unsetRelation('payments')));
        }

        return $this->ok('Hires', [
            'hires' => $page,
            'counts' => [
                'all' => (int) $all->sum(),
                'open' => $this->openCount($all),
                'requested' => $viewer === 'freelancer' ? $newForExpert(clone $base)->count() : (int) ($all['requested'] ?? 0), 'contacted' => (int) ($all['contacted'] ?? 0), 'active' => (int) ($all['active'] ?? 0),
                'completed' => (int) ($all['completed'] ?? 0),
            ],
            'viewer' => $viewer,
        ]);
    }

    /**
     * One hire with its updates. Admins see everything. In a request sent to the admin the dropshipper sees the
     * service but not the expert, and the expert who got the job sees the work but not the dropshipper;
     * in an older direct job contacts open once the expert accepted.
     */
    protected function hireDetail(Hire $hire, string $viewer): array
    {
        $hire->loadMissing(['dropshipper:id,name,business_name,phone,email', 'freelancer:id,name,business_name,phone,email', 'freelancer.marketerProfile']);
        if ($viewer === 'freelancer' && $hire->isViaAdmin()) {
            return $this->jobForExpert($hire);
        }
        $hideExpert = $hire->isViaAdmin() && $viewer !== 'admin';
        $unlocked = $viewer === 'admin' || (!$hideExpert && in_array($hire->status, [Hire::STATUS_ACTIVE, Hire::STATUS_COMPLETED], true));
        $d = $hire->dropshipper;
        $f = $hideExpert ? null : $hire->freelancer;
        $fp = $f?->marketerProfile;

        return $hire->only(['id', 'service_id', 'mode', 'skill', 'title', 'brief', 'budget_note', 'preferred_time', 'status', 'decline_reason', 'cancel_reason',
            'cancelled_by', 'accepted_at', 'completed_at', 'cancelled_at', 'last_update_at', 'rating', 'review', 'reviewed_at', 'created_at']) + [
            'is_quiet' => $hire->is_quiet,
            'next' => $this->progress()->for($hire, $viewer, $viewer === 'admin' && $this->isAccountsAdmin(request())),
            'dropshipper' => $d ? ['id' => $d->id, 'name' => $d->name, 'business_name' => $d->business_name]
                + ($unlocked ? ['phone' => $d->phone, 'email' => $d->email] : []) : null,
            'freelancer' => $f ? ['id' => $f->id, 'name' => $f->name, 'business_name' => $f->business_name, 'avatar' => $fp?->avatar,
                'verified' => $fp?->freelance_verified_at !== null]
                + ($unlocked ? ['phone' => $f->phone, 'email' => $f->email, 'whatsapp' => $fp?->whatsapp] : []) : null,
            'service' => !$hire->service ? null : ($viewer === 'admin'
                ? $hire->service->only(['id', 'title', 'short_description', 'description', 'cover_image', 'proof_image', 'youtube_url', 'price_from', 'delivery_days', 'status'])
                : ['id' => $hire->service_id, 'title' => $hire->title, 'cover_image' => $hire->service->cover_image]),
            'contact_unlocked' => $unlocked,
            // Base rate and markup are for admins; the dropshipper sees the final price, the expert of an older job neither.
            'quote' => !$hire->quote && !$hire->details ? null : match ($viewer) { 'admin' => $this->jobPrice($hire), 'dropshipper' => ExpertPricing::forDropshipper($this->jobPrice($hire)), default => null },
            'details' => $hire->details,
            'product' => HireForm::product($hire->details, $viewer === 'admin'),
            'estimate' => ExpertPricing::estimate(ExpertPricing::forDropshipper($this->jobPrice($hire)), HireForm::totalUsd($hire->details)),
            'price_offer' => $viewer === 'dropshipper' && $this->needsPriceAnswer($hire) ? $this->priceOffer($hire) : null,
            'money' => match ($viewer) { 'dropshipper' => $this->money()->forDropshipper($hire), 'admin' => $this->money()->forAdmin($hire, $this->isAccountsAdmin(request())), default => null },
            'reports' => app(HireReports::class)->block($hire, $viewer),
            'updates' => $this->thread($hire, $viewer === 'dropshipper' ? FreelanceHireUpdate::THREAD_DROPSHIPPER : null),
        ] + ($viewer === 'admin' && $hire->isViaAdmin() ? $this->assignment($hire) : []);
    }

    /** A job from the admin, for the expert who has it: the work, their own price, never who the dropshipper is. */
    protected function jobForExpert(Hire $hire): array
    {
        $text = new ExpertPublicText($hire->dropshipper);
        $price = ExpertPricing::forExpert($hire->quote);

        return $hire->only(['id', 'mode', 'skill', 'title', 'accepted_at', 'completed_at', 'cancelled_at', 'last_update_at', 'rating', 'review', 'created_at', 'is_quiet']) + [
            'status' => $this->expertStatus($hire),
            'next' => $this->progress()->for($hire, 'expert'),
            'brief' => $text->clean($hire->brief),
            'budget_note' => $text->clean($hire->budget_note) ?: null,
            'details' => HireForm::forExpert($hire->details, $text, $hire->assign_status === Hire::ASSIGN_ACCEPTED && in_array($hire->status, Hire::OPEN_STATUSES, true)),
            'product' => HireForm::product($hire->details, true),
            'quote' => $price,
            'estimate' => ExpertPricing::estimate($price, HireForm::totalUsd($hire->details)),
            'dropshipper' => null, 'freelancer' => null, 'service' => null, 'contact_unlocked' => false,
            'money' => $this->money()->forExpert($hire),
            'reports' => app(HireReports::class)->block($hire, 'freelancer'),
            'updates' => $this->thread($hire, FreelanceHireUpdate::THREAD_EXPERT)
                // Messages of an expert who had this job before are not for the next one.
                ->filter(fn ($u) => $u['author_role'] === 'admin' ? $u['created_at'] >= $this->jobSince($hire) : $u['user_id'] === $hire->freelancer_id)
                ->map(fn ($u) => array_diff_key($u, ['user_id' => 1]))->values(),
        ];
    }

    /** When the current expert got the job. */
    protected function jobSince(Hire $hire)
    {
        return $hire->logs()->where('action', 'assigned')->latest('id')->value('created_at') ?? $hire->created_at;
    }

    /** Status as the expert should read it. */
    protected function expertStatus(Hire $hire): string
    {
        return match (true) {
            !in_array($hire->status, Hire::OPEN_STATUSES, true) => $hire->status,
            $hire->assign_status === Hire::ASSIGN_OFFERED => Hire::STATUS_REQUESTED,
            $hire->status === Hire::STATUS_ACTIVE => Hire::STATUS_ACTIVE,
            default => 'accepted', // ResellerBrain has not started the work yet
        };
    }

    protected function thread(Hire $hire, ?string $thread)
    {
        return $hire->updates()->with('author:id,name,business_name')->when($thread, fn ($q) => $q->where('thread', $thread))->oldest('id')->get()
            ->map(fn (FreelanceHireUpdate $u) => [
                'id' => $u->id, 'author_role' => $u->author_role, 'body' => $u->body, 'link' => $u->link, 'created_at' => $u->created_at,
                'author' => $u->author?->business_name ?: $u->author?->name,
            ] + ($thread === FreelanceHireUpdate::THREAD_DROPSHIPPER ? [] : ['thread' => $u->thread, 'user_id' => (int) $u->user_id]));
    }

    /** Ad spend to check, a dropshipper who wants to stop, or a marketer to pay. */
    protected function whereMoneyWork(Builder $q): Builder
    {
        return $this->progress()->moneyWork($q);
    }

    protected function needsPriceAnswer(Hire $hire): bool
    {
        return $hire->assign_status === Hire::ASSIGN_PRICE && in_array($hire->status, Hire::OPEN_STATUSES, true);
    }

    /**
     * Price of an ad job as it stands: the price kept with the request (or, when there is none, the expert's price of today),
     * with the dollar rate and service charge an admin set for this job. Nothing is agreed by it.
     */
    protected function jobPrice(Hire $hire): ?array
    {
        $profile = $hire->skill === 'ad_marketer' ? $hire->freelancer?->marketerProfile : null;

        return ExpertPricing::forJob($hire->quote ?? ($profile ? ExpertPricing::full($profile) : null), $hire->details);
    }

    /** The price for the dropshipper to agree to: of another expert, or a new price for the same one. */
    protected function priceOffer(Hire $hire): array
    {
        $price = ExpertPricing::forDropshipper($hire->offer['quote']);

        return ['title' => $hire->offer['title'], 'same_expert' => (int) $hire->offer['freelancer_id'] === (int) $hire->freelancer_id, 'quote' => $price, 'estimate' => ExpertPricing::estimate($price, HireForm::totalUsd($hire->details))];
    }

    /** Who has the job, the offer that waits, the history and a text for WhatsApp. Admins only. */
    protected function assignment(Hire $hire): array
    {
        $offered = $hire->offer ? User::find($hire->offer['freelancer_id']) : null;

        return [
            'assign_status' => $hire->assign_status,
            'assign_note' => $hire->assign_note,
            'asked_expert' => $hire->requested_expert_id ? (($u = User::find($hire->requested_expert_id)) ? ($u->business_name ?: $u->name) : null) : null,
            'offer' => $hire->offer ? ['expert' => $offered ? ($offered->business_name ?: $offered->name) : null, 'quote' => $hire->offer['quote'],
                'same_expert' => $this->priceOffer($hire)['same_expert'], 'estimate' => $this->priceOffer($hire)['estimate']] : null,
            'job_price' => $this->jobPrice($hire), // for the edit form, also before the request has a budget
            'expert_estimate' => ExpertPricing::estimate(ExpertPricing::forExpert($this->jobPrice($hire)), HireForm::totalUsd($hire->details)),
            'whatsapp_text' => HireForm::whatsappText($hire, new ExpertPublicText($hire->dropshipper)),
            'history' => $hire->logs()->with('user:id,name,business_name')->latest('id')->limit(50)->get()
                ->map(fn ($l) => ['id' => $l->id, 'action' => $l->action, 'data' => $l->data, 'created_at' => $l->created_at, 'by' => $l->user?->business_name ?: $l->user?->name]),
        ];
    }

    protected function log(Hire $hire, ?int $by, string $action, array $data = []): void
    {
        if ($admin = ActForExpert::admin()) {
            [$by, $data] = [$admin->id, $data + ['for_expert' => true]];
        }
        $hire->logs()->create(['user_id' => $by, 'action' => $action, 'data' => $data ?: null]);
    }

    /** Approved, active partners who listed themselves and were verified by an admin. */
    protected function listedFreelancers(): Builder
    {
        return User::with('marketerProfile')->where('user_type', 'marketer')->where('banned', 0)
            ->whereHas('marketerProfile', fn ($p) => $p->where('application_status', MarketerProfile::STATUS_APPROVED)
                ->where('freelance_listed', true)->whereNotNull('freelance_verified_at'));
    }

    /** Live services of partners that dropshippers may hire. */
    protected function visibleServices(): Builder
    {
        return MarketerService::with('partner.marketerProfile')->where('status', MarketerService::STATUS_ACTIVE)->where('images_status', 'approved')
            ->whereIn('user_id', $this->listedFreelancers()->select('id'));
    }

    /**
     * What a dropshipper sees of a service: title, image, description and screenshot, plus ResellerBrain's own rating.
     * expert_id leads to the same person's ad expert card, which shows the first name.
     * Only add a field here that does not tell who the expert is. Price, delivery days and video stay with the admin.
     */
    protected function serviceForDropshipper(MarketerService $s, ?array $stats, ?Hire $open): array
    {
        $text = new ExpertPublicText($s->partner);
        $stats ??= MarketerServiceController::emptyStats();
        $p = $s->partner->marketerProfile;
        // Ad work of someone who is also on the page as an ad expert: hire there, with the price, the full form and the locked budget.
        $adExpert = $s->skill === 'ad_marketer' && $p->display_name && in_array('ad_marketer', $p->skills ?? [], true) && ExpertPricing::isSet($p);

        return [
            'id' => $s->id,
            'expert_id' => $adExpert ? $p->id : null,
            'skill' => $s->skill,
            'title' => $this->publicTitle($s),
            'short_description' => $text->clean($s->short_description),
            'description' => $text->clean($s->description),
            'cover_image' => $s->cover_image,
            'proof_image' => $s->proof_image,
            'stats' => ['avg_rating' => $stats['avg_rating'], 'reviews' => $stats['reviews'], 'completed' => $stats['completed']],
            'open_request' => $open ? ['id' => $open->id, 'status' => $open->status] : null,
            'ad_form' => $s->skill === 'ad_marketer' ? ['platforms' => $p->platforms ?: ['facebook'], 'min_daily_budget_usd' => $p->min_daily_budget_usd] : null, // limits of the full form
        ];
    }

    protected function publicTitle(MarketerService $s): string
    {
        $text = new ExpertPublicText($s->partner);
        $title = $text->clean($s->title);

        return $text->hasWords($title) ? $title : 'Expert service'; // the title was only a name or a number
    }

    protected function openRequestExists(int $dropshipperId, int $expertId, ?int $serviceId): bool
    {
        return Hire::where('dropshipper_id', $dropshipperId)->askedFor([$expertId])->where('service_id', $serviceId)->whereIn('status', Hire::OPEN_STATUSES)->exists();
    }

    /** Jobs an expert may see: the ones the admin gave them, and the older direct ones. */
    protected function expertJobs(Request $request): Builder
    {
        return Hire::where('freelancer_id', $request->user()->id)
            ->where(fn ($w) => $w->where('mode', '!=', Hire::MODE_ADMIN)->orWhereIn('assign_status', Hire::WITH_EXPERT));
    }

    /** Open requests that no expert has now. */
    protected function whereToAssign(Builder $q): Builder
    {
        return $q->toAssign();
    }

    protected function openCount($byStatus): int
    {
        return (int) collect(Hire::OPEN_STATUSES)->sum(fn ($s) => $byStatus[$s] ?? 0);
    }

    /** Admin's view of an expert (who they are, links, numbers). Never for dropshippers. */
    protected function card(User $u, ?array $stats): array
    {
        $p = $u->marketerProfile;

        return [
            'id' => $u->id,
            'name' => $u->name,
            'business_name' => $u->business_name,
            'avatar' => $p?->avatar,
            'agency_logo' => $p?->agency_logo,
            'headline' => $p?->headline,
            'bio' => (string) ($p?->bio ?? ''),
            'skills' => $p?->skills ?? [],
            'services' => $p?->services ?? [],
            'level' => $p?->level,
            'verified' => $p?->freelance_verified_at !== null,
            'verified_at' => $p?->freelance_verified_at,
            'facebook_page' => $p?->facebook_page,
            'portfolio_url' => $p?->portfolio_url,
            'ad_spend_usd' => $p?->ad_spend_usd,
            'campaigns_run' => $p?->campaigns_run,
            'member_since' => $u->created_at,
            'stats' => $stats ?? $this->emptyStats(),
        ];
    }

    /** Rating and job counts per freelancer, in one query. */
    protected function statsFor(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        return Hire::whereIn('freelancer_id', $ids)
            ->selectRaw("freelancer_id, AVG(rating) AS avg_rating, COUNT(rating) AS reviews,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active")
            ->groupBy('freelancer_id')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->freelancer_id => [
                'avg_rating' => $r->avg_rating !== null ? round((float) $r->avg_rating, 1) : null,
                'reviews' => (int) $r->reviews, 'completed' => (int) $r->completed, 'active' => (int) $r->active,
            ]])->all();
    }

    protected function emptyStats(): array
    {
        return ['avg_rating' => null, 'reviews' => 0, 'completed' => 0, 'active' => 0];
    }

    protected function whereQuiet(Builder $q, $before): Builder
    {
        return $q->where('status', Hire::STATUS_ACTIVE)->whereNull('work_done_at')->where(fn ($m) => $m->where('mode', '!=', Hire::MODE_ADMIN)->orWhere('assign_status', Hire::ASSIGN_ACCEPTED))
            ->where(fn ($w) => $w->where('last_update_at', '<', $before)
            ->orWhere(fn ($n) => $n->whereNull('last_update_at')->where('accepted_at', '<', $before)));
    }

    protected function asDropshipper(Request $request): ?JsonResponse
    {
        $u = $request->user();
        if ($u?->user_type !== 'dropshipper' || (int) $u->banned !== 0) {
            return $this->failed('Only an active dropshipper account can hire freelancers.', 403);
        }

        return null;
    }

    protected function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    /** $link: the page in this person's panel that a click opens. */
    protected function notify(int $to, ?int $from, string $title, string $text, ?string $link = null): void
    {
        $this->notifications->createNotificationSafely([
            'title' => $title, 'subtitle' => $text, 'created_by' => $from, 'send_to' => $to, 'link' => $link,
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
        ]);
    }

    /** Tell whoever is across from the dropshipper: the admin for a request sent to the admin, else the expert. */
    protected function notifyOtherSide(Hire $hire, ?int $from, string $title, string $text): void
    {
        $hire->isViaAdmin() ? $this->notifyAdmins($from, $title, $text, $hire) : $this->notify($hire->freelancer_id, $from, $title, $text, $this->expertLink($hire->id));
    }

    /** The expert, only while they have a job from the admin. */
    protected function notifyExpert(Hire $hire, ?int $from, string $title, string $text): void
    {
        if ($hire->isWithExpert()) {
            $this->notify($hire->freelancer_id, $from, $title, $text, $this->expertLink($hire->id));
        }
    }

    protected function tellDropshipper(Hire $hire, ?int $from, string $title, string $text): void
    {
        $this->notify($hire->dropshipper_id, $from, $title, $text, "/app/my-hires?open={$hire->id}");
    }

    /** The job in the marketer panel. */
    protected function expertLink(int $hireId): string
    {
        return "/marketer-panel/freelance?open={$hireId}";
    }

    protected function notifyAdmins(?int $from, string $title, string $text, ?Hire $hire = null): void
    {
        if (ActForExpert::admin()) {
            return; // an admin did it
        }
        $this->notifications->createAdminNotifications([
            'title' => $title, 'subtitle' => $text, 'created_by' => $from, 'link' => '/admin-panel/freelance' . ($hire ? "?open={$hire->id}" : ''),
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
        ]);
    }

    protected function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
    }

    protected function failed(string $message, int $status, ?array $errors = null): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $status);
    }

    protected function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
