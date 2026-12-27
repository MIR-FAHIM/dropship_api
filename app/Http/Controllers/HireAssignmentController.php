<?php

namespace App\Http\Controllers;

use App\Models\FreelanceHire as Hire;
use App\Models\User;
use App\Service\ExpertPricing;
use App\Service\HireForm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hire Experts, between the request and the work: the admin corrects the form and gives the job to an expert.
 *  - The expert the dropshipper asked for keeps the price of the day of the request.
 *  - Another expert with another price: the dropshipper must agree first, only then does that expert see the job.
 */
class HireAssignmentController extends FreelanceController
{
    /* ======================= Dropshipper ======================= */

    /** GET /dropshipper/freelance/products?search= — products to choose from in the hire form. */
    public function products(Request $request): JsonResponse
    {
        return $this->asDropshipper($request) ?? $this->adminProducts($request);
    }

    /** POST /dropshipper/freelance/hires/{id}/price {agree} — the answer to another expert's price. */
    public function answerPrice(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        if (!$request->has('agree')) {
            return $this->failed('Say yes or no to the price.', 422);
        }
        $yes = $request->boolean('agree');
        $me = $request->user();
        $result = DB::transaction(function () use ($id, $me, $yes) {
            $hire = Hire::where('dropshipper_id', $me->id)->lockForUpdate()->find($id);
            if (!$hire || !$this->needsPriceAnswer($hire)) {
                return null;
            }
            if (!$yes) {
                $hire->update(['assign_status' => Hire::ASSIGN_PRICE_REFUSED, 'offer' => null]);
                $this->log($hire, $me->id, 'price_refused');

                return 'refused';
            }
            $offer = $hire->offer;
            if (!$this->listedFreelancers()->whereKey($offer['freelancer_id'])->exists()) {
                $hire->update(['assign_status' => null, 'offer' => null]);
                $this->log($hire, $me->id, 'unassigned');

                return 'gone';
            }
            $this->log($hire, $me->id, 'price_agreed');
            $this->giveTo($hire, $offer['freelancer_id'], $offer['title'], $offer['quote'], $me->id);

            return 'agreed';
        });
        if (!$result) {
            return $this->failed('There is no price to answer now.', 422);
        }
        $hire = Hire::find($id);
        $who = $me->business_name ?: $me->name;
        $this->notifyAdmins($me->id, match ($result) { 'agreed' => 'Dropshipper agreed to the price', 'gone' => 'Expert is no longer available', default => 'Dropshipper refused the price' },
            "{$who}: \"{$hire->title}\"");
        if ($result === 'agreed') {
            $this->tellExpertAboutJob($hire, $me->id);
        }
        if ($result === 'gone') {
            return $this->failed('This expert is no longer available. ResellerBrain will find someone else.', 422);
        }

        return $this->ok($yes ? 'You agreed to the price' : 'ResellerBrain will find another expert', $this->hireDetail($hire, 'dropshipper'));
    }

    /* ======================= Admin ======================= */

    /** GET /admin/freelance/products?search= */
    public function adminProducts(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search'));
        $rows = HireForm::liveProducts()->with('primaryImage')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%")))
            ->withExists(['videos as active_video' => fn ($v) => $v->where('status', 'active')])
            ->latest('id')->limit(20)->get();

        return $this->ok('Products', ['products' => $rows->map(fn ($p) => [
            'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'image' => $p->primaryImage?->url,
            'has_video' => $p->active_video || trim((string) $p->video_link) !== '',
        ])]);
    }

    /** GET /admin/freelance/hires/{id}/experts — who can do this job, the one the dropshipper asked for first. */
    public function candidates(int $id): JsonResponse
    {
        $hire = Hire::find($id);
        if (!$hire || !$hire->isViaAdmin()) {
            return $this->failed('Hire not found', 404);
        }
        $people = $this->listedFreelancers()->latest('id')->limit(300)->get()->filter(fn (User $u) => $u->id === $hire->askedExpertId()
            || ($hire->skill === 'ad_marketer' ? ExpertPricing::isSet($u->marketerProfile) && $u->marketerProfile->display_name
                : in_array($hire->skill, $u->marketerProfile->skills ?? [], true)));
        $stats = $this->statsFor($people->pluck('id')->all());
        $usd = HireForm::totalUsd($hire->details);

        return $this->ok('Experts', ['experts' => $people->map(function (User $u) use ($hire, $stats, $usd) {
            $p = $u->marketerProfile;
            $quote = $this->quoteFor($hire, $u);

            return [
                'id' => $u->id, 'name' => $u->business_name ?: $u->name, 'display_name' => $p->display_name, 'level' => $p->level,
                'asked' => $u->id === $hire->askedExpertId(),
                'has_job' => $hire->isWithExpert() && $u->id === (int) $hire->freelancer_id,
                'quote' => $quote,
                'estimate' => ExpertPricing::estimate(ExpertPricing::forDropshipper($quote), $usd),
                'expert_estimate' => ExpertPricing::estimate(ExpertPricing::forExpert($quote), $usd),
                'needs_agreement' => $this->priceDiffers($hire, $quote),
                'problem' => $this->problem($hire, $u, $quote),
                'stats' => $stats[$u->id] ?? $this->emptyStats(),
            ];
        })->sortByDesc('asked')->values()]);
    }

