<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\PartnerStore;
use App\Models\Product;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PartnerApiController extends Controller
{
    private const PRODUCT_RELATIONS = [
        'primaryImage', 'images.image', 'category', 'productAttributes.attribute', 'productAttributes.value',
    ];

    /** Delivery charge the partner's customer pays: 70 inside Dhaka, 130 elsewhere (same as the panel). */
    public const DELIVERY_INSIDE_DHAKA = 70.0;
    public const DELIVERY_OUTSIDE_DHAKA = 130.0;

    /** Dropshippers pay the 1% COD charge out of their profit. */
    public const COD_RATE = 0.01;

    public static function deliveryChargeFor(?string $district): float
    {
        return ($district && stripos($district, 'dhaka') !== false)
            ? self::DELIVERY_INSIDE_DHAKA
            : self::DELIVERY_OUTSIDE_DHAKA;
    }

    private function isOrderable(Product $product): bool
    {
        return (int) $product->published === 1 && (int) $product->approved === 1;
    }

    /**
     * Standard JSON success response
     */
    private function success(string $message, mixed $data = null, int $code = 200): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    /**
     * Standard JSON failed response
     */
    private function failed(string $message, mixed $errors = null, int $code = 400): JsonResponse
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors,
        ], $code);
    }

    /**
     * Resolve image URL from Upload instance, ID, or raw path
     */
    private function resolveImageUrl(mixed $uploadOrId): ?string
    {
        if (empty($uploadOrId)) {
            return null;
        }

        if ($uploadOrId instanceof Upload) {
            return $uploadOrId->url;
        }

        if (is_numeric($uploadOrId)) {
            $upload = Upload::find($uploadOrId);
            return $upload?->url;
        }

        if (is_string($uploadOrId)) {
            if (str_starts_with($uploadOrId, 'http://') || str_starts_with($uploadOrId, 'https://')) {
                return $uploadOrId;
            }
            return asset('storage/' . ltrim($uploadOrId, '/'));
        }

        return null;
    }

    /**
     * Format product object for partner API consumer
     */
    private function formatProduct(Product $product): array
    {
        $primaryImageUrl = null;
        if ($product->relationLoaded('primaryImage') && ($product->primaryImage instanceof Upload)) {
            $primaryImageUrl = $product->primaryImage->url;
        } else {
            $primaryImageUrl = $this->resolveImageUrl($product->thumbnail_img ?: ($product->primaryImage ?? null));
        }

        $galleryImages = [];
        if ($product->relationLoaded('images') && $product->images->isNotEmpty()) {
            foreach ($product->images as $img) {
                $resolved = ($img->image instanceof Upload) 
                    ? $img->image->url 
                    : $this->resolveImageUrl($img->image);

                if ($resolved) {
                    $galleryImages[] = $resolved;
                }
            }
        } elseif (!empty($product->photos)) {
            $photoIds = explode(',', $product->photos);
            foreach ($photoIds as $pId) {
                $resolved = $this->resolveImageUrl(trim($pId));
                if ($resolved) {
                    $galleryImages[] = $resolved;
                }
            }
        }

        if ($primaryImageUrl && !in_array($primaryImageUrl, $galleryImages, true)) {
            array_unshift($galleryImages, $primaryImageUrl);
        }

        $wholesalePrice = (float) ($product->admin_price > 0 ? $product->admin_price : $product->unit_price);
        $maxResellPrice = (float) ($product->max_resell_price > $wholesalePrice ? $product->max_resell_price : round($wholesalePrice * 1.5, 2));
        // unit_price is the vendor's price, so it is never shown to partners.
        $suggestedPrice = round(min($maxResellPrice, $wholesalePrice * 1.3), 2);

        $variants = $product->relationLoaded('productAttributes')
            ? $product->productAttributes->map(fn ($attr) => [
                'id' => $attr->id, // send this as items.*.attribute_id when ordering
                'attribute_id' => $attr->attribute_id,
                'attribute' => $attr->attribute?->name,
                'value' => $attr->value?->value,
                'color_code' => $attr->value?->color_code,
                'stock' => (int) $attr->stock,
                'is_active' => (bool) $attr->is_active,
            ])->values()->all()
            : [];

        return [
            'id' => $product->id,
            'available' => $this->isOrderable($product) && (int) $product->current_stock > 0,
            'name' => $product->name,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'admin_price' => $wholesalePrice,         // Wholesale price dropshipper pays to ResellerBrain
            'suggested_price' => $suggestedPrice,     // Recommended retail price
            'max_resell_price' => $maxResellPrice,    // Maximum ceiling price
            'current_stock' => (int) $product->current_stock,
            'in_stock' => (int) $product->current_stock > 0,
            'min_qty' => (int) ($product->min_qty ?: 1),
            'weight' => (float) $product->weight,
            'primary_image_url' => $primaryImageUrl,
            'gallery_images' => array_values(array_unique($galleryImages)),
            'description' => $product->description,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug ?? null,
            ] : null,
            'variants' => $variants,
            'attributes' => $variants, // older name, kept for existing clients
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }

    // ==========================================
    // PARTNER EXTERNAL API (Authenticated via PartnerApiAuth)
    // ==========================================

    /**
     * GET /api/partner/v1/auth/verify
     * Verify credentials and return store & dropshipper account status
     */
    public function verifyAuth(Request $request): JsonResponse
    {
        /** @var PartnerStore $store */
        $store = $request->get('partner_store');
        /** @var User $user */
        $user = $request->get('partner_user');
        // Wallet balance comes from the reseller_transactions ledger.
        $balances = app(\App\Service\OrderAccountingService::class)->calculateUserBalances((int) $user->id);

        return $this->success('Partner authenticated successfully', [
            'store' => [
                'id' => $store->id,
                'store_name' => $store->store_name,
                'store_domain' => $store->store_domain,
                'store_url' => $store->store_url,
                'is_active' => $store->is_active,
                'webhook_url' => $store->webhook_url,
                'last_sync_at' => $store->last_sync_at?->toIso8601String(),
            ],
            'dropshipper' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'balance' => (float) $balances['net_balance'],
                'available_balance' => (float) $balances['available_balance'],
                'banned' => (bool) ($user->banned ?? false),
            ],
        ]);
    }

    /**
     * GET /api/partner/v1/categories
     * All categories, flat. parent_id (0 = top level), level and order_level let a
     * partner (AddaBuy) rebuild the same tree. A category whose parent was deleted
     * is reported at the top level.
     */
    public function categories(Request $request): JsonResponse
    {
        $rows = Category::query()
            ->select('id', 'parent_id', 'level', 'order_level', 'name', 'slug', 'banner', 'icon')
            ->orderByRaw('COALESCE(order_level, 999999) asc')
            ->orderBy('name')
            ->get();
        $ids = $rows->pluck('id')->flip();

        $categories = $rows->map(function ($cat) use ($ids) {
            $parentId = (int) ($cat->parent_id ?? 0);

            return [
                'id' => $cat->id,
                'parent_id' => ($parentId && isset($ids[$parentId]) && $parentId !== (int) $cat->id) ? $parentId : 0,
                'level' => (int) ($cat->level ?? 0),
                'order_level' => $cat->order_level === null ? null : (int) $cat->order_level,
                'name' => $cat->name,
                'slug' => $cat->slug ?: Str::slug($cat->name),
                'icon' => $this->resolveImageUrl($cat->icon),
                'banner' => $this->resolveImageUrl($cat->banner),
            ];
        })->values();

        return $this->success('Categories fetched successfully', $categories);
    }

    /**
     * GET /api/partner/v1/products
     * Paginated product catalog with wholesale prices
     */
    public function products(Request $request): JsonResponse
    {
        // Sync check for products the partner already holds: ?ids=1,2,3 (max 100).
        // Answers even for products that are out of stock, unpublished or deleted,
        // so the partner can hide them.
        if ($request->filled('ids')) {
            $ids = collect(explode(',', (string) $request->input('ids')))
                ->map(fn ($v) => (int) trim($v))->filter(fn ($v) => $v > 0)->unique()->take(100)->values();

            $found = Product::with(self::PRODUCT_RELATIONS)->whereIn('id', $ids)->get()
                ->filter(fn (Product $p) => $this->isOrderable($p));

            return $this->success('Products retrieved successfully', [
                'products' => $found->map(fn ($p) => $this->formatProduct($p))->values(),
                'unavailable_ids' => $ids->diff($found->pluck('id'))->values(),
            ]);
        }

        try {
            $query = Product::query()
                ->with(self::PRODUCT_RELATIONS)
                ->where('published', 1)
                ->where('approved', 1);

            // Filter in stock only (default true)
            if ($request->boolean('in_stock_only', true)) {
                $query->where('current_stock', '>', 0);
            }

            // Filter by category
            if ($request->filled('category_id')) {
                $query->where('category_id', $request->input('category_id'));
            }

            // Delta sync: fetch only products updated after a certain timestamp
            if ($request->filled('updated_after')) {
                $query->where('updated_at', '>=', $request->input('updated_after'));
            }

            // Search by keyword
            if ($request->filled('search')) {
                $term = '%' . trim($request->input('search')) . '%';
                $query->where(function ($q) use ($term) {
                    $q->where('name', 'like', $term)
                      ->orWhere('sku', 'like', $term);
                });
            }

            $perPage = min((int) $request->input('per_page', 24), 100);
            $paginator = $query->latest('updated_at')->paginate($perPage);

            $formatted = collect($paginator->items())->map(fn($p) => $this->formatProduct($p));

            return $this->success('Products retrieved successfully', [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'products' => $formatted,
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Failed to retrieve products: ' . $e->getMessage(), null, 500);
        }
    }

    /**
     * GET /api/partner/v1/products/{id}
     * Real-time single product stock & wholesale price check
     */
    public function productDetails(Request $request, string|int $id): JsonResponse
    {
        $product = Product::with(self::PRODUCT_RELATIONS)
            ->where('published', 1)
            ->where('approved', 1)
            ->where(function ($q) use ($id) {
                if (is_numeric($id)) {
                    $q->where('id', $id)->orWhere('sku', (string) $id);
                } else {
                    $q->where('sku', $id)->orWhere('slug', $id);
                }
            })
            ->first();

        if (!$product) {
            return $this->failed('Product not found or currently unavailable.', null, 404);
        }

        return $this->success('Product details retrieved successfully', $this->formatProduct($product));
    }

    /**
     * POST /api/partner/v1/orders/create
     * External website places an order into ResellerBrain for white-label dropship fulfillment
     */
    public function createOrder(Request $request): JsonResponse
    {
        /** @var PartnerStore $store */
        $store = $request->get('partner_store');
        /** @var User $dropshipper */
        $dropshipper = $request->get('partner_user');

        $validator = Validator::make($request->all(), [
            'external_order_id' => 'required|string|max:100|regex:/^[A-Za-z0-9._\-]+$/',
            'customer_name' => 'required|string|max:191',
            'customer_phone' => 'required|string|max:20',
            'shipping_address' => 'required|string|max:500',
            'district' => 'nullable|string|max:100',
            'zone' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:100',
            // Ignored: the delivery charge is set by ResellerBrain (70 inside Dhaka, 130 elsewhere).
            'shipping_fee' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:500',
            'pay_advance_from_wallet' => 'nullable|boolean',
            'items' => 'required|array|min:1|max:50',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1|max:1000',
            'items.*.selling_price' => 'required|numeric|min:0',
            'items.*.attribute_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return $this->failed('Validation error', $validator->errors(), 422);
        }

        $validated = $validator->validated();
        $externalOrderId = $validated['external_order_id'];

        // The same external order is never booked twice (safe to retry).
        $existingOrder = Order::where('user_id', $dropshipper->id)
            ->where('note', 'like', '%[ExtOrder:' . $externalOrderId . ']%')
            ->first();

        if ($existingOrder) {
            return $this->failed('Order with external_order_id [' . $externalOrderId . '] was already received.', [
                'order_number' => $existingOrder->order_number,
                'status' => $existingOrder->orderStatus?->name ?? 'Pending',
            ], 409);
        }

        $accounting = app(\App\Service\OrderAccountingService::class);

        try {
            DB::beginTransaction();

            $productIds = collect($validated['items'])->pluck('product_id')->unique()->all();
            $products = Product::whereIn('id', $productIds)->lockForUpdate()->get()->keyBy('id');

            $itemsData = [];
            $sellingSubtotal = 0.0;
            $baseCost = 0.0;
            $primaryVendorId = null;

            foreach ($validated['items'] as $item) {
                $productId = (int) $item['product_id'];
                $qty = (int) $item['quantity'];
                $sellingPrice = round((float) $item['selling_price'], 2);
                $attributeId = $item['attribute_id'] ?? null;

                $product = $products->get($productId);
                if (!$product || !$this->isOrderable($product)) {
                    DB::rollBack();
                    return $this->failed("Product ID {$productId} is not available.", ['product_id' => $productId], 422);
                }

                if ((int) $product->current_stock < $qty) {
                    DB::rollBack();
                    return $this->failed("Insufficient stock for product '{$product->name}'. Available: {$product->current_stock}, Requested: {$qty}", ['product_id' => $productId], 422);
                }

                if ($attributeId) {
                    $variant = \App\Models\ProductAttribute::where('id', $attributeId)
                        ->where('product_id', $product->id)
                        ->first();
                    if (!$variant || !$variant->is_active) {
                        DB::rollBack();
                        return $this->failed("Variant {$attributeId} is not available for '{$product->name}'.", ['product_id' => $productId], 422);
                    }
                }

                $adminPrice = (float) ($product->admin_price > 0 ? $product->admin_price : $product->unit_price);

                if ($sellingPrice < $adminPrice) {
                    DB::rollBack();
                    return $this->failed("Selling price ({$sellingPrice} ৳) for '{$product->name}' cannot be lower than ResellerBrain wholesale cost ({$adminPrice} ৳).", ['product_id' => $productId], 422);
                }

                $primaryVendorId ??= $product->vendor_id;

                $lineTotal = round($sellingPrice * $qty, 2);
                $sellingSubtotal += $lineTotal;
                $baseCost += round($adminPrice * $qty, 2);

                $itemsData[] = [
                    'product' => $product,
                    'qty' => $qty,
                    'selling_price' => $sellingPrice,
                    'admin_price' => $adminPrice,
                    'line_total' => $lineTotal,
                    'line_profit' => round(($sellingPrice - $adminPrice) * $qty, 2),
                    'attribute_id' => $attributeId,
                ];
            }

            // Same money rules as a panel order: the customer pays products + delivery charge,
            // the dropshipper's profit = products − wholesale − 1% COD.
            $shippingFee = self::deliveryChargeFor($validated['district'] ?? null);
            $totalCollectableCod = round($sellingSubtotal + $shippingFee, 2);
            $codFee = round($totalCollectableCod * self::COD_RATE, 2);
            $resellerProfit = round($sellingSubtotal - $baseCost - $codFee, 2);

            if ($resellerProfit < 0) {
                DB::rollBack();
                return $this->failed('Selling prices do not cover the wholesale cost plus the 1% COD charge.', [
                    'selling_subtotal' => round($sellingSubtotal, 2),
                    'wholesale_total' => round($baseCost, 2),
                    'cod_fee' => $codFee,
                ], 422);
            }

            // Spread the COD charge over the lines so line profits add up to the order profit.
            $lineProfitSum = array_sum(array_column($itemsData, 'line_profit'));
            foreach ($itemsData as $i => $line) {
                $share = $lineProfitSum > 0 ? $line['line_profit'] / $lineProfitSum : 1 / count($itemsData);
                $itemsData[$i]['line_profit'] = round($line['line_profit'] - $codFee * $share, 2);
            }

            $orderNumber = 'ORD-P' . $store->id . '-' . date('Ymd') . '-' . strtoupper(Str::random(5));

            $storeAnnotation = "[Store:{$store->store_name}][ExtOrder:{$externalOrderId}]";
            $customNote = !empty($validated['note']) ? ' | ' . trim($validated['note']) : '';

            $order = Order::create([
                'user_id' => $dropshipper->id,
                'order_number' => $orderNumber,
                'status' => 1, // Pending
                'payment_status' => 'unpaid',

                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'],
                'shipping_address' => $validated['shipping_address'],

                'district' => $validated['district'] ?? null,
                'zone' => $validated['zone'] ?? null,
                'area' => $validated['area'] ?? null,

                'subtotal' => round($sellingSubtotal, 2),
                'reseller_price' => round($sellingSubtotal, 2),
                'shipping_fee' => $shippingFee,
                'discount' => 0.0,
                'total' => $totalCollectableCod,
                'reseller_profit' => $resellerProfit,
                'vendor_id' => $primaryVendorId,

                'note' => $storeAnnotation . $customNote,
            ]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status_id' => 1,
                'note' => "Order ingested via Partner API from Store: {$store->store_name} (Ext ID: {$externalOrderId})",
                'changed_by' => $dropshipper->id,
                'source' => \App\Models\OrderStatusHistory::SOURCE_SYSTEM,
            ]);

            // Stock is not reserved at "Pending", same as panel orders.
            foreach ($itemsData as $item) {
                $p = $item['product'];

                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $p->id,
                    'shop_id' => $p->vendor_id,
                    'attribute_id' => $item['attribute_id'],
                    'product_name' => $p->name,
                    'sku' => $p->sku,
                    'unit_price' => $item['selling_price'],
                    'admin_price' => $item['admin_price'],
                    'reseller_price' => $item['selling_price'],
                    'qty' => $item['qty'],
                    'line_total' => $item['line_total'],
                    'line_total_reseller_profit' => $item['line_profit'],
                    'status' => 1,
                    'note' => "Partner Ext-Order: {$externalOrderId}",
                ]);
            }

            // 130/70 reliability deposit while the account has fewer than 5 completed orders.
            $eligibility = $accounting->checkAdvanceEligibility($dropshipper->id);
            $advanceAmount = $eligibility['requires_advance'] ? $shippingFee : 0.0;
            $advanceStatus = 'none';

            if ($advanceAmount > 0 && !empty($validated['pay_advance_from_wallet'])) {
                $accounting->payAdvanceFromWallet($order, $advanceAmount);
                $advanceStatus = 'approved';
            } elseif ($advanceAmount > 0) {
                $accounting->processOrderBooking($order, [
                    'amount' => $advanceAmount,
                    'status' => 'pending',
                    'recipient' => 'platform',
                ]);
                $advanceStatus = 'pending';
            } else {
                $accounting->processOrderBooking($order, ['amount' => 0.00, 'status' => 'none', 'recipient' => 'none']);
            }

            DB::commit();

            return $this->success('Order received and successfully queued for fulfillment in ResellerBrain', [
                'order_number' => $order->order_number,
                'external_order_id' => $externalOrderId,
                'status' => 'Pending',
                'customer_name' => $order->customer_name,
                'delivery_charge' => $shippingFee,
                'total_cod' => (float) $order->total,
                'cod_fee' => $codFee,
                'reseller_profit' => (float) $order->reseller_profit,
                'advance_required' => $advanceAmount > 0,
                'advance_amount' => $advanceAmount,
                'advance_status' => $advanceStatus,
                'items_count' => count($itemsData),
                'created_at' => $order->created_at->toIso8601String(),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return $this->failed($e->getMessage(), $e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);
            return $this->failed('Failed to process partner order.', null, 500);
        }
    }

    /**
     * GET /api/partner/v1/orders/{orderNumber}/status
     * Real-time fulfillment & tracking status for an order
     */
    public function orderStatus(Request $request, string $orderNumber): JsonResponse
    {
        /** @var PartnerStore $store */
        $store = $request->get('partner_store');
        /** @var User $dropshipper */
        $dropshipper = $request->get('partner_user');

        $order = Order::with(['orderStatus', 'deliveryInformation', 'items'])
            ->where('user_id', $dropshipper->id)
            ->where(function ($q) use ($orderNumber) {
                $q->where('order_number', $orderNumber)
                  ->orWhere('note', 'like', "%[ExtOrder:{$orderNumber}]%");
            })
            ->first();

        if (!$order) {
            return $this->failed("Order '{$orderNumber}' not found for this partner store.", null, 404);
        }

        $courier = null;
        if ($order->deliveryInformation) {
            $info = $order->deliveryInformation;
            $courier = [
                'consignment_id' => $info->consignment_id,
                'tracking_code' => $info->consignment_id,
                'delivery_fee' => (float) $info->delivery_fee,
                'total_fee' => (float) $info->total_fee,
            ];
        }

        return $this->success('Order status retrieved successfully', [
            'order_number' => $order->order_number,
            'status_id' => $order->status,
            'status_name' => $order->orderStatus?->name ?? 'Pending',
            'status_type' => $order->orderStatus?->type,
            'payment_status' => $order->payment_status,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'subtotal' => (float) $order->subtotal,
            'shipping_fee' => (float) $order->shipping_fee,
            'total' => (float) $order->total,
            'reseller_profit' => (float) $order->reseller_profit,
            'courier' => $courier,
            'items_count' => $order->items->count(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ]);
    }

    /**
     * POST /api/partner/v1/webhook/test
     * Test webhook delivery to external client store
     */
    public function testWebhook(Request $request): JsonResponse
    {
        /** @var PartnerStore $store */
        $store = $request->get('partner_store');

        if (empty($store->webhook_url)) {
            return $this->failed('Webhook URL is not configured for this partner store.', null, 422);
        }

        $payload = [
            'event' => 'ping',
            'timestamp' => now()->toIso8601String(),
            'store_id' => $store->id,
            'store_name' => $store->store_name,
            'message' => 'ResellerBrain Partner Webhook connection test successful.',
        ];

        $payloadJson = json_encode($payload);
        $signature = hash_hmac('sha256', $payloadJson, $store->webhook_secret ?? $store->api_secret);

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-RB-Signature' => $signature,
                    'User-Agent' => 'ResellerBrain-Webhook/1.0',
                ])
                ->post($store->webhook_url, $payload);

            return $this->success('Webhook test dispatched', [
                'webhook_url' => $store->webhook_url,
                'http_status' => $response->status(),
                'response_body' => Str::limit($response->body(), 300),
                'success' => $response->successful(),
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Webhook dispatch failed: ' . $e->getMessage(), null, 502);
        }
    }

    // ==========================================
    // RESELLERBRAIN DASHBOARD MANAGEMENT API (Authenticated via ResellerBrain User Token)
    // ==========================================

    /**
     * GET /api/partner/store
     * Fetch the partner store credentials & details for the logged-in dropshipper
     */
    public function getStore(Request $request): JsonResponse
    {
        $user = $request->get('api_user') ?: $request->user();
        if (!$user) {
            return $this->failed('Unauthenticated', null, 401);
        }

        $store = PartnerStore::where('user_id', $user->id)->first();

        return $this->success('Store details retrieved', [
            'has_store' => (bool) $store,
            'store' => $store ? [
                'id' => $store->id,
                'store_name' => $store->store_name,
                'store_domain' => $store->store_domain,
                'store_url' => $store->store_url,
                'api_key' => $store->api_key,
                'api_secret' => $store->api_secret, // Exposed to owner in their own dashboard
                'webhook_url' => $store->webhook_url,
                'webhook_secret' => $store->webhook_secret,
                'is_active' => (bool) $store->is_active,
                'last_sync_at' => $store->last_sync_at?->toIso8601String(),
                'created_at' => $store->created_at?->toIso8601String(),
            ] : null,
        ]);
    }

    /**
     * POST /api/partner/store/save
     * Create or update the partner store credentials
     */
    public function saveStore(Request $request): JsonResponse
    {
        $user = $request->get('api_user') ?: $request->user();
        if (!$user) {
            return $this->failed('Unauthenticated', null, 401);
        }

        $validator = Validator::make($request->all(), [
            'store_name' => 'required|string|max:191',
            'store_domain' => 'nullable|string|max:191',
            'store_url' => 'nullable|url|max:255',
            'webhook_url' => 'nullable|url|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return $this->failed('Validation error', $validator->errors(), 422);
        }

        $store = PartnerStore::where('user_id', $user->id)->first();

        if (!$store) {
            $store = PartnerStore::create([
                'user_id' => $user->id,
                'store_name' => $request->input('store_name'),
                'store_domain' => $request->input('store_domain'),
                'store_url' => $request->input('store_url'),
                'api_key' => PartnerStore::generateApiKey(),
                'api_secret' => PartnerStore::generateApiSecret(),
                'webhook_url' => $request->input('webhook_url'),
                'webhook_secret' => PartnerStore::generateWebhookSecret(),
                'is_active' => true,
            ]);
            $message = 'Partner store created and API keys generated successfully';
        } else {
            $store->update([
                'store_name' => $request->input('store_name', $store->store_name),
                'store_domain' => $request->input('store_domain', $store->store_domain),
                'store_url' => $request->input('store_url', $store->store_url),
                'webhook_url' => $request->input('webhook_url', $store->webhook_url),
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $store->is_active,
            ]);
            $message = 'Partner store updated successfully';
        }

        return $this->success($message, [
            'id' => $store->id,
            'store_name' => $store->store_name,
            'store_domain' => $store->store_domain,
            'store_url' => $store->store_url,
            'api_key' => $store->api_key,
            'api_secret' => $store->api_secret,
            'webhook_url' => $store->webhook_url,
            'webhook_secret' => $store->webhook_secret,
            'is_active' => (bool) $store->is_active,
        ]);
    }

    /**
     * POST /api/partner/store/regenerate-secret
     * Regenerate API Secret
     */
    public function regenerateSecret(Request $request): JsonResponse
    {
        $user = $request->get('api_user') ?: $request->user();
        if (!$user) {
            return $this->failed('Unauthenticated', null, 401);
        }

        $store = PartnerStore::where('user_id', $user->id)->first();
        if (!$store) {
            return $this->failed('Partner store not found', null, 404);
        }

        $newSecret = PartnerStore::generateApiSecret();
        $store->update(['api_secret' => $newSecret]);

        return $this->success('API Secret regenerated successfully. Update this in your external store configuration.', [
            'api_key' => $store->api_key,
            'api_secret' => $newSecret,
        ]);
    }
}
