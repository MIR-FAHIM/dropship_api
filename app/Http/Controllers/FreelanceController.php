<?php

namespace App\Http\Controllers;

use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHireUpdate;
use App\Models\MarketerProfile;
use App\Models\MarketerService;
use App\Models\User;
use App\Service\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Freelance marketplace, phase 1 (connect + monitor).
 *  - Partners (marketer accounts: ad marketers + skilled people) fill a listing; an admin verifies them.
 *  - Dropshippers browse verified partners and send hire requests.
 *  - The partner accepts or declines, posts progress updates; the dropshipper completes and reviews.
 *  - Payment happens outside ResellerBrain for now; admins monitor every hire and its updates.
 */
class FreelanceController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /* ======================= Dropshipper ======================= */

    /** GET /dropshipper/freelance/freelancers?skill=&search= */
    public function freelancers(Request $request): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $q = $this->listedFreelancers();
        if ($request->filled('skill') && in_array($request->input('skill'), MarketerProfile::SKILLS, true)) {
            $q->whereHas('marketerProfile', fn ($p) => $p->whereJsonContains('skills', $request->input('skill')));
        }
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%")
                ->orWhereHas('marketerProfile', fn ($p) => $p->where('headline', 'like', "%{$s}%")));
        }
        $page = $q->paginate(max(1, min(48, (int) $request->input('per_page', 24))));
        $stats = $this->statsFor($page->getCollection()->pluck('id')->all());
        $page->setCollection($page->getCollection()->map(fn (User $u) => $this->card($u, $stats[$u->id] ?? null)));

        return $this->ok('Freelancers', ['freelancers' => $page, 'skills' => MarketerProfile::SKILLS]);
    }

    /** GET /dropshipper/freelance/freelancers/{id} — profile with reviews. */
    public function freelancer(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        $u = $this->listedFreelancers()->find($id);
        if (!$u) {
            return $this->failed('This freelancer is not available.', 404);
        }
        $stats = $this->statsFor([$u->id]);
        $reviews = Hire::with('dropshipper:id,name,business_name')->where('freelancer_id', $u->id)->whereNotNull('rating')
            ->latest('reviewed_at')->limit(20)->get()
            ->map(fn (Hire $h) => [
                'rating' => $h->rating, 'review' => $h->review, 'skill' => $h->skill, 'reviewed_at' => $h->reviewed_at,
                'by' => $h->dropshipper?->business_name ?: $h->dropshipper?->name,
            ]);

        return $this->ok('Freelancer', $this->card($u, $stats[$u->id] ?? null, true) + ['reviews' => $reviews]);
    }

    /** GET /dropshipper/freelance/hires?status= */
    public function myHires(Request $request): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }

        return $this->hireList($request, Hire::where('dropshipper_id', $request->user()->id), 'dropshipper');
    }

    /** POST /dropshipper/freelance/hires {freelancer_id, skill, title, brief, budget_note} */
    public function requestHire(Request $request): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        try {
            $data = $request->validate([
                'freelancer_id' => ['required', 'integer'],
                'skill' => ['required', Rule::in(MarketerProfile::SKILLS)],
                'title' => ['required', 'string', 'min:4', 'max:160'],
                'brief' => ['required', 'string', 'min:10', 'max:3000'],
                'budget_note' => ['nullable', 'string', 'max:160'],
                'service_id' => ['nullable', 'integer'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $freelancer = $this->listedFreelancers()->find($data['freelancer_id']);
        if (!$freelancer) {
            return $this->failed('This freelancer is not available.', 422, ['freelancer_id' => ['Choose a listed freelancer.']]);
        }
        // Hiring for one of the freelancer's live services (counts toward that service's stats).
        if (!empty($data['service_id']) && !MarketerService::where('id', $data['service_id'])->where('user_id', $freelancer->id)
            ->where('status', MarketerService::STATUS_ACTIVE)->exists()) {
            return $this->failed('This service is not available.', 422, ['service_id' => ['Choose one of the freelancer\'s live services.']]);
        }
        if (!in_array($data['skill'], $freelancer->marketerProfile->skills ?? [], true)) {
            return $this->failed('This freelancer does not offer that service.', 422, ['skill' => ['Choose one of the freelancer\'s skills.']]);
        }
        $me = $request->user();
        if (Hire::where('dropshipper_id', $me->id)->where('freelancer_id', $freelancer->id)->whereIn('status', Hire::OPEN_STATUSES)->exists()) {
            return $this->failed('You already have an open request or job with this freelancer.', 422);
        }

        $hire = Hire::create([
            'dropshipper_id' => $me->id, 'freelancer_id' => $freelancer->id, 'service_id' => $data['service_id'] ?? null, 'mode' => Hire::MODE_CONNECT,
            'skill' => $data['skill'], 'title' => trim($data['title']), 'brief' => trim($data['brief']),
            'budget_note' => $data['budget_note'] ?? null, 'status' => Hire::STATUS_REQUESTED,
        ]);
        $who = $me->business_name ?: $me->name;
        $this->notify($freelancer->id, $me->id, 'New hire request', "{$who} wants to hire you: {$hire->title}");
        $this->notifications->createAdminNotifications([
            'title' => 'Freelance hire request', 'subtitle' => "{$who} → " . ($freelancer->business_name ?: $freelancer->name) . ": {$hire->title}",
            'created_by' => $me->id, 'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
        ]);

        return $this->ok('Hire request sent', $this->hireDetail($hire->fresh(), 'dropshipper'), 201);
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
        $this->notify($hire->freelancer_id, $hire->dropshipper_id, 'Job completed', "\"{$hire->title}\" was marked as completed.");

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
        $this->notify($hire->freelancer_id, $hire->dropshipper_id, 'New review', "You got {$data['rating']}★ for \"{$hire->title}\".");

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
        return $this->hireList($request, Hire::where('freelancer_id', $request->user()->id), 'freelancer');
    }

    /** GET /marketer/freelance/hires/{id} */
    public function freelancerHire(Request $request, int $id): JsonResponse
    {
        $hire = Hire::where('freelancer_id', $request->user()->id)->find($id);

        return $hire ? $this->ok('Hire', $this->hireDetail($hire, 'freelancer')) : $this->failed('Hire not found', 404);
    }

    /** POST /marketer/freelance/hires/{id}/accept */
    public function accept(Request $request, int $id): JsonResponse
    {
        $hire = Hire::where('freelancer_id', $request->user()->id)->find($id);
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
        $hire = Hire::where('freelancer_id', $request->user()->id)->find($id);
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
        return $this->cancel($request, Hire::where('freelancer_id', $request->user()->id)->find($id), 'freelancer');
    }

    /** POST /marketer/freelance/hires/{id}/updates {body, link} */
    public function freelancerUpdate(Request $request, int $id): JsonResponse
    {
        return $this->postUpdate($request, Hire::where('freelancer_id', $request->user()->id)->find($id), 'freelancer');
    }

    /* ======================= Admin ======================= */

    /** GET /admin/freelance/freelancers?status=waiting|verified|all&search= */
    public function adminFreelancers(Request $request): JsonResponse
    {
        $q = User::with('marketerProfile')->where('user_type', 'marketer')
            ->whereHas('marketerProfile', fn ($p) => $p->where('application_status', MarketerProfile::STATUS_APPROVED)
                ->where(fn ($w) => $w->where('freelance_listed', true)->orWhereNotNull('freelance_verified_at')));
        match ((string) $request->input('status', 'all')) {
            'waiting' => $q->whereHas('marketerProfile', fn ($p) => $p->where('freelance_listed', true)->whereNull('freelance_verified_at')),
            'verified' => $q->whereHas('marketerProfile', fn ($p) => $p->whereNotNull('freelance_verified_at')),
            default => null,
        };
        if ($request->filled('search')) {
            $s = trim((string) $request->input('search'));
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
        }
        $rows = $q->latest('id')->paginate(max(1, min(100, (int) $request->input('per_page', 30))));
        $stats = $this->statsFor($rows->getCollection()->pluck('id')->all());
        $rows->setCollection($rows->getCollection()->map(fn (User $u) => $this->card($u, $stats[$u->id] ?? null, true) + [
            'freelance_listed' => (bool) $u->marketerProfile?->freelance_listed,
            'banned' => (int) $u->banned,
        ]));
        $waiting = MarketerProfile::where('application_status', MarketerProfile::STATUS_APPROVED)
            ->where('freelance_listed', true)->whereNull('freelance_verified_at')->count();

        return $this->ok('Freelancers', ['freelancers' => $rows, 'waiting' => $waiting]);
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
            $verified ? 'Your freelance profile is verified. Dropshippers can now find and hire you.' : 'Your freelance profile is no longer listed. Contact ResellerBrain for details.');

        return $this->ok($verified ? 'Freelancer verified' : 'Verification removed', ['verified' => $verified]);
    }

    /** GET /admin/freelance/hires?status=open|requested|active|quiet|completed|declined|cancelled|all&search= */
    public function adminHires(Request $request): JsonResponse
    {
        $q = Hire::query();
        $status = (string) $request->input('status', 'open');
        $quietBefore = now()->subDays(Hire::QUIET_DAYS);
        match ($status) {
            'open' => $q->whereIn('status', Hire::OPEN_STATUSES),
            'quiet' => $this->whereQuiet($q, $quietBefore),
            'requested', 'active', 'completed', 'declined', 'cancelled' => $q->where('status', $status),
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
            'open' => (int) (($all['requested'] ?? 0) + ($all['active'] ?? 0)),
            'quiet' => $this->whereQuiet(Hire::query(), $quietBefore)->count(),
            'avg_rating' => round((float) Hire::whereNotNull('rating')->avg('rating'), 2),
        ];
        foreach (['requested', 'active', 'completed', 'declined', 'cancelled'] as $s) {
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

    /** POST /admin/freelance/hires/{id}/updates — admin note, visible to both sides. */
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
        if ($by !== 'freelancer') {
            $this->notify($hire->freelancer_id, $actor, 'Job cancelled', $text);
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
        if ($role !== 'freelancer') {
            $this->notify($hire->freelancer_id, $userId, $title, "\"{$hire->title}\": {$snippet}");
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
            'requested', 'active', 'completed', 'declined', 'cancelled' => $q->where('status', $status),
            default => null,
        };
        $all = (clone $base)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return $this->ok('Hires', [
            'hires' => $q->paginate(max(1, min(50, (int) $request->input('per_page', 20)))),
            'counts' => [
                'all' => (int) $all->sum(),
                'open' => (int) (($all['requested'] ?? 0) + ($all['active'] ?? 0)),
                'requested' => (int) ($all['requested'] ?? 0), 'active' => (int) ($all['active'] ?? 0),
                'completed' => (int) ($all['completed'] ?? 0),
            ],
            'viewer' => $viewer,
        ]);
    }

    /** One hire with its updates; contact details only once the freelancer accepted (admins always). */
    private function hireDetail(Hire $hire, string $viewer): array
    {
        $hire->loadMissing(['dropshipper:id,name,business_name,phone,email', 'freelancer:id,name,business_name,phone,email', 'freelancer.marketerProfile']);
        $unlocked = $viewer === 'admin' || in_array($hire->status, [Hire::STATUS_ACTIVE, Hire::STATUS_COMPLETED], true);
        $d = $hire->dropshipper;
        $f = $hire->freelancer;
        $fp = $f?->marketerProfile;

        return $hire->only(['id', 'service_id', 'mode', 'skill', 'title', 'brief', 'budget_note', 'status', 'decline_reason', 'cancel_reason',
            'cancelled_by', 'accepted_at', 'completed_at', 'cancelled_at', 'last_update_at', 'rating', 'review', 'reviewed_at', 'created_at']) + [
            'is_quiet' => $hire->is_quiet,
            'dropshipper' => $d ? ['id' => $d->id, 'name' => $d->name, 'business_name' => $d->business_name]
                + ($unlocked ? ['phone' => $d->phone, 'email' => $d->email] : []) : null,
            'freelancer' => $f ? ['id' => $f->id, 'name' => $f->name, 'business_name' => $f->business_name, 'avatar' => $fp?->avatar,
                'verified' => $fp?->freelance_verified_at !== null]
                + ($unlocked ? ['phone' => $f->phone, 'email' => $f->email, 'whatsapp' => $fp?->whatsapp] : []) : null,
            'contact_unlocked' => $unlocked,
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

    private function card(User $u, ?array $stats, bool $full = false): array
    {
        $p = $u->marketerProfile;
        $bio = (string) ($p?->bio ?? '');

        return [
            'id' => $u->id,
            'name' => $u->name,
            'business_name' => $u->business_name,
            'avatar' => $p?->avatar,
            'agency_logo' => $p?->agency_logo,
            'headline' => $p?->headline,
            'bio' => $full ? $bio : mb_strimwidth($bio, 0, 180, '…'),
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
        return $q->where('status', Hire::STATUS_ACTIVE)->where(fn ($w) => $w->where('last_update_at', '<', $before)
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
