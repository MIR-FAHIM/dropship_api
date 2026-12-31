<?php

namespace App\Service;

use App\Http\Controllers\MarketerPaymentAccountController;
use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHirePayment as Payment;
use App\Models\FreelanceHireSpend as Spend;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Models\WalletTopup;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money of an ad job (a hire with the full form and a price). User's rules, 2026-12-27:
 *  1. The marketer accepted → the dropshipper sees the total and agrees → ad budget and service charge are locked in the wallet.
 *  2. Ads run on the marketer's card. The marketer adds the spend with a screenshot; only approved spend counts.
 *  3. ResellerBrain pays the marketer before or after the work, in parts if needed.
 *  4. Completed: approved ad cost + service charge leave the wallet. Stopped midway: only the approved ad cost, no service charge.
 * A dropshipper may pay outside the website: an admin records it, and it goes into the wallet as an approved recharge (WalletTopup::collected_outside).
 * Never more than the dropshipper agreed to. Locked money is still in the wallet, but not available (OrderAccountingService).
 * Lock order everywhere: the hire row, then the user row.
 */
class HireMoney
{
    public function __construct(private readonly OrderAccountingService $accounting)
    {
    }

    public static function billable(Hire $hire): bool
    {
        return $hire->isViaAdmin() && $hire->quote && $hire->details;
    }

    /** The total the dropshipper has to agree to now: {usd, dollar_rate, ads, fee, total}. */
    public function need(Hire $hire): ?array
    {
        if (!self::billable($hire)) {
            return null;
        }
        $price = ExpertPricing::forDropshipper($hire->quote);
        $usd = HireForm::totalUsd($hire->details);
        $spends = $this->spends($hire)->where('status', '!=', Spend::REJECTED);
        // Spend of an earlier marketer, or from before the rate was changed, keeps its own rate.
        $before = $spends->filter(fn (Spend $s) => (int) $s->user_id !== (int) $hire->freelancer_id || abs($s->dollar_rate - $price['dollar_rate']) >= 0.001);
        $left = max(0, $usd - $before->sum('usd'));
        $ads = $before->sum('charge') + ceil(round($left * $price['dollar_rate'], 2));
        $ads = round(max($ads, $spends->sum('charge')), 2);
        $fee = round(ExpertPricing::estimate($price, $usd)['fee'], 2);

        return ['usd' => $usd, 'dollar_rate' => (float) $price['dollar_rate'], 'ads' => $ads, 'fee' => $fee, 'total' => round($ads + $fee, 2)];
    }

    /** The money for exactly today's price and budget is locked. */
    public function agreed(Hire $hire): bool
    {
        $need = $hire->money_status === Hire::MONEY_LOCKED ? $this->need($hire) : null;

        return $need && abs($need['ads'] - $hire->locked_ads) < 0.01 && abs($need['fee'] - $hire->locked_fee) < 0.01;
    }

    /** The dropshipper has a total to agree to. */
    public function waitsForDropshipper(Hire $hire): bool
    {
        return self::billable($hire) && in_array($hire->status, Hire::OPEN_STATUSES, true) && $hire->assign_status === Hire::ASSIGN_ACCEPTED
            && $hire->money_status !== Hire::MONEY_SETTLED && !$hire->stop_requested_at && !$this->agreed($hire);
    }

    /** The dropshipper agrees to the total they saw. */
    public function lock(int $hireId, int $dropshipperId, float $seenTotal): Hire
    {
        return DB::transaction(function () use ($hireId, $dropshipperId, $seenTotal) {
            $hire = Hire::where('dropshipper_id', $dropshipperId)->lockForUpdate()->find($hireId);
            if (!$hire || !$this->waitsForDropshipper($hire)) {
                $this->stop('There is no total to agree to now.');
            }
            $need = $this->need($hire);
            if (abs($need['total'] - $seenTotal) >= 0.01) {
                $this->stop('The total has changed. Look at the new total and try again.');
            }
            User::lockForUpdate()->findOrFail($dropshipperId);
            $free = $this->accounting->calculateUserBalances($dropshipperId)['available_balance'] + $hire->lockedTotal();
            if ($need['total'] > $free + 0.001) {
                $this->stop('Your available balance is ৳' . number_format($free, 2) . '. Recharge ৳' . number_format($need['total'] - $free, 2) . ' more first.');
            }
            $hire->update(['money_status' => Hire::MONEY_LOCKED, 'locked_ads' => $need['ads'], 'locked_fee' => $need['fee'],
                'money' => ['usd' => $need['usd'], 'dollar_rate' => $need['dollar_rate'], 'agreed_at' => now()->toIso8601String()]]);
            $this->log($hire, $dropshipperId, 'money_locked', ['ads' => $need['ads'], 'fee' => $need['fee']]);

            return $hire;
        });
    }

