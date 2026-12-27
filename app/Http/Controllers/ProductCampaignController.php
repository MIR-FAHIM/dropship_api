<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductCampaignDropshipper as Campaign;
use App\Models\User;
use App\Service\FirebasePushNotificationService;
use App\Service\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product command center, phase 3 (admin product page → "ক্যাম্পেইন ড্রপশিপার"):
 *  - dropshippers the team asked to run a campaign with this product, status invited → agreed → running → stopped;
 *  - their orders of this product counted live from real orders (since they were added, and all time);
 *  - they see the product on their dashboard as soon as they are added and answer there (MyCampaignController);
 *  - "send to dropshipper": an in-app notification + app push with the product link (WhatsApp is opened by the admin).
 */
class ProductCampaignController extends Controller
{
    /** Order statuses: delivered (incl. CarryBee paid / completed) and cancelled or returned. */
    private const DELIVERED = [6, 9, 10, 13];
    private const FAILED = [7, 8, 11, 12];
    private const MAX_PER_ADD = 50;
    private const INTEREST_DAYS = 30;

    public function __construct(
        private NotificationService $notifications,
        private FirebasePushNotificationService $push,
    ) {}

    /** GET /products/{id}/campaign */
    public function show(int $id): JsonResponse
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', 404);
        }

        return $this->ok('Campaign dropshippers', $this->payload($product));
    }

    /** GET /products/{id}/campaign/candidates?search= — dropshippers not yet in this campaign.
     * Most interested first: opened this product most in 30 days, then most active on all products. */
    public function candidates(Request $request, int $id): JsonResponse
    {
        if (!Product::whereKey($id)->exists()) {
            return $this->failed('Product not found', 404);
        }
        $search = trim((string) $request->query('search', ''));
        $taken = Campaign::where('product_id', $id)->pluck('user_id');

        $clicks = DB::table('product_clicks')->whereNotNull('clicked_by')->where('created_at', '>=', now()->subDays(self::INTEREST_DAYS))
            ->groupBy('clicked_by')
            ->selectRaw('clicked_by, COUNT(*) as all_clicks, SUM(CASE WHEN product_id = ? THEN 1 ELSE 0 END) as this_clicks,
                MAX(CASE WHEN product_id = ? THEN created_at END) as last_click_at', [$id, $id]);

        $users = User::where('user_type', 'dropshipper')
            ->whereNotIn('users.id', $taken)
            ->leftJoinSub($clicks, 'k', 'k.clicked_by', '=', 'users.id')
            // Switched-off accounts can not sign in: only found by searching.
            ->when($search === '', fn ($q) => $q->where('banned', 0))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")->orWhere('users.id', ctype_digit($search) ? (int) $search : -1)))
            ->orderByRaw('COALESCE(k.this_clicks, 0) DESC, COALESCE(k.all_clicks, 0) DESC')
            ->orderByDesc('users.id')->limit(30)
            ->get(['users.id', 'name', 'phone', 'banned', 'k.this_clicks', 'k.all_clicks', 'k.last_click_at']);

        $orders = $this->orderCounts($id, $users->pluck('id'));
        $allOrders = DB::table('orders')->whereIn('user_id', $users->pluck('id'))->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');

        return $this->ok('Candidates', $users->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'phone' => $u->phone, 'is_banned' => (bool) $u->banned,
            'orders_all_time' => (int) ($orders[$u->id]->orders ?? 0),
            'orders_any_product' => (int) ($allOrders[$u->id] ?? 0),
            'clicks_30d' => (int) $u->this_clicks,
            'all_clicks_30d' => (int) $u->all_clicks,
            'last_click_at' => $u->last_click_at,
        ])->values());
    }

    /** POST /products/{id}/campaign-dropshippers {user_ids: [], note?} */
    public function add(Request $request, int $id): JsonResponse
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', 404);
        }
        try {
            $data = $request->validate([
                'user_ids' => ['required', 'array', 'min:1', 'max:' . self::MAX_PER_ADD],
                'user_ids.*' => ['integer', 'distinct'],
                'note' => ['nullable', 'string', 'max:2000'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }

        $valid = User::where('user_type', 'dropshipper')->whereIn('id', $data['user_ids'])->pluck('id');
        if ($valid->count() !== count($data['user_ids'])) {
            return $this->failed('Only dropshipper accounts can be added.', 422, ['user_ids' => ['Choose dropshipper accounts only.']]);
        }
        $existing = Campaign::where('product_id', $id)->whereIn('user_id', $valid)->pluck('user_id');
        $admin = $this->adminId($request);
        $note = isset($data['note']) ? (trim($data['note']) ?: null) : null;
        foreach ($valid->diff($existing) as $userId) {
            Campaign::create([
                'product_id' => $id, 'user_id' => $userId, 'status' => 'invited', 'note' => $note,
                'added_by' => $admin, 'status_changed_at' => now(),
            ]);
        }

        return $this->ok($existing->isEmpty() ? 'Dropshippers added' : 'Added; some were already in this campaign',
            $this->payload($product), 201);
    }

    /** PATCH /products/{id}/campaign-dropshippers/{cid} {status?, note?} */
    public function update(Request $request, int $id, int $cid): JsonResponse
    {
        $row = Campaign::where('product_id', $id)->find($cid);
        if (!$row) {
            return $this->failed('Campaign dropshipper not found', 404);
        }
        try {
            $data = $request->validate([
                'status' => ['sometimes', Rule::in(Campaign::STATUSES)],
                'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        if (array_key_exists('note', $data)) {
            $row->note = $data['note'] !== null ? (trim($data['note']) ?: null) : null;
        }
        if (isset($data['status']) && $data['status'] !== $row->status) {
            $row->status = $data['status'];
            $row->status_changed_at = now();
            if ($row->status === 'invited') {
                $row->fill(['answer' => null, 'answered_at' => null]); // invited again: ask again
            }
        }
        $row->save();

        return $this->ok('Updated', $this->payload(Product::find($id)));
    }

    /** DELETE /products/{id}/campaign-dropshippers/{cid} */
    public function remove(int $id, int $cid): JsonResponse
    {
        $row = Campaign::where('product_id', $id)->find($cid);
        if (!$row) {
            return $this->failed('Campaign dropshipper not found', 404);
        }
        $row->delete();

        return $this->ok('Removed', $this->payload(Product::find($id)));
    }

    /**
     * POST /products/{id}/campaign/send {ids?: [campaign row ids], message?}
     * Sends the product to the chosen campaign dropshippers (all stopped-excluded rows when ids is empty):
     * an in-app notification plus an app push. Returns how many got it.
     */
    public function send(Request $request, int $id): JsonResponse
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', 404);
        }
        try {
            $data = $request->validate([
                'ids' => ['nullable', 'array', 'max:500'],
                'ids.*' => ['integer'],
                'message' => ['nullable', 'string', 'max:1000'],
            ]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }

        $rows = Campaign::with('user:id,name,phone,banned,device_token')->where('product_id', $id)
            ->when(!empty($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']), fn ($q) => $q->where('status', '!=', 'stopped'))
            ->get();
        if ($rows->isEmpty()) {
            return $this->failed('No dropshippers to send to.', 422);
        }

        $message = trim((string) ($data['message'] ?? '')) ?: $this->defaultMessage($product);
        $title = Str::limit("ক্যাম্পেইন প্রোডাক্ট: {$product->name}", 180, '…');
        $admin = $this->adminId($request);
        $image = $product->primaryImage?->external_link ?: ($product->primaryImage?->file_name ?: $product->thumbnail_img);
        $sent = 0;
        $pushed = 0;
        foreach ($rows as $row) {
            if (!$row->user) {
                continue;
            }
            $note = $this->notifications->createNotificationSafely([
                'title' => $title, 'subtitle' => Str::limit($message, 250, '…'), 'created_by' => $admin, 'send_to' => $row->user_id,
                'is_seen' => false, 'type' => 'product_campaign', 'is_active' => true,
                'image' => $image, 'module' => 'product', 'link' => "/app/productdetails/{$product->id}",
            ]);
            if (!$note) {
                continue;
            }
            $sent++;
            try {
                $result = $this->push->sendToUser($row->user, $title, Str::limit($message, 300, '…'), [
                    'type' => 'product_campaign', 'product_id' => (string) $product->id, 'url' => $this->productUrl($product),
                ]);
                if (($result['success'] ?? false) === true) {
                    $pushed++;
                }
            } catch (\Throwable $e) {
                Log::warning('Product campaign push failed', ['product_id' => $product->id, 'user_id' => $row->user_id, 'error' => $e->getMessage()]);
            }
            $row->forceFill(['sent_count' => $row->sent_count + 1, 'last_sent_at' => now()])->save();
        }

        return $this->ok("Sent to {$sent} dropshipper(s)", ['sent' => $sent, 'pushed' => $pushed] + $this->payload($product));
    }

    /* ----------------------------------------------------------------- */

    private function payload(Product $product): array
    {
        $rows = Campaign::with(['user:id,name,phone,banned', 'addedBy:id,name'])->where('product_id', $product->id)
            ->orderByRaw("CASE status WHEN 'running' THEN 0 WHEN 'agreed' THEN 1 WHEN 'invited' THEN 2 ELSE 3 END")
            ->orderByDesc('id')->get();

        $since = $this->ordersSinceAdded($product->id);
        $all = $this->orderCounts($product->id, $rows->pluck('user_id'));

        $list = $rows->map(function (Campaign $r) use ($since, $all) {
            $s = $since[$r->user_id] ?? null;

            return [
                'id' => $r->id,
                'user_id' => $r->user_id,
                'name' => $r->user?->name ?? "User #{$r->user_id} (deleted)",
                'phone' => $r->user?->phone,
                'is_banned' => (bool) ($r->user?->banned),
                'status' => $r->status,
                'note' => $r->note,
                'sent_count' => $r->sent_count,
                'last_sent_at' => $r->last_sent_at,
                'status_changed_at' => $r->status_changed_at,
                'seen_at' => $r->seen_at,
                'answer' => $r->answer,
                'answered_at' => $r->answered_at,
                'added_by' => $r->addedBy?->name,
                'created_at' => $r->created_at,
                'orders' => [
                    'since_added' => (int) ($s->orders ?? 0),
                    'qty' => (int) ($s->qty ?? 0),
                    'delivered' => (int) ($s->delivered ?? 0),
                    'failed' => (int) ($s->failed ?? 0),
                    'last_order_at' => $s->last_order_at ?? null,
                    'all_time' => (int) ($all[$r->user_id]->orders ?? 0),
                ],
            ];
        })->values();

        $ids = $rows->pluck('user_id');
        $suggested = $this->orderCounts($product->id, null, now()->subDays(90))
            ->reject(fn ($o, $userId) => $ids->contains($userId))
            ->sortByDesc('orders')->take(5);
        $suggestUsers = User::where('user_type', 'dropshipper')->whereIn('id', $suggested->keys())->get(['id', 'name', 'phone'])->keyBy('id');

        return [
            'product_id' => $product->id,
            'dropshippers' => $list,
            'totals' => [
                'dropshippers' => $list->count(),
                'running' => $list->where('status', 'running')->count(),
                'seen' => $list->whereNotNull('seen_at')->count(),
                'need_help' => $list->where('answer', 'help')->where('status', '!=', 'stopped')->count(),
                'with_orders' => $list->filter(fn ($r) => $r['orders']['since_added'] > 0)->count(),
                'orders' => $list->sum(fn ($r) => $r['orders']['since_added']),
                'delivered' => $list->sum(fn ($r) => $r['orders']['delivered']),
            ],
            // Dropshippers who already sold this product in the last 90 days but are not in the campaign yet.
            'suggested' => $suggested->filter(fn ($o, $userId) => $suggestUsers->has($userId))
                ->map(fn ($o, $userId) => ['id' => $userId, 'name' => $suggestUsers[$userId]->name, 'phone' => $suggestUsers[$userId]->phone, 'orders_90d' => (int) $o->orders])
                ->values(),
            'message' => $this->defaultMessage($product),
            'product_url' => $this->productUrl($product),
            'statuses' => Campaign::STATUSES,
        ];
    }

    /** Orders of this product per campaign dropshipper, counted from the day they were added. */
    private function ordersSinceAdded(int $productId): Collection
    {
        return DB::table('product_campaign_dropshippers as c')
            ->join('orders as o', fn ($j) => $j->on('o.user_id', '=', 'c.user_id')->on('o.created_at', '>=', 'c.created_at'))
            ->join('order_items as oi', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.product_id', '=', 'c.product_id'))
            ->where('c.product_id', $productId)
            ->groupBy('c.user_id')
            ->selectRaw('c.user_id, COUNT(DISTINCT o.id) as orders, SUM(oi.qty) as qty, MAX(o.created_at) as last_order_at,
                COUNT(DISTINCT CASE WHEN o.status IN (' . implode(',', self::DELIVERED) . ') THEN o.id END) as delivered,
                COUNT(DISTINCT CASE WHEN o.status IN (' . implode(',', self::FAILED) . ') THEN o.id END) as failed')
            ->get()->keyBy('user_id');
    }

    /** Orders of this product per user (optionally only these users / only since a date). */
    private function orderCounts(int $productId, ?Collection $userIds, $since = null): Collection
    {
        if ($userIds !== null && $userIds->isEmpty()) {
            return collect();
        }

        return DB::table('orders as o')
            ->join('order_items as oi', 'oi.order_id', '=', 'o.id')
            ->where('oi.product_id', $productId)
            ->when($userIds !== null, fn ($q) => $q->whereIn('o.user_id', $userIds))
            ->when($since, fn ($q) => $q->where('o.created_at', '>=', $since)->whereNotIn('o.status', self::FAILED))
            ->whereNotNull('o.user_id')
            ->groupBy('o.user_id')
            ->selectRaw('o.user_id, COUNT(DISTINCT o.id) as orders')
            ->get()->keyBy('user_id');
    }

    private function defaultMessage(Product $product): string
    {
        $lines = ["🔥 ক্যাম্পেইন প্রোডাক্ট: {$product->name}"];
        if ((float) $product->admin_price > 0) {
            $lines[] = 'বেস প্রাইস: ৳' . rtrim(rtrim(number_format((float) $product->admin_price, 2, '.', ''), '0'), '.');
        }
        if ((float) $product->max_resell_price > 0) {
            $lines[] = 'সর্বোচ্চ বিক্রয় মূল্য: ৳' . rtrim(rtrim(number_format((float) $product->max_resell_price, 2, '.', ''), '0'), '.');
        }
        $lines[] = 'এই প্রোডাক্ট দিয়ে এখনই অ্যাড চালান। বিস্তারিত: ' . $this->productUrl($product);

        return implode("\n", $lines);
    }

    private function productUrl(Product $product): string
    {
        return config('app.frontend_url', 'https://resellerbrain.com') . '/products-detail-home/' . $product->id;
    }

    private function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    private function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
    }

    private function failed(string $message, int $status, ?array $errors = null): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $status);
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
