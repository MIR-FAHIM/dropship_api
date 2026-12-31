<?php

namespace App\Service;

use App\Models\CarrybeeInvoiceLine;
use App\Models\FreelanceHirePayment;
use App\Models\MarketerCommission;
use App\Models\Order;
use App\Models\OrderSettlement;
use App\Models\PayoutFlag;
use App\Models\ResellerTransaction;
use App\Models\ReturnChargeReceipt;
use App\Models\SettlementInvoice;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WalletTopup;
use App\Models\WithdrawRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin cashflow report: every taka that came into or went out of ResellerBrain's own
 * accounts (bKash / bank / CarryBee payouts), and who the money in hand belongs to.
 *
 * Cash IN (money lands in the platform's account):
 *  - CarryBee payouts for parcels sent from the platform's CarryBee account
 *    (CarryBee's paid invoice lines: collected − delivery fee − COD fee, return charges included).
 *    Paid orders whose invoice isn't synced yet are estimated from the order breakdown.
 *  - Vendor payments: vendors with their own CarryBee account pay the admin through vendor invoices.
 *  - Dropshipper deposits (130/70 advance) paid by bKash/Nagad and verified by the admin.
 *  - Wallet top-ups approved by the admin, and the payment method charge paid on top of them.
 *  - Return charges dropshippers gave by bKash/Nagad/bank/cash (from the wallet is not cash).
 *
 * Cash OUT (money leaves the platform's account):
 *  - Vendor payouts (product price for parcels sent from the platform account).
 *  - Dropshipper payouts: withdraw requests, payout invoices, direct profit payments, admin wallet payouts
 *    (all of them are withdraw_requests with status "transferred").
 *  - Marketer commission payouts.
 *  - Ad jobs (Hire Experts): what marketers get for ad cost and work; money a marketer gives back comes in.
 *
 * Not cash: wallet credits (profit, refunds, adjustments) only move money between "admin" and
 * "dropshipper wallet" inside the same account, so they show up in the position, not the cash book.
 *
 * The position (as of now) splits the calculated cash into money that belongs to others
 * (wallets, deposits, unpaid vendors/dropshippers/marketers) and the platform's own money.
 * Amounts that are owed to the platform but not received yet (CarryBee, vendors) are shown
 * separately; they are not cash until they arrive.
 */
class CashflowReportService
{
    public const TZ = 'Asia/Dhaka';
    private const MAX_ENTRIES = 500;

    public const CATEGORIES = [
        'carrybee_payout' => ['in', 'CarryBee payouts', 'COD money CarryBee sent for parcels from the platform CarryBee account, after its delivery and COD fees'],
        'vendor_payment' => ['in', 'Vendor payments', 'Vendors with their own CarryBee account giving the admin its share (vendor invoices)'],
        'deposit_received' => ['in', 'Dropshipper deposits', 'Reliability deposits (advance) paid by bKash/Nagad and verified by the admin'],
        'wallet_topup' => ['in', 'Wallet top-ups', 'Dropshippers adding money to their wallet'],
        'topup_charge' => ['in', 'Recharge charges', 'The payment method charge (bKash, Nagad, bank) that dropshippers paid on top of a wallet top-up. It is ResellerBrain\'s own money, not in any wallet'],
        'return_charge' => ['in', 'Return charges from dropshippers', 'CarryBee return charges that dropshippers gave by bKash, Nagad, bank or cash'],
        'vendor_payout' => ['out', 'Vendor payouts', 'Product price paid to vendors for parcels sent from the platform CarryBee account'],
        'dropshipper_withdraw' => ['out', 'Withdraw requests paid', 'Dropshippers withdrawing their wallet balance'],
        'dropshipper_profit_payout' => ['out', 'Profit paid directly', 'Order profit sent straight to the dropshipper (payout invoice or direct payment)'],
        'dropshipper_admin_payout' => ['out', 'Wallet payouts by admin', 'Wallet balance paid out by the admin by hand'],
        'marketer_payout' => ['out', 'Marketer commission paid', 'Partner/marketer commission payouts'],
        'hire_payment' => ['out', 'Marketers paid for ad jobs', 'Ad cost at their own dollar rate, given to marketers for Hire Experts jobs, minus what they gave back'],
    ];

    public function __construct(
        private readonly AdminMoneyBoardService $moneyBoard,
        private readonly OrderAccountingService $accounting,
    ) {
    }

    public function build(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $today = Carbon::now(self::TZ)->startOfDay();
        $from = $dateFrom ? Carbon::parse($dateFrom, self::TZ)->startOfDay() : $today->copy()->startOfMonth();
        $to = $dateTo ? Carbon::parse($dateTo, self::TZ)->startOfDay() : $today->copy();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366);
        }
        $fromKey = $from->toDateString();
        $toKey = $to->toDateString();

        $events = $this->cashEvents();
        $board = $this->moneyBoard->cached();

        // ---- Opening, period and closing ----
        $opening = 0.0;
        $closingAllTime = 0.0;
        $period = [];
        foreach ($events as $e) {
            $signed = $e['direction'] === 'in' ? $e['amount'] : -$e['amount'];
            $closingAllTime += $signed;
            if ($e['day'] < $fromKey) {
                $opening += $signed;
            } elseif ($e['day'] <= $toKey) {
                $period[] = $e;
            }
        }

        $byCategory = [];
        foreach (self::CATEGORIES as $key => [$direction, $label, $hint]) {
            $byCategory[$key] = ['key' => $key, 'direction' => $direction, 'label' => $label, 'hint' => $hint, 'amount' => 0.0, 'count' => 0, 'estimated_amount' => 0.0];
        }
        $daily = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $daily[$d->toDateString()] = ['date' => $d->toDateString(), 'cash_in' => 0.0, 'cash_out' => 0.0];
        }
        foreach ($period as $e) {
            // A category's total runs in its own direction (a return-only CarryBee invoice lowers "CarryBee payouts").
            $byCategory[$e['category']]['amount'] += $e['direction'] === $byCategory[$e['category']]['direction'] ? $e['amount'] : -$e['amount'];
            $byCategory[$e['category']]['count']++;
            if ($e['estimated']) {
                $byCategory[$e['category']]['estimated_amount'] += $e['amount'];
            }
            $daily[$e['day']][$e['direction'] === 'in' ? 'cash_in' : 'cash_out'] += $e['amount'];
        }

        $cashIn = array_sum(array_map(fn ($c) => $c['direction'] === 'in' ? $c['amount'] : 0, $byCategory));
        $cashOut = array_sum(array_map(fn ($c) => $c['direction'] === 'out' ? $c['amount'] : 0, $byCategory));
        $closing = $opening + $cashIn - $cashOut;

        $running = $opening;
        $dailyRows = [];
        foreach ($daily as $row) {
            $running += $row['cash_in'] - $row['cash_out'];
            $dailyRows[] = [
                'date' => $row['date'],
                'cash_in' => round($row['cash_in'], 2),
                'cash_out' => round($row['cash_out'], 2),
                'net' => round($row['cash_in'] - $row['cash_out'], 2),
                'balance' => round($running, 2),
            ];
        }

        // ---- Cash book: period entries, newest first, with the balance after each one ----
        usort($period, fn ($a, $b) => [$a['at'], $a['sort']] <=> [$b['at'], $b['sort']]);
        $running = $opening;
        foreach ($period as &$e) {
            $running += $e['direction'] === 'in' ? $e['amount'] : -$e['amount'];
            $e['balance_after'] = round($running, 2);
        }
        unset($e);
        $entries = array_map(fn ($e) => [
            'date' => $e['at'],
            'direction' => $e['direction'],
            'category' => $e['category'],
            'label' => self::CATEGORIES[$e['category']][1],
            'party' => $e['party'],
            'party_type' => $e['party_type'],
            'party_id' => $e['party_id'],
            'reference' => $e['reference'],
            'method' => $e['method'],
            'detail' => $e['detail'],
            'order_id' => $e['order_id'],
            'amount' => round($e['amount'], 2),
            'balance_after' => $e['balance_after'],
            'estimated' => $e['estimated'],
        ], array_slice(array_reverse($period), 0, self::MAX_ENTRIES));

        // ---- Income (accrual) in the period, from the money board's per-order figures ----
        $incomeOrders = 0;
        $incomeAmount = 0.0;
        foreach (($board['completed']['income_by_day'] ?? []) as $day => $row) {
            if ($day >= $fromKey && $day <= $toKey) {
                $incomeOrders += $row['orders'];
                $incomeAmount += $row['income'];
            }
        }
        $marketerPaid = $byCategory['marketer_payout']['amount'];

        $position = $this->position($closingAllTime, $board);

        return [
            'generated_at' => now()->toIso8601String(),
            'period' => ['from' => $fromKey, 'to' => $toKey, 'timezone' => self::TZ, 'days' => count($dailyRows)],
            'summary' => [
                'opening_balance' => round($opening, 2),
                'cash_in' => round($cashIn, 2),
                'cash_out' => round($cashOut, 2),
                'net_change' => round($cashIn - $cashOut, 2),
                'closing_balance' => round($closing, 2),
                'entries' => count($period),
            ],
            'cash_in' => array_values(array_map([$this, 'roundCategory'], array_filter($byCategory, fn ($c) => $c['direction'] === 'in'))),
            'cash_out' => array_values(array_map([$this, 'roundCategory'], array_filter($byCategory, fn ($c) => $c['direction'] === 'out'))),
            'income' => [
                'completed_orders' => $incomeOrders,
                'admin_income' => round($incomeAmount, 2),
                'marketer_commission_paid' => round($marketerPaid, 2),
                'net_income' => round($incomeAmount - $marketerPaid, 2),
                'all_time_admin_income' => round((float) ($board['completed']['admin_income'] ?? 0), 2),
                'expected_on_open_orders' => round((float) ($board['settling']['admin_income'] ?? 0) + (float) ($board['waiting_carrybee']['admin_income'] ?? 0), 2),
                'note' => 'Admin income = CarryBee cash − CarryBee fees − vendor price − dropshipper profit, counted on the day an order is fully settled (vendor and dropshipper both paid). It is profit, not cash: the cash arrives when CarryBee or the vendor pays.',
            ],
            'position' => $position,
            'daily' => $dailyRows,
            'entries' => $entries,
            'entries_total' => count($period),
            'entries_limit' => self::MAX_ENTRIES,
            'checks' => $this->checks($board, $position, $byCategory),
        ];
    }

    /** Every cash movement in or out of the platform's accounts, all time. */
    private function cashEvents(): array
    {
        $events = [];
        $users = [];
        $vendors = [];
        $sort = 0;

        $push = function (string $category, $at, float $amount, array $extra = []) use (&$events, &$sort) {
            if ($amount == 0.0 || !$at) {
                return;
            }
            $direction = self::CATEGORIES[$category][0];
            if ($amount < 0) {
                $amount = -$amount;
                if (in_array($category, ['vendor_payment', 'vendor_payout'], true)) {
                    // A vendor invoice where the admin pays the vendor (or the other way round).
                    $category = $category === 'vendor_payment' ? 'vendor_payout' : 'vendor_payment';
                    $direction = self::CATEGORIES[$category][0];
                } elseif ($category === 'carrybee_payout') {
                    // A CarryBee invoice of only return charges: CarryBee takes money from the platform.
                    $direction = 'out';
                } elseif ($category === 'hire_payment') {
                    $direction = 'in'; // the marketer gave money back
                } else {
                    return; // other kinds are never negative; skip bad data instead of guessing
                }
            }
            $time = Carbon::parse($at)->timezone(self::TZ);
            $events[] = $extra + [
                'category' => $category,
                'direction' => $direction,
                'amount' => round($amount, 2),
                'at' => $time->format('Y-m-d H:i'),
                'day' => $time->toDateString(),
                'sort' => $sort++,
                'party' => null,
                'party_type' => null,
                'party_id' => null,
                'reference' => null,
                'method' => null,
                'detail' => null,
                'order_id' => null,
                'estimated' => false,
            ];
        };

        // 1. CarryBee payouts into the platform's CarryBee account: one entry per paid CarryBee invoice.
        $lines = CarrybeeInvoiceLine::whereNull('vendor_id')
            ->whereIn(DB::raw('LOWER(receivable_status)'), ['paid', 'received'])
            ->get(['invoice_id', 'invoiced_date', 'order_id', 'line_type', 'collected', 'total_fee', 'created_at']);
        foreach ($lines->groupBy('invoice_id') as $invoiceId => $group) {
            $net = (float) $group->sum(fn ($l) => (float) $l->collected - (float) $l->total_fee);
            $first = $group->first();
            $returns = $group->where('line_type', CarrybeeInvoiceLine::TYPE_RETURN)->count();
            $push('carrybee_payout', $first->invoiced_date ?: $first->created_at, $net, [
                'party' => 'CarryBee',
                'party_type' => 'courier',
                'reference' => (string) $invoiceId,
                'detail' => $group->count() . ' parcel(s)' . ($returns ? ", {$returns} return(s)" : '')
                    . ' · collected ৳' . number_format((float) $group->sum('collected'), 2)
                    . ' − fees ৳' . number_format((float) $group->sum('total_fee'), 2),
            ]);
        }

        // CarryBee paid these platform-account orders but its invoice isn't synced yet: estimate from the order.
        $syncedOrderIds = $lines->pluck('order_id')->filter()->unique()->all();
        $unsynced = Order::with(['settlements', 'deliveryInformation', 'items.shop', 'items.product.vendor'])
            ->whereNotNull('carrybee_paid_at')
            ->where(fn ($q) => $q->whereNull('courier_account_owner')->orWhere('courier_account_owner', '!=', 'vendor'))
            ->when($syncedOrderIds, fn ($q) => $q->whereNotIn('id', $syncedOrderIds))
            ->get();
        foreach ($unsynced as $order) {
            $b = $this->accounting->calculateOrderStakeBreakdown($order);
            if (!empty($b['has_own_delivery_account'])) {
                continue;
            }
            $net = (float) $b['courier']['collectable_amount'] - (float) $b['courier']['total_courier_fee'];
            $push('carrybee_payout', $order->carrybee_paid_at, $net, [
                'party' => 'CarryBee',
                'party_type' => 'courier',
                'reference' => $order->carrybee_invoice_id ?: null,
                'order_id' => $order->id,
                'detail' => "Order {$order->order_number} · estimated (CarryBee invoice not synced yet)",
                'estimated' => true,
            ]);
        }

        // 2. Vendor payments (own-account vendors pay the admin through vendor invoices).
        $vendorInvoices = SettlementInvoice::where('type', SettlementInvoice::TYPE_VENDOR_SETTLEMENT)
            ->whereIn('status', [SettlementInvoice::STATUS_PAID, SettlementInvoice::STATUS_APPROVED])
            ->get();
        $vendors += Vendor::whereIn('id', $vendorInvoices->pluck('vendor_id')->filter()->unique())->pluck('shop_name', 'id')->all();
        $invoiceSettled = [];
        foreach ($vendorInvoices as $inv) {
            $invoiceSettled[$inv->invoice_number] = true;
            foreach ((array) $inv->order_ids as $oid) {
                $invoiceSettled[$inv->invoice_number . '-' . $oid] = true;
            }
            $amount = $inv->paid_amount !== null && (float) $inv->paid_amount != 0.0 ? (float) $inv->paid_amount : (float) $inv->total_amount_owed;
            // An invoice for a vendor without its own CarryBee account is the admin paying the
            // vendor's product price (its "amount owed" is 0 there), so it is cash out.
            $breakdown = collect((array) $inv->orders_breakdown);
            if ($breakdown->isNotEmpty() && $breakdown->every(fn ($b) => empty($b['has_own_delivery_account']))) {
                $amount = -(float) $breakdown->sum(fn ($b) => (float) ($b['supplier']['vendor_price'] ?? 0));
            }
            $push('vendor_payment', $inv->paid_at ?: $inv->approved_at ?: $inv->settled_at ?: $inv->created_at, $amount, [
                'party' => $vendors[$inv->vendor_id] ?? ('Vendor #' . $inv->vendor_id),
                'party_type' => 'vendor',
                'party_id' => $inv->vendor_id,
                'reference' => $inv->invoice_number,
                'method' => $inv->payment_method,
                'detail' => $inv->orders_count . ' order(s)' . ($inv->trx_id ? " · trx {$inv->trx_id}" : '')
                    . ($inv->status === SettlementInvoice::STATUS_PAID ? ' · waiting for admin approval' : ''),
            ]);
        }

        // 3. Deposits paid by bKash/Nagad and verified by the admin.
        $deposits = Order::where('advance_status', 'approved')
            ->where('advance_amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('advance_payment_method')->orWhere('advance_payment_method', '!=', 'wallet'))
            ->get(['id', 'order_number', 'user_id', 'advance_amount', 'advance_payment_method', 'advance_trx_id', 'advance_verified_at', 'updated_at']);
        // 4. Wallet top-ups.
        $topups = WalletTopup::where('status', 'approved')->get();
        // 5. Dropshipper payouts (every kind is a transferred withdraw request).
        $withdraws = WithdrawRequest::where('status', 'transferred')->get();
        // 6. Marketer payouts.
        $marketerPayouts = SettlementInvoice::where('type', SettlementInvoice::TYPE_MARKETER_COMMISSION)
            ->where('status', SettlementInvoice::STATUS_PAID)->get();
        // Marketers of ad jobs.
        $hirePayments = FreelanceHirePayment::whereNull('voided_at')->get();
        // Return charges received from dropshippers.
        $returnCharges = ReturnChargeReceipt::where('status', ReturnChargeReceipt::STATUS_RECEIVED)->where('payment_method', '!=', 'wallet')->get();

        $userIds = $deposits->pluck('user_id')->merge($topups->pluck('user_id'))->merge($withdraws->pluck('user_id'))
            ->merge($marketerPayouts->pluck('marketer_id'))->merge($hirePayments->pluck('marketer_id'))->merge($returnCharges->pluck('dropshipper_id'))->filter()->unique();
        $users = User::whereIn('id', $userIds)->pluck('name', 'id')->all();
        $userName = fn ($id) => $users[$id] ?? ('User #' . $id);

        foreach ($deposits as $o) {
            $push('deposit_received', $o->advance_verified_at ?: $o->updated_at, (float) $o->advance_amount, [
                'party' => $userName($o->user_id),
                'party_type' => 'dropshipper',
                'party_id' => $o->user_id,
                'reference' => $o->advance_trx_id,
                'method' => $o->advance_payment_method,
                'order_id' => $o->id,
                'detail' => "Deposit for order {$o->order_number}",
            ]);
        }
        foreach ($topups as $t) {
            $push('wallet_topup', $t->approved_at ?: $t->updated_at, (float) $t->amount, [
                'party' => $userName($t->user_id),
                'party_type' => 'dropshipper',
                'party_id' => $t->user_id,
                'reference' => $t->trx_id,
                'method' => $t->payment_method,
                'detail' => "Wallet top-up #{$t->id}" . ($t->collected_outside ? ' · paid outside the website' : '') . ($t->hire_id ? " · ad job #{$t->hire_id}" : ''),
            ]);
        }
        foreach ($topups->where('charge', '>', 0) as $t) {
            $push('topup_charge', $t->approved_at ?: $t->updated_at, (float) $t->charge, [
                'party' => $userName($t->user_id),
                'party_type' => 'dropshipper',
                'party_id' => $t->user_id,
                'reference' => $t->trx_id,
                'method' => $t->payment_method,
                'detail' => "Charge ({$t->charge_rule}) of wallet top-up #{$t->id}",
            ]);
        }
        foreach ($returnCharges as $r) {
            $push('return_charge', $r->received_at, (float) $r->amount, [
                'party' => $userName($r->dropshipper_id),
                'party_type' => 'dropshipper',
                'party_id' => $r->dropshipper_id,
                'reference' => $r->trx_id,
                'method' => $r->payment_method,
                'detail' => 'Return charge for ' . count((array) $r->orders) . ' order(s)',
            ]);
        }
        foreach ($withdraws as $w) {
            $category = match ($w->type) {
                'direct_disbursement' => 'dropshipper_profit_payout',
                'admin_wallet_payout' => 'dropshipper_admin_payout',
                default => 'dropshipper_withdraw',
            };
            $push($category, $w->transferred_at ?: $w->updated_at, (float) $w->amount, [
                'party' => $userName($w->user_id),
                'party_type' => 'dropshipper',
                'party_id' => $w->user_id,
                'reference' => $w->bank_reference,
                'method' => $w->payment_method,
                'detail' => trim("Withdraw #{$w->id}" . ($w->note ? ' · ' . mb_strimwidth($w->note, 0, 90, '…') : '')),
            ]);
        }
        foreach ($marketerPayouts as $inv) {
            $push('marketer_payout', $inv->paid_at ?: $inv->updated_at, (float) $inv->total_amount_owed, [
                'party' => $userName($inv->marketer_id),
                'party_type' => 'marketer',
                'party_id' => $inv->marketer_id,
                'reference' => $inv->invoice_number,
                'method' => $inv->payment_method,
                'detail' => $inv->orders_count . ' commission(s)' . ($inv->trx_id ? " · trx {$inv->trx_id}" : ''),
            ]);
        }

        foreach ($hirePayments as $p) {
            $push('hire_payment', $p->paid_at ?: $p->created_at, $p->signed(), [
                'party' => $userName($p->marketer_id),
                'party_type' => 'marketer',
                'party_id' => $p->marketer_id,
                'reference' => $p->trx_id,
                'method' => $p->method,
                'detail' => "Ad job #{$p->hire_id}" . ($p->direction === FreelanceHirePayment::BACK ? ' · given back by the marketer' : ''),
            ]);
        }

        // 7. Vendor payouts for parcels sent from the platform account.
        $vendorPayouts = OrderSettlement::with('order:id,order_number')
            ->where('settlement_type', OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE)
            ->where('direction', OrderSettlement::DIRECTION_PLATFORM_OWES_PAYEE)
            ->where('status', OrderSettlement::STATUS_SETTLED)
            ->get();
        $vendors += Vendor::whereIn('id', $vendorPayouts->pluck('vendor_id')->filter()->unique()->diff(array_keys($vendors)))->pluck('shop_name', 'id')->all();
        foreach ($vendorPayouts as $s) {
            // Settled through a vendor invoice: the invoice entry above already counts that money.
            if ((float) $s->settleable_amount <= 0 || isset($invoiceSettled[(string) $s->settled_trx_id])) {
                continue;
            }
            $push('vendor_payout', $s->settled_at ?: $s->updated_at, (float) $s->settleable_amount, [
                'party' => $vendors[$s->vendor_id] ?? ('Vendor #' . $s->vendor_id),
                'party_type' => 'vendor',
                'party_id' => $s->vendor_id,
                'reference' => $s->settled_trx_id,
                'order_id' => $s->order_id,
                'detail' => 'Product price for order ' . ($s->order?->order_number ?: "#{$s->order_id}"),
            ]);
        }

        return $events;
    }

    /** Who the calculated cash belongs to, and what is still coming in or going out. */
    private function position(float $cash, array $board): array
    {
        // Dropshipper wallets: completed credits − debits per dropshipper.
        $wallets = ResellerTransaction::where('status', 'completed')
            ->selectRaw("reseller_id, SUM(CASE WHEN trx_type = 'credit' THEN amount ELSE -amount END) AS balance")
            ->groupBy('reseller_id')
            ->pluck('balance', 'reseller_id')
            ->map(fn ($v) => round((float) $v, 2));
        $walletPositive = (float) $wallets->filter(fn ($v) => $v > 0)->sum();
        $walletNegative = (float) -$wallets->filter(fn ($v) => $v < 0)->sum();

        // Deposits paid from the wallet: they left the wallet but the platform still holds them until
        // the order ends (then they are credited back as advance_refund).
        $refundedOrders = ResellerTransaction::where('type', 'advance_refund')->pluck('order_id')->filter()->all();
        $walletDeposits = (float) ResellerTransaction::where('type', 'order_advance')
            ->where('trx_type', 'debit')->where('status', 'completed')
            ->when($refundedOrders, fn ($q) => $q->whereNotIn('order_id', $refundedOrders))
            ->sum('amount');

        $hires = app(HireMoney::class)->position();
        $marketersOwed = (float) MarketerCommission::where('status', MarketerCommission::STATUS_EARNED)->sum('amount');

        $owes = $board['owes'] ?? [];
        $sum = fn (string $key) => (float) collect($owes[$key] ?? [])->sum('amount');

        $belongsToOthers = [
            ['key' => 'dropshipper_wallets', 'label' => 'Dropshipper wallet balances', 'amount' => round($walletPositive, 2),
                'hint' => 'Money dropshippers can withdraw: credited profit, top-ups, bKash deposits and refunds, minus what they spent or withdrew.'],
            ['key' => 'deposits_from_wallet', 'label' => 'Deposits held (paid from wallet)', 'amount' => round($walletDeposits, 2),
                'hint' => 'Deposits paid from the wallet for orders that have not ended yet. They go back to the wallet when the order finishes.'],
            ['key' => 'dropshipper_profit_due', 'label' => 'Dropshipper profit not paid yet', 'amount' => round($sum('admin_owes_dropshippers'), 2),
                'hint' => 'Profit on orders CarryBee has paid, not yet credited to the wallet or paid out.', 'parties' => $owes['admin_owes_dropshippers'] ?? []],
            ['key' => 'vendors_due', 'label' => 'Vendors to be paid', 'amount' => round($sum('admin_owes_vendors'), 2),
                'hint' => 'Product price (and credits) the admin will give vendors.', 'parties' => $owes['admin_owes_vendors'] ?? []],
            ['key' => 'marketers_due', 'label' => 'Marketer commission not paid', 'amount' => round($marketersOwed, 2),
                'hint' => 'Commission earned by marketers that is not paid yet.'],
            ['key' => 'hire_marketers_due', 'label' => 'Marketers of ad jobs to be paid', 'amount' => $hires['due'],
                'hint' => 'Ad cost of finished ad jobs, at the marketers\' own dollar rate, that they have not received yet.'],
        ];
        $othersTotal = array_sum(array_column($belongsToOthers, 'amount'));
        $platformOwn = $cash - $othersTotal;

        $comingIn = [
            ['key' => 'with_carrybee', 'label' => 'With CarryBee (delivered, not paid yet)', 'amount' => round((float) ($board['waiting_carrybee']['platform_account'] ?? 0), 2),
                'hint' => 'Expected CarryBee payout for delivered parcels from the platform account (' . (int) ($board['waiting_carrybee']['orders'] ?? 0) . ' orders in total wait for CarryBee).'],
            ['key' => 'vendors_will_give', 'label' => 'Vendors will give to admin', 'amount' => round($sum('vendors_owe_admin'), 2),
                'hint' => 'Vendors with their own CarryBee account collected the COD money; the admin\'s share is still with them.', 'parties' => $owes['vendors_owe_admin'] ?? []],
            ['key' => 'dropshippers_will_give', 'label' => 'Dropshippers will give to admin', 'amount' => round($sum('dropshippers_owe_admin') + $walletNegative, 2),
                'hint' => 'Return penalties dropshippers carry, plus wallets that went below zero.', 'parties' => $owes['dropshippers_owe_admin'] ?? []],
            ['key' => 'hire_paid_ahead', 'label' => 'Paid to marketers ahead for running ad jobs', 'amount' => $hires['ahead'],
                'hint' => 'Comes from the dropshippers\' locked balances when the jobs end.'],
            ['key' => 'hire_marketers_will_give', 'label' => 'Marketers will give back (ad jobs)', 'amount' => $hires['back'],
                'hint' => 'Marketers who received more than their finished ad jobs cost.'],
        ];
        $comingInTotal = array_sum(array_column($comingIn, 'amount'));

        $pendingWithdraws = WithdrawRequest::whereIn('status', ['pending', 'approved'])->get(['amount']);
        $unpaidPayouts = SettlementInvoice::whereIn('type', [SettlementInvoice::TYPE_DROPSHIPPER_PAYOUT, SettlementInvoice::TYPE_MARKETER_COMMISSION])
            ->where('status', SettlementInvoice::STATUS_PENDING)->get(['type', 'total_amount_owed']);
        $goingOutSoon = [
            ['key' => 'withdraw_requests', 'label' => 'Withdraw requests waiting', 'count' => $pendingWithdraws->count(), 'amount' => round((float) $pendingWithdraws->sum('amount'), 2),
                'hint' => 'Already inside the wallet balances above; this is how much is asked for right now.'],
            ['key' => 'dropshipper_payout_invoices', 'label' => 'Unpaid dropshipper payout invoices',
                'count' => $unpaidPayouts->where('type', SettlementInvoice::TYPE_DROPSHIPPER_PAYOUT)->count(),
                'amount' => round((float) $unpaidPayouts->where('type', SettlementInvoice::TYPE_DROPSHIPPER_PAYOUT)->sum('total_amount_owed'), 2),
                'hint' => 'Part of "Dropshipper profit not paid yet".'],
            ['key' => 'marketer_payout_invoices', 'label' => 'Unpaid marketer payouts',
                'count' => $unpaidPayouts->where('type', SettlementInvoice::TYPE_MARKETER_COMMISSION)->count(),
                'amount' => round((float) $unpaidPayouts->where('type', SettlementInvoice::TYPE_MARKETER_COMMISSION)->sum('total_amount_owed'), 2),
                'hint' => 'Part of "Marketer commission not paid".'],
        ];

        return [
            'cash_balance' => round($cash, 2),
            'belongs_to_others' => $belongsToOthers,
            'belongs_to_others_total' => round($othersTotal, 2),
            'platform_own' => round($platformOwn, 2),
            'coming_in' => $comingIn,
            'coming_in_total' => round($comingInTotal, 2),
            'platform_after_all_settled' => round($platformOwn + $comingInTotal, 2),
            'going_out_soon' => $goingOutSoon,
            'vendor_accounts_waiting' => round((float) ($board['waiting_carrybee']['vendor_accounts'] ?? 0), 2),
            'note' => 'Cash balance is calculated from the records since the system started. Compare it with your real bKash, Nagad and bank balances: a gap means money that was moved outside the system (owner investment, expenses, or payments not recorded here).',
        ];
    }

    private function checks(array $board, array $position, array $byCategory): array
    {
        $alerts = $board['alerts'] ?? [];
        $checks = [];
        $add = function (string $level, string $message, ?string $link = null) use (&$checks) {
            $checks[] = ['level' => $level, 'message' => $message, 'link' => $link];
        };

        if ($byCategory['carrybee_payout']['estimated_amount'] > 0) {
            $add('warning', 'CarryBee payouts of ৳' . number_format($byCategory['carrybee_payout']['estimated_amount'], 2)
                . ' in this period are estimated because CarryBee\'s invoice is not synced yet. Run the CarryBee reconcile to get the exact amount.', '/admin-panel/delivery/carrybee-reconcile');
        }
        if ($position['cash_balance'] < 0) {
            $add('danger', 'More cash went out than came in according to the records. Some incoming money is missing from the system (for example owner investment or CarryBee payouts before the invoice sync started).');
        }
        if ($position['platform_own'] < 0) {
            $add('danger', 'The money that belongs to dropshippers, vendors and marketers (৳' . number_format($position['belongs_to_others_total'], 2)
                . ') is more than the calculated cash. Collect from CarryBee and vendors before paying everyone out.');
        }
        if (($alerts['open_flags'] ?? 0) > 0) {
            $add('warning', "{$alerts['open_flags']} payout flag(s) are open: overpaid ৳" . number_format((float) ($alerts['overpaid_open'] ?? 0), 2)
                . ', underpaid ৳' . number_format((float) ($alerts['underpaid_open'] ?? 0), 2) . '.', '/admin-panel/delivery/carrybee-reconcile');
        }
        if (($alerts['penalties_undecided'] ?? 0) > 0) {
            $add('warning', "{$alerts['penalties_undecided']} return charge(s) of ৳" . number_format((float) $alerts['penalties_undecided_amount'], 2) . ' have no payer chosen yet.');
        }
        $pendingDeposits = Order::whereIn('advance_status', ['pending', 'submitted'])->where('advance_amount', '>', 0);
        if (($n = (clone $pendingDeposits)->count()) > 0) {
            $add('info', "{$n} deposit payment(s) of ৳" . number_format((float) $pendingDeposits->sum('advance_amount'), 2) . ' are waiting for verification. They are not counted as cash until approved.');
        }
        $pendingTopups = WalletTopup::where('status', 'pending');
        if (($n = (clone $pendingTopups)->count()) > 0) {
            $add('info', "{$n} wallet top-up(s) of ৳" . number_format((float) $pendingTopups->sum('amount'), 2) . ' are waiting for approval.');
        }
        $awaitingApproval = SettlementInvoice::where('type', SettlementInvoice::TYPE_VENDOR_SETTLEMENT)->where('status', SettlementInvoice::STATUS_PAID)->count();
        if ($awaitingApproval > 0) {
            $add('info', "{$awaitingApproval} vendor invoice payment(s) were sent by vendors and wait for your approval. They are counted as cash in; check the money arrived.");
        }
        if (($alerts['absorbed_by_platform'] ?? 0) > 0) {
            $add('info', 'The platform absorbed ৳' . number_format((float) $alerts['absorbed_by_platform'], 2) . ' on orders where the dropshipper profit went below zero.');
        }

        return $checks;
    }

    private function roundCategory(array $c): array
    {
        $c['amount'] = round($c['amount'], 2);
        $c['estimated_amount'] = round($c['estimated_amount'], 2);

        return $c;
    }
}