    /**
     * Money the dropshipper gave ResellerBrain outside the website, for this job. It only fills the wallet: the dropshipper still agrees to the total.
     *
     * @param array{amount: mixed, method: string, trx_id?: ?string, note?: ?string, paid_on?: ?string} $data
     */
    public function addOutsidePayment(int $hireId, array $data, int $adminId): WalletTopup
    {
        return DB::transaction(function () use ($hireId, $data, $adminId) {
            $hire = Hire::lockForUpdate()->find($hireId);
            if (!$hire || !self::billable($hire) || !in_array($hire->status, Hire::OPEN_STATUSES, true) || $hire->money_status === Hire::MONEY_SETTLED) {
                $this->stop('A payment can be recorded only for an open job that has a price.');
            }
            User::lockForUpdate()->findOrFail($hire->dropshipper_id);
            $amount = round((float) $data['amount'], 2);
            $trx = trim((string) ($data['trx_id'] ?? '')) ?: null;
            if ($trx && ($used = $this->accounting->paymentTrxAlreadyUsed($trx))) {
                $this->stop("This transaction number was already used for {$used}.", 'trx_id');
            }
            if (!$trx && WalletTopup::where('hire_id', $hire->id)->where('amount', $amount)->where('status', 'approved')->where('created_at', '>', now()->subMinutes(2))->exists()) {
                $this->stop('The same payment was recorded a moment ago. Wait two minutes if there really were two.');
            }
            $topup = WalletTopup::create(['user_id' => $hire->dropshipper_id, 'hire_id' => $hire->id, 'amount' => $amount, 'payment_method' => $data['method'],
                'collected_outside' => true, 'trx_id' => $trx, 'status' => 'pending']);
            if (!$trx) {
                $topup->update(['trx_id' => "CASH-{$topup->id}"]);
            }
            $topup = $this->accounting->approveWalletTopup($topup, $adminId, $data['note'] ?? null);
            $day = $data['paid_on'] ?? null;
            if ($day && $day !== now('Asia/Dhaka')->toDateString()) { // the cash book counts it on the day the money came
                $topup->update(['approved_at' => Carbon::parse("{$day} 12:00", 'Asia/Dhaka')->utc()]);
            }
            $this->log($hire, $adminId, 'outside_payment', ['amount' => $amount, 'method' => $data['method']]);

            return $topup;
        });
    }

    /** A wrong entry: the money leaves the wallet again, when it is not locked or used. */
    public function removeOutsidePayment(int $hireId, int $topupId, int $adminId): WalletTopup
    {
        return DB::transaction(function () use ($hireId, $topupId, $adminId) {
            $hire = Hire::lockForUpdate()->find($hireId);
            $topup = $hire ? WalletTopup::where('hire_id', $hire->id)->where('collected_outside', true)->where('status', 'approved')->find($topupId) : null;
            if (!$topup) {
                $this->stop('Payment not found.');
            }
            User::lockForUpdate()->findOrFail($topup->user_id);
            $free = $this->accounting->calculateUserBalances((int) $topup->user_id)['available_balance'];
            if ($topup->amount > $free + 0.001) {
                $this->stop('This money is already locked or used. Only ৳' . number_format(max(0, $free), 2) . ' is free in the wallet.');
            }
            $topup = $this->accounting->rejectWalletTopup($topup, $adminId, 'Wrong entry');
            $this->log($hire, $adminId, 'outside_payment_void', ['amount' => $topup->amount, 'method' => $topup->payment_method]);

            return $topup;
        });
    }

    /** The marketer may add ad spend: money is locked at this marketer's rate. */
    public function canSpend(Hire $hire): bool
    {
        return $hire->money_status === Hire::MONEY_LOCKED && $hire->assign_status === Hire::ASSIGN_ACCEPTED
            && in_array($hire->status, Hire::OPEN_STATUSES, true) && abs($hire->money['dollar_rate'] - $hire->quote['dollar_rate']) < 0.001;
    }

