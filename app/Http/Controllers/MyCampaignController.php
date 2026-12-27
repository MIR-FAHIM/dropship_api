<?php

namespace App\Http\Controllers;

use App\Models\ProductCampaignDropshipper as Campaign;
use App\Models\User;
use App\Service\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dropshipper dashboard → "আপনার জন্য ক্যাম্পেইন প্রোডাক্ট": products the team asked them to advertise.
 *  GET  /me/campaign-products              waiting, agreed and running ones that are on sale
 *  POST /me/campaign-products/{id}/answer  {answer: seen | run | help | running | no}
 * The answer moves the status the admin sees on the product page (ProductCampaignController).
 */
class MyCampaignController extends Controller
{
    private const STATUS_AFTER = ['run' => 'agreed', 'running' => 'running', 'no' => 'stopped'];
    private const MAX_SHOWN = 6;
    private const REPORT_DAYS = 30;
    private const TZ = 'Asia/Dhaka';
    /** Panel actions that mean "took photos, video or text for selling". */
    private const CONTENT_CODES = ['product.download_assets', 'product.copy_title', 'product.copy_description',
        'product.video_copy_link', 'product.video_download', 'social.copy_caption', 'facebook.post_publish'];

    public function __construct(private NotificationService $notifications)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->dropshipper($request);
        $rows = Campaign::with(['product.primaryImage'])->where('user_id', $user->id)->where('status', '!=', 'stopped')
            ->whereHas('product', fn ($p) => $p->where('published', 1)->where('approved', 1)->whereHas('vendor', fn ($v) => $v->where('is_active', 1)))
            ->orderByRaw("CASE WHEN answer IS NULL AND status = 'invited' THEN 0 ELSE 1 END")
            ->orderByDesc('id')->limit(self::MAX_SHOWN)->get();

        [$activity, $views] = $rows->isEmpty() ? [null, collect()] : $this->activity($user);

        return response()->json([
            'status' => 'success',
            'message' => 'Campaign products',
            'data' => $rows->map(fn (Campaign $r) => $this->line($r) + ['your_views' => (int) $views->get($r->product_id, 0)])->all(),
            'activity' => $activity,
        ]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $user = $this->dropshipper($request);
        $answer = $request->input('answer');
        if (!is_string($answer) || !in_array($answer, ['seen', ...Campaign::ANSWERS], true)) {
            return response()->json(['status' => 'failed', 'message' => 'Choose one of the answers.', 'errors' => ['answer' => ['Choose one of the answers.']]], 422);
        }
        $row = Campaign::with('product.primaryImage')->where('user_id', $user->id)->find($id);
        if (!$row || !$row->product) {
            return response()->json(['status' => 'failed', 'message' => 'This campaign product is no longer in your list.', 'errors' => null], 404);
        }

        $wasRunning = $row->status === 'running';
        $row->seen_at ??= now();
        if ($answer !== 'seen') {
            $changed = $row->answer !== $answer;
            $status = self::STATUS_AFTER[$answer] ?? $row->status;
            if ($changed) {
                $row->fill(['answer' => $answer, 'answered_at' => now()]);
            }
            if ($status !== $row->status) {
                $row->fill(['status' => $status, 'status_changed_at' => now()]);
            }
        }
        $row->save();
        if ($changed ?? false) {
            $this->tellAdmins($row, $user, $wasRunning);
        }

        return $this->answer('Saved', $this->line($row));
    }

    /**
     * The dropshipper's own last 30 days, shown above the products.
     * Null when they did almost nothing: the card must not say we studied activity that is not there.
     *
     * @return array{0: ?array, 1: \Illuminate\Support\Collection} report, product id => times opened
     */
    private function activity(User $user): array
    {
        $firstDay = now(self::TZ)->startOfDay()->subDays(self::REPORT_DAYS - 1);
        $from = $firstDay->copy()->utc();

        $clicks = DB::table('product_clicks')->where('clicked_by', $user->id)->where('created_at', '>=', $from)->get(['product_id', 'created_at']);
        $views = $clicks->countBy('product_id');
        $panel = DB::table('activity_daily_users as d')->join('activity_event_types as t', 't.id', '=', 'd.event_type_id')
            ->where('d.user_id', $user->id)->where('d.day', '>=', $firstDay->toDateString())->get(['d.day', 't.code', 'd.count']);
        $days = $clicks->map(fn ($c) => Carbon::parse($c->created_at, 'UTC')->setTimezone(self::TZ)->toDateString())
            ->merge($panel->map(fn ($p) => substr((string) $p->day, 0, 10)))->unique()->count();

        if ($days < 2 || $clicks->count() < 3) {
            return [null, $views];
        }

        return [[
            'days' => self::REPORT_DAYS,
            'active_days' => $days,
            'products_seen' => $views->count(),
            'content_taken' => (int) $panel->whereIn('code', self::CONTENT_CODES)->sum('count'),
            'orders' => DB::table('orders')->where('user_id', $user->id)->where('created_at', '>=', $from)->count(),
        ], $views];
    }

    private function line(Campaign $row): array
    {
        $product = $row->product;
        $cost = (float) ($product->admin_price > 0 ? $product->admin_price : $product->unit_price);
        $sell = (float) $product->max_resell_price;
        // Same sum as the order form: what the customer pays − product − delivery − 1% COD charge.
        $profit = fn (float $delivery) => round($sell - $cost - $delivery - round($sell * PartnerApiController::COD_RATE), 2);
        $outside = $profit(PartnerApiController::DELIVERY_OUTSIDE_DHAKA);

        return [
            'id' => $row->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'image' => $product->primaryImage?->url,
            'your_price' => $cost,
            'selling_price' => $sell > 0 ? $sell : null,
            'profit' => $sell > 0 && $outside > 0 ? ['outside_dhaka' => $outside, 'inside_dhaka' => $profit(PartnerApiController::DELIVERY_INSIDE_DHAKA)] : null,
            'in_stock' => (int) $product->current_stock > 0,
            'status' => $row->status,
            'answer' => $row->answer,
            'seen' => (bool) $row->seen_at,
        ];
    }

    private function tellAdmins(Campaign $row, User $user, bool $wasRunning): void
    {
        $said = ['run' => 'অ্যাড চালাতে রাজি', 'help' => 'সাহায্য চেয়েছেন', 'running' => 'অ্যাড চালু করেছেন', 'no' => $wasRunning ? 'অ্যাড বন্ধ করেছেন' : 'আগ্রহী না'][$row->answer];
        $this->notifications->createAdminNotifications([
            'title' => Str::limit("ক্যাম্পেইন: {$user->name} (#{$user->id}) {$said}", 180, '…'),
            'subtitle' => Str::limit($row->product->name, 250, '…'),
            'created_by' => $user->id,
            'type' => 'product_campaign',
            'module' => 'product',
            'link' => "/admin-panel/products/{$row->product_id}",
        ]);
    }

    private function dropshipper(Request $request): User
    {
        $user = $request->user();
        if (!$user || $user->user_type !== 'dropshipper') {
            abort(response()->json(['status' => 'failed', 'message' => 'Only dropshippers have campaign products.', 'errors' => null], 403));
        }

        return $user;
    }

    private function answer(string $message, mixed $data): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data]);
    }
}
