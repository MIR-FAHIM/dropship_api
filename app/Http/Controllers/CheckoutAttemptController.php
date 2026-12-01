<?php

namespace App\Http\Controllers;

use App\Models\CheckoutAttempt;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Continue to Checkout" clicks in the quick order modal.
 *  - POST /checkout-attempts            (logged-in dropshipper) records one click
 *  - GET  /reports/checkout-attempts    (admin) list + summary: how many tried, how many the
 *    form stopped and why, how many reached checkout, how many placed an order.
 */
class CheckoutAttemptController extends Controller
{
    private function success($message, $data = null, int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }

    public function store(Request $request)
    {
        try {
            $data = $request->validate([
                'uid' => ['required', 'uuid'],
                'outcome' => ['required', 'in:continued,blocked'],
                'block_reason' => ['nullable', 'string', 'max:500'],
                'source' => ['nullable', 'string', 'max:30'],
                'product_id' => ['nullable', 'integer'],
                'product_name' => ['nullable', 'string', 'max:500'],
                'attribute_label' => ['nullable', 'string', 'max:255'],
                'quantity' => ['nullable', 'integer', 'min:0', 'max:100000'],
                'collection_amount' => ['nullable', 'numeric'],
                'delivery_charge' => ['nullable', 'numeric'],
                'estimated_profit' => ['nullable', 'numeric'],
                'district_name' => ['nullable', 'string', 'max:100'],
                'thana_name' => ['nullable', 'string', 'max:100'],
                'requires_advance' => ['nullable', 'boolean'],
            ]);
            $userId = $request->user()?->id;
            if (!$userId) {
                return $this->failed('Login required', null, 401);
            }

            // One row per click. The uid is reused for every click in the same modal session
            // so a blocked click followed by a successful one updates the same attempt.
            $existing = CheckoutAttempt::where('uid', $data['uid'])->first();
            if ($existing && $existing->user_id !== $userId) {
                return $this->failed('Invalid attempt', null, 422);
            }

            $attempt = CheckoutAttempt::updateOrCreate(['uid' => $data['uid']], $data + [
                'user_id' => $userId,
                'source' => $data['source'] ?? 'quick_order',
                'block_reason' => $data['outcome'] === CheckoutAttempt::OUTCOME_BLOCKED ? ($data['block_reason'] ?? null) : null,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
            ]);

            return $this->success('Recorded', ['id' => $attempt->id, 'uid' => $attempt->uid], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Filters: date_from, date_to (Y-m-d, Bangladesh time), status (ordered | not_ordered |
     * blocked | continued), user_id, product_id, search (dropshipper name/phone, product), page, per_page.
     */
    public function index(Request $request)
    {
        try {
            $v = $request->validate([
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d'],
                'status' => ['nullable', 'in:ordered,not_ordered,blocked,continued'],
                'user_id' => ['nullable', 'integer'],
                'product_id' => ['nullable', 'integer'],
                'search' => ['nullable', 'string', 'max:255'],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            ]);

            $tz = 'Asia/Dhaka';
            $from = Carbon::parse($v['date_from'] ?? now($tz)->subDays(29)->toDateString(), $tz)->startOfDay()->utc();
            $to = Carbon::parse($v['date_to'] ?? now($tz)->toDateString(), $tz)->endOfDay()->utc();

            $base = CheckoutAttempt::query()
                ->whereBetween('created_at', [$from, $to])
                ->when($v['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
                ->when($v['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
                ->when($v['search'] ?? null, function ($q, $s) {
                    $q->where(function ($w) use ($s) {
                        $w->where('product_name', 'like', "%{$s}%")
                            ->orWhere('district_name', 'like', "%{$s}%")
                            ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
                    });
                });

            // ---- Summary (for the period and filters, before the status filter) ----
            $total = (clone $base)->count();
            $blocked = (clone $base)->where('outcome', CheckoutAttempt::OUTCOME_BLOCKED)->count();
            $continued = (clone $base)->where('outcome', CheckoutAttempt::OUTCOME_CONTINUED)->count();
            $ordered = (clone $base)->whereNotNull('order_id')->count();
            $summary = [
                'total_attempts' => $total,
                'blocked' => $blocked,
                'reached_checkout' => $continued,
                'ordered' => $ordered,
                'reached_but_not_ordered' => (clone $base)->where('outcome', CheckoutAttempt::OUTCOME_CONTINUED)->whereNull('order_id')->count(),
                'unique_dropshippers' => (clone $base)->distinct('user_id')->count('user_id'),
                'conversion_percent' => $total > 0 ? round($ordered / $total * 100, 1) : 0,
                'checkout_conversion_percent' => $continued > 0 ? round($ordered / $continued * 100, 1) : 0,
                'top_block_reasons' => (clone $base)->where('outcome', CheckoutAttempt::OUTCOME_BLOCKED)->whereNotNull('block_reason')
                    ->select('block_reason', DB::raw('COUNT(*) as count'))->groupBy('block_reason')->orderByDesc('count')->limit(6)->get(),
                'top_products_not_ordered' => (clone $base)->whereNull('order_id')->whereNotNull('product_id')
                    ->select('product_id', DB::raw('MAX(product_name) as product_name'), DB::raw('COUNT(*) as attempts'), DB::raw('COUNT(DISTINCT user_id) as dropshippers'))
                    ->groupBy('product_id')->orderByDesc('attempts')->limit(6)->get(),
            ];

            // Day by day (Bangladesh date).
            $daily = [];
            foreach ((clone $base)->get(['created_at', 'outcome', 'order_id']) as $a) {
                $d = $a->created_at->copy()->timezone($tz)->toDateString();
                $daily[$d] ??= ['date' => $d, 'attempts' => 0, 'blocked' => 0, 'reached_checkout' => 0, 'ordered' => 0];
                $daily[$d]['attempts']++;
                $daily[$d][$a->outcome === CheckoutAttempt::OUTCOME_BLOCKED ? 'blocked' : 'reached_checkout']++;
                if ($a->order_id) {
                    $daily[$d]['ordered']++;
                }
            }
            ksort($daily);

            // ---- List ----
            $list = (clone $base)
                ->with(['user:id,name,phone,user_type,verified_at', 'order:id,order_number,status'])
                ->when($v['status'] ?? null, function ($q, $status) {
                    match ($status) {
                        'ordered' => $q->whereNotNull('order_id'),
                        'not_ordered' => $q->whereNull('order_id'),
                        'blocked' => $q->where('outcome', CheckoutAttempt::OUTCOME_BLOCKED),
                        'continued' => $q->where('outcome', CheckoutAttempt::OUTCOME_CONTINUED),
                    };
                })
                ->orderByDesc('id')
                ->paginate($v['per_page'] ?? 20);

            return $this->success('Checkout attempts fetched', [
                'period' => ['from' => $from->copy()->timezone($tz)->toDateString(), 'to' => $to->copy()->timezone($tz)->toDateString(), 'timezone' => $tz],
                'summary' => $summary,
                'daily' => array_values($daily),
                'attempts' => $list,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