    /** Dollars left in the agreed ad budget, after everything that is not rejected. */
    public function leftUsd(Hire $hire): float
    {
        $left = $hire->locked_ads - $this->spends($hire)->where('status', '!=', Spend::REJECTED)->sum('charge');
        $usd = floor(round(max(0, $left) / $hire->quote['dollar_rate'] * 100, 4)) / 100;

        return min($usd, max(0, round($hire->money['usd'] - $this->spends($hire)->where('status', '!=', Spend::REJECTED)->sum('usd'), 2)));
    }

    /** @param callable(): string $storeImage called only when the spend is accepted */
    public function addSpend(int $hireId, int $marketerId, array $data, callable $storeImage): Spend
    {
        return DB::transaction(function () use ($hireId, $marketerId, $data, $storeImage) {
            $hire = Hire::where('freelancer_id', $marketerId)->lockForUpdate()->find($hireId);
            if (!$hire || !self::billable($hire) || !$this->canSpend($hire)) {
                $this->stop('Ad spend can be added only after the budget is locked and while the job is open.');
            }
            $usd = round((float) $data['usd'], 2);
            $left = $this->leftUsd($hire);
            if ($usd > $left + 0.001) {
                $this->stop("Only \${$left} is left in the agreed ad budget. Tell ResellerBrain if the ads need more.", 'usd');
            }

            return Spend::create(['hire_id' => $hire->id, 'user_id' => $marketerId, 'usd' => $usd,
                'dollar_rate' => $hire->quote['dollar_rate'], 'base_rate' => $hire->quote['base_dollar_rate'],
                'charge' => round($usd * $hire->quote['dollar_rate'], 2), 'cost' => round($usd * $hire->quote['base_dollar_rate'], 2),
                'spent_on' => $data['spent_on'], 'note' => $data['note'] ?? null, 'image' => $storeImage(), 'status' => Spend::PENDING]);
        });
    }

    public function reviewSpend(int $hireId, int $spendId, bool $ok, ?string $reason, ?int $adminId): Spend
    {
        return DB::transaction(function () use ($hireId, $spendId, $ok, $reason, $adminId) {
            $hire = Hire::lockForUpdate()->find($hireId);
            $spend = $hire ? Spend::where('hire_id', $hire->id)->find($spendId) : null;
            if (!$spend) {
                $this->stop('Ad spend not found.');
            }
            if ($hire->money_status !== Hire::MONEY_LOCKED) {
                $this->stop('The money of this job is already settled.');
            }
            if ($ok && $spend->status === Spend::REJECTED) { // its place in the budget may be used by now
                $others = $this->spends($hire)->where('status', '!=', Spend::REJECTED)->sum('charge');
                if ($others + $spend->charge > $hire->locked_ads + 0.001) {
                    $this->stop('This is more than the ad budget the dropshipper agreed to.');
                }
            }
            $spend->update(['status' => $ok ? Spend::APPROVED : Spend::REJECTED, 'reject_reason' => $ok ? null : $reason, 'reviewed_by' => $adminId, 'reviewed_at' => now()]);
            $this->log($hire, $adminId, $ok ? 'spend_approved' : 'spend_rejected', ['usd' => $spend->usd, 'reason' => $ok ? null : $reason]);

            return $spend;
        });
    }

    /**
     * End of the job. Call inside a transaction with the hire row locked, before its status changes.
     * Returns {charged, unlocked}, or null when no money was locked.
     */
    public function settle(Hire $hire, bool $completed, ?int $by): ?array
    {
        if ($hire->money_status !== Hire::MONEY_LOCKED) {
            return null;
        }
        $spends = $this->spends($hire);
        if ($spends->contains('status', Spend::PENDING)) {
            $this->stop('Check the waiting ad spend first.');
        }
        $ads = round(min($spends->where('status', Spend::APPROVED)->sum('charge'), $hire->locked_ads), 2);
        if ($completed && $ads <= 0) {
            $this->stop('There is no approved ad spend. Ask the marketer to add it, or stop the job instead.');
        }
        // A lower charge set after the lock counts at once, a higher one only after the dropshipper's yes.
        $feeNow = $hire->quote && $hire->money ? (float) ExpertPricing::estimate(ExpertPricing::forDropshipper($hire->quote), $hire->money['usd'])['fee'] : $hire->locked_fee;
        if ($completed && $feeNow > $hire->locked_fee + 0.009) {
            $this->stop('The dropshipper has not agreed to the new service charge yet.');
        }
        $fee = $completed ? round(min($feeNow, $hire->locked_fee), 2) : 0.0;
        $locked = $hire->lockedTotal();
        User::lockForUpdate()->findOrFail($hire->dropshipper_id);
        foreach (['hire_ads' => [$ads, 'Ad cost'], 'hire_fee' => [$fee, 'Service charge']] as $type => [$amount, $label]) {
            if ($amount > 0) {
                ResellerTransaction::create(['reseller_id' => $hire->dropshipper_id, 'ref_id' => $hire->id, 'type' => $type, 'trx_type' => 'debit', 'source' => 'wallet',
                    'trx_id' => strtoupper(str_replace('_', '-', $type)) . "-{$hire->id}", 'amount' => $amount, 'status' => 'completed', 'note' => "{$label} of ad job #{$hire->id}: {$hire->title}"]);
            }
        }
        $charged = round($ads + $fee, 2);
        $hire->update(['money_status' => $charged > 0 ? Hire::MONEY_SETTLED : null, 'charged_ads' => $ads, 'charged_fee' => $fee,
            'locked_ads' => $charged > 0 ? $hire->locked_ads : 0, 'locked_fee' => $charged > 0 ? $hire->locked_fee : 0,
            'money' => $charged > 0 ? $hire->money : null, 'settled_at' => $charged > 0 ? now() : null]);
        $this->log($hire, $by, 'money_settled', ['ads' => $ads, 'fee' => $fee, 'unlocked' => round($locked - $charged, 2)]);

        return ['charged' => $charged, 'unlocked' => round($locked - $charged, 2)];
    }

