<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ActForExpert;
use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHirePayment as Payment;
use App\Models\FreelanceHireSpend as Spend;
use App\Service\HireMoney;
use App\Service\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Hire Experts, the money of an ad job: agree and lock, ad spend with screenshots, payments to the marketer. Rules: HireMoney. */
class HireMoneyController extends FreelanceController
{
    /** POST /dropshipper/freelance/hires/{id}/money {total} — agree to the total; it is locked in the wallet. */
    public function agree(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->asDropshipper($request)) {
            return $deny;
        }
        try {
            $data = $request->validate(['total' => ['required', 'numeric', 'min:0']]);
            $hire = $this->money()->lock($id, $request->user()->id, (float) $data['total']);
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        $me = $request->user();
        $this->notifyAdmins($me->id, 'Money locked for an ad job', ($me->business_name ?: $me->name) . " agreed to ৳{$hire->lockedTotal()} for \"{$hire->title}\".", $hire);

        return $this->ok('Money locked', $this->hireDetail($hire->fresh(), 'dropshipper'));
    }

    /** POST /marketer/freelance/hires/{id}/spends (multipart: usd, spent_on, image, note) */
    public function addSpend(Request $request, int $id): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);
        if (!$hire) {
            return $this->failed('Hire not found', 404);
        }
        try {
            $data = $request->validate([
                'usd' => ['required', 'numeric', 'min:0.01', 'max:100000'],
                'spent_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:' . $hire->created_at->timezone('Asia/Dhaka')->toDateString(), 'before_or_equal:' . now('Asia/Dhaka')->toDateString()],
                'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
                'note' => ['nullable', 'string', 'max:300'],
            ], ['image.required' => 'Add a screenshot of the spend.', 'spent_on.before_or_equal' => 'The date can not be in the future.']);
            $spend = $this->money()->addSpend($id, $request->user()->id, $data, fn () => $request->file('image')->store('hire-spends', 'public'));
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        $me = $request->user();
        if (ActForExpert::admin()) { // the spend stands under the expert's name, so the history keeps who added it
            $this->log($hire, null, 'spend_added', ['usd' => $spend->usd]);
        }
        $this->notifyAdmins($me->id, 'Ad spend to check', ($me->business_name ?: $me->name) . " added \${$spend->usd} for \"{$hire->title}\".", $hire);

        return $this->ok('Ad spend added. ResellerBrain will check it.', $this->hireDetail($hire->fresh(), 'freelancer'), 201);
    }

    /** DELETE /marketer/freelance/hires/{id}/spends/{spendId} — a wrong entry, while nobody has checked it. */
    public function deleteSpend(Request $request, int $id, int $spendId): JsonResponse
    {
        $hire = $this->expertJobs($request)->find($id);
        $spend = $hire ? Spend::where('hire_id', $id)->where('user_id', $request->user()->id)->find($spendId) : null;
        // One statement with the status, so an approval at the same moment wins.
        if (!$spend || !Spend::whereKey($spend->id)->where('status', Spend::PENDING)->delete()) {
            return $this->failed('Only ad spend that is not checked yet can be deleted.', 422);
        }
        Storage::disk('public')->delete($spend->image);

        return $this->ok('Deleted', $this->hireDetail($hire, 'freelancer'));
    }

    /** PATCH /admin/freelance/hires/{id}/spends/{spendId} {approve, reason} */
    public function reviewSpend(Request $request, int $id, int $spendId): JsonResponse
    {
        $ok = $request->boolean('approve');
        $reason = mb_substr(trim((string) $request->input('reason', '')), 0, 300);
        if (!$ok && $reason === '') {
            return $this->failed('Write why, so the marketer can correct it.', 422, ['reason' => ['A reason is required.']]);
        }
        try {
            $spend = $this->money()->reviewSpend($id, $spendId, $ok, $reason ?: null, $this->adminId($request));
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        $this->notify($spend->user_id, $this->adminId($request), $ok ? 'Ad spend approved' : 'Ad spend not accepted', "\${$spend->usd} of {$spend->spent_on->toDateString()}" . ($ok ? '.' : ": {$reason}"), $this->expertLink($id));

        return $this->ok('Saved', $this->hireDetail(Hire::find($id), 'admin'));
    }

    /** POST /admin/freelance/hires/{id}/payments {marketer_id, direction: out|back, amount, method, trx_id, note, paid_at, slip: file} */
    public function addPayment(Request $request, int $id): JsonResponse
    {
        try {
            $data = $request->validate([
                'marketer_id' => ['required', 'integer'],
                'direction' => ['required', Rule::in([Payment::OUT, Payment::BACK])],
                'amount' => ['required', 'numeric', 'min:1', 'max:10000000'],
                'method' => ['required', Rule::in(Payment::METHODS)],
                'trx_id' => ['required_unless:method,cash', 'nullable', 'string', 'max:100'],
                'note' => ['nullable', 'string', 'max:300'],
                'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
                'slip' => ['nullable', ...PrivateFiles::RULES],
            ], ['trx_id.required_unless' => 'Write the transaction number.', 'slip.max' => 'The slip must be 5 MB or smaller.', 'slip.mimes' => 'The slip must be a JPG, PNG, WEBP or PDF file.',
                'slip.uploaded' => 'The slip is too large for our server. Choose a smaller file.']);
            $payment = $this->money()->addPayment($id, $data, $this->adminId($request));
            if ($request->hasFile('slip')) {
                $payment->update(['slip' => PrivateFiles::store($request->file('slip'), 'payout-slips')]);
            }
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        if ($payment->direction === Payment::OUT) {
            $this->notify($payment->marketer_id, $this->adminId($request), 'Payment sent', '৳' . number_format($payment->amount, 2) . " by {$payment->method}" . ($payment->trx_id ? " ({$payment->trx_id})" : '') . " for ad job #{$id}.", $this->expertLink($id));
        }

        return $this->ok('Payment saved', $this->hireDetail(Hire::find($id), 'admin'), 201);
    }

    /** POST /admin/freelance/hires/{id}/outside-payments {amount, method, trx_id, paid_on, note} — the dropshipper paid ResellerBrain outside the website. */
    public function addOutsidePayment(Request $request, int $id): JsonResponse
    {
        try {
            $data = $request->validate([
                'amount' => ['required', 'numeric', 'min:1', 'max:1000000'],
                'method' => ['required', Rule::in(Payment::METHODS)],
                'trx_id' => ['required_unless:method,cash', 'nullable', 'string', 'max:100'],
                'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:' . now('Asia/Dhaka')->toDateString()],
                'note' => ['nullable', 'string', 'max:300'],
            ], ['trx_id.required_unless' => 'Write the transaction number.', 'paid_on.before_or_equal' => 'The date can not be in the future.']);
            $topup = $this->money()->addOutsidePayment($id, $data, $this->adminId($request));
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        $this->notify($topup->user_id, $this->adminId($request), 'আপনার পেমেন্ট পাওয়া গেছে', '৳' . number_format($topup->amount, 2) . ' আপনার ব্যালেন্সে যোগ হয়েছে।', "/app/my-hires?open={$id}");

        return $this->ok('Payment recorded', $this->hireDetail(Hire::find($id), 'admin'), 201);
    }

    /** DELETE /admin/freelance/hires/{id}/outside-payments/{topupId} — a wrong entry. */
    public function removeOutsidePayment(Request $request, int $id, int $topupId): JsonResponse
    {
        try {
            $topup = $this->money()->removeOutsidePayment($id, $topupId, $this->adminId($request));
        } catch (ValidationException $e) {
            return $this->refused($e);
        }
        $this->notify($topup->user_id, $this->adminId($request), 'ব্যালেন্স ঠিক করা হয়েছে', '৳' . number_format($topup->amount, 2) . ' ভুল করে যোগ হয়েছিল, তাই ব্যালেন্স থেকে বাদ দেওয়া হয়েছে।', "/app/my-hires?open={$id}");

        return $this->ok('Payment removed', $this->hireDetail(Hire::find($id), 'admin'));
    }

    /** DELETE /admin/freelance/hires/{id}/payments/{paymentId} — a wrong entry: it stays in the list, crossed out. */
    public function voidPayment(Request $request, int $id, int $paymentId): JsonResponse
    {
        try {
            $this->money()->voidPayment($id, $paymentId, $this->adminId($request));
        } catch (ValidationException $e) {
            return $this->refused($e);
        }

        return $this->ok('Payment removed', $this->hireDetail(Hire::find($id), 'admin'));
    }
}
