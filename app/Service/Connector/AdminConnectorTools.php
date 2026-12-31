<?php

namespace App\Service\Connector;

use App\Models\CarrybeeInvoiceLine;
use App\Models\CheckoutAttempt;
use App\Models\Order;
use App\Models\OrderErrorLog;
use App\Models\OrderItem;
use App\Models\OrderReturnPenalty;
use App\Models\OrderStatus;
use App\Models\PayoutFlag;
use App\Models\Product;
use App\Models\ProductCampaignDropshipper;
use App\Models\ProductClicks;
use App\Models\User;
use App\Models\WalletTopup;
use App\Models\WithdrawRequest;
use App\Service\ActivityReportService;
use App\Service\AdminMoneyBoardService;
use App\Service\CashflowReportService;
use App\Service\OrderAccountingService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What Claude can look up for an admin: the whole business, read-only. Money figures come from the same services
 * as the admin panel. Left out everywhere: customers' names, phones and addresses on orders, all phone numbers and
 * emails, bank and transaction numbers, notes on orders. Chats, leads, tickets, KYC and marketers: AdminPeopleTools.
 * Potential dropshippers: PotentialDropshipperTools. Ad jobs of the marketers, with the guide: AdJobTools.
 */
class AdminConnectorTools
{
    use ConnectorToolSet;
    use AdJobTools;
    use AdminPeopleTools;
    use PotentialDropshipperTools;

    private const TIMEZONE = 'Asia/Dhaka';
    private const PAGE_SIZE = 20;
    private const LIST_LIMIT = 50;
    /** What a dropshipper pressed on the recommended product => how it is called here. */
    private const RECOMMENDATION_ANSWERS = ['run' => 'will_run_ads', 'help' => 'needs_help', 'running' => 'ad_is_running', 'no' => 'not_interested_or_stopped'];

    public function __construct(
        private OrderAccountingService $accounting,
        private AdminMoneyBoardService $moneyBoard,
        private CashflowReportService $cashflow,
        private ActivityReportService $activity,
    ) {
    }