    /* ---------- the marketer's side ---------- */

    /**
     * What ResellerBrain and each marketer of this job give each other:
     * earned = approved ad cost (+ own service charge when completed), expected = the whole job when all goes well,
     * can_pay = the most that can be paid now, due > 0: ResellerBrain will give, < 0: the marketer will give back.
     */
    public function accounts(Hire $hire): Collection
    {
        if (!self::billable($hire)) {
            return collect();
        }
        $spends = $this->spends($hire);
        $payments = $this->payments($hire)->whereNull('voided_at');
        $current = $hire->assign_status === Hire::ASSIGN_ACCEPTED ? (int) $hire->freelancer_id : null;
        $locked = $hire->money_status === Hire::MONEY_LOCKED;
        $price = ExpertPricing::forExpert($hire->quote);
        $baseFee = $hire->money ? (float) ExpertPricing::estimate($price, $hire->money['usd'])['fee'] : 0.0;

        return collect([$current])->merge($spends->pluck('user_id'))->merge($payments->pluck('marketer_id'))->filter()->map(fn ($id) => (int) $id)->unique()->values()
            ->map(function (int $id) use ($hire, $spends, $payments, $current, $locked, $price, $baseFee) {
                $approved = $spends->where('user_id', $id)->where('status', Spend::APPROVED);
                $cost = round($approved->sum('cost'), 2);
                $fee = $id === $current && $hire->charged_fee > 0 ? $baseFee : 0.0;
                $earned = round($cost + $fee, 2);
                $expected = $earned;
                if ($id === $current && $locked) {
                    $others = $spends->where('user_id', '!=', $id)->where('status', '!=', Spend::REJECTED)->sum('usd');
                    $expected = round(max($cost, max(0, $hire->money['usd'] - $others) * $price['dollar_rate']) + $baseFee, 2);
                }
                $paid = round($payments->where('marketer_id', $id)->sum(fn (Payment $p) => $p->signed()), 2);

                return ['marketer_id' => $id, 'cost' => $cost, 'fee' => $fee, 'earned' => $earned, 'expected' => $expected, 'paid' => $paid,
                    'due' => round($earned - $paid, 2), 'can_pay' => max(0, round($expected - $paid, 2)), 'open' => $locked];
            });
    }

