<?php

namespace App\Http\Controllers;

use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHirePayment as Payment;
use App\Models\SettlementInvoice as Invoice;
use App\Models\User;
use App\Models\WalletTopup;
use App\Service\NotificationService;
use App\Service\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everything ResellerBrain paid one marketer, in one list: ad jobs and commission. The marketer sees what they received and for what,
 * never the dropshipper, our markup, our profit or the charge of a recharge.
 */
class MarketerPayoutController extends Controller
{
    /** GET /marketer/payouts */
    public function mine(Request $request): JsonResponse
    {
        return $this->ok('Payout history', $this->history($request->user()->id));
    }

    /** GET /marketer/payouts/{kind}/{id}/slip   kind: job | commission */
    public function mySlip(Request $request, string $kind, int $id): Response
    {
        $row = $this->find($kind, $id);

        return PrivateFiles::show($row && (int) $row->marketer_id === $request->user()->id && !$row->voided_at ? $row->slip : null);
    }

    /** GET /admin/marketers/{id}/money — payouts, and the recharges dropshippers made for this marketer's jobs with their charge. */
    public function forAdmin(int $id): JsonResponse
    {
        if (!User::where('user_type', 'marketer')->whereKey($id)->exists()) {
            return $this->fail('Marketer not found', 404);
        }
        $jobs = Hire::with('dropshipper:id,name,business_name')->where('freelancer_id', $id)->get(['id', 'title', 'dropshipper_id'])->keyBy('id');
        $deposits = WalletTopup::whereIn('hire_id', $jobs->keys())->latest('id')->limit(200)->get();
        $ok = $deposits->where('status', 'approved');

        return $this->ok('Marketer money', $this->history($id, true) + [
            'pay_to' => app(MarketerPaymentAccountController::class)->accountsOf($id),
            'deposits' => $deposits->map(fn (WalletTopup $t) => $t->only(['id', 'hire_id', 'amount', 'charge', 'charge_rule', 'payment_method', 'trx_id', 'status', 'collected_outside', 'created_at', 'approved_at'])
                + ['title' => $jobs[$t->hire_id]->title, 'dropshipper' => $jobs[$t->hire_id]->dropshipper?->business_name ?: $jobs[$t->hire_id]->dropshipper?->name])->values(),
            'deposit_total' => round($ok->sum('amount'), 2), 'charge_total' => round($ok->sum('charge'), 2),
        ]);
    }

    /** GET /admin/marketers/payouts/{kind}/{id}/slip */
    public function adminSlip(string $kind, int $id): Response
    {
        return PrivateFiles::show($this->find($kind, $id)?->slip);
    }

    /** POST /admin/marketers/payouts/{kind}/{id}/slip (multipart: slip) — the bank slip, also some days after the payment. */
    public function saveSlip(Request $request, string $kind, int $id): JsonResponse
    {
        $row = $this->find($kind, $id);
        if (!$row || $row->voided_at || ($kind === 'commission' && $row->status !== Invoice::STATUS_PAID)) {
            return $this->fail('Payment not found', 404);
        }
        try {
            $request->validate(['slip' => ['required', ...PrivateFiles::RULES]], ['slip.required' => 'Choose the slip.', 'slip.max' => 'The file must be 5 MB or smaller.',
                'slip.mimes' => 'Use a JPG, PNG, WEBP or PDF file.', 'slip.uploaded' => 'The file is too large for our server. Choose a smaller one.']);
        } catch (ValidationException $e) {
            return $this->fail(collect($e->errors())->flatten()->first(), 422, $e->errors());
        }
        $old = $row->slip;
        $row->forceFill(['slip' => PrivateFiles::store($request->file('slip'), 'payout-slips')])->save();
        PrivateFiles::delete($old);
        app(NotificationService::class)->createNotificationSafely(['title' => 'Payment slip added', 'subtitle' => 'You can see the slip in your payout history.', 'send_to' => $row->marketer_id,
            'created_by' => ($request->attributes->get('api_user') ?? $request->user())?->id, 'link' => '/marketer-panel/earnings', 'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance']);

        return $this->ok('Slip saved', ['has_slip' => true]);
    }

    private function find(string $kind, int $id): Payment|Invoice|null
    {
        return $kind === 'job' ? Payment::find($id) : Invoice::where('type', Invoice::TYPE_MARKETER_COMMISSION)->find($id);
    }

    /** Newest first. status: paid | returned (the marketer gave money back) | removed (a wrong entry; admins only) */
    private function history(int $marketerId, bool $admin = false): array
    {
        $payments = Payment::where('marketer_id', $marketerId)->when(!$admin, fn ($q) => $q->whereNull('voided_at'))->get();
        $jobs = Hire::whereIn('id', $payments->pluck('hire_id'))->get()->keyBy('id');
        $rows = new Collection();
        foreach ($payments as $p) {
            $rows->push(['kind' => 'job', 'id' => $p->id, 'date' => $p->paid_at, 'amount' => $p->amount, 'status' => $p->voided_at ? 'removed' : ($p->direction === Payment::BACK ? 'returned' : 'paid'),
                'hire_id' => $p->hire_id, 'title' => $jobs->get($p->hire_id)?->title, 'product_name' => $jobs->get($p->hire_id)?->details['product_name'] ?? null,
                'method' => $p->method, 'trx_id' => $p->trx_id, 'has_slip' => $p->slip !== null]);
        }
        foreach (Invoice::where('type', Invoice::TYPE_MARKETER_COMMISSION)->where('marketer_id', $marketerId)->where('status', Invoice::STATUS_PAID)->get() as $i) {
            $rows->push(['kind' => 'commission', 'id' => $i->id, 'date' => $i->paid_at, 'amount' => (float) $i->total_amount_owed, 'status' => 'paid', 'hire_id' => null,
                'title' => $i->invoice_number, 'product_name' => null, 'method' => $i->payment_method, 'trx_id' => $i->trx_id, 'has_slip' => $i->slip !== null]);
        }
        $sum = fn (string $status) => round($rows->where('status', $status)->sum('amount'), 2);

        return ['payouts' => $rows->sortByDesc(fn ($r) => $r['date']?->timestamp)->values(), 'received' => round($sum('paid') - $sum('returned'), 2)];
    }

    private function fail(string $message, int $status, ?array $errors = null): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $status);
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
