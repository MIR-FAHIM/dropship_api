<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\FreelanceHire;
use App\Models\WalletTopup;
use App\Service\AdminAlertService;
use App\Service\DepositCharge;
use App\Service\FirebasePushNotificationService;
use App\Service\NotificationService;
use App\Service\OrderAccountingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WalletTopupController extends Controller
{
    protected $notificationService;
    protected $orderAccountingService;

    public function __construct(
        NotificationService $notificationService,
        OrderAccountingService $orderAccountingService
    ) {
        $this->notificationService = $notificationService;
        $this->orderAccountingService = $orderAccountingService;
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status'  => 'success',
            'message' => $message,
            'data'    => $data,
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status'  => 'failed',
            'message' => $message,
            'errors'  => $errors,
        ], $code);
    }

    /** The admin's answer to a recharge: bell notification and a push. Neither can undo the answer. */
    private function tellDropshipper(WalletTopup $topup, int $adminId, string $title, string $text): void
    {
        $page = '/app/billing/payments';
        $text = Str::limit($text, 250, '…');
        $this->notificationService->createNotificationSafely([
            'title'      => $title,
            'subtitle'   => $text,
            'created_by' => $adminId,
            'send_to'    => $topup->user_id,
            'is_seen'    => false,
            'type'       => 'payment',
            'is_active'  => true,
            'image'      => null,
            'module'     => 'wallet',
            'link'       => $page,
        ]);

        try {
            if ($topup->user) {
                app(FirebasePushNotificationService::class)->sendToUser($topup->user, $title, $text, [
                    'type' => 'wallet_recharge', 'topup_id' => (string) $topup->id, 'url' => config('app.frontend_url') . $page,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Recharge push failed.', ['topup_id' => $topup->id, 'exception' => $e->getMessage()]);
        }
    }

    /** GET /wallet/topup/methods — how a dropshipper can pay, with the charge of each method. */
    public function methods()
    {
        return $this->success('Payment methods', collect(DepositCharge::all())->where('on', true)->map(fn ($m) => array_diff_key($m, ['on' => 1]))->values());
    }

    /**
     * POST /wallet/topup
     * Dropshipper submits wallet recharge request.
     */
    public function requestTopup(Request $request)
    {
        try {
            $userId = (int) ($request->user()?->id ?: $request->input('user_id'));
            if (!$userId) {
                return $this->failed('User ID is required', null, 400);
            }

            $validated = $request->validate([
                'amount' => ['required', 'numeric', 'min:10'],
                'payment_method' => ['required', 'string', 'max:50'],
                'trx_id' => ['required', 'string', 'max:100'],
                'sender_phone' => ['nullable', 'string', 'max:30'],
                'receipt_image' => ['nullable', 'string', 'max:255'],
                'charge' => ['nullable', 'numeric', 'min:0'], // what the dropshipper saw; an older app does not send it
                'hire_id' => ['nullable', 'integer'],
            ]);

            $method = DepositCharge::for($validated['payment_method'], (float) $validated['amount']);
            if ($method && !$method['on']) {
                return $this->failed('This payment method is not available now. Choose another one.', null, 422);
            }
            $charge = isset($validated['charge']) ? ($method['charge'] ?? 0.0) : 0.0;
            if (isset($validated['charge']) && abs($charge - (float) $validated['charge']) > 0.015) {
                return $this->failed('The charge of this payment method has changed. Refresh the page and check the new total.', null, 422);
            }
            $hireId = !empty($validated['hire_id']) ? FreelanceHire::where('dropshipper_id', $userId)->whereKey($validated['hire_id'])->value('id') : null;

            // A rejected recharge does not block its transaction ID: it can be submitted again.
            $existing = WalletTopup::where('trx_id', $validated['trx_id'])->where('status', '!=', 'rejected')->first();
            if ($existing) {
                return $this->failed('This transaction ID was already submitted (recharge #' . $existing->id . ', ' . $existing->status . ').', null, 422);
            }
            // The same payment can't also be an order advance.
            if ($usedBy = $this->orderAccountingService->paymentTrxAlreadyUsed($validated['trx_id'])) {
                return $this->failed("This transaction ID was already used for {$usedBy}.", null, 422);
            }

            $topup = WalletTopup::create([
                'user_id' => $userId,
                'hire_id' => $hireId,
                'amount' => (float) $validated['amount'],
                'charge' => $charge,
                'charge_rule' => $charge > 0 ? $method['rule'] : null,
                'payment_method' => $validated['payment_method'],
                'sender_phone' => $validated['sender_phone'] ?? null,
                'trx_id' => $validated['trx_id'],
                'receipt_image' => $validated['receipt_image'] ?? null,
                'status' => 'pending',
            ]);

            $formattedAmount = number_format((float) $topup->amount, 2, '.', '');

            // Tell the admins: bell notification and a push to their phones
            $user = $topup->user;
            app(AdminAlertService::class)->send(
                'New Wallet Recharge Request',
                Str::limit($user?->business_name ?: $user?->name ?: 'Dropshipper', 60) . " submitted wallet recharge of {$formattedAmount} BDT via {$topup->payment_method} (Trx: {$topup->trx_id})." . ($topup->charge > 0 ? ' With the charge, check that ' . number_format($topup->amount + $topup->charge, 2, '.', '') . ' BDT came.' : ''),
                ['type' => 'wallet_recharge', 'topup_id' => (string) $topup->id, 'user_id' => (string) $topup->user_id],
                (int) $userId,
                'payment',
                'wallet',
            );

            // Notify Reseller request received
            $this->notificationService->createNotificationSafely([
                'title'      => 'Recharge Request Submitted',
                'subtitle'   => "Your wallet recharge request of {$formattedAmount} BDT is pending admin verification.",
                'created_by' => $userId,
                'send_to'    => $userId,
                'is_seen'    => false,
                'type'       => 'payment',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'wallet',
            ]);

            return $this->success('Wallet recharge request submitted successfully.', $topup, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /wallet/topup/my-history
     * Dropshipper views their recharge history.
     */
    public function myTopups(Request $request)
    {
        try {
            $userId = (int) ($request->user()?->id ?: $request->input('user_id'));
            if (!$userId) {
                return $this->failed('User ID is required', null, 400);
            }

            $perPage = (int) $request->input('per_page', 20);
            $query = WalletTopup::with('order:id,order_number')->where('user_id', $userId)->latest();

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            $items = $query->paginate($perPage);

            return $this->success('Wallet recharge history fetched successfully.', $items);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /wallet/topup/all
     * Admin views all recharge requests.
     */
    public function allTopups(Request $request)
    {
        try {
            $perPage = (int) $request->input('per_page', 20);
            $query = WalletTopup::with(['user:id,name,email,phone', 'order:id,order_number,advance_amount,advance_status'])->latest();

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->user_id);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('trx_id', 'like', "%{$search}%")
                      ->orWhere('sender_phone', 'like', "%{$search}%")
                      ->orWhereHas('user', function ($sub) use ($search) {
                          $sub->where('name', 'like', "%{$search}%")
                              ->orWhere('phone', 'like', "%{$search}%");
                      });
                });
            }

            $items = $query->paginate($perPage);

            $pendingCount = WalletTopup::where('status', 'pending')->count();
            $approvedTotal = (float) WalletTopup::where('status', 'approved')->sum('amount');

            return $this->success('All recharge requests fetched successfully.', [
                'items' => $items,
                'pending_count' => $pendingCount,
                'charge_total' => round((float) WalletTopup::where('status', 'approved')->sum('charge'), 2),
                'approved_total' => $approvedTotal,
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /wallet/topup/{id}/approve
     * Admin approves a recharge request.
     */
    public function approveTopup(Request $request, $id)
    {
        try {
            $topup = WalletTopup::find($id);
            if (!$topup) {
                return $this->failed('Top-up request not found', null, 404);
            }

            if ($topup->status === 'approved') {
                return $this->failed('This recharge request is already approved.', null, 400);
            }

            $adminId = (int) ($request->user()?->id ?: 1);
            $note = $request->input('admin_note', 'Approved by Admin');
            if ($request->boolean('no_charge') && $topup->charge > 0) { // only the recharge itself came
                $topup->update(['charge' => 0, 'charge_rule' => null]);
            }

            $topup = $this->orderAccountingService->approveWalletTopup($topup, $adminId, $note);
            $formattedAmount = number_format((float) $topup->amount, 2, '.', '');

            $this->tellDropshipper($topup, $adminId, 'Wallet Recharge Approved', "Your wallet recharge of {$formattedAmount} BDT has been verified and added to your balance.");

            return $this->success('Wallet recharge approved successfully.', $topup);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /wallet/topup/{id}/reject
     * Admin rejects a recharge request.
     */
    public function rejectTopup(Request $request, $id)
    {
        try {
            $topup = WalletTopup::find($id);
            if (!$topup) {
                return $this->failed('Top-up request not found', null, 404);
            }

            $validated = $request->validate([
                'reason' => ['required', 'string', 'max:255'],
            ]);

            $adminId = (int) ($request->user()?->id ?: 1);
            $topup = $this->orderAccountingService->rejectWalletTopup($topup, $adminId, $validated['reason']);
            $formattedAmount = number_format((float) $topup->amount, 2, '.', '');

            $this->tellDropshipper($topup, $adminId, 'Wallet Recharge Rejected', "Your recharge request of {$formattedAmount} BDT was rejected: {$validated['reason']}.");

            return $this->success('Wallet recharge rejected successfully.', $topup);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed($e->validator->errors()->first() ?: 'Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