    /** POST /admin/freelance/hires/{id}/assign {expert_id | null} — null takes the job back. */
    public function assign(Request $request, int $id): JsonResponse
    {
        $adminId = $this->adminId($request);
        $expertId = $request->input('expert_id');
        $expert = $expertId ? $this->listedFreelancers()->find((int) $expertId) : null;
        if ($expertId && !$expert) {
            return $this->failed('Choose a verified, active expert.', 422, ['expert_id' => ['Choose an expert from the list.']]);
        }
        $before = null;
        $error = DB::transaction(function () use ($id, $expert, $adminId, &$before) {
            $hire = Hire::lockForUpdate()->find($id);
            if (!$hire || !$hire->isViaAdmin()) {
                return 'Hire not found';
            }
            if (!in_array($hire->status, Hire::OPEN_STATUSES, true)) {
                return 'This request is closed.';
            }
            $before = clone $hire;
            if (!$expert) {
                if ($hire->assign_status !== null) {
                    $this->takeBack($hire);
                    $hire->update(['assign_status' => null, 'assign_note' => null, 'offer' => null]);
                    $this->log($hire, $adminId, 'unassigned');
                }

                return null;
            }
            if ($hire->isWithExpert() && (int) $hire->freelancer_id === $expert->id) {
                return 'This expert already has the job.';
            }
            $quote = $this->quoteFor($hire, $expert);
            if ($problem = $this->problem($hire, $expert, $quote)) {
                return $problem;
            }
            $title = $hire->skill === 'ad_marketer' && $hire->service_id === null ? 'Ad expert: ' . $expert->marketerProfile->display_name : $hire->title;
            $name = $expert->business_name ?: $expert->name;
            if ($this->priceDiffers($hire, $quote)) {
                $this->takeBack($hire);
                $hire->update(['assign_status' => Hire::ASSIGN_PRICE, 'assign_note' => null,
                    'offer' => ['freelancer_id' => $expert->id, 'title' => $title, 'quote' => $quote]]);
                $this->log($hire, $adminId, 'price_sent', ['expert' => $name]);
            } else {
                $this->giveTo($hire, $expert->id, $title, $quote, $adminId);
            }

            return null;
        });
        if ($error) {
            return $this->failed($error, $error === 'Hire not found' ? 404 : 422);
        }

        $hire = Hire::find($id);
        // Whoever had the job is told that it is gone.
        if ($before->isWithExpert() && !($hire->isWithExpert() && $hire->freelancer_id === $before->freelancer_id)) {
            $this->notify($before->freelancer_id, $adminId, 'Job taken back', "ResellerBrain took back \"{$before->title}\".");
        }
        if ($hire->assign_status === Hire::ASSIGN_PRICE) {
            $this->notify($hire->dropshipper_id, $adminId, 'Another expert, another price', "Please look at the new price for \"{$hire->title}\" and answer yes or no.");
        } elseif ($hire->assign_status === Hire::ASSIGN_OFFERED) {
            $this->tellExpertAboutJob($hire, $adminId);
        }

        return $this->ok(match ($hire->assign_status) {
            Hire::ASSIGN_PRICE => 'The dropshipper must agree to the new price first', Hire::ASSIGN_OFFERED => 'Job sent to the expert', default => 'Job taken back',
        }, $this->hireDetail($hire, 'admin'));
    }

