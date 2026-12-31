<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Service\AutoApprovalService;
use App\Service\DepositCharge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin → Settings. */
class AdminSettingsController extends Controller
{
    public function __construct(private readonly AutoApprovalService $autoApproval) {}

    /** GET /admin/settings/auto-approval */
    public function autoApproval(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Auto approval settings',
            'data' => $this->autoApproval->settings() + ['waiting' => $this->waitingCounts()],
        ]);
    }

    /** PUT /admin/settings/auto-approval {marketer?, dropshipper?, supplier?} */
    public function updateAutoApproval(Request $request): JsonResponse
    {
        $data = $request->validate([
            'marketer' => ['sometimes', 'boolean'],
            'dropshipper' => ['sometimes', 'boolean'],
            'supplier' => ['sometimes', 'boolean'],
        ]);
        $admin = $request->attributes->get('api_user') ?? $request->user();
        $settings = $this->autoApproval->update($data, $admin?->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Auto approval settings saved',
            'data' => $settings + ['waiting' => $this->waitingCounts()],
        ]);
    }

    /** GET /admin/settings/deposit-charges */
    public function depositCharges(): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => 'Payment method charges', 'data' => DepositCharge::all()]);
    }

    /** PUT /admin/settings/deposit-charges {methods: [{method, on, type: percent|fixed, value, pay_to}]} */
    public function updateDepositCharges(Request $request): JsonResponse
    {
        $data = $request->validate([
            'methods' => ['required', 'array'],
            'methods.*.method' => ['required', 'distinct', Rule::in(array_keys(DepositCharge::METHODS))],
            'methods.*.on' => ['required', 'boolean'],
            'methods.*.type' => ['required', Rule::in([DepositCharge::PERCENT, DepositCharge::FIXED])],
            'methods.*.value' => ['required', 'numeric', 'min:0', 'max:10000'],
            'methods.*.pay_to' => ['nullable', 'string', 'max:500'],
        ]);
        $admin = $request->attributes->get('api_user') ?? $request->user();

        return response()->json(['status' => 'success', 'message' => 'Payment method charges saved', 'data' => DepositCharge::save($data['methods'], $admin?->id)]);
    }

    /** How many sign-ups of each kind are still waiting for review. */
    private function waitingCounts(): array
    {
        $counts = User::where('awaiting_approval', true)->where('banned', 1)
            ->whereIn('user_type', ['marketer', 'dropshipper', 'vendor'])
            ->selectRaw('user_type, COUNT(*) AS n')->groupBy('user_type')->pluck('n', 'user_type');

        return [
            'marketer' => (int) ($counts['marketer'] ?? 0),
            'dropshipper' => (int) ($counts['dropshipper'] ?? 0),
            'supplier' => (int) ($counts['vendor'] ?? 0),
        ];
    }
}
