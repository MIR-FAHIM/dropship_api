<?php

namespace App\Service;

use App\Models\OrderReturnPenalty;
use App\Models\ResellerTransaction;
use App\Models\ReturnChargeReceipt;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Return charges the admin decided a dropshipper carries (order_return_penalties.payer = dropshipper):
 * what is still to come, marking it as received, and undoing a mistake.
 *
 * bKash / Nagad / bank / cash is real money coming in: it goes in the company transactions and the
 * cashflow report. "wallet" takes the amount from the dropshipper's balance, which is not new cash.
 *
 * Wallet rows have no order_id: one row covers many orders, and (order_id, type, trx_type) is unique,
 * so receiving again after an undo would be refused. The orders are on the receipt.
 */
class ReturnChargeReceiptService
{
    private const TZ = 'Asia/Dhaka';
    private const HISTORY_LIMIT = 100;

    public function __construct(private readonly OrderAccountingService $accounting)
    {
    }

    /** Everything still to receive, per dropshipper, and the latest receipts. */
    public function overview(): array
    {
        $open = OrderReturnPenalty::with('order.user:id,name')
            ->where('payer', 'dropshipper')
            ->whereColumn('amount', '>', 'received_amount')
            ->orderBy('order_id')
            ->get()
            ->filter(fn (OrderReturnPenalty $p) => $p->order?->user_id);
        $held = $this->heldDeposits($open->pluck('order_id'));

        $dropshippers = $open->groupBy(fn ($p) => $p->order->user_id)->map(function (Collection $rows, $userId) use ($held) {
            return [
                'id' => (int) $userId,
                'name' => $rows->first()->order->user?->name ?: "Dropshipper #{$userId}",
                'wallet_available' => $this->accounting->calculateUserBalances((int) $userId)['available_balance'],
                'amount' => round($rows->sum(fn ($p) => $p->outstanding()), 2),
                'deposit_held' => round($rows->sum(fn ($p) => $held[$p->order_id] ?? 0), 2),
                'orders' => $rows->map(fn ($p) => [
                    'order_id' => $p->order_id,
                    'order_number' => $p->order->order_number,
                    'ordered_at' => $p->order->created_at?->toIso8601String(),
                    'charge' => $p->amount,
                    'received' => $p->received_amount,
                    'amount' => $p->outstanding(),
                    // Deposit paid from the wallet that the platform still holds for this returned order.
                    'deposit_held' => $held[$p->order_id] ?? 0,
                ])->values()->all(),
            ];
        })->sortByDesc('amount')->values();

        return [
            'total' => round($dropshippers->sum('amount'), 2),
            'dropshippers' => $dropshippers->all(),
            'receipts' => ReturnChargeReceipt::with(['dropshipper:id,name', 'receiver:id,name', 'undoer:id,name'])
                ->latest('id')->limit(self::HISTORY_LIMIT)->get()->map(fn ($r) => $this->present($r))->all(),
        ];
    }

    /**
     * @param array{dropshipper_id:int, order_ids:int[], amount:float, payment_method:string, trx_id?:?string, received_on?:?string, note?:?string} $data
     */
    public function receive(array $data, ?int $adminId): array
    {
        $method = $data['payment_method'];
        $trxId = trim((string) ($data['trx_id'] ?? '')) ?: null;
        if (!in_array($method, ReturnChargeReceipt::METHODS, true)) {
            throw new InvalidArgumentException('Unknown payment method.');
        }
        if ($method === 'wallet') {
            $trxId = null;
        } elseif ($method !== 'cash' && $trxId === null) {
            throw new InvalidArgumentException('Enter the transaction ID of the payment.');
        }

        $receipt = DB::transaction(function () use ($data, $method, $trxId, $adminId) {
            // Locks the wallet too, so a withdraw can't use the same balance at the same moment.
            $dropshipper = User::lockForUpdate()->find($data['dropshipper_id']);
            if (!$dropshipper) {
                throw new InvalidArgumentException('Dropshipper not found.');
            }
            if ($trxId && ReturnChargeReceipt::where('trx_id', $trxId)->where('payment_method', $method)->where('status', ReturnChargeReceipt::STATUS_RECEIVED)->exists()) {
                throw new InvalidArgumentException("Transaction {$trxId} is already recorded on another return charge payment.");
            }

            $orderIds = array_values(array_unique(array_map('intval', $data['order_ids'])));
            $penalties = OrderReturnPenalty::with('order:id,order_number,user_id')->whereIn('order_id', $orderIds)->lockForUpdate()->get()->keyBy('order_id');
            $rows = [];
            foreach ($orderIds as $orderId) {
                $penalty = $penalties->get($orderId);
                if (!$penalty || (int) $penalty->order?->user_id !== (int) $dropshipper->id) {
                    throw new InvalidArgumentException("Order #{$orderId} has no return charge of this dropshipper.");
                }
                if ($penalty->payer !== 'dropshipper') {
                    throw new InvalidArgumentException("The return charge of {$penalty->order->order_number} is not carried by the dropshipper.");
                }
                if ($penalty->outstanding() <= 0) {
                    throw new InvalidArgumentException("The return charge of {$penalty->order->order_number} was already received.");
                }
                $rows[] = ['order_id' => $orderId, 'order_number' => $penalty->order->order_number, 'amount' => $penalty->outstanding()];
            }

            $amount = round(array_sum(array_column($rows, 'amount')), 2);
            if (abs($amount - (float) $data['amount']) >= 0.01) {
                throw new InvalidArgumentException('The total is now ৳' . number_format($amount, 2) . '. Reload the page and check it again.');
            }
            if ($method === 'wallet') {
                $available = $this->accounting->calculateUserBalances((int) $dropshipper->id)['available_balance'];
                if ($amount > $available + 0.001) {
                    throw new InvalidArgumentException('Only ৳' . number_format($available, 2) . ' is available in this wallet. Select fewer orders or choose another method.');
                }
            }

            $receipt = ReturnChargeReceipt::create([
                'dropshipper_id' => $dropshipper->id,
                'amount' => $amount,
                'payment_method' => $method,
                'trx_id' => $trxId,
                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'orders' => $rows,
                'status' => ReturnChargeReceipt::STATUS_RECEIVED,
                'received_at' => $method === 'wallet' ? now() : $this->receivedAt($data['received_on'] ?? null),
                'received_by' => $adminId,
            ]);
            foreach ($rows as $row) {
                $penalty = $penalties[$row['order_id']];
                $penalty->update(['received_amount' => round($penalty->received_amount + $row['amount'], 2)]);
            }

            $orders = implode(', ', array_column($rows, 'order_number'));
            if ($method === 'wallet') {
                $this->walletRow($receipt, 'debit', 'return_charge', "Return charge for {$orders}");
            } else {
                Transaction::create([
                    'ref_id' => $receipt->id,
                    'type' => 'return_charge',
                    'amount' => $amount,
                    'trx_id' => $trxId ?: "RC-{$receipt->id}",
                    'trx_type' => 'credit',
                    'source' => $method,
                    'status' => 'completed',
                    'note' => "Return charge from dropshipper #{$dropshipper->id} for {$orders}",
                ]);
            }

            return $receipt;
        });
        $this->forgetReports();

        return $this->present($receipt->load(['dropshipper:id,name', 'receiver:id,name']));
    }

