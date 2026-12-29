<?php

namespace App\Service;

use App\Models\FreelanceHire;
use App\Models\PotentialDropshipper;
use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Potential Dropshippers: who shows by their actions that they may sell soon.
 * The goal is to bring each of them to a campaign (product_campaign_dropshippers) or to professional
 * marketing (a Hire Experts request, which the dropshipper sends because their money is in it).
 * How far they are ("stage") is read from those two places, so nobody has to keep it up to date here.
 *
 * Every dropshipper gets points for what they did in the last 14 Dhaka days. 50+ is hot, 30-49 warm,
 * less is not on the list. The points were chosen from the live data of December 2026 (few orders,
 * so they are a starting guess): change them here, the page reads rules() for its explanation.
 * Logging in gives no points: people who only logged in did not order.
 */
class PotentialDropshipperService
{
    public const DAYS = 14;
    public const HOT = 50;
    public const WARM = 30;
    /** "Not interested" leaves the list for this long, the same as in the Take Care funnel. */
    public const REST_DAYS = 60;
    /** Someone who ordered after the team contacted them stays visible this long. */
    public const ORDERED_DAYS = 30;

    private const ANSWERED = 25;
    private const QUICK_ORDER = 25;
    private const DAYS_BACK = [3 => 20, 2 => 10];
    private const OPENS = [30 => 20, 15 => 15, 5 => 10];
    private const MATERIAL = 15;
    private const SETUP = 10;
    private const ORDERED_BEFORE = 10;

    private const QUICK_ORDER_CODE = 'product.quick_order_open';
    private const TAKE_CARE_CODE = 'takecare.submit';
    private const MATERIAL_CODES = [
        'product.download_assets', 'product.copy_title', 'product.copy_description', 'product.video_play',
        'product.video_download', 'product.video_copy_link', 'social.copy_caption', 'qa.copy_answer',
    ];

    /** The points, for the "how is this counted" part of the page. */
    public function rules(): array
    {
        return [
            'days' => self::DAYS, 'hot' => self::HOT, 'warm' => self::WARM, 'rest_days' => self::REST_DAYS,
            'answered' => self::ANSWERED, 'quick_order' => self::QUICK_ORDER, 'material' => self::MATERIAL,
            'setup' => self::SETUP, 'ordered_before' => self::ORDERED_BEFORE,
            'days_back' => $this->steps(self::DAYS_BACK), 'opens' => $this->steps(self::OPENS),
        ];
    }

    public function list(): array
    {
        $today = now(ActivityEventService::TZ)->startOfDay();
        $fromDay = $today->copy()->subDays(self::DAYS - 1);
        $from = $fromDay->copy()->utc();

        $opens = $this->opens($from);
        $actions = $this->actions($fromDay, $today);
        $campaigns = DB::table('product_campaign_dropshippers')->orderByDesc('id')
            ->get(['user_id', 'product_id', 'status', 'answer', 'answered_at', 'seen_at', 'created_at'])->groupBy('user_id');
        $hires = FreelanceHire::whereIn('status', [...FreelanceHire::OPEN_STATUSES, FreelanceHire::STATUS_COMPLETED])->orderByDesc('id')
            ->get(['id', 'dropshipper_id', 'title', 'status', 'assign_status', 'mode', 'created_at'])->groupBy('dropshipper_id');
        $landing = DB::table('reseller_product_pages')->where('created_at', '>=', $from)->distinct()->pluck('reseller_id')->flip();
        $work = PotentialDropshipper::with('editor:id,name')->get()->keyBy('user_id');

        $ids = $opens->keys()->merge($actions->keys())->merge($campaigns->keys())->merge($hires->keys())->merge($landing->keys())->merge($work->keys())->unique();
        $orders = DB::table('orders')->whereIn('user_id', $ids)->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as n, SUM(CASE WHEN status IN (9, 10) THEN 1 ELSE 0 END) as completed, MAX(created_at) as last_at')
            ->get()->keyBy('user_id');

        $rows = User::where('user_type', 'dropshipper')->where('banned', 0)->whereIn('id', $ids)->get(['id', 'name', 'phone', 'created_at'])
            ->map(fn (User $u) => $this->row($u, $from, $opens[$u->id] ?? null, $actions[$u->id] ?? collect(),
                $campaigns[$u->id] ?? collect(), $hires[$u->id] ?? collect(), $landing->has($u->id), $orders[$u->id] ?? null, $work[$u->id] ?? null))
            ->filter()
            ->sortBy([['due', 'desc'], ['score', 'desc'], ['last_open_at', 'desc'], ['id', 'desc']])
            ->values();

        return ['rules' => $this->rules(), 'from' => $fromDay->toDateString(), 'to' => $today->toDateString(), 'people' => $this->withProducts($rows)];
    }

