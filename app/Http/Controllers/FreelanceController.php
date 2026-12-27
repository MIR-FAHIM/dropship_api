<?php

namespace App\Http\Controllers;

use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHireUpdate;
use App\Models\MarketerProfile;
use App\Models\MarketerProof;
use App\Models\MarketerService;
use App\Models\User;
use App\Service\ExpertPricing;
use App\Service\ExpertPublicText;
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
 *  - A hire request goes to the admin (mode = admin). The expert does not see it and nobody's contact is opened:
 *    ResellerBrain talks with both sides and changes the status.
 *  - Older direct requests (mode = connect: expert accepts, contacts open) keep working, but no new ones are made.
 */
class FreelanceController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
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

    /** POST /dropshipper/freelance/hires {service_id or expert_id, brief, budget_note, preferred_time} — a request to the admin, not to the expert. */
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
        $service = $expert = null;
        if (!empty($data['expert_id'])) {
            $expert = MarketerProfile::with('user')->visibleAdExpert()->find($data['expert_id']);
            if (!$expert || !ExpertPricing::isSet($expert)) {
                return $this->failed('This expert is not available now.', 422, ['expert_id' => ['Choose an expert from the list.']]);
            }
        } elseif (!$service = $this->visibleServices()->find($data['service_id'])) {
            return $this->failed('This service is not available.', 422, ['service_id' => ['Choose a service from the list.']]);
        }
        $partner = $expert?->user ?? $service->partner;
        $skill = $expert ? 'ad_marketer' : ($service->skill ?? $partner->marketerProfile->skills[0] ?? 'other');
        $title = $expert ? "Ad expert: {$expert->display_name}" : $service->title;
        $me = $request->user();
        $hire = DB::transaction(function () use ($me, $service, $expert, $partner, $skill, $title, $data) {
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
                'brief' => trim($data['brief']), 'budget_note' => trim((string) ($data['budget_note'] ?? '')) ?: null,
                'preferred_time' => trim((string) ($data['preferred_time'] ?? '')) ?: null, 'status' => Hire::STATUS_REQUESTED,
            ]);
        });
        if (!$hire) {
            return $this->failed('You already sent a request for this. ResellerBrain will contact you.', 422);
        }
        $who = $me->business_name ?: $me->name;
        $this->notifyAdmins($me->id, 'Expert hire request', "{$who} wants to hire " . ($partner->business_name ?: $partner->name) . ": {$title}");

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
        $hire->update(['status' => Hire::STATUS_COMPLETED, 'completed_at' => now()]);
        $this->notifyOtherSide($hire, $hire->dropshipper_id, 'Job completed', "\"{$hire->title}\" was marked as completed.");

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

        if ($firstListing) {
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
        if ($hire->status !== Hire::STATUS_REQUESTED) {
            return $this->failed('Only a new request can be accepted.', 422);
        }
        $hire->update(['status' => Hire::STATUS_ACTIVE, 'accepted_at' => now()]);
        $this->notify($hire->dropshipper_id, $hire->freelancer_id, 'Hire accepted',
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
        if ($hire->status !== Hire::STATUS_REQUESTED) {
            return $this->failed('Only a new request can be declined.', 422);
        }
        $reason = trim((string) $request->input('reason', '')) ?: null;
        $hire->update(['status' => Hire::STATUS_DECLINED, 'decline_reason' => $reason ? mb_substr($reason, 0, 1000) : null]);
        $this->notify($hire->dropshipper_id, $hire->freelancer_id, 'Hire declined',
            "\"{$hire->title}\" was declined" . ($reason ? ": {$reason}" : '.'));

        return $this->ok('Request declined', $this->hireDetail($hire->fresh(), 'freelancer'));
    }

    /** POST /marketer/freelance/hires/{id}/cancel {reason} */
    public function freelancerCancel(Request $request, int $id): JsonResponse
    {
        return $this->cancel($request, $this->expertJobs($request)->find($id), 'freelancer');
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
    private function waitingPictures(?array $ids = null): array
    {
        $count = fn ($q) => $q->when($ids !== null, fn ($w) => $w->whereIn('user_id', $ids))->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id')->pluck('n', 'user_id')->all();
        $sum = $count(MarketerProof::where('status', MarketerProof::PENDING));
        foreach ($count(MarketerService::where('images_status', 'pending')) as $id => $n) {
            $sum[$id] = ($sum[$id] ?? 0) + $n;
        }

        return array_map('intval', $sum);
    }

    private function partnersWithPictures(): array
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

    /** GET /admin/freelance/hires?status=open|requested|contacted|active|quiet|completed|declined|cancelled|all&search= */
    public function adminHires(Request $request): JsonResponse
    {
        $q = Hire::query();
        $status = (string) $request->input('status', 'open');
        $quietBefore = now()->subDays(Hire::QUIET_DAYS);
        match ($status) {
            'open' => $q->whereIn('status', Hire::OPEN_STATUSES),
            'quiet' => $this->whereQuiet($q, $quietBefore),
            'requested', 'contacted', 'active', 'completed', 'declined', 'cancelled' => $q->where('status', $status),
            default => null,
        };
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $q->where(fn ($w) => $w->where('title', 'like', "%{$s}%")
                ->orWhereHas('dropshipper', fn ($u) => $u->where('name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%"))
                ->orWhereHas('freelancer', fn ($u) => $u->where('name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%")));
        }
        $rows = $q->with(['dropshipper:id,name,business_name,phone', 'freelancer:id,name,business_name,phone'])
            ->withCount('updates')->latest('id')->paginate(max(1, min(100, (int) $request->input('per_page', 20))));

        $all = Hire::selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $counts = [
            'all' => (int) $all->sum(),
            'open' => $this->openCount($all),
            'quiet' => $this->whereQuiet(Hire::query(), $quietBefore)->count(),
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
        $wasOpen = in_array($hire->status, Hire::OPEN_STATUSES, true);
        if (!$wasOpen && in_array($status, Hire::OPEN_STATUSES, true) && $this->openRequestExists($hire->dropshipper_id, $hire->freelancer_id, $hire->service_id)) {
            return $this->failed('The dropshipper has a newer open request for this service. Use that one.', 422);
        }
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $hire->update([
            'status' => $status,
            'accepted_at' => in_array($status, [Hire::STATUS_ACTIVE, Hire::STATUS_COMPLETED], true) ? ($hire->accepted_at ?? now()) : null,
            'completed_at' => $status === Hire::STATUS_COMPLETED ? now() : null,
            'decline_reason' => $status === Hire::STATUS_DECLINED ? $note : null,
        ]);
        [$title, $text] = match ($status) {
            Hire::STATUS_CONTACTED => ['We are working on your request', "ResellerBrain is arranging the expert for \"{$hire->title}\"."],
            Hire::STATUS_ACTIVE => ['Expert hired', "The work for \"{$hire->title}\" has started."],
            Hire::STATUS_COMPLETED => ['Job completed', "\"{$hire->title}\" is completed. You can rate the work."],
            Hire::STATUS_DECLINED => ['Hire request not possible', "\"{$hire->title}\" could not be arranged" . ($note ? ": {$note}" : '.')],
            default => [null, null],
        };
        if ($title) {
            $this->notify($hire->dropshipper_id, $this->adminId($request), $title, $text);
        }

        return $this->ok('Status saved', $this->hireDetail($hire->fresh(), 'admin'));
    }

    /** POST /admin/freelance/hires/{id}/updates — admin note, visible to the dropshipper (and to the expert of an older direct job). */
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

    private function cancel(Request $request, ?Hire $hire, string $by): JsonResponse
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
        $hire->update([
            'status' => Hire::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $by,
            'cancel_reason' => $reason !== '' ? mb_substr($reason, 0, 1000) : null,
        ]);
        $text = "\"{$hire->title}\" was cancelled" . ($reason !== '' ? ": {$reason}" : '.');
        $actor = $by === 'admin' ? $this->adminId($request) : $request->user()->id;
        if ($by !== 'dropshipper') {
            $this->notify($hire->dropshipper_id, $actor, 'Job cancelled', $text);
        }
        if ($by === 'dropshipper' || ($by === 'admin' && !$hire->isViaAdmin())) {
            $this->notifyOtherSide($hire, $actor, 'Job cancelled', $text);
        }

        return $this->ok('Cancelled', $this->hireDetail($hire->fresh(), $by));
    }

    private function postUpdate(Request $request, ?Hire $hire, string $role): JsonResponse
    {
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        try {
            $data = $request->validate([
                'body' => ['required', 'string', 'min:2', 'max:3000'],
                'link' => ['nullable', 'url', 'max:500'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        if ($role !== 'admin' && !in_array($hire->status, Hire::OPEN_STATUSES, true)) {
            return $this->failed('This job is closed. Updates are no longer possible.', 422);
        }
        if ($role === 'freelancer' && $hire->status !== Hire::STATUS_ACTIVE) {
            return $this->failed('Accept the request before posting updates.', 422);
        }
        $userId = $role === 'admin' ? $this->adminId($request) : $request->user()->id;

        DB::transaction(function () use ($hire, $userId, $role, $data) {
            FreelanceHireUpdate::create(['hire_id' => $hire->id, 'user_id' => $userId, 'author_role' => $role,
                'body' => trim($data['body']), 'link' => $data['link'] ?? null]);
            if ($role === 'freelancer') {
                $hire->update(['last_update_at' => now()]);
            }
        });

        $title = match ($role) { 'freelancer' => 'Progress update', 'admin' => 'Note from ResellerBrain', default => 'New message' };
        $snippet = mb_strimwidth(trim($data['body']), 0, 90, '…');
        if ($role !== 'dropshipper') {
            $this->notify($hire->dropshipper_id, $userId, $title, "\"{$hire->title}\": {$snippet}");
        }
        if ($role === 'dropshipper' || ($role === 'admin' && !$hire->isViaAdmin())) {
            $this->notifyOtherSide($hire, $userId, $title, "\"{$hire->title}\": {$snippet}");
        }

        return $this->ok('Update posted', $this->hireDetail($hire->fresh(), $role), 201);
    }

    private function hireList(Request $request, Builder $base, string $viewer): JsonResponse
    {
        $q = (clone $base)->with(['dropshipper:id,name,business_name,avatar', 'freelancer:id,name,business_name', 'freelancer.marketerProfile:id,user_id,avatar'])
            ->withCount('updates')->latest('id');
        $status = (string) $request->input('status', 'all');
        match ($status) {
            'open' => $q->whereIn('status', Hire::OPEN_STATUSES),
            'requested', 'contacted', 'active', 'completed', 'declined', 'cancelled' => $q->where('status', $status),
            default => null,
        };
        $all = (clone $base)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        $page = $q->paginate(max(1, min(50, (int) $request->input('per_page', 20))));
        if ($viewer === 'dropshipper') {
            // A request sent to the admin never says who the expert is.
            $page->setCollection($page->getCollection()->map(fn (Hire $h) => $h->isViaAdmin()
                ? $h->unsetRelation('freelancer')->makeHidden('freelancer_id') : $h));
        }

        return $this->ok('Hires', [
            'hires' => $page,
            'counts' => [
                'all' => (int) $all->sum(),
                'open' => $this->openCount($all),
                'requested' => (int) ($all['requested'] ?? 0), 'contacted' => (int) ($all['contacted'] ?? 0), 'active' => (int) ($all['active'] ?? 0),
                'completed' => (int) ($all['completed'] ?? 0),
            ],
            'viewer' => $viewer,
        ]);
    }

    /**
     * One hire with its updates. Admins see everything. In a request sent to the admin the dropshipper sees the
     * service but not the expert; in an older direct job contacts open once the expert accepted.
     */
    private function hireDetail(Hire $hire, string $viewer): array
    {
        $hire->loadMissing(['dropshipper:id,name,business_name,phone,email', 'freelancer:id,name,business_name,phone,email', 'freelancer.marketerProfile']);
        $hideExpert = $hire->isViaAdmin() && $viewer !== 'admin';
        $unlocked = $viewer === 'admin' || (!$hideExpert && in_array($hire->status, [Hire::STATUS_ACTIVE, Hire::STATUS_COMPLETED], true));
        $d = $hire->dropshipper;
        $f = $hideExpert ? null : $hire->freelancer;
        $fp = $f?->marketerProfile;

        return $hire->only(['id', 'service_id', 'mode', 'skill', 'title', 'brief', 'budget_note', 'preferred_time', 'status', 'decline_reason', 'cancel_reason',
            'cancelled_by', 'accepted_at', 'completed_at', 'cancelled_at', 'last_update_at', 'rating', 'review', 'reviewed_at', 'created_at']) + [
            'is_quiet' => $hire->is_quiet,
            'dropshipper' => $d ? ['id' => $d->id, 'name' => $d->name, 'business_name' => $d->business_name]
                + ($unlocked ? ['phone' => $d->phone, 'email' => $d->email] : []) : null,
            'freelancer' => $f ? ['id' => $f->id, 'name' => $f->name, 'business_name' => $f->business_name, 'avatar' => $fp?->avatar,
                'verified' => $fp?->freelance_verified_at !== null]
                + ($unlocked ? ['phone' => $f->phone, 'email' => $f->email, 'whatsapp' => $fp?->whatsapp] : []) : null,
            'service' => !$hire->service ? null : ($viewer === 'admin'
                ? $hire->service->only(['id', 'title', 'short_description', 'description', 'cover_image', 'proof_image', 'youtube_url', 'price_from', 'delivery_days', 'status'])
                : ['id' => $hire->service_id, 'title' => $hire->title, 'cover_image' => $hire->service->cover_image]),
            'contact_unlocked' => $unlocked,
            // Base rate and markup are for admins; the dropshipper sees the final price, an expert neither.
            'quote' => match ($viewer) { 'admin' => $hire->quote, 'dropshipper' => ExpertPricing::forDropshipper($hire->quote), default => null },
            'updates' => $hire->updates()->with('author:id,name,business_name')->oldest('id')->get()
                ->map(fn (FreelanceHireUpdate $u) => [
                    'id' => $u->id, 'author_role' => $u->author_role, 'body' => $u->body, 'link' => $u->link, 'created_at' => $u->created_at,
                    'author' => $u->author?->business_name ?: $u->author?->name,
                ]),
        ];
    }

    /** Approved, active partners who listed themselves and were verified by an admin. */
    private function listedFreelancers(): Builder
    {
        return User::with('marketerProfile')->where('user_type', 'marketer')->where('banned', 0)
            ->whereHas('marketerProfile', fn ($p) => $p->where('application_status', MarketerProfile::STATUS_APPROVED)
                ->where('freelance_listed', true)->whereNotNull('freelance_verified_at'));
    }

    /** Live services of partners that dropshippers may hire. */
    private function visibleServices(): Builder
    {
        return MarketerService::with('partner.marketerProfile')->where('status', MarketerService::STATUS_ACTIVE)->where('images_status', 'approved')
            ->whereIn('user_id', $this->listedFreelancers()->select('id'));
    }

    /**
     * What a dropshipper sees of a service: title, image, description and screenshot, plus ResellerBrain's own rating.
     * Only add a field here that does not tell who the expert is. Price, delivery days and video stay with the admin.
     */
    private function serviceForDropshipper(MarketerService $s, ?array $stats, ?Hire $open): array
    {
        $text = new ExpertPublicText($s->partner);
        $stats ??= MarketerServiceController::emptyStats();

        return [
            'id' => $s->id,
            'skill' => $s->skill,
            'title' => $this->publicTitle($s),
            'short_description' => $text->clean($s->short_description),
            'description' => $text->clean($s->description),
            'cover_image' => $s->cover_image,
            'proof_image' => $s->proof_image,
            'stats' => ['avg_rating' => $stats['avg_rating'], 'reviews' => $stats['reviews'], 'completed' => $stats['completed']],
            'open_request' => $open ? ['id' => $open->id, 'status' => $open->status] : null,
        ];
    }

    private function publicTitle(MarketerService $s): string
    {
        $text = new ExpertPublicText($s->partner);
        $title = $text->clean($s->title);

        return $text->hasWords($title) ? $title : 'Expert service'; // the title was only a name or a number
    }

    private function openRequestExists(int $dropshipperId, int $expertId, ?int $serviceId): bool
    {
        return Hire::where('dropshipper_id', $dropshipperId)->where('freelancer_id', $expertId)->where('service_id', $serviceId)->whereIn('status', Hire::OPEN_STATUSES)->exists();
    }

    /** Jobs an expert may see: the older direct ones. Requests sent to the admin stay with the admin. */
    private function expertJobs(Request $request): Builder
    {
        return Hire::where('freelancer_id', $request->user()->id)->where('mode', '!=', Hire::MODE_ADMIN);
    }

    private function openCount($byStatus): int
    {
        return (int) collect(Hire::OPEN_STATUSES)->sum(fn ($s) => $byStatus[$s] ?? 0);
    }

    /** Admin's view of an expert (who they are, links, numbers). Never for dropshippers. */
    private function card(User $u, ?array $stats): array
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
    private function statsFor(array $ids): array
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

    private function emptyStats(): array
    {
        return ['avg_rating' => null, 'reviews' => 0, 'completed' => 0, 'active' => 0];
    }

    private function whereQuiet(Builder $q, $before): Builder
    {
        return $q->where('status', Hire::STATUS_ACTIVE)->where('mode', '!=', Hire::MODE_ADMIN)->where(fn ($w) => $w->where('last_update_at', '<', $before)
            ->orWhere(fn ($n) => $n->whereNull('last_update_at')->where('accepted_at', '<', $before)));
    }

    private function asDropshipper(Request $request): ?JsonResponse
    {
        $u = $request->user();
        if ($u?->user_type !== 'dropshipper' || (int) $u->banned !== 0) {
            return $this->failed('Only an active dropshipper account can hire freelancers.', 403);
        }

        return null;
    }

    private function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    private function notify(int $to, ?int $from, string $title, string $text): void
    {
        $this->notifications->createNotificationSafely([
            'title' => $title, 'subtitle' => $text, 'created_by' => $from, 'send_to' => $to,
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
        ]);
    }

    /** Tell whoever is across from the dropshipper: the admin for a request sent to the admin, else the expert. */
    private function notifyOtherSide(Hire $hire, ?int $from, string $title, string $text): void
    {
        $hire->isViaAdmin() ? $this->notifyAdmins($from, $title, $text) : $this->notify($hire->freelancer_id, $from, $title, $text);
    }

    private function notifyAdmins(?int $from, string $title, string $text): void
    {
        $this->notifications->createAdminNotifications([
            'title' => $title, 'subtitle' => $text, 'created_by' => $from,
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
        ]);
    }

    private function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
    }

    private function failed(string $message, int $status, ?array $errors = null): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $status);
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
