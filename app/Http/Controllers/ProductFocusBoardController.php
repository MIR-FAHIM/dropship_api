<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\User;
use App\Service\ProductReadinessService as Readiness;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Product command center, phase 4: the weekly focus board.
 * Every pinned focus product with its readiness score, what to do next, stock, campaign and
 * this week's orders vs last week (week starts Saturday, Dhaka time, like the activity report).
 */
class ProductFocusBoardController extends Controller
{
    private const TZ = 'Asia/Dhaka';

    /** GET /products/focus-board?date=Y-m-d (any day in the week to show; default this week) */
    public function index(Request $request): JsonResponse
    {
        $date = $request->query('date');
        try {
            $anchor = $date ? Carbon::createFromFormat('Y-m-d', (string) $date, self::TZ) : now(self::TZ);
        } catch (\Throwable) {
            return response()->json(['status' => 'failed', 'message' => 'date must be Y-m-d'], 422);
        }
        $from = $anchor->copy()->startOfWeek(Carbon::SATURDAY);
        $to = $anchor->copy()->endOfWeek(Carbon::FRIDAY);
        $prevFrom = $from->copy()->subWeek();

        $products = Readiness::withChecklistCounts(Product::query())
            ->where('admin_fav', true)
            ->orderByDesc('admin_fav_at')
            ->get();

        $ids = $products->pluck('id');
        $thisWeek = $this->ordersBetween($ids, $from, $to);
        $lastWeek = $this->ordersBetween($ids, $prevFrom, $from->copy()->subSecond());
        $pinners = User::whereIn('id', $products->pluck('admin_fav_by')->filter()->unique())->pluck('name', 'id');

        $rows = $products->map(function (Product $p) use ($thisWeek, $lastWeek, $pinners) {
            $checklist = Readiness::checklist($p);
            $r = Readiness::score($p, $checklist);

            return [
                'id' => $p->id,
                'name' => $p->name,
                'image' => $p->thumbnail_url,
                'admin_price' => (float) $p->admin_price,
                'admin_fav_at' => $p->admin_fav_at,
                'pinned_by' => $p->admin_fav_by ? ($pinners[$p->admin_fav_by] ?? null) : null,
                'score' => $r['score'],
                'level' => $r['level'],
                'parts' => $r['parts'],
                'next' => $r['next'],
                'content_pending' => $checklist['pending'],
                'content_missing' => array_values(array_map(fn ($i) => $i['key'], array_filter($checklist['items'], fn ($i) => !$i['done']))),
                'stock' => $r['stock'],
                'campaign' => $r['campaign'],
                'backup_vendors' => $r['backup_vendors'],
                'orders_this_week' => (int) ($thisWeek[$p->id]->orders ?? 0),
                'qty_this_week' => (int) ($thisWeek[$p->id]->qty ?? 0),
                'dropshippers_this_week' => (int) ($thisWeek[$p->id]->sellers ?? 0),
                'orders_last_week' => (int) ($lastWeek[$p->id]->orders ?? 0),
            ];
        })
            // Lowest score first: what needs the team's attention this week.
            ->sortBy([['score', 'asc'], ['orders_this_week', 'desc']])->values();

        return response()->json(['status' => 'success', 'message' => 'Focus board', 'data' => [
            'week' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'is_current' => now(self::TZ)->between($from, $to)],
            'summary' => [
                'products' => $rows->count(),
                'avg_score' => $rows->count() ? (int) round($rows->avg('score')) : 0,
                'ready' => $rows->where('level', 'ready')->count(),
                'needs_work' => $rows->where('level', 'needs_work')->count(),
                'content_pending' => $rows->sum('content_pending'),
                'orders_this_week' => $rows->sum('orders_this_week'),
                'orders_last_week' => $rows->sum('orders_last_week'),
                'running_dropshippers' => $rows->sum(fn ($r) => $r['campaign']['running']),
            ],
            'products' => $rows,
        ]]);
    }

    /** Orders per product in a Dhaka-time window (all dropshippers, not cancelled / returned). */
    private function ordersBetween($ids, Carbon $from, Carbon $to)
    {
        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->whereIn('oi.product_id', $ids)
            ->whereBetween('o.created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->whereNotIn('o.status', Readiness::FAILED_ORDER_STATUSES)
            ->groupBy('oi.product_id')
            ->selectRaw('oi.product_id, COUNT(DISTINCT o.id) as orders, SUM(oi.qty) as qty, COUNT(DISTINCT o.user_id) as sellers')
            ->get()->keyBy('product_id');
    }
}