    /** One person, or null when they do not belong on the list. */
    private function row(User $u, Carbon $from, ?array $opens, Collection $actions, Collection $campaigns, Collection $hires, bool $landing, ?object $orders, ?PotentialDropshipper $work): ?array
    {
        $status = $work->status ?? 'new';
        if ($status === 'not_interested' && $work->status_at?->lt(now()->subDays(self::REST_DAYS))) {
            $status = 'new';
        }
        $lastOrder = $orders?->last_at ? Carbon::parse($orders->last_at, 'UTC') : null;
        $orderedNow = $lastOrder && $lastOrder->gte($from);
        if (in_array($status, ['contacted', 'follow_up'], true) && $lastOrder && $work->contacted_at && $lastOrder->gte($work->contacted_at)) {
            $status = 'ordered';
        }

        $answered = $campaigns->first(fn ($c) => in_array($c->answer, ['run', 'help', 'running'], true) && $c->answered_at && Carbon::parse($c->answered_at, 'UTC')->gte($from));
        $quick = (int) ($actions[self::QUICK_ORDER_CODE] ?? 0);
        $material = (int) $actions->only(self::MATERIAL_CODES)->sum();

        $reasons = array_values(array_filter([
            $answered ? ['key' => 'answered', 'points' => self::ANSWERED, 'value' => $answered->answer] : null,
            $quick && !$orderedNow ? ['key' => 'quick_order', 'points' => self::QUICK_ORDER, 'value' => $quick] : null,
            $this->reason('days_back', self::DAYS_BACK, $opens['days'] ?? 0),
            $this->reason('opens', self::OPENS, $opens['total'] ?? 0),
            $material ? ['key' => 'material', 'points' => self::MATERIAL, 'value' => $material] : null,
            $landing ? ['key' => 'landing_page', 'points' => self::SETUP, 'value' => 1]
                : (($actions[self::TAKE_CARE_CODE] ?? 0) ? ['key' => 'take_care', 'points' => self::SETUP, 'value' => 1] : null),
            $orders ? ['key' => 'ordered_before', 'points' => self::ORDERED_BEFORE, 'value' => (int) $orders->n] : null,
        ]));
        $score = array_sum(array_column($reasons, 'points'));

        // People the team is already working with stay, even when their score goes down.
        [$stage, $track] = $this->stage($campaigns, $hires, $work);
        $working = in_array($status, ['contacted', 'follow_up', 'not_interested', 'hidden'], true)
            || in_array($stage, ['agreed', 'running'], true)
            || ($work?->added_at && $status === 'new')
            || ($status === 'ordered' && $lastOrder->gte(now()->subDays(self::ORDERED_DAYS)));
        if ($score < self::WARM && !$working) {
            return null;
        }

        return [
            'id' => $u->id, 'name' => $u->name, 'phone' => $u->phone, 'joined_at' => $u->created_at?->toIso8601String(),
            'score' => $score,
            'level' => $score >= self::HOT ? 'hot' : ($score >= self::WARM ? 'warm' : 'low'),
            'stage' => $stage, 'track' => $track,
            'marketing_invited_at' => $work?->marketing_invited_at?->toIso8601String(),
            'hire' => ($hire = $hires->first()) ? ['id' => $hire->id, 'title' => $hire->title, 'status' => $hire->status, 'requested_at' => $hire->created_at?->toIso8601String()] : null,
            'added' => (bool) $work?->added_at,
            'group' => match (true) {
                (bool) $answered => 'said_yes',
                (bool) $orderedNow => 'active_seller',
                $quick > 0 => 'almost_ordered',
                (bool) $orders => 'looking_again',
                default => 'never_ordered',
            },
            'reasons' => $reasons,
            'last_open_at' => $opens ? Carbon::parse($opens['last_at'], 'UTC')->toIso8601String() : null,
            'products' => array_slice($opens['products'] ?? [], 0, 3, true),
            'recommended' => $campaigns->map(fn ($c) => ['product_id' => (int) $c->product_id, 'status' => $c->status, 'answer' => $c->answer,
                'invited_at' => $c->created_at, 'seen_at' => $c->seen_at, 'answered_at' => $c->answered_at])->values()->all(),
            'orders' => (int) ($orders->n ?? 0), 'orders_completed' => (int) ($orders->completed ?? 0),
            'last_order_at' => $lastOrder?->toIso8601String(),
            'status' => $status, 'note' => $work?->note,
            'follow_up_on' => $status === 'follow_up' ? $work->follow_up_on?->toDateString() : null,
            'due' => $status === 'follow_up' && $work->follow_up_on && $work->follow_up_on->toDateString() <= now(ActivityEventService::TZ)->toDateString(),
            'contacted_at' => $work?->contacted_at?->toIso8601String(),
            'updated_by' => $work?->editor?->name,
        ];
    }