    private function tools(): array
    {
        $page = ['type' => 'integer', 'minimum' => 1, 'description' => 'Page number, starting at 1.'];
        $dates = fn (string $default) => [
            'from' => ['type' => 'string', 'format' => 'date', 'description' => "First day, YYYY-MM-DD, Bangladesh time. {$default}"],
            'to' => ['type' => 'string', 'format' => 'date', 'description' => 'Last day, YYYY-MM-DD, Bangladesh time. Default today.'],
        ];
        $dateRules = ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']];
        $pageRule = ['page' => ['nullable', 'integer', 'min:1', 'max:1000']];

        return [
            'business_summary' => [
                'method' => 'businessSummary',
                'title' => 'Business summary',
                'description' => 'Orders placed in a period with their current status, sales without cancelled orders, the same numbers for the period just before, new dropshippers, and what is waiting for the admin now.',
                'properties' => $dates('Default today.'),
                'rules' => $dateRules,
            ],
            'cash_flow' => [
                'method' => 'cashFlow',
                'title' => 'Cash flow',
                'description' => 'Cash that came in and went out of ResellerBrain\'s own accounts in a period, by kind, the balance, the admin\'s income, and who the money in hand belongs to. Same numbers as the Cashflow page.',
                'properties' => $dates('Default the first day of this month.'),
                'rules' => $dateRules,
            ],
            'money_to_settle' => [
                'method' => 'moneyToSettle',
                'title' => 'Who will give money to whom',
                'description' => 'As of now: which vendors and dropshippers the admin will give money to, which will give money to the admin, how much is still with CarryBee, and the admin\'s income. Same numbers as the dashboard\'s money board.',
                'properties' => [],
                'rules' => [],
            ],
            'list_orders' => [
                'method' => 'listOrders',
                'title' => 'List orders',
                'description' => 'Orders of all dropshippers, newest first, with status, dropshipper, vendor, products and total, plus how many match and their sum.',
                'properties' => [
                    'status' => ['type' => 'string', 'description' => 'Order status name, for example Pending, Shipped, Delivered, Returned or Cancelled.'],
                    'search' => ['type' => 'string', 'description' => 'Order number, courier tracking id or product name.'],
                    'dropshipper_id' => ['type' => 'integer', 'description' => 'Only this dropshipper (id from list_dropshippers).'],
                    'vendor_id' => ['type' => 'integer', 'description' => 'Only orders with products of this vendor.'],
                    'page' => $page,
                ] + $dates('Default: no limit.'),
                'rules' => [
                    'status' => ['nullable', 'string', 'max:60'],
                    'search' => ['nullable', 'string', 'max:100'],
                    'dropshipper_id' => ['nullable', 'integer', 'min:1'],
                    'vendor_id' => ['nullable', 'integer', 'min:1'],
                ] + $dateRules + $pageRule,
            ],
            'get_order' => [
                'method' => 'getOrder',
                'title' => 'Get one order',
                'description' => 'One order with its products, courier progress and how the money is split between vendor, dropshipper, CarryBee and admin.',
                'properties' => ['order_number' => ['type' => 'string', 'description' => 'Order number, for example ORD-20261210-ABC123.']],
                'required' => ['order_number'],
                'rules' => ['order_number' => ['required', 'string', 'max:60']],
            ],
            'list_dropshippers' => [
                'method' => 'listDropshippers',
                'title' => 'List dropshippers',
                'description' => 'Dropshippers with their number of orders, order total in a period and last order date. Can show who stopped ordering or never ordered.',
                'properties' => [
                    'search' => ['type' => 'string', 'description' => 'Name or id.'],
                    'group' => ['type' => 'string', 'enum' => ['all', 'stopped_ordering', 'never_ordered'], 'description' => 'stopped_ordering: ordered before, but not in the last quiet_days days. Default all.'],
                    'quiet_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365, 'description' => 'For stopped_ordering. Default 30.'],
                    'sort' => ['type' => 'string', 'enum' => ['most_orders', 'newest', 'last_order'], 'description' => 'most_orders counts orders in the period. Default most_orders.'],
                    'page' => $page,
                ] + $dates('For the order count and total. Default: no limit.'),
                'rules' => [
                    'search' => ['nullable', 'string', 'max:100'],
                    'group' => ['nullable', 'in:all,stopped_ordering,never_ordered'],
                    'quiet_days' => ['nullable', 'integer', 'min:1', 'max:365'],
                    'sort' => ['nullable', 'in:most_orders,newest,last_order'],
                ] + $dateRules + $pageRule,
            ],
            'list_product_clickers' => [
                'method' => 'listProductClickers',
                'title' => 'List product clickers',
                'description' => 'Dropshippers who opened products in a period, with how often, their top 5 products, their orders and failed order attempts. Use it to find people to follow up: by default only those who never ordered. The clicks are the "product clicks" of activity_report; clicks_of_everyone shows how they split between dropshippers, other accounts and visitors.',
                'properties' => [
                    'group' => ['type' => 'string', 'enum' => ['all', 'no_order_in_period', 'never_ordered'], 'description' => 'Default never_ordered; with dropshipper_id the default is all. A cancelled order counts as an order.'],
                    'dropshipper_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this dropshipper (id from list_dropshippers).'],
                    'sort' => ['type' => 'string', 'enum' => ['most_clicks', 'latest_click'], 'description' => 'Default most_clicks.'],
                    'page' => $page,
                ] + $dates('Default 29 days before the last day, so 30 days in all.'),
                'rules' => [
                    'group' => ['nullable', 'in:all,no_order_in_period,never_ordered'],
                    'dropshipper_id' => ['nullable', 'integer', 'min:1'],
                    'sort' => ['nullable', 'in:most_clicks,latest_click'],
                ] + $dateRules + $pageRule,
            ],
            'list_product_recommendations' => [
                'method' => 'listProductRecommendations',
                'title' => 'List product recommendations',
                'description' => 'Products our team recommended to dropshippers to run ads with (campaign products): how many, to whom, who opened or answered, and what they answered. The totals and by_product cover everybody in the chosen period; the list below them follows the response filter, latest answers first.',
                'properties' => [
                    'response' => ['type' => 'string', 'enum' => ['all', 'answered', 'no_answer', ...array_values(self::RECOMMENDATION_ANSWERS)], 'description' => 'Which rows to list. Default all.'],
                    'dropshipper_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this dropshipper (id from list_dropshippers).'],
                    'product_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only this product (id from list_products).'],
                    'page' => $page,
                ] + $dates('Counts the day the product was recommended. Default: all recommendations so far.'),
                'rules' => [
                    'response' => ['nullable', 'in:all,answered,no_answer,' . implode(',', self::RECOMMENDATION_ANSWERS)],
                    'dropshipper_id' => ['nullable', 'integer', 'min:1'],
                    'product_id' => ['nullable', 'integer', 'min:1'],
                ] + $dateRules + $pageRule,
            ],
            'list_products' => [
                'method' => 'listProducts',
                'title' => 'List products',
                'description' => 'Products with vendor, vendor price, admin price, stock and pieces sold in a period (cancelled and returned orders left out). Use sort best_selling, or stock_below to find low stock.',
                'properties' => [
                    'search' => ['type' => 'string', 'description' => 'Words from the name, or a product code such as p495v63.'],
                    'vendor_id' => ['type' => 'integer', 'description' => 'Only this vendor\'s products.'],
                    'stock_below' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only products with less stock than this.'],
                    'sort' => ['type' => 'string', 'enum' => ['best_selling', 'lowest_stock', 'newest'], 'description' => 'Default best_selling.'],
                    'page' => $page,
                ] + $dates('For pieces sold. Default 29 days before the last day.'),
                'rules' => [
                    'search' => ['nullable', 'string', 'max:100'],
                    'vendor_id' => ['nullable', 'integer', 'min:1'],
                    'stock_below' => ['nullable', 'integer', 'min:1', 'max:1000000'],
                    'sort' => ['nullable', 'in:best_selling,lowest_stock,newest'],
                ] + $dateRules + $pageRule,
            ],
            'carrybee_problems' => [
                'method' => 'carrybeeProblems',
                'title' => 'CarryBee problems',
                'description' => 'What does not match between CarryBee\'s invoices and our records: payouts that were too high or too low, return charges nobody was chosen to pay, and invoice lines without an order.',
                'properties' => [],
                'rules' => [],
            ],
            'activity_report' => [
                'method' => 'activityReport',
                'title' => 'Activity report',
                'description' => 'How many people signed in, registered, opened products, ordered, asked for a withdrawal and so on, in one day, week (Saturday to Friday) or month.',
                'properties' => [
                    'period' => ['type' => 'string', 'enum' => ['day', 'week', 'month'], 'description' => 'Default day.'],
                    'date' => ['type' => 'string', 'format' => 'date', 'description' => 'Any day inside the period, YYYY-MM-DD. Default today.'],
                ],
                'rules' => ['period' => ['nullable', 'in:day,week,month'], 'date' => ['nullable', 'date_format:Y-m-d']],
            ],
        ] + $this->adJobTools($page, $pageRule, $dates, $dateRules) + $this->potentialTools($page, $pageRule, $dates, $dateRules) + $this->peopleTools($page, $pageRule);
    }

    private function businessSummary(array $input): array
    {
        [$from, $to] = $this->period($input);
        $days = (int) round($from->diffInDays($to)); // $to is the last second of the last day
        $before = [$from->copy()->subDays($days), $from->copy()->subSecond()];
        $statuses = OrderStatus::pluck('name', 'id');

        return [
            'period' => $this->periodText($from, $to),
            'orders' => $this->orderNumbers($from, $to),
            'current_status_of_these_orders' => Order::whereBetween('created_at', $this->utc($from, $to))->toBase()->selectRaw('status, COUNT(*) as n')
                ->groupBy('status')->orderByDesc('n')->pluck('n', 'status')->mapWithKeys(fn ($n, $id) => [$statuses[$id] ?? "Status {$id}" => (int) $n])->all(),
            'period_before' => $this->periodText(...$before) + $this->orderNumbers(...$before),
            'dropshippers' => [
                'new' => User::where('user_type', 'dropshipper')->whereBetween('created_at', $this->utc($from, $to))->count(),
                'who_ordered' => Order::whereBetween('created_at', $this->utc($from, $to))->distinct()->count('user_id'),
                'total' => User::where('user_type', 'dropshipper')->count(),
            ],
            'waiting_for_the_admin_now' => [
                'pending_orders' => Order::where('status', Order::STATUS_PENDING)->count(),
                'withdraw_requests' => WithdrawRequest::where('status', 'pending')->count(),
                'withdraw_amount' => (float) WithdrawRequest::where('status', 'pending')->sum('amount'),
                'wallet_topups_to_check' => WalletTopup::where('status', 'pending')->count(),
            ],
        ];
    }

    private function orderNumbers(Carbon $from, Carbon $to): array
    {
        $orders = fn () => Order::whereBetween('created_at', $this->utc($from, $to));

        return [
            'placed' => $orders()->count(),
            'cancelled' => $orders()->where('status', Order::STATUS_CANCELLED)->count(),
            'sales_without_cancelled' => round((float) $orders()->where('status', '!=', Order::STATUS_CANCELLED)->sum('total'), 2),
        ];
    }

    private function cashFlow(array $input): array
    {
        $r = $this->cashflow->build($input['from'] ?? null, $input['to'] ?? null);
        $kinds = fn (array $rows) => collect($rows)->filter(fn ($c) => $c['count'] > 0)
            ->map(fn ($c) => ['kind' => $c['label'], 'amount' => $c['amount'], 'entries' => $c['count']])->values()->all();
        $sum = $r['summary'];

        return [
            'period' => ['from' => $r['period']['from'], 'to' => $r['period']['to']],
            'balance_at_start' => $sum['opening_balance'],
            'cash_in' => $sum['cash_in'],
            'cash_out' => $sum['cash_out'],
            'balance_at_end' => $sum['closing_balance'],
            'cash_in_by_kind' => $kinds($r['cash_in']),
            'cash_out_by_kind' => $kinds($r['cash_out']),
            'income' => $r['income'],
            'money_in_hand_now' => $this->positionLines($r['position']),
            'latest_entries' => array_map(fn ($e) => [
                'date' => $e['date'], 'direction' => $e['direction'], 'kind' => $e['label'], 'with' => $e['party'], 'amount' => $e['amount'],
            ], array_slice($r['entries'], 0, 20)),
        ];
    }

    private function moneyToSettle(): array
    {
        $b = $this->moneyBoard->cached();
        $people = fn (array $rows) => ['count' => count($rows), 'largest_first' => array_map(
            fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'orders' => $p['orders'], 'amount' => $p['amount']], array_slice($rows, 0, self::LIST_LIMIT))];
        $done = $b['completed'];
        unset($done['income_by_day']);

        return [
            'as_of' => $this->time($b['generated_at']),
            'admin_will_give' => $b['owes']['admin_owes'],
            'admin_will_get' => $b['owes']['owed_to_admin'],
            'admin_will_give_to_vendors' => $people($b['owes']['admin_owes_vendors']),
            'admin_will_give_to_dropshippers' => $people($b['owes']['admin_owes_dropshippers']),
            'vendors_will_give_to_admin' => $people($b['owes']['vendors_owe_admin']),
            'dropshippers_will_give_to_admin' => $people($b['owes']['dropshippers_owe_admin']),
            'delivered_waiting_for_carrybee_to_pay' => $b['waiting_carrybee'],
            'carrybee_paid_not_fully_settled' => $b['settling'],
            'fully_settled_orders' => $done,
        ];
    }

    private function listOrders(array $input): array|string
    {
        $statuses = OrderStatus::pluck('name', 'id');
        $query = Order::query();
        if (isset($input['status'])) {
            $wanted = mb_strtolower(trim($input['status']));
            $ids = $statuses->filter(fn ($name) => mb_strtolower($name) === $wanted)->keys();
            if ($ids->isEmpty()) {
                return 'There is no such status. Use one of: ' . $statuses->implode(', ') . '.';
            }
            $query->whereIn('status', $ids);
        }
        $this->limitDates($query, $input);
        if (isset($input['dropshipper_id'])) {
            $query->where('user_id', $input['dropshipper_id']);
        }
        if (isset($input['vendor_id'])) {
            $query->whereHas('items.product', fn ($p) => $p->where('vendor_id', $input['vendor_id']));
        }
        if (isset($input['search'])) {
            $like = $this->like($input['search']);
            $query->where(fn ($q) => $q->where('order_number', 'like', $like)
                ->orWhereHas('items', fn ($i) => $i->where('product_name', 'like', $like))
                ->orWhereHas('deliveryInformation', fn ($d) => $d->where('consignment_id', 'like', $like)));
        }

        $sum = (float) (clone $query)->sum('total');
        $found = $query->with(['user:id,name', 'deliveryInformation', 'items:id,order_id,product_id,product_name,qty', 'items.product:id,vendor_id', 'items.product.vendor:id,shop_name'])
            ->latest()->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return $this->pageOf($found) + [
            'total_of_all_matching' => round($sum, 2),
            'orders' => $found->getCollection()->map(fn (Order $o) => $this->orderLine($o, $statuses[$o->getAttributes()['status']] ?? null))->all(),
        ];
    }

    private function getOrder(array $input): array|string
    {
        $order = Order::where('order_number', trim($input['order_number'], " #\t\n"))->first();
        if (!$order) {
            return 'There is no order with this number. Use list_orders to find it.';
        }
        $b = $this->accounting->calculateOrderStakeBreakdown($order);
        $vendorGives = (float) $b['supplier']['supplier_owes_platform'];
        $courier = $order->deliveryInformation;

        return $this->orderLine($order, OrderStatus::whereKey($order->getAttributes()['status'])->value('name')) + [
            'money' => [
                'customer_paid_to_courier' => $b['courier']['collectable_amount'],
                'carrybee_fees' => $b['courier']['total_courier_fee'],
                'vendor_price' => $b['supplier']['vendor_price'],
                'dropshipper_profit' => $b['dropshipper']['profit'],
                'admin_profit' => $b['platform']['net_profit'],
                'courier_account_of' => $b['has_own_delivery_account'] ? 'vendor' : 'admin',
                'vendor_will_give_to_admin' => max(0.0, $vendorGives),
                'admin_will_give_to_vendor' => $b['has_own_delivery_account'] ? max(0.0, -$vendorGives) : (float) $b['supplier']['platform_owes_supplier'],
                'vendor_settled' => $b['supplier']['is_settled'],
                'dropshipper_settled' => $b['dropshipper']['is_settled'],
                'from_carrybee_final_invoice' => $b['carrybee']['reconciled'],
            ],
            'courier' => $courier?->consignment_id ? [
                'tracking_id' => $courier->consignment_id,
                'latest_update' => $courier->courier_stage ? (config('carrybee.event_labels')[$courier->courier_stage] ?? $courier->courier_stage) : null,
                'updated_at' => $this->time($courier->courier_stage_at),
            ] : null,
        ];
    }

    private function listDropshippers(array $input): array
    {
        $inPeriod = function ($q) use ($input) {
            $this->limitDates($q, $input);
            $q->where('status', '!=', Order::STATUS_CANCELLED);
        };
        $query = User::where('user_type', 'dropshipper')->select(['id', 'name', 'banned', 'created_at'])
            ->withCount(['orders as period_orders' => $inPeriod, 'orders'])
            ->withSum(['orders as period_total' => $inPeriod], 'total')
            ->withMax('orders', 'created_at');

        if (isset($input['search'])) {
            $term = trim($input['search']);
            $query->where(fn ($q) => $q->where('name', 'like', $this->like($term))->when(ctype_digit($term), fn ($w) => $w->orWhere('id', (int) $term)));
        }
        $quiet = (int) ($input['quiet_days'] ?? 30);
        match ($input['group'] ?? 'all') {
            'stopped_ordering' => $query->has('orders')->whereDoesntHave('orders', fn ($q) => $q->where('created_at', '>=', now()->subDays($quiet))),
            'never_ordered' => $query->doesntHave('orders'),
            default => null,
        };
        match ($input['sort'] ?? 'most_orders') {
            'newest' => $query->orderByDesc('created_at'),
            'last_order' => $query->orderByDesc('orders_max_created_at'),
            default => $query->orderByDesc('period_orders'),
        };
        $found = $query->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return $this->pageOf($found) + ['dropshippers' => $found->getCollection()->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'active_account' => (int) $u->banned === 0,
            'joined' => $this->time($u->created_at),
            'orders_in_period_without_cancelled' => (int) $u->period_orders,
            'order_total_in_period' => round((float) $u->period_total, 2),
            'orders_ever' => (int) $u->orders_count,
            'last_order' => $this->time($u->orders_max_created_at),
        ])->all()];
    }

    private function listProductClickers(array $input): array
    {
        [$from, $to] = $this->last30Days($input);
        $between = $this->utc($from, $to);
        $inPeriod = fn ($q) => $q->whereBetween('orders.created_at', $between);
        $cancelled = fn ($q) => $q->where('orders.status', Order::STATUS_CANCELLED);
        $clicks = ProductClicks::whereBetween('created_at', $between)->whereNotNull('clicked_by')->groupBy('clicked_by')
            ->selectRaw('clicked_by, COUNT(*) as clicks, COUNT(DISTINCT product_id) as products, MIN(created_at) as first_click, MAX(created_at) as last_click');

        $query = User::where('user_type', 'dropshipper')->joinSub($clicks, 'c', 'c.clicked_by', '=', 'users.id')
            ->select(['users.id', 'users.name', 'users.banned', 'users.created_at', 'c.clicks', 'c.products', 'c.first_click', 'c.last_click'])
            ->withCount([
                'orders', 'orders as cancelled_orders' => $cancelled, 'orders as period_orders' => $inPeriod,
                'orders as period_cancelled' => fn ($q) => $cancelled($inPeriod($q)),
            ])->withMax('orders', 'created_at');
        if (isset($input['dropshipper_id'])) {
            $query->where('users.id', $input['dropshipper_id']);
        }
        match ($input['group'] ?? (isset($input['dropshipper_id']) ? 'all' : 'never_ordered')) {
            'never_ordered' => $query->doesntHave('orders'),
            'no_order_in_period' => $query->whereDoesntHave('orders', $inPeriod),
            default => null,
        };
        $found = $query->orderByDesc(($input['sort'] ?? 'most_clicks') === 'latest_click' ? 'c.last_click' : 'c.clicks')
            ->orderByDesc('c.last_click')->orderByDesc('users.id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        $ids = $found->getCollection()->pluck('id');
        $top = ProductClicks::whereIn('clicked_by', $ids)->whereBetween('product_clicks.created_at', $between)->whereNotNull('product_id')
            ->leftJoin('products', 'products.id', '=', 'product_clicks.product_id')
            ->groupBy('clicked_by', 'product_id', 'products.name', 'products.sku', 'products.vendor_id')
            ->selectRaw('clicked_by, product_id, products.name, products.sku, products.vendor_id, COUNT(*) as clicks')
            ->orderByDesc('clicks')->orderByDesc('product_id')->toBase()->get()->groupBy('clicked_by');
        $failed = OrderErrorLog::whereIn('user_id', $ids)->whereBetween('created_at', $between)
            ->selectRaw('user_id, message as reason, COUNT(*) as times')->groupBy('user_id', 'message')->toBase()->get()->groupBy('user_id');
        $stopped = CheckoutAttempt::whereIn('user_id', $ids)->whereBetween('created_at', $between)->where('outcome', CheckoutAttempt::OUTCOME_BLOCKED)
            ->selectRaw('user_id, block_reason as reason, COUNT(*) as times')->groupBy('user_id', 'block_reason')->toBase()->get()->groupBy('user_id');

        return ['period' => $this->periodText($from, $to), 'clicks_of_everyone' => $this->clicksOfEveryone($from, $to)] + $this->pageOf($found) + [
            'dropshippers' => $found->getCollection()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'active_account' => (int) $u->banned === 0,
                'joined' => $this->time($u->created_at),
                'clicks' => (int) $u->clicks,
                'different_products' => (int) $u->products,
                'first_click' => $this->time($u->first_click),
                'last_click' => $this->time($u->last_click),
                'top_products' => $top->get($u->id, collect())->take(5)->map(fn ($p) => [
                    'id' => (int) $p->product_id,
                    'name' => $p->name ?? 'Deleted product',
                    'sku' => $p->sku ?: ($p->vendor_id ? "p{$p->product_id}v{$p->vendor_id}" : null),
                    'clicks' => (int) $p->clicks,
                ])->values()->all(),
                'orders_in_period' => (int) $u->period_orders,
                'cancelled_in_period' => (int) $u->period_cancelled,
                'orders_ever' => (int) $u->orders_count,
                'cancelled_ever' => (int) $u->cancelled_orders,
                'last_order' => $this->time($u->orders_max_created_at),
                'failed_order_attempts' => $this->attempts($failed->get($u->id, collect())),
                'stopped_by_the_order_form' => $this->attempts($stopped->get($u->id, collect())),
            ])->all(),
        ];
    }

    /** The "product clicks" line of the activity report for these days, split by who clicked. */
    private function clicksOfEveryone(Carbon $from, Carbon $to): array
    {
        $who = "CASE WHEN a.uid IS NULL THEN 'visitor' WHEN u.user_type = 'dropshipper' THEN 'dropshipper' ELSE 'other' END";
        $rows = DB::query()->fromSub($this->activity->source('product_clicks', $from, $to), 'a')->leftJoin('users as u', 'u.id', '=', 'a.uid')
            ->selectRaw("{$who} as who, COUNT(*) as clicks, COUNT(DISTINCT a.uid) as people")->groupByRaw($who)->get()->keyBy('who');
        $count = fn (string $key) => ['people' => (int) ($rows[$key]->people ?? 0), 'clicks' => (int) ($rows[$key]->clicks ?? 0)];

        return [
            'total_as_in_activity_report' => ['people' => (int) $rows->sum('people'), 'clicks' => (int) $rows->sum('clicks')],
            'dropshippers' => $count('dropshipper'),
            'other_accounts' => $count('other') + ['meaning' => 'Admins, vendors, marketers and removed accounts.'],
            'visitors_not_signed_in' => ['clicks' => $count('visitor')['clicks']],
        ];
    }

    /** @param Collection $rows reason and times, one row per saved text */
    private function attempts(Collection $rows): array
    {
        $reasons = $rows->groupBy(fn ($r) => $this->failReason($r->reason) ?? 'No reason saved')->map(fn ($same) => (int) $same->sum('times'))->sortDesc();

        return ['times' => $reasons->sum(), 'reasons' => $reasons->take(5)->map(fn ($times, $reason) => ['reason' => $reason, 'times' => $times])->values()->all()];
    }

    /** Checkout saves "what | Errors: {json}" or "what | exception". An exception can hold the customer's details, so it is left out. */
    private function failReason(?string $saved): ?string
    {
        [$what, $detail] = explode(' | ', (string) $saved, 2) + [1 => ''];
        $errors = str_starts_with($detail, 'Errors: ') ? json_decode(substr($detail, 8), true) : null;

        return PrivateText::clean($what . (is_array($errors) ? ': ' . implode(' ', Arr::flatten($errors)) : ''), 300);
    }

    private function listProductRecommendations(array $input): array
    {
        $table = (new ProductCampaignDropshipper())->getTable();
        $all = ProductCampaignDropshipper::query()
            ->when(isset($input['from']), fn ($q) => $q->where("{$table}.created_at", '>=', $this->day($input['from'])->utc()))
            ->when(isset($input['to']), fn ($q) => $q->where("{$table}.created_at", '<=', $this->day($input['to'])->endOfDay()->utc()))
            ->when(isset($input['dropshipper_id']), fn ($q) => $q->where("{$table}.user_id", $input['dropshipper_id']))
            ->when(isset($input['product_id']), fn ($q) => $q->where("{$table}.product_id", $input['product_id']));

        $sums = 'COUNT(*) as recommended, COUNT(DISTINCT user_id) as people, COUNT(DISTINCT product_id) as products, COALESCE(SUM(sent_count), 0) as messages, COUNT(seen_at) as seen, COUNT(answer) as answered';
        foreach (array_keys(self::RECOMMENDATION_ANSWERS) as $answer) {
            $sums .= ", COALESCE(SUM(CASE WHEN answer = '{$answer}' THEN 1 ELSE 0 END), 0) as answer_{$answer}";
        }
        $responses = fn ($row) => collect(self::RECOMMENDATION_ANSWERS)->mapWithKeys(fn ($name, $answer) => [$name => (int) $row->{"answer_{$answer}"}])->all()
            + ['no_answer' => (int) $row->recommended - (int) $row->answered];
        $total = (clone $all)->selectRaw($sums)->toBase()->first();
        $products = (clone $all)->selectRaw("product_id, {$sums}")->groupBy('product_id')->orderByDesc('recommended')->orderByDesc('product_id')->limit(self::LIST_LIMIT)->toBase()->get();
        $names = Product::whereIn('id', $products->pluck('product_id'))->pluck('name', 'id');

        $response = $input['response'] ?? 'all';
        match ($response) {
            'all' => null,
            'answered' => $all->whereNotNull('answer'),
            'no_answer' => $all->whereNull('answer'),
            default => $all->where('answer', array_search($response, self::RECOMMENDATION_ANSWERS, true)),
        };
        // Their own orders of that same product after it was recommended, without cancelled ones.
        $orders = Order::query()->selectRaw('COUNT(DISTINCT orders.id)')->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->whereColumn('orders.user_id', "{$table}.user_id")->whereColumn('order_items.product_id', "{$table}.product_id")
            ->whereColumn('orders.created_at', '>=', "{$table}.created_at")->where('orders.status', '!=', Order::STATUS_CANCELLED);
        $found = $all->with(['user:id,name', 'product:id,name'])->select("{$table}.*")->selectSub($orders, 'orders_after')
            ->orderByRaw('CASE WHEN answered_at IS NULL THEN 1 ELSE 0 END')->orderByDesc('answered_at')->orderByDesc("{$table}.id")
            ->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return [
            'period' => ['from' => $input['from'] ?? 'the beginning', 'to' => $input['to'] ?? 'now'],
            'totals' => [
                'recommendations' => (int) $total->recommended,
                'dropshippers' => (int) $total->people,
                'different_products' => (int) $total->products,
                'app_messages_sent' => (int) $total->messages,
                'seen_on_dashboard' => (int) $total->seen,
                'answered' => (int) $total->answered,
                'answered_percent' => $total->recommended ? round($total->answered * 100 / $total->recommended, 1) : 0,
                'responses' => $responses($total),
            ],
            'meaning' => 'One recommendation is one product for one dropshipper; it shows on their dashboard at once, and the team can also send it as an app message, more than once. Only the last answer is kept. Recommendations the team removed are not counted.',
            'by_product' => $products->map(fn ($p) => [
                'id' => (int) $p->product_id,
                'name' => $names[$p->product_id] ?? 'Deleted product',
                'recommended_to' => (int) $p->recommended,
                'seen' => (int) $p->seen,
                'answered' => (int) $p->answered,
                'responses' => $responses($p),
            ])->all(),
        ] + $this->pageOf($found) + [
            'recommendations' => $found->getCollection()->map(fn (ProductCampaignDropshipper $r) => [
                'dropshipper' => ['id' => $r->user_id, 'name' => $r->user?->name ?? 'Deleted account'],
                'product' => ['id' => (int) $r->product_id, 'name' => $r->product?->name ?? 'Deleted product'],
                'recommended_at' => $this->time($r->created_at),
                'app_messages_sent' => $r->sent_count,
                'last_message_at' => $this->time($r->last_sent_at),
                'seen_at' => $this->time($r->seen_at),
                'response' => self::RECOMMENDATION_ANSWERS[$r->answer] ?? 'no_answer',
                'answered_at' => $this->time($r->answered_at),
                'status_set_in_admin' => $r->status,
                'orders_of_it_since_then' => (int) $r->orders_after,
            ])->all(),
        ];
    }

    private function listProducts(array $input): array
    {
        [$from, $to] = $this->last30Days($input);
        $sold = OrderItem::selectRaw('COALESCE(SUM(order_items.qty), 0)')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereColumn('order_items.product_id', 'products.id')
            ->whereNotIn('orders.status', Order::CARRYBEE_NON_PAYABLE_STATUSES)
            ->whereBetween('orders.created_at', $this->utc($from, $to));
        $query = Product::query()->select(['id', 'name', 'sku', 'vendor_id', 'unit_price', 'admin_price', 'current_stock', 'published', 'approved'])
            ->selectSub($sold, 'sold')->with('vendor:id,shop_name');

        foreach (preg_split('/\s+/u', trim($input['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $id = preg_match('/^p(\d+)v\d*$/i', $word, $m) ? (int) $m[1] : null;
            $query->where(fn ($q) => $q->where('name', 'like', $this->like($word))->orWhere('sku', 'like', $this->like($word))->when($id, fn ($w) => $w->orWhere('id', $id)));
        }
        if (isset($input['vendor_id'])) {
            $query->where('vendor_id', $input['vendor_id']);
        }
        if (isset($input['stock_below'])) {
            $query->where('current_stock', '<', (int) $input['stock_below']);
        }
        match ($input['sort'] ?? 'best_selling') {
            'lowest_stock' => $query->orderBy('current_stock'),
            'newest' => null,
            default => $query->orderByDesc('sold'),
        };
        $found = $query->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return ['pieces_sold_in' => $this->periodText($from, $to)] + $this->pageOf($found) + ['products' => $found->getCollection()->map(fn (Product $p) => [
            'id' => $p->id,
            'code' => $p->sku ?: "p{$p->id}v{$p->vendor_id}",
            'name' => $p->name,
            'vendor' => ['id' => $p->vendor_id, 'name' => $p->vendor?->shop_name],
            'vendor_price' => (float) $p->unit_price,
            'admin_price' => (float) $p->admin_price,
            'stock' => (int) $p->current_stock,
            'pieces_sold' => (int) $p->sold,
            'on_sale' => (bool) $p->published && (bool) $p->approved,
        ])->all()];
    }

    private function carrybeeProblems(): array
    {
        $flags = PayoutFlag::where('status', PayoutFlag::STATUS_OPEN);
        $undecided = OrderReturnPenalty::whereNull('payer')->where('amount', '>', 0);
        $lost = CarrybeeInvoiceLine::whereNull('order_id');

        return [
            'payouts_that_do_not_match' => ['count' => (clone $flags)->count(), 'latest' => $flags->with('order:id,order_number')->latest('id')->limit(self::LIST_LIMIT)->get()
                ->map(fn (PayoutFlag $f) => ['order_number' => $f->order?->order_number, 'party' => $f->party, 'problem' => $f->flag, 'paid_or_locked' => $f->recorded, 'correct' => $f->correct, 'difference' => $f->difference])->all()],
            'return_charges_without_a_payer' => ['count' => (clone $undecided)->count(), 'total' => round((float) (clone $undecided)->sum('amount'), 2),
                'latest' => $undecided->with('order:id,order_number')->latest('id')->limit(self::LIST_LIMIT)->get()->map(fn (OrderReturnPenalty $p) => ['order_number' => $p->order?->order_number, 'amount' => $p->amount])->all()],
            'invoice_lines_without_an_order' => ['count' => (clone $lost)->count(), 'latest' => $lost->latest('id')->limit(self::LIST_LIMIT)->get()
                ->map(fn (CarrybeeInvoiceLine $l) => ['carrybee_invoice' => $l->invoice_id, 'tracking_id' => $l->consignment_id, 'collected' => $l->collected, 'fee' => $l->total_fee])->all()],
            'paid_by_carrybee_but_invoice_not_read_yet' => $this->moneyBoard->cached()['alerts']['paid_not_synced'],
        ];
    }

    private function activityReport(array $input): array
    {
        $r = $this->activity->report($input['period'] ?? 'day', $input['date'] ?? null);

        return [
            'period' => ['from' => $this->time($r['from']), 'to' => $this->time($r['to'])],
            'activities' => array_map(fn ($line) => ['what' => str_replace('_', ' ', $line['key']), 'times' => $line['events'], 'people' => $line['users'], 'points' => $line['points']], $r['lines']),
            'total_points' => $r['points'],
            'points_meaning' => 'Each activity gives points (an order 5, a product opened 1 ...), so days can be compared. Our own team gives none.',
        ];
    }

    // --- helpers ---

    private function orderLine(Order $order, ?string $status): array
    {
        $vendor = $order->items->first()?->product?->vendor;

        return [
            'order_number' => $order->order_number,
            'date' => $this->time($order->created_at),
            'status' => $status,
            'dropshipper' => ['id' => $order->user_id, 'name' => $order->user?->name],
            'vendor' => $vendor ? ['id' => $vendor->id, 'name' => $vendor->shop_name] : null,
            'district' => $order->district,
            'products' => $order->items->map(fn ($i) => ['name' => $i->product_name, 'quantity' => (int) $i->qty])->all(),
            'total' => (float) $order->total,
            'link' => $this->website("admin-panel/orders/{$order->id}"),
        ];
    }

    private function pageOf($found): array
    {
        return ['total_found' => $found->total(), 'page' => $found->currentPage(), 'pages' => $found->lastPage()];
    }

    private function like(string $text): string
    {
        return '%' . addcslashes(trim($text), '%_\\') . '%';
    }

    private function day(?string $date): Carbon
    {
        return $date ? Carbon::createFromFormat('!Y-m-d', $date, self::TIMEZONE) : Carbon::now(self::TIMEZONE)->startOfDay();
    }

    /** @return array{0: Carbon, 1: Carbon} whole days, Bangladesh time; both default to today */
    private function period(array $input): array
    {
        $to = $this->day($input['to'] ?? $input['from'] ?? null);
        $from = isset($input['from']) ? $this->day($input['from']) : $to->copy();
        if (isset($input['from']) && !isset($input['to'])) {
            $to = $this->day(null)->max($from);
        }

        return $from->gt($to) ? [$to, $from->copy()->endOfDay()] : [$from, $to->copy()->endOfDay()];
    }

    /** @return array{0: Carbon, 1: Carbon} whole days, Bangladesh time; "to" defaults to today, "from" to 29 days before it */
    private function last30Days(array $input): array
    {
        $to = $this->day($input['to'] ?? null)->endOfDay();
        $from = isset($input['from']) ? $this->day($input['from']) : $to->copy()->startOfDay()->subDays(29);

        return $from->gt($to) ? [$to->copy()->startOfDay(), $from->copy()->endOfDay()] : [$from, $to];
    }

    private function periodText(Carbon $from, Carbon $to): array
    {
        return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    }

    private function utc(Carbon $from, Carbon $to): array
    {
        return [$from->copy()->utc(), $to->copy()->utc()];
    }

    private function limitDates($query, array $input): void
    {
        if (isset($input['from'])) {
            $query->where('orders.created_at', '>=', $this->day($input['from'])->utc());
        }
        if (isset($input['to'])) {
            $query->where('orders.created_at', '<=', $this->day($input['to'])->endOfDay()->utc());
        }
    }

    /** The cash position; the lists of names are in money_to_settle. */
    private function positionLines(array $position): array
    {
        $lines = fn (array $rows) => array_map(fn ($r) => ['what' => $r['label'], 'amount' => $r['amount'], 'meaning' => $r['hint']], $rows);

        return [
            'cash_balance' => $position['cash_balance'],
            'belongs_to_others' => $lines($position['belongs_to_others']),
            'belongs_to_others_total' => $position['belongs_to_others_total'],
            'own_money' => $position['platform_own'],
            'coming_in' => $lines($position['coming_in']),
            'coming_in_total' => $position['coming_in_total'],
            'own_money_after_all_is_settled' => $position['platform_after_all_settled'],
            'going_out_soon' => $lines($position['going_out_soon']),
            'note' => $position['note'],
        ];
    }
}