    public function addPayment(int $hireId, array $data, ?int $adminId): Payment
    {
        return DB::transaction(function () use ($hireId, $data, $adminId) {
            $hire = Hire::lockForUpdate()->find($hireId);
            $account = $hire ? $this->accounts($hire)->firstWhere('marketer_id', (int) $data['marketer_id']) : null;
            if (!$account) {
                $this->stop('This marketer has no work or payment in this job.', 'marketer_id');
            }
            $back = $data['direction'] === Payment::BACK;
            if (!$back && !$hire->money_status) {
                $this->stop('Pay the marketer after the dropshipper agreed to the total.');
            }
            $most = $back ? max(0, $account['paid']) : $account['can_pay'];
            $amount = round((float) $data['amount'], 2);
            if ($amount > $most + 0.001) {
                $this->stop(($back ? 'The marketer has only received ৳' : 'The most you can pay now is ৳') . number_format($most, 2) . '.', 'amount');
            }
            $trx = trim((string) ($data['trx_id'] ?? '')) ?: null;
            if ($trx && Payment::where('method', $data['method'])->where('trx_id', $trx)->whereNull('voided_at')->exists()) {
                $this->stop('This transaction number is already recorded.', 'trx_id');
            }
            $payment = Payment::create(['hire_id' => $hire->id, 'marketer_id' => $account['marketer_id'], 'direction' => $data['direction'], 'amount' => $amount,
                'method' => $data['method'], 'trx_id' => $trx, 'note' => trim((string) ($data['note'] ?? '')) ?: null, 'paid_at' => $data['paid_at'] ?? now(), 'created_by' => $adminId]);
            $this->log($hire, $adminId, $back ? 'payment_back' : 'payment', ['amount' => $amount, 'method' => $data['method']]);

            return $payment;
        });
    }

    public function voidPayment(int $hireId, int $paymentId, ?int $adminId): Payment
    {
        return DB::transaction(function () use ($hireId, $paymentId, $adminId) {
            $hire = Hire::lockForUpdate()->find($hireId);
            $payment = $hire ? Payment::where('hire_id', $hire->id)->whereNull('voided_at')->find($paymentId) : null;
            if (!$payment) {
                $this->stop('Payment not found.');
            }
            $payment->update(['voided_at' => now(), 'voided_by' => $adminId]);
            $this->log($hire, $adminId, 'payment_void', ['amount' => $payment->amount, 'method' => $payment->method]);

            return $payment;
        });
    }

    /* ---------- what each viewer sees ---------- */

    /** Final amounts only: no marketer rate, name, screenshot or markup. */
    public function forDropshipper(Hire $hire): ?array
    {
        if (!self::billable($hire)) {
            return null;
        }
        $waits = $this->waitsForDropshipper($hire);
        $need = $waits ? $this->need($hire) : null;
        $locked = $hire->money_status === Hire::MONEY_LOCKED;
        $free = $waits ? round($this->accounting->calculateUserBalances((int) $hire->dropshipper_id)['available_balance'] + ($locked ? $hire->lockedTotal() : 0), 2) : null;
        $approved = $this->spends($hire)->where('status', Spend::APPROVED);

        return ['status' => $hire->money_status, 'to_agree' => $need, 'available' => $free, 'short_by' => $need ? max(0, round($need['total'] - $free, 2)) : null,
            'locked_ads' => $hire->locked_ads, 'locked_fee' => $hire->locked_fee,
            'spent_usd' => round($approved->sum('usd'), 2), 'spent' => round($approved->sum('charge'), 2),
            'charged_ads' => $hire->charged_ads, 'charged_fee' => $hire->charged_fee,
            'unlocked' => $hire->money_status === Hire::MONEY_SETTLED ? round($hire->lockedTotal() - $hire->charged_ads - $hire->charged_fee, 2) : 0,
            'stop_requested_at' => $hire->stop_requested_at];
    }

    /** The marketer's own spend and payments, at their own rate. */
    public function forExpert(Hire $hire): ?array
    {
        if (!self::billable($hire)) {
            return null;
        }
        $id = (int) $hire->freelancer_id;
        $can = $this->canSpend($hire);

        return ['ready' => $can, 'can_add' => $can, 'left_usd' => $can ? $this->leftUsd($hire) : 0,
            'account' => ($a = $this->accounts($hire)->firstWhere('marketer_id', $id)) ? array_diff_key($a, ['can_pay' => 1]) : null,
            'stop_requested' => $hire->stop_requested_at !== null,
            'has_pay_account' => app(MarketerPaymentAccountController::class)->accountsOf($id) !== [],
            'spends' => $this->spends($hire)->where('user_id', $id)->sortByDesc('id')->map(fn (Spend $s) => $s->only(['id', 'usd', 'cost', 'image', 'note', 'status', 'reject_reason']) + ['spent_on' => $s->spent_on->toDateString()])->values(),
            'payments' => $this->payments($hire)->where('marketer_id', $id)->whereNull('voided_at')->sortByDesc('id')->map(fn (Payment $p) => $p->only(['id', 'direction', 'amount', 'method', 'trx_id', 'paid_at']) + ['has_slip' => $p->slip !== null])->values()];
    }