    /** PUT /admin/freelance/hires/{id}/form {brief, budget_note, preferred_time, details} — correct the request; the history keeps old and new. */
    public function saveForm(Request $request, int $id): JsonResponse
    {
        $hire = Hire::with('freelancer.marketerProfile')->find($id);
        if (!$hire || !$hire->isViaAdmin()) {
            return $this->failed('Hire not found', 404);
        }
        if (!in_array($hire->status, Hire::OPEN_STATUSES, true)) {
            return $this->failed('This request is closed.', 422);
        }
        try {
            $data = $request->validate([
                'brief' => ['required', 'string', 'min:5', 'max:3000'],
                'budget_note' => ['nullable', 'string', 'max:160'],
                'preferred_time' => ['nullable', 'string', 'max:120'],
            ]);
            $new = ['brief' => trim($data['brief']), 'budget_note' => trim((string) ($data['budget_note'] ?? '')) ?: null,
                'preferred_time' => trim((string) ($data['preferred_time'] ?? '')) ?: null];
            $old = $hire->only(array_keys($new));
            $details = $hire->details ? HireForm::validate((array) $request->input('details', []), $hire->freelancer->marketerProfile, $hire->dropshipper_id, $hire->details) : null;
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $changes = HireForm::diff($old, $new) + ($details ? HireForm::diff($hire->details, $details) : []);
        if ($changes) {
            DB::transaction(function () use ($hire, $new, $details, $changes, $request) {
                $hire->update($new + ['details' => $details]);
                $this->log($hire, $this->adminId($request), 'edited', $changes);
            });
            $this->notify($hire->dropshipper_id, $this->adminId($request), 'Your request was updated', "ResellerBrain corrected \"{$hire->title}\". "
                . ($this->money()->waitsForDropshipper($hire->fresh()) ? 'The total is waiting for your yes.' : 'Please have a look.'));
            $this->notifyExpert($hire, $this->adminId($request), 'Job details changed', "The details of \"{$hire->title}\" changed. Please have a look.");
        }

        return $this->ok('Saved', $this->hireDetail($hire->fresh(), 'admin'));
    }

    /* ======================= shared ======================= */

    /** The expert already on the request keeps its price; for anyone else, the price of today. */
    private function quoteFor(Hire $hire, User $expert): ?array
    {
        if ($hire->skill !== 'ad_marketer') {
            return null;
        }

        return $hire->quote && $expert->id === (int) $hire->freelancer_id ? $hire->quote : ExpertPricing::full($expert->marketerProfile);
    }

    private function priceDiffers(Hire $hire, ?array $quote): bool
    {
        return $quote !== null && $quote !== $hire->quote
            && ExpertPricing::forDropshipper($quote) != ExpertPricing::forDropshipper($hire->quote);
    }

    /** Why this expert can not get the job, or null. */
    private function problem(Hire $hire, User $expert, ?array $quote): ?string
    {
        if (!$hire->details) {
            return null;
        }
        $p = $expert->marketerProfile;
        if ($quote === null || !$p->display_name) {
            return 'This expert has not finished the ad expert profile.';
        }
        if (!in_array($hire->details['platform'], $p->platforms ?? [], true)) {
            return 'This expert does not work on ' . ucfirst($hire->details['platform']) . '.';
        }
        if ($hire->details['daily_budget_usd'] < (float) $p->min_daily_budget_usd) {
            return 'The lowest daily budget for this expert is $' . (float) $p->min_daily_budget_usd . '. Change the budget first.';
        }

        return null;
    }

    private function giveTo(Hire $hire, int $expertId, string $title, ?array $quote, ?int $by): void
    {
        $asked = $hire->askedExpertId();
        $this->takeBack($hire);
        $hire->update([
            'freelancer_id' => $expertId, 'requested_expert_id' => $expertId === $asked ? null : $asked, 'title' => $title, 'quote' => $quote,
            'assign_status' => Hire::ASSIGN_OFFERED, 'assign_note' => null, 'offer' => null,
            'status' => $hire->status === Hire::STATUS_REQUESTED ? Hire::STATUS_CONTACTED : $hire->status,
        ]);
        $expert = User::find($expertId);
        $this->log($hire, $by, 'assigned', ['expert' => $expert?->business_name ?: $expert?->name]);
    }

    /** Work can not be "in progress" while nobody has accepted it. */
    private function takeBack(Hire $hire): void
    {
        if ($hire->isWithExpert()) {
            $hire->fill(['accepted_at' => null, 'last_update_at' => null, 'status' => $hire->status === Hire::STATUS_ACTIVE ? Hire::STATUS_CONTACTED : $hire->status]);
        }
    }

    private function tellExpertAboutJob(Hire $hire, ?int $from): void
    {
        $this->notifyExpert($hire, $from, 'New job from ResellerBrain', "\"{$hire->title}\" — open Freelance to accept or decline it.");
    }
}