    /** Pressed by mistake: the charges are open again and the money record is reversed. */
    public function undo(int $receiptId, string $reason, ?int $adminId): array
    {
        $receipt = DB::transaction(function () use ($receiptId, $reason, $adminId) {
            $receipt = ReturnChargeReceipt::lockForUpdate()->findOrFail($receiptId);
            if ($receipt->status !== ReturnChargeReceipt::STATUS_RECEIVED) {
                throw new InvalidArgumentException('This payment was already undone.');
            }
            $rows = collect($receipt->orders)->keyBy('order_id');
            OrderReturnPenalty::whereIn('order_id', $rows->keys())->lockForUpdate()->get()
                ->each(fn ($p) => $p->update(['received_amount' => max(0, round($p->received_amount - (float) $rows[$p->order_id]['amount'], 2))]));

            if ($receipt->payment_method === 'wallet') {
                $this->walletRow($receipt, 'credit', 'return_charge_undo', 'Return charge given back: ' . $rows->pluck('order_number')->implode(', '));
            } else {
                Transaction::where('type', 'return_charge')->where('ref_id', $receipt->id)->update(['status' => 'reversed']);
            }
            $receipt->update(['status' => ReturnChargeReceipt::STATUS_UNDONE, 'undone_at' => now(), 'undone_by' => $adminId, 'undo_reason' => $reason]);

            return $receipt;
        });
        $this->forgetReports();

        return $this->present($receipt->load(['dropshipper:id,name', 'receiver:id,name', 'undoer:id,name']));
    }

    private function walletRow(ReturnChargeReceipt $receipt, string $direction, string $type, string $note): void
    {
        ResellerTransaction::create([
            'reseller_id' => $receipt->dropshipper_id,
            'amount' => $receipt->amount,
            'trx_id' => ($direction === 'debit' ? 'RC-' : 'RC-UNDO-') . $receipt->id,
            'trx_type' => $direction,
            'type' => $type,
            'source' => 'wallet',
            'ref_id' => $receipt->id,
            'status' => 'completed',
            'note' => $note,
        ]);
    }

    /** Today = now; an earlier day is stored at noon Bangladesh time so it lands on that day in the cash book. */
    private function receivedAt(?string $day): Carbon
    {
        $today = Carbon::now(self::TZ)->toDateString();
        if (!$day || $day === $today) {
            return now();
        }
        if ($day > $today) {
            throw new InvalidArgumentException('The date can not be in the future.');
        }

        return Carbon::parse($day . ' 12:00', self::TZ)->utc();
    }

    /** order_id => deposit debited from the wallet for the order and never given back. */
    private function heldDeposits(Collection $orderIds): array
    {
        $refunded = ResellerTransaction::whereIn('order_id', $orderIds)->where('type', 'advance_refund')->pluck('order_id');

        return ResellerTransaction::whereIn('order_id', $orderIds->diff($refunded))
            ->where('type', 'order_advance')->where('trx_type', 'debit')->where('status', 'completed')
            ->pluck('amount', 'order_id')->map(fn ($v) => round((float) $v, 2))->all();
    }

    private function forgetReports(): void
    {
        Cache::forget('admin-money-board');
    }

    private function present(ReturnChargeReceipt $r): array
    {
        return [
            'id' => $r->id,
            'dropshipper' => ['id' => $r->dropshipper_id, 'name' => $r->dropshipper?->name ?: "Dropshipper #{$r->dropshipper_id}"],
            'amount' => $r->amount,
            'payment_method' => $r->payment_method,
            'trx_id' => $r->trx_id,
            'note' => $r->note,
            'orders' => $r->orders,
            'status' => $r->status,
            'received_at' => $r->received_at?->toIso8601String(),
            'received_by' => $r->receiver?->name,
            'undone_at' => $r->undone_at?->toIso8601String(),
            'undone_by' => $r->undone_by ? $r->undoer?->name : null,
            'undo_reason' => $r->undo_reason,
        ];
    }
}