    /** $accountsAdmin: this admin pays the marketers, so they also see where each one wants the money. */
    public function forAdmin(Hire $hire, bool $accountsAdmin = false): ?array
    {
        if (!self::billable($hire)) {
            return null;
        }
        $accounts = $this->accounts($hire);
        $spends = $this->spends($hire);
        $payments = $this->payments($hire);
        $outside = WalletTopup::where('hire_id', $hire->id)->where('collected_outside', true)->latest('id')->get();
        $names = User::whereIn('id', $accounts->pluck('marketer_id')->merge($payments->pluck('created_by'))->merge($outside->pluck('approved_by'))->filter()->unique())->get(['id', 'name', 'business_name'])
            ->mapWithKeys(fn (User $u) => [$u->id => $u->business_name ?: $u->name]);
        $earned = $accounts->sum('earned');

        return ['waiting_dropshipper' => $this->waitsForDropshipper($hire), 'need' => $this->need($hire), 'agreed' => $this->agreed($hire), 'left_usd' => $this->canSpend($hire) ? $this->leftUsd($hire) : null]
            + $this->forDropshipper($hire) + [
                'stop_reason' => $hire->stop_reason, 'settled_at' => $hire->settled_at, 'agreed_at' => $hire->money['agreed_at'] ?? null,
                'spends' => $spends->sortByDesc('id')->map(fn (Spend $s) => $s->only(['id', 'usd', 'charge', 'cost', 'image', 'note', 'status', 'reject_reason']) + ['spent_on' => $s->spent_on->toDateString(), 'by' => $names[$s->user_id] ?? null])->values(),
                'accounts' => $accounts->map(fn ($a) => $a + ['name' => $names[$a['marketer_id']] ?? "#{$a['marketer_id']}",
                    'pay_to' => $accountsAdmin ? app(MarketerPaymentAccountController::class)->accountsOf($a['marketer_id']) : []])->values(),
                'payments' => $payments->sortByDesc('id')->map(fn (Payment $p) => $p->only(['id', 'marketer_id', 'direction', 'amount', 'method', 'trx_id', 'note', 'paid_at', 'voided_at']) + ['has_slip' => $p->slip !== null, 'to' => $names[$p->marketer_id] ?? null, 'by' => $names[$p->created_by] ?? null])->values(),
                'can_record_outside' => $accountsAdmin && in_array($hire->status, Hire::OPEN_STATUSES, true) && $hire->money_status !== Hire::MONEY_SETTLED,
                'outside_payments' => $outside->map(fn (WalletTopup $t) => $t->only(['id', 'amount', 'trx_id']) + ['method' => $t->payment_method, 'note' => $t->status === 'approved' ? $t->admin_note : null,
                    'paid_at' => $t->status === 'approved' ? $t->approved_at : $t->created_at, 'voided' => $t->status !== 'approved', 'by' => $names[$t->approved_by] ?? null])->values(),
                'income' => $hire->money_status === Hire::MONEY_SETTLED ? round($hire->charged_ads + $hire->charged_fee - $earned, 2) : null,
            ];
    }

    /** For the cashflow report: closed jobs (due either way) and money paid ahead for running jobs. */
    public function position(): array
    {
        $out = ['due' => 0.0, 'back' => 0.0, 'ahead' => 0.0];
        $ids = Payment::whereNull('voided_at')->distinct()->pluck('hire_id');
        Hire::where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('money_status', [Hire::MONEY_LOCKED, Hire::MONEY_SETTLED]))->get()->each(function (Hire $hire) use (&$out) {
            foreach ($this->accounts($hire) as $a) {
                if ($a['open']) {
                    $out['ahead'] += $a['paid']; // comes from the locked balance when the job ends
                } else {
                    $out[$a['due'] >= 0 ? 'due' : 'back'] += abs($a['due']);
                }
            }
        });

        return array_map(fn ($v) => round($v, 2), $out);
    }

    /* ---------- */

    /** Fresh from the database, except in lists, which load the rows of all jobs at once. */
    public function spends(Hire $hire): Collection
    {
        return $hire->relationLoaded('spends') ? $hire->spends : Spend::where('hire_id', $hire->id)->get();
    }

    private function payments(Hire $hire): Collection
    {
        return $hire->relationLoaded('payments') ? $hire->payments : Payment::where('hire_id', $hire->id)->get();
    }

    private function log(Hire $hire, ?int $by, string $action, array $data): void
    {
        $hire->logs()->create(['user_id' => $by, 'action' => $action, 'data' => array_filter($data, fn ($v) => $v !== null)]);
    }

    private function stop(string $message, string $field = 'money'): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
