<?php

namespace App\Service\Connector;

use App\Http\Controllers\PartnerApiController;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PartnerStore;
use App\Models\Product;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Service\OrderAccountingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What Claude can look up for a signed-in dropshipper. Read-only. Orders and wallet always start from $user,
 * never from an id Claude sends. Supplier prices, supplier names and customers' phone/address are left out.
 */
class ConnectorTools
{
    use ConnectorToolSet;

    private const TIMEZONE = 'Asia/Dhaka';
    private const PAGE_SIZE = 10;
    /** Made by the website project: node scripts/partner-guide-for-claude.mjs. Do not edit it by hand. */
    private const WEBSITE_GUIDE = 'guides/partner-api.md';

    public function __construct(private OrderAccountingService $accounting)
    {
    }

    private function tools(): array
    {
        $topics = array_keys($this->websiteTopics());
        $page = ['type' => 'integer', 'minimum' => 1, 'description' => 'Page number, starting at 1.'];
        $date = fn (string $which) => ['type' => 'string', 'format' => 'date', 'description' => "{$which} order date, YYYY-MM-DD, Bangladesh time."];

        return [
            'search_products' => [
                'method' => 'searchProducts',
                'title' => 'Search products',
                'description' => 'Search the ResellerBrain products a dropshipper can sell. Returns product code, the price the dropshipper pays, the maximum selling price, and stock.',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Words from the product name, or a product code such as p495v63.'],
                    'category_id' => ['type' => 'integer', 'description' => 'Category id from list_categories. Includes its sub-categories.'],
                    'min_price' => ['type' => 'number', 'description' => 'Lowest price the dropshipper pays, in taka.'],
                    'max_price' => ['type' => 'number', 'description' => 'Highest price the dropshipper pays, in taka.'],
                    'include_out_of_stock' => ['type' => 'boolean', 'description' => 'Also show products with no stock. Default false.'],
                    'sort' => ['type' => 'string', 'enum' => ['newest', 'price_low', 'price_high'], 'description' => 'Default newest.'],
                    'page' => $page,
                ],
                'rules' => [
                    'query' => ['nullable', 'string', 'max:100'],
                    'category_id' => ['nullable', 'integer', 'min:1'],
                    'min_price' => ['nullable', 'numeric', 'min:0'],
                    'max_price' => ['nullable', 'numeric', 'min:0'],
                    'include_out_of_stock' => ['nullable', 'boolean'],
                    'sort' => ['nullable', 'in:newest,price_low,price_high'],
                    'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
                ],
            ],
            'get_product' => [
                'method' => 'getProduct',
                'title' => 'Get product details',
                'description' => 'Full details of one product: description, variants with stock, photos and delivery charges. With customer_pays it also works out the dropshipper\'s profit for one piece, inside and outside Dhaka.',
                'properties' => [
                    'product' => ['type' => 'string', 'description' => 'Product id or product code, for example 495 or p495v63.'],
                    'customer_pays' => ['type' => 'number', 'description' => 'Total the customer would pay for one piece, delivery included, in taka.'],
                ],
                'required' => ['product'],
                'rules' => [
                    'product' => ['required', 'max:60', fn ($a, $v, $fail) => is_string($v) || is_int($v) ? null : $fail('product must be an id or a code.')],
                    'customer_pays' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
                ],
            ],
            'list_categories' => [
                'method' => 'listCategories',
                'title' => 'List product categories',
                'description' => 'All product categories with their ids, for use in search_products.',
                'properties' => [],
                'rules' => [],
            ],
            'list_my_orders' => [
                'method' => 'listOrders',
                'title' => 'List my orders',
                'description' => 'The signed-in dropshipper\'s own orders, newest first, with status, amount and profit, plus how many orders match.',
                'properties' => [
                    'status' => ['type' => 'string', 'description' => 'Order status name, for example Pending, Shipped, Delivered, Returned or Cancelled.'],
                    'search' => ['type' => 'string', 'description' => 'Order number, courier tracking id, customer name or product name.'],
                    'from' => $date('First'),
                    'to' => $date('Last'),
                    'page' => $page,
                ],
                'rules' => [
                    'status' => ['nullable', 'string', 'max:60'],
                    'search' => ['nullable', 'string', 'max:100'],
                    'from' => ['nullable', 'date_format:Y-m-d'],
                    'to' => ['nullable', 'date_format:Y-m-d'],
                    'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
                ],
            ],
            'get_my_order' => [
                'method' => 'getOrder',
                'title' => 'Get one of my orders',
                'description' => 'One of the signed-in dropshipper\'s own orders: products, delivery progress, courier tracking id, and how the profit is made up.',
                'properties' => ['order_number' => ['type' => 'string', 'description' => 'Order number, for example ORD-20261210-ABC123.']],
                'required' => ['order_number'],
                'rules' => ['order_number' => ['required', 'string', 'max:60']],
            ],
            'get_my_wallet' => [
                'method' => 'getWallet',
                'title' => 'Get my wallet',
                'description' => 'The signed-in dropshipper\'s wallet: balance, the amount that can be withdrawn now, and the latest transactions.',
                'properties' => [],
                'rules' => [],
            ],
            'website_connection_guide' => [
                'method' => 'websiteGuide',
                'title' => 'Guide: connect my own website',
                'description' => 'How a dropshipper connects their own online shop (WordPress/WooCommerce, Shopify, Wix, Laravel, custom or any other) to ResellerBrain through the API: whether it is possible, who does what, prices, orders, delivery charge, errors, and code for their developer. Use it for any question about connecting a website or the API. Read the topic that fits before answering, and answer in the person\'s own language with simple words.',
                'properties' => ['topic' => ['type' => 'string', 'enum' => $topics, 'description' => 'Default start, which also says what each topic is about. website_types and questions suit shop owners.']],
                'rules' => ['topic' => ['nullable', 'string', 'in:' . implode(',', $topics)]],
            ],
            'get_my_website' => [
                'method' => 'getWebsite',
                'title' => 'Check my website connection',
                'description' => 'Whether the signed-in dropshipper\'s own website is connected: keys made, switched on or off, last request that arrived, and orders received from it. Use it when the website or its orders do not work. The API keys are never shown.',
                'properties' => [],
                'rules' => [],
            ],
        ];
    }

    /** Without a topic: the start page and the list of topics, so Claude can choose the next one. */
    private function websiteGuide(array $input): array
    {
        $topics = $this->websiteTopics();
        $topic = $input['topic'] ?? 'start';

        return [
            'topic' => $topic,
            'guide' => $topics[$topic]['text'],
            'topics' => array_map(fn ($t) => $t['about'], $topics),
            'page_to_share_with_a_developer' => $this->website('developers/partner-api'),
            'page_with_the_keys' => $this->website('app/my-website'),
        ];
    }

    private function websiteTopics(): array
    {
        $parts = preg_split('/^=== (\w+) \| (.+?)\R/mu', file_get_contents(resource_path(self::WEBSITE_GUIDE)), -1, PREG_SPLIT_DELIM_CAPTURE);
        $topics = [];
        for ($i = 1; $i + 2 < count($parts); $i += 3) {
            $topics[$parts[$i]] = ['about' => $parts[$i + 1], 'text' => trim($parts[$i + 2])];
        }

        return $topics;
    }

    /** Never the keys, and only whether a webhook address is saved: that address can hold a secret of its own. */
    private function getWebsite(array $input, User $user): array
    {
        $page = $this->website('app/my-website');
        $store = PartnerStore::where('user_id', $user->id)->first();
        if (!$store) {
            return ['connected' => false, 'meaning' => 'No keys were made yet. Save a store name on the My Website page to get them.', 'page' => $page];
        }

        $orders = Order::where('user_id', $user->id)->where('order_number', 'like', "ORD-P{$store->id}-%");

        return [
            'store_name' => $store->store_name,
            'domain' => $store->store_domain,
            'keys_made' => $this->time($store->created_at),
            'switched_on' => $store->is_active,
            'last_accepted_request' => $this->time($store->last_sync_at),
            'webhook_address_saved' => (bool) $store->webhook_url,
            'orders_received_from_website' => (clone $orders)->count(),
            'last_order_from_website' => $this->time($orders->max('created_at')),
            'meaning' => match (true) {
                !$store->is_active => 'The connection is switched off, so every request gets 403. Switch it on on the My Website page.',
                !$store->last_sync_at => 'The keys were made, but no request with correct keys has arrived yet. The developer still has to connect the website, or the keys on the server are wrong.',
                default => 'The keys work. Refused orders are not listed here: the reason is in the answer the website got.',
            },
            'page' => $page,
        ];
    }

    private function searchProducts(array $input): array
    {
        $price = 'CASE WHEN admin_price > 0 THEN admin_price ELSE unit_price END';
        $query = $this->sellable()->with('category:id,name');

        foreach (preg_split('/\s+/u', trim($input['query'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $codeId = $this->idFromCode($word);
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)
                ->when($codeId, fn ($w) => $w->orWhere('id', $codeId)));
        }
        if (isset($input['category_id'])) {
            $query->whereIn('category_id', $this->withSubCategories((int) $input['category_id']));
        }
        if (isset($input['min_price'])) {
            $query->whereRaw("{$price} >= ? + 0", [(float) $input['min_price']]);
        }
        if (isset($input['max_price'])) {
            $query->whereRaw("{$price} <= ? + 0", [(float) $input['max_price']]);
        }
        if (!filter_var($input['include_out_of_stock'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('current_stock', '>', 0);
        }
        match ($input['sort'] ?? 'newest') {
            'price_low' => $query->orderByRaw("{$price} asc"),
            'price_high' => $query->orderByRaw("{$price} desc"),
            default => null,
        };

        $found = $query->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return [
            'total_found' => $found->total(),
            'page' => $found->currentPage(),
            'pages' => $found->lastPage(),
            'products' => $found->getCollection()->map(fn (Product $p) => $this->productLine($p))->all(),
        ];
    }

    private function getProduct(array $input): array|string
    {
        $code = trim((string) $input['product']);
        $id = ctype_digit($code) ? (int) $code : $this->idFromCode($code);
        $product = $this->sellable()
            ->with(['category:id,name', 'primaryImage', 'images.image', 'productAttributes.attribute', 'productAttributes.value'])
            ->where(fn ($q) => $q->where('sku', $code)->when($id, fn ($w) => $w->orWhere('id', $id)))
            ->when($id, fn ($q) => $q->orderByRaw('id = ? desc', [$id]))
            ->first();
        if (!$product) {
            return 'No product on sale has this id or code. Use search_products to find it.';
        }

        $photos = collect([$product->primaryImage?->url])->merge($product->images->map(fn ($i) => $i->image?->url))->filter()->unique()->take(8)->values()->all();
        $charges = ['inside_dhaka' => PartnerApiController::DELIVERY_INSIDE_DHAKA, 'outside_dhaka' => PartnerApiController::DELIVERY_OUTSIDE_DHAKA];
        $details = $this->productLine($product) + [
            'minimum_quantity' => (int) ($product->min_qty ?: 1),
            'description' => Str::limit(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', (string) $product->description))))), 3000),
            'variants' => $product->productAttributes->where('is_active', true)->map(fn ($a) => [
                'type' => $a->attribute?->name, 'value' => $a->value?->value, 'stock' => (int) $a->stock,
            ])->values()->all(),
            'photos' => $photos,
            'delivery_charge' => $charges,
        ];

        if (isset($input['customer_pays'])) {
            // Same sum as the website's order form: total − product − delivery − 1% cash-on-delivery charge.
            $pays = (float) $input['customer_pays'];
            $cod = round($pays * PartnerApiController::COD_RATE);
            $details['profit_estimate'] = [
                'customer_pays_in_total' => $pays,
                'cod_charge' => $cod,
                'profit' => array_map(fn ($delivery) => round($pays - $this->price($product) - $delivery - $cod, 2), $charges),
            ];
        }

        return $details;
    }

    private function listCategories(): array
    {
        $rows = Category::orderByRaw('COALESCE(order_level, 999999) asc')->orderBy('name')->get(['id', 'parent_id', 'name']);
        $names = $rows->pluck('name', 'id');

        return ['categories' => $rows->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'inside' => $names[$c->parent_id] ?? null])->all()];
    }

    private function listOrders(array $input, User $user): array|string
    {
        $statuses = OrderStatus::pluck('name', 'id');
        $query = Order::where('user_id', $user->id)->with(['deliveryInformation', 'items:id,order_id,product_name,qty']);

        if (isset($input['status'])) {
            $wanted = mb_strtolower(trim($input['status']));
            $ids = $statuses->filter(fn ($name) => mb_strtolower($name) === $wanted)->keys();
            if ($ids->isEmpty()) {
                return 'There is no such status. Use one of: ' . $statuses->implode(', ') . '.';
            }
            $query->whereIn('status', $ids);
        }
        if (isset($input['from'])) {
            $query->where('created_at', '>=', Carbon::createFromFormat('!Y-m-d', $input['from'], self::TIMEZONE)->utc());
        }
        if (isset($input['to'])) {
            $query->where('created_at', '<=', Carbon::createFromFormat('!Y-m-d', $input['to'], self::TIMEZONE)->endOfDay()->utc());
        }
        if (isset($input['search'])) {
            $like = '%' . addcslashes(trim($input['search']), '%_\\') . '%';
            $query->where(fn ($q) => $q->where('order_number', 'like', $like)->orWhere('customer_name', 'like', $like)
                ->orWhereHas('items', fn ($i) => $i->where('product_name', 'like', $like))
                ->orWhereHas('deliveryInformation', fn ($d) => $d->where('consignment_id', 'like', $like)));
        }

        $found = $query->latest()->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return [
            'total_found' => $found->total(),
            'page' => $found->currentPage(),
            'pages' => $found->lastPage(),
            'orders' => $found->getCollection()->map(fn (Order $o) => $this->orderLine($o, $statuses[$o->getAttributes()['status']] ?? null))->all(),
        ];
    }

    private function getOrder(array $input, User $user): array|string
    {
        $order = Order::where('user_id', $user->id)->where('order_number', trim($input['order_number'], " #\t\n"))
            ->with(['deliveryInformation', 'items:id,order_id,product_name,qty'])->first();
        if (!$order) {
            return 'You have no order with this number. Use list_my_orders to find it.';
        }

        $money = $this->orderMoney($order);
        $courier = $order->deliveryInformation;

        return $this->orderLine($order, OrderStatus::whereKey($order->getAttributes()['status'])->value('name')) + [
            'profit_breakdown' => [
                'customer_pays_in_total' => $money['cod'],
                'product_price' => $money['product'],
                'delivery_charge' => $money['delivery'],
                'cod_charge' => $money['cod_charge'],
                'profit' => $money['profit'],
            ],
            'courier' => $courier?->consignment_id ? [
                'tracking_id' => $courier->consignment_id,
                'latest_update' => $this->stageLabel($courier->courier_stage),
                'updated_at' => $this->time($courier->courier_stage_at),
                'problem' => $courier->issue_reason,
            ] : null,
        ];
    }

    private function getWallet(array $input, User $user): array
    {
        $balances = $this->accounting->calculateUserBalances((int) $user->id);
        $rows = ResellerTransaction::where('reseller_id', $user->id)->with('order:id,order_number')->orderByDesc('id')->limit(10)->get();

        return [
            'balance' => $balances['net_balance'],
            'can_withdraw_now' => $balances['available_balance'],
            'waiting_in_withdraw_requests' => $balances['pending_reserved'],
            'locked_for_ad_jobs' => $balances['hire_locked'],
            'latest_transactions' => $rows->map(fn (ResellerTransaction $t) => [
                'date' => $this->time($t->created_at),
                'direction' => $t->trx_type === 'credit' ? 'money in' : 'money out',
                'amount' => (float) $t->amount,
                'for' => $t->type ? str_replace('_', ' ', $t->type) : null,
                'order_number' => $t->order?->order_number,
                'status' => $t->status,
            ])->all(),
        ];
    }

    private function sellable(): Builder
    {
        return Product::query()->where('published', 1)->where('approved', 1)->whereHas('vendor', fn ($v) => $v->where('is_active', 1));
    }

    private function price(Product $product): float
    {
        return (float) ($product->admin_price > 0 ? $product->admin_price : $product->unit_price);
    }

    private function productLine(Product $product): array
    {
        return [
            'id' => $product->id,
            'code' => $product->sku ?: "p{$product->id}v{$product->vendor_id}",
            'name' => $product->name,
            'category' => $product->category?->name,
            'your_price' => $this->price($product),
            'maximum_selling_price' => $product->max_resell_price > 0 ? (float) $product->max_resell_price : null,
            'stock' => (int) $product->current_stock,
            'link' => $this->website("app/productdetails/{$product->id}"),
        ];
    }

    private function orderLine(Order $order, ?string $status): array
    {
        $money = $this->orderMoney($order);

        return [
            'order_number' => $order->order_number,
            'date' => $this->time($order->created_at),
            'status' => $status,
            'customer' => $order->customer_name,
            'district' => $order->district,
            'products' => $order->items->map(fn ($i) => ['name' => $i->product_name, 'quantity' => (int) $i->qty])->all(),
            'customer_pays' => $money['cod'],
            'profit' => $money['profit'],
            'link' => $this->website("app/orders-details/{$order->id}"),
        ];
    }

    /** The same sums as "Order Profit Calculation" on the website's order page. */
    private function orderMoney(Order $order): array
    {
        $profit = (float) $order->reseller_profit;
        $delivery = (float) $order->shipping_fee;
        $cod = (float) ($order->deliveryInformation?->collectable_amount ?? $order->remaining_cod ?? $order->total);
        $charge = round($cod * PartnerApiController::COD_RATE);

        return ['cod' => $cod, 'delivery' => $delivery, 'cod_charge' => $charge, 'product' => round($cod - $delivery - $charge - $profit, 2), 'profit' => $profit];
    }

    /** p495v63 → 495 */
    private function idFromCode(string $code): ?int
    {
        return preg_match('/^p(\d+)v\d*$/i', $code, $m) ? (int) $m[1] : null;
    }

    private function withSubCategories(int $id): array
    {
        $children = Category::get(['id', 'parent_id'])->groupBy('parent_id');
        $all = [$id];
        for ($i = 0; $i < count($all); $i++) {
            foreach ($children[$all[$i]] ?? [] as $child) {
                if (!in_array($child->id, $all, true)) {
                    $all[] = $child->id;
                }
            }
        }

        return $all;
    }

    private function stageLabel(?string $stage): ?string
    {
        return $stage ? (config('carrybee.event_labels')[$stage] ?? $stage) : null; // keys contain dots, so no dot lookup
    }
}