    /**
     * How far they are on the way to a campaign or professional marketing, and on which of the two.
     * new → invited (we recommended a product or invited them) → agreed (they said yes, or asked for an expert) → running.
     */
    private function stage(Collection $campaigns, Collection $hires, ?PotentialDropshipper $work): array
    {
        $open = $hires->whereIn('status', FreelanceHire::OPEN_STATUSES);
        $live = $campaigns->filter(fn ($c) => $c->status !== 'stopped' && $c->answer !== 'no');

        return match (true) {
            $open->contains('status', FreelanceHire::STATUS_ACTIVE) => ['running', 'marketing'],
            $live->contains(fn ($c) => $c->status === 'running' || $c->answer === 'running') => ['running', 'campaign'],
            $open->isNotEmpty() => ['agreed', 'marketing'],
            $live->contains(fn ($c) => $c->status === 'agreed' || in_array($c->answer, ['run', 'help'], true)) => ['agreed', 'campaign'],
            // An invitation that led to a finished job is not open any more.
            $work?->marketing_invited_at && !$hires->contains(fn ($h) => $h->created_at->gte($work->marketing_invited_at)) => ['invited', 'marketing'],
            $live->isNotEmpty() => ['invited', 'campaign'],
            default => ['new', null],
        };
    }

    /** Product opens per person: total, days, last time and the products they open most. */
    private function opens(Carbon $from): Collection
    {
        // Bangladesh is UTC+6 all year.
        $day = DB::getDriverName() === 'sqlite' ? "date(created_at, '+6 hours')" : 'DATE(DATE_ADD(created_at, INTERVAL 6 HOUR))';

        return DB::query()->fromSub(
            DB::table('product_clicks')->whereNotNull('clicked_by')->where('created_at', '>=', $from)
                ->selectRaw("clicked_by, product_id, created_at, {$day} as d"), 'c'
        )->groupBy('clicked_by', 'product_id', 'd')
            ->selectRaw('clicked_by, product_id, d, COUNT(*) as n, MAX(created_at) as last_at')->get()
            ->groupBy('clicked_by')->map(fn (Collection $r) => [
                'total' => (int) $r->sum('n'),
                'days' => $r->pluck('d')->unique()->count(),
                'last_at' => $r->max('last_at'),
                'products' => $r->groupBy('product_id')->map(fn ($p) => (int) $p->sum('n'))->sortDesc()->all(),
            ]);
    }

    /**
     * Button actions per person: user_id => [code => times]. Past days come from the daily summary, today from the
     * raw events, so today is always complete and reading the list writes nothing.
     */
    private function actions(Carbon $fromDay, Carbon $today): Collection
    {
        $types = DB::table('activity_event_types')->whereIn('code', [...self::MATERIAL_CODES, self::QUICK_ORDER_CODE, self::TAKE_CARE_CODE])->pluck('code', 'id');
        $past = DB::table('activity_daily_users')->whereIn('event_type_id', $types->keys())
            ->where('day', '>=', $fromDay->toDateString())->where('day', '<', $today->toDateString())
            ->groupBy('user_id', 'event_type_id')->selectRaw('user_id, event_type_id, SUM(count) as n')->get();
        $now = DB::table('activity_events')->whereIn('event_type_id', $types->keys())->where('created_at', '>=', $today->copy()->utc())
            ->groupBy('user_id', 'event_type_id')->selectRaw('user_id, event_type_id, COUNT(*) as n')->get();

        return $past->concat($now)->groupBy('user_id')->map(fn (Collection $rows) => $rows
            ->groupBy(fn ($r) => $types[$r->event_type_id])->map(fn (Collection $r) => (int) $r->sum('n')));
    }

    /** Puts names on the product ids; says which ones can be ordered now. */
    private function withProducts(Collection $rows): Collection
    {
        $ids = $rows->flatMap(fn ($r) => [...array_keys($r['products']), ...array_column($r['recommended'], 'product_id')])->unique();
        $products = Product::whereIn('id', $ids)->get(['id', 'name', 'sku', 'vendor_id', 'published', 'approved']);
        Product::flagOrderable($products);
        $products = $products->keyBy('id');

        return $rows->map(function ($r) use ($products) {
            $r['products'] = collect($r['products'])->filter(fn ($n, $id) => $products->has($id))->map(fn ($n, $id) => [
                'id' => $id, 'name' => $products[$id]->name, 'sku' => $products[$id]->sku, 'opens' => $n, 'is_orderable' => $products[$id]->is_orderable,
            ])->values()->all();
            $r['recommended'] = array_values(array_filter(array_map(
                fn ($c) => $products->has($c['product_id']) ? $c + ['name' => $products[$c['product_id']]->name] : null, $r['recommended'])));

            return $r;
        });
    }

    private function reason(string $key, array $steps, int $value): ?array
    {
        foreach ($steps as $min => $points) {
            if ($value >= $min) {
                return ['key' => $key, 'points' => $points, 'value' => $value];
            }
        }

        return null;
    }

    private function steps(array $steps): array
    {
        return array_map(fn ($min, $points) => ['from' => $min, 'points' => $points], array_keys($steps), $steps);
    }
}
