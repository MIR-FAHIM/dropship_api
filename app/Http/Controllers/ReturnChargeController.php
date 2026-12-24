<?php

namespace App\Http\Controllers;

use App\Models\ReturnChargeReceipt;
use App\Service\ReturnChargeReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Admin → Delivery → Return charges: money dropshippers will give for returned parcels. */
class ReturnChargeController extends Controller
{
    public function __construct(private readonly ReturnChargeReceiptService $charges)
    {
    }

    /** GET /delivery-companies/carrybee/return-charges */
    public function index(): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => 'Return charges', 'data' => $this->charges->overview()]);
    }

    /** POST /delivery-companies/carrybee/return-charges/receive */
    public function receive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dropshipper_id' => ['required', 'integer'],
            'order_ids' => ['required', 'array', 'min:1', 'max:300'],
            'order_ids.*' => ['integer', 'distinct'],
            'amount' => ['required', 'numeric', 'min:0.01'], // the total the admin saw; refused if it changed since
            'payment_method' => ['required', Rule::in(ReturnChargeReceipt::METHODS)],
            'trx_id' => ['nullable', 'string', 'max:100'],
            'received_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->run(fn () => $this->charges->receive($data, $this->adminId($request)), 'Return charge received');
    }

    /** POST /delivery-companies/carrybee/return-charges/receipts/{id}/undo  {reason} */
    public function undo(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->run(fn () => $this->charges->undo($id, $data['reason'], $this->adminId($request)), 'Payment undone');
    }

    private function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    private function run(callable $fn, string $message): JsonResponse
    {
        try {
            return response()->json(['status' => 'success', 'message' => $message, 'data' => $fn()]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['status' => 'failed', 'message' => $e->getMessage()], 422);
        }
    }
}
