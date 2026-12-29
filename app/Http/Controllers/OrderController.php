<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\OrderStatusHistory;
use App\Models\Transaction;
use App\Models\OrderItem;
use App\Models\OrderItemChangeLog;
use App\Models\OrderErrorLog;
use App\Models\OrderSettlement;
use App\Models\ResellerTransaction;
use App\Models\User;
use App\Models\DeliveryCompany;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\SettlementInvoice;
use App\Service\RecordAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Service\NotificationService;
use App\Service\OrderAccountingService;
use App\Service\OrderStatusTransitionService;
use App\Service\CarrybeeService;
use App\Service\CompanyTransactionService;
use App\Service\FirebasePushNotificationService;
use App\Service\MuthobartaSmsService;

class OrderController extends Controller
{
    protected NotificationService $notificationService;
    protected OrderAccountingService $orderAccountingService;
    protected MuthobartaSmsService $smsService;
    protected CompanyTransactionService $companyTransactions;
    protected FirebasePushNotificationService $firebasePushNotificationService;

    public function __construct(
        NotificationService $notificationService,
        OrderAccountingService $orderAccountingService,
        MuthobartaSmsService $smsService,
        CompanyTransactionService $companyTransactions,
        FirebasePushNotificationService $firebasePushNotificationService
    ) {
        $this->notificationService = $notificationService;
        $this->orderAccountingService = $orderAccountingService;
        $this->smsService = $smsService;
        $this->companyTransactions = $companyTransactions;
        $this->firebasePushNotificationService = $firebasePushNotificationService;
    }
    private function maskSensitive(array $payload): array
    {
        unset($payload['password'], $payload['password_confirmation']);
        return $payload;
    }

    private function resolveCheckoutUser(Request $request): ?User
    {
        $userId = $request->input('user_id');

        if (!empty($userId)) {
            $user = User::find($userId);
            if ($user) {
                return $user;
            }
        }

        return $request->attributes->get('api_user') ?? $request->user();
    }

    private function storeOrderError(
        Request $request,
        string $message,
        ?User $user = null,
        string $level = 'error',
        ?\Throwable $exception = null,
        ?array $extraData = null
    ): void {
        try {
            $logMessage = $message;

            if ($exception instanceof \Illuminate\Validation\ValidationException) {
                $logMessage .= ' | Errors: ' . json_encode($exception->errors(), JSON_UNESCAPED_UNICODE);
            } elseif ($exception) {
                $logMessage .= ' | ' . $exception->getMessage();
            }

            $requestPayload = $this->maskSensitive($request->all());
            if (!empty($extraData)) {
                $requestPayload['_error_context'] = $extraData;
            }

            OrderErrorLog::create([
                'user_id'      => $user?->id,
                'level'        => $level,
                'message'      => $logMessage,
                'file'         => $exception?->getFile(),
                'line'         => $exception?->getLine(),
                'url'          => $request->fullUrl(),
                'method'       => $request->method(),
                'ip_address'   => $request->ip(),
                'user_agent'   => $request->userAgent(),
                'request_data' => json_encode($requestPayload, JSON_UNESCAPED_UNICODE),
                'stack_trace'  => $exception?->getTraceAsString(),
                'created_at'   => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to write order error log: ' . $e->getMessage(), [
                'original_message' => $message,
                'url'              => $request->fullUrl(),
            ]);
        }
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors
        ], $code);
    }

    private function getCarrybeeLogisticData(Order $order): array
    {
        $order->loadMissing('deliveryInformation');

        $deliveryInfo = $order->deliveryInformation;
        $fallbackCollectable = (float) ($deliveryInfo?->collectable_amount ?? $order->total ?? 0);
        $fallbackDeliveryFee = (float) ($deliveryInfo?->delivery_fee ?? $order->shipping_fee ?? 0);
        $fallbackCodFee = 0;

        if (!$deliveryInfo?->consignment_id) {
            return [
                'collectable_amount' => 0,
                'delivery_fee' => 0,
                'cod_fee' => 0,
                'has_consignment' => false,
                'source' => 'no_delivery_assignment',
            ];
        }

        try {
            $deliveryCompany = null;
            if ($deliveryInfo->delivery_company_id) {
                $deliveryCompany = DeliveryCompany::where('id', $deliveryInfo->delivery_company_id)
                    ->where('is_active', true)
                    ->first();
            }

            if (!$deliveryCompany) {
                $deliveryCompany = DeliveryCompany::where('is_active', true)->latest()->first();
            }

            if (!$deliveryCompany || !$deliveryCompany->api_key || !$deliveryCompany->secret_key || !$deliveryCompany->client_context) {
                return [
                    'collectable_amount' => $fallbackCollectable,
                    'delivery_fee' => $fallbackDeliveryFee,
                    'cod_fee' => $fallbackCodFee,
                    'has_consignment' => true,
                    'source' => 'local',
                ];
            }

            $service = new CarrybeeService(
                $deliveryCompany->api_key,
                $deliveryCompany->secret_key,
                $deliveryCompany->client_context
            );

            $result = $service->getOrderDetails($deliveryInfo->consignment_id);
            $body = $result['body'] ?? [];
            $details = $body['data']['data'] ?? $body['data'] ?? [];

            if (($result['status'] ?? 500) >= 400 || !is_array($details)) {
                return [
                    'collectable_amount' => $fallbackCollectable,
                    'delivery_fee' => $fallbackDeliveryFee,
                    'cod_fee' => $fallbackCodFee,
                    'has_consignment' => true,
                    'source' => 'local',
                ];
            }

            return [
                'collectable_amount' => (float) ($details['collectable_amount'] ?? $fallbackCollectable),
                'delivery_fee' => (float) ($details['delivery_fee'] ?? $fallbackDeliveryFee),
                'cod_fee' => (float) ($details['cod_fee'] ?? $fallbackCodFee),
                'has_consignment' => true,
                'source' => 'carrybee',
            ];
        } catch (\Throwable $e) {
            return [
                'collectable_amount' => $fallbackCollectable,
                'delivery_fee' => $fallbackDeliveryFee,
                'cod_fee' => $fallbackCodFee,
                'has_consignment' => true,
                'source' => 'local',
            ];
        }
    }

    private function normalizePrice($value): ?float
    {
        return is_null($value) ? null : round((float) $value, 2);
    }

    private function resolveAdminPrice($item, ?float $unitPrice): ?float
    {
        $adminPrice = $item->admin_price ?? $item->product?->admin_price ?? null;

        if (!is_null($adminPrice)) {
            return $this->normalizePrice($adminPrice);
        }

        return !is_null($unitPrice) ? (float) ceil($unitPrice * 1.05) : null;
    }

    private function calculateItemResellerProfit($item): float
    {
        $qty = (int) ($item->qty ?? 0);
        $adminPrice = $this->normalizePrice($item->admin_price ?? $item->unit_price);
        $resellerPrice = $this->normalizePrice($item->reseller_price);

        if (is_null($adminPrice) || is_null($resellerPrice)) {
            return 0;
        }

        return round($qty * ($resellerPrice - $adminPrice), 2);
    }

    private function calculateItemCompanyProductCommission($item): float
    {
        $qty = (int) ($item->qty ?? 0);
        $unitPrice = $this->normalizePrice($item->unit_price);
        $adminPrice = $this->normalizePrice($item->admin_price ?? $item->unit_price);

        if (is_null($unitPrice) || is_null($adminPrice)) {
            return 0;
        }

        return round($qty * ($adminPrice - $unitPrice), 2);
    }

    private function createOrderSettlements(Order $order, ?int $createdBy = null): void
    {
        $order->loadMissing(['items.shop']);

        $itemsByVendor = $order->items->groupBy('shop_id');
        foreach ($itemsByVendor as $vendorId => $items) {
            if (empty($vendorId)) {
                continue;
            }

            $vendorAmount = round($items->sum(function ($item) {
                return (float) ($item->unit_price ?? 0) * (int) ($item->qty ?? 0);
            }), 2);

            $vendor = $items->first()?->shop;

            OrderSettlement::updateOrCreate(
                [
                    'order_id' => $order->id,
                    'settlement_type' => OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE,
                    'vendor_id' => $vendorId,
                ],
                [
                    'payable_user_id' => $vendor?->user_id,
                    'user_type' => 'vendor',
                    'settleable_amount' => $vendorAmount,
                    'currency' => 'BDT',
                    'status' => OrderSettlement::STATUS_PENDING,
                    'admin_note' => 'Supplier product price settlement for order #' . $order->order_number,
                    'trx_id' => 'SET-' . $order->id . '-SUP-' . $vendorId,
                    'created_by' => $createdBy,
                ]
            );
        }

        $resellerProfit = round($order->items->sum(function ($item) {
            return $this->calculateItemResellerProfit($item);
        }), 2);

        OrderSettlement::updateOrCreate(
            [
                'order_id' => $order->id,
                'settlement_type' => OrderSettlement::TYPE_RESELLER_PROFIT,
                'payable_user_id' => $order->user_id,
            ],
            [
                'vendor_id' => null,
                'user_type' => 'dropshipper',
                'settleable_amount' => $resellerProfit,
                'currency' => 'BDT',
                'status' => OrderSettlement::STATUS_PENDING,
                'admin_note' => 'Dropshipper profit settlement for order #' . $order->order_number,
                'trx_id' => 'SET-' . $order->id . '-RES-' . $order->user_id,
                'created_by' => $createdBy,
            ]
        );

        $logisticData = $this->getCarrybeeLogisticData($order);
        $collectableAmount = round((float) $logisticData['collectable_amount'], 2);
        $chargedShippingFee = round((float) ($order->shipping_fee ?? 0), 2);
        $deliveryFee = round((float) $logisticData['delivery_fee'], 2);
        $codFee = round((float) $logisticData['cod_fee'], 2);
        $totalDeliveryCost = round($deliveryFee + $codFee, 2);
        $hasConsignment = (bool) $logisticData['has_consignment'];
        $logisticSource = $logisticData['source'];

        $shippingSettlement = OrderSettlement::updateOrCreate(
            [
                'order_id' => $order->id,
                'settlement_type' => OrderSettlement::TYPE_SHIPPING_CHARGE,
                'payable_user_id' => null,
            ],
            [
                'vendor_id' => null,
                'user_type' => 'shipping',
                'settleable_amount' => $hasConsignment ? $totalDeliveryCost : 0,
                'currency' => 'BDT',
                'status' => $hasConsignment ? OrderSettlement::STATUS_SETTLED : OrderSettlement::STATUS_PENDING,
                'admin_note' => $hasConsignment
                    ? 'Shipping charge already settled for order #' . $order->order_number . " (delivery_fee {$deliveryFee} + cod_fee {$codFee} = {$totalDeliveryCost}, {$logisticSource})"
                    : 'Shipping charge not settled: no delivery assignment consignment for order #' . $order->order_number,
                'trx_id' => 'SET-' . $order->id . '-SHP',
                'created_by' => $createdBy,
                'settled_at' => $hasConsignment ? now() : null,
            ]
        );

        $this->companyTransactions->recordSettlement($shippingSettlement);

        $logisticEarning = $hasConsignment ? round($chargedShippingFee - $totalDeliveryCost, 2) : 0;
        OrderSettlement::updateOrCreate(
            [
                'order_id' => $order->id,
                'settlement_type' => OrderSettlement::TYPE_COMPANY_LOGISTIC_EARNING,
                'payable_user_id' => null,
            ],
            [
                'vendor_id' => null,
                'user_type' => 'company',
                'settleable_amount' => $logisticEarning,
                'currency' => 'BDT',
                'status' => OrderSettlement::STATUS_PENDING,
                'admin_note' => $hasConsignment
                    ? 'Company logistic earning for order #' . $order->order_number . " (shipping_fee {$chargedShippingFee} - total_delivery_cost {$totalDeliveryCost}; delivery_fee {$deliveryFee}, cod_fee {$codFee}, {$logisticSource}, collectable {$collectableAmount})"
                    : 'Company logistic earning not calculated: no delivery assignment consignment for order #' . $order->order_number,
                'trx_id' => 'SET-' . $order->id . '-COM-LOG',
                'created_by' => $createdBy,
            ]
        );

        $companyProductCommission = round($order->items->sum(function ($item) {
            return $this->calculateItemCompanyProductCommission($item);
        }), 2);

        OrderSettlement::updateOrCreate(
            [
                'order_id' => $order->id,
                'settlement_type' => OrderSettlement::TYPE_COMPANY_PRODUCT_COMMISSION,
                'payable_user_id' => null,
            ],
            [
                'vendor_id' => null,
                'user_type' => 'company',
                'settleable_amount' => $companyProductCommission,
                'currency' => 'BDT',
                'status' => OrderSettlement::STATUS_PENDING,
                'admin_note' => 'Company product commission earning for order #' . $order->order_number . ' (admin_price - unit_price)',
                'trx_id' => 'SET-' . $order->id . '-COM-COM',
                'created_by' => $createdBy,
            ]
        );
    }

    /**
     * POST /orders/checkout
     * Body: user_id, customer_name, customer_phone, shipping_address, zone, district, area, lat, lon, note
     *
     * Converts ACTIVE cart -> order + order_items in ONE DB transaction
     */
    public function checkout(Request $request)
    {
        $transactionStarted = false;
        try {
            // Defensive handling for items passed as JSON string or stringified '[object Object]'
            if ($request->has('items') && is_string($request->input('items'))) {
                $rawItemsStr = trim($request->input('items'));
                if ($rawItemsStr === '[object Object]' || $rawItemsStr === '') {
                    $request->merge(['items' => null]);
                } else {
                    $decoded = json_decode($rawItemsStr, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                        $request->merge(['items' => $decoded]);
                    }
                }
            }

            $validated = $request->validate([
                'user_id' => ['required', 'integer', 'exists:users,id'],

                'customer_name' => ['nullable', 'string', 'max:255'],
                'customer_phone' => ['nullable', 'string', 'max:50'],
                'shipping_address' => ['nullable', 'string', 'max:1000'],

                'division' => ['nullable', 'string', 'max:100'],
                'zone' => ['nullable', 'string', 'max:100'],
                'district' => ['nullable', 'string', 'max:100'],
                'area' => ['nullable', 'string', 'max:100'],
                'thana' => ['nullable', 'string', 'max:100'],
                'lat' => ['nullable', 'numeric'],
                'lon' => ['nullable', 'numeric'],

                'delivery_charge' => ['required', 'numeric', 'min:0'],
                'note' => ['nullable', 'string'],

                // Direct checkout support (Phase 5 Two-Step flow)
                'customer_collection_amount' => ['nullable', 'numeric', 'min:0'],
                'collection_amount' => ['nullable', 'numeric', 'min:0'],
                'product_id' => ['nullable', 'integer', 'exists:products,id'],
                'qty' => ['nullable', 'integer', 'min:1'],
                'attribute_id' => ['nullable', 'integer'],
                'items' => ['nullable', 'array'],
            ]);

            $actor = $request->user();
            if (!$actor || $actor->banned !== 0
                || ((int) $actor->id !== (int) $validated['user_id'] && !$actor->canManagePlatformAccounts())) {
                return $this->failed('Not allowed to place an order for this user', null, 403);
            }

            if (empty($validated['area']) && !empty($validated['thana'])) {
                $validated['area'] = $validated['thana'];
            }

            $rawCollectionAmount = $request->input('customer_collection_amount') ?? $request->input('collection_amount');
            $hasCollectionAmount = !is_null($rawCollectionAmount) && $rawCollectionAmount !== '';
            $collectionAmount = $hasCollectionAmount ? (float) $rawCollectionAmount : null;

            // Direct items or Cart items resolution
            $hasDirectItems = $request->has('items') || $request->filled('product_id');
            $resolvedItems = [];
            $cart = null;

            if ($hasDirectItems) {
                if ($request->has('items') && is_array($request->input('items'))) {
                    $rawItems = $request->input('items');
                } else {
                    $rawItems = [[
                        'product_id' => (int) $request->input('product_id'),
                        'qty' => (int) $request->input('qty', 1),
                        'attribute_id' => $request->input('attribute_id') ? (int) $request->input('attribute_id') : null,
                        'reseller_price' => $request->input('reseller_price'),
                    ]];
                }

                foreach ($rawItems as $idx => $rItem) {
                    $pId = (int) ($rItem['product_id'] ?? 0);
                    $product = Product::find($pId);
                    if (!$product) {
                        return $this->failed("Product with ID {$pId} not found", null, 404);
                    }
                    $resolvedItems[] = (object) [
                        'id' => 'direct_' . ($idx + 1),
                        'product_id' => $product->id,
                        'shop_id' => $product->shop_id ?? $product->vendor_id,
                        'attribute_id' => $rItem['attribute_id'] ?? null,
                        'qty' => max(1, (int) ($rItem['qty'] ?? 1)),
                        'product' => $product,
                        'unit_price' => $product->unit_price,
                        'admin_price' => $product->admin_price,
                        'reseller_price' => $rItem['reseller_price'] ?? null,
                        'note' => $rItem['note'] ?? null,
                    ];
                }
            } else {
                $cart = Cart::where('user_id', $validated['user_id'])
                    ->where('status', 'active')
                    ->latest()
                    ->first();

                if (!$cart) {
                    $this->storeOrderError($request, 'Checkout failed: active cart not found', $this->resolveCheckoutUser($request), 'warning');
                    return $this->failed('Active cart not found', null, 404);
                }

                $cartItems = CartItem::with(['product'])
                    ->where('cart_id', $cart->id)
                    ->get();

                if ($cartItems->count() === 0) {
                    $this->storeOrderError($request, 'Checkout failed: cart is empty', $this->resolveCheckoutUser($request), 'warning');
                    return $this->failed('Cart is empty', null, 409);
                }

                $resolvedItems = $cartItems;
            }

            // Also stops old carts and saved links when the vendor was switched off later.
            foreach ($resolvedItems as $item) {
                if (!$item->product || !$item->product->canBeOrdered()) {
                    $name = $item->product?->name;
                    $errorData = ['product_id' => $item->product_id, 'product_name' => $name];
                    $this->storeOrderError($request, 'Checkout failed: product is not available', $this->resolveCheckoutUser($request), 'warning', null, $errorData);

                    return $this->failed($name
                        ? "“{$name}” এখন পাওয়া যাচ্ছে না।" . ($cart ? ' কার্ট থেকে সরিয়ে আবার চেষ্টা করুন।' : '')
                        : Product::NOT_ORDERABLE_MESSAGE, $errorData, 422);
                }
            }

            $shippingFee = (float) $request->input('delivery_charge', 0);
            $discount = 0;
            $subtotal = 0;
            $resellerProfit = 0;
            $itemPricing = [];

            if ($hasCollectionAmount) {
                // Phase 5 business rule:
                // Estimated Dropshipper Profit = Customer Collection Amount - Product Cost - Delivery Charge - COD Charge (1%)
                $codFee = round($collectionAmount * 0.01, 2);
                $totalBaseCost = 0;
                $totalQty = 0;

                foreach ($resolvedItems as $item) {
                    $qty = (int) ($item->qty ?? 1);
                    $totalQty += $qty;
                    $unitPrice = $this->normalizePrice($item->unit_price ?? $item->product?->unit_price);
                    $adminPrice = $this->resolveAdminPrice($item, $unitPrice);
                    $totalBaseCost += round($qty * $adminPrice, 2);
                }

                $resellerProfit = round($collectionAmount - $totalBaseCost - $shippingFee - $codFee, 2);

                if ($collectionAmount < round($totalBaseCost + $shippingFee + $codFee, 2)) {
                    $errorData = [
                        'collection_amount' => $collectionAmount,
                        'total_product_cost' => $totalBaseCost,
                        'delivery_charge' => $shippingFee,
                        'cod_fee' => $codFee,
                        'estimated_profit' => $resellerProfit,
                    ];
                    $this->storeOrderError(
                        $request,
                        'Checkout failed: Customer Collection Amount is insufficient to cover base cost, delivery, and COD fee',
                        $this->resolveCheckoutUser($request),
                        'warning',
                        null,
                        $errorData
                    );
                    return $this->failed('Customer Collection Amount is insufficient to cover product cost and delivery charges', $errorData, 422);
                }

                $total = round($collectionAmount, 2);
                $subtotal = round($collectionAmount - $shippingFee, 2);

                // Allocate item prices proportionally
                foreach ($resolvedItems as $item) {
                    $qty = (int) ($item->qty ?? 1);
                    $unitPrice = $this->normalizePrice($item->unit_price ?? $item->product?->unit_price);
                    $adminPrice = $this->resolveAdminPrice($item, $unitPrice);
                    $itemResellerPrice = $totalQty > 0 ? round(($collectionAmount - $shippingFee - $codFee) / $totalQty, 2) : $adminPrice;
                    $lineTotal = round($qty * $itemResellerPrice, 2);
                    $lineProfit = round($qty * ($itemResellerPrice - $adminPrice), 2);

                    $itemPricing[$item->id] = [
                        'unit_price' => $unitPrice,
                        'admin_price' => $adminPrice,
                        'reseller_price' => $itemResellerPrice,
                        'line_total' => $lineTotal,
                        'line_total_reseller_profit' => $lineProfit,
                    ];
                }
            } else {
                // Legacy / Standard cart calculation
                foreach ($resolvedItems as $ci) {
                    $qty = (int) ($ci->qty ?? 0);
                    $unitPrice = $this->normalizePrice($ci->unit_price ?? $ci->product?->unit_price);
                    $adminPrice = $this->resolveAdminPrice($ci, $unitPrice);
                    $resellerPrice = $this->normalizePrice($ci->reseller_price ?? $adminPrice);

                    if (!is_null($adminPrice) && !is_null($resellerPrice) && $resellerPrice < $adminPrice) {
                        $errorData = [
                            'item_id'        => $ci->id,
                            'product_id'     => $ci->product_id,
                            'admin_price'    => $adminPrice,
                            'reseller_price' => $resellerPrice,
                        ];
                        $this->storeOrderError(
                            $request,
                            'Checkout failed: Cart item reseller price cannot be less than admin price',
                            $this->resolveCheckoutUser($request),
                            'warning',
                            null,
                            $errorData
                        );
                        return $this->failed('Cart item reseller price can not be less than admin price', $errorData, 422);
                    }

                    $lineTotal = !is_null($resellerPrice) ? round($qty * $resellerPrice, 2) : 0;
                    $lineResellerProfit = (!is_null($resellerPrice) && !is_null($adminPrice))
                        ? round($qty * ($resellerPrice - $adminPrice), 2)
                        : 0;

                    $subtotal += $lineTotal;
                    $resellerProfit += $lineResellerProfit;
                    $itemPricing[$ci->id] = [
                        'unit_price' => $unitPrice,
                        'admin_price' => $adminPrice,
                        'reseller_price' => $resellerPrice,
                        'line_total' => $lineTotal,
                        'line_total_reseller_profit' => $lineResellerProfit,
                    ];
                }

                $total = round(($subtotal + $shippingFee) - $discount, 2);
            }

            DB::beginTransaction();
            $transactionStarted = true;

            // Generate an order_number that is human-friendly and unique
            $orderNumber = 'ORD-' . date('Ymd') . '-' . strtoupper(Str::random(6));

            $firstItem = is_array($resolvedItems) ? ($resolvedItems[0] ?? null) : $resolvedItems->first();
            $vendorId = $firstItem?->shop_id ?? $firstItem?->product?->vendor_id ?? null;

            $order = Order::create([
                'user_id' => $validated['user_id'],
                'order_number' => $orderNumber,

                'status' => 1,
                'payment_status' => 'unpaid',

                'customer_name' => $validated['customer_name'] ?? null,
                'customer_phone' => $validated['customer_phone'] ?? null,
                'shipping_address' => $validated['shipping_address'] ?? null,

                'zone' => $validated['zone'] ?? null,
                'district' => $validated['district'] ?? null,
                'area' => $validated['area'] ?? null,
                'lat' => $validated['lat'] ?? null,
                'lon' => $validated['lon'] ?? null,

                'subtotal' => round($subtotal, 2),
                'reseller_price' => round($subtotal, 2),
                'reseller_profit' => round($resellerProfit, 2),
                'shipping_fee' => $shippingFee,
                'discount' => $discount,
                'total' => $total,
                'vendor_id' => $vendorId,

                'note' => $validated['note'] ?? null,
            ]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status_id' => 1,
                'note' => 'Order created via checkout',
                'changed_by' => $validated['user_id'],
                'source' => OrderStatusHistory::SOURCE_SYSTEM,
            ]);

            foreach ($resolvedItems as $ci) {
                $product = $ci->product;
                $pricing = $itemPricing[$ci->id];

                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $ci->product_id,
                    'shop_id' => $ci->shop_id ?? $product?->vendor_id,
                    'attribute_id' => $ci->attribute_id,

                    // Snapshot important product fields
                    'product_name' => $product ? ($product->name ?? null) : null,
                    'sku' => $product ? ($product->sku ?? null) : null,

                    // Snapshot cart-time pricing
                    'unit_price' => $pricing['unit_price'],
                    'admin_price' => $pricing['admin_price'],
                    'reseller_price' => $pricing['reseller_price'],
                    'qty' => $ci->qty,
                    'line_total' => $pricing['line_total'],
                    'line_total_reseller_profit' => $pricing['line_total_reseller_profit'],

                    'status' => 1,
                    'note' => $ci->note ?? null,
                ]);
            }

            // Mark cart as checked_out if cart was used
            if ($cart) {
                $cart->status = 'checked_out';
                $cart->save();
            }

            // Check advance eligibility (< 5 completed orders rule)
            $eligibility = $this->orderAccountingService->checkAdvanceEligibility($order->user_id);
            $payFromWallet = filter_var($request->input('pay_from_wallet', false), FILTER_VALIDATE_BOOLEAN);
            $advanceAmountInput = (float) $request->input('advance_amount', 0);
            
            // Advance delivery charge reflects actual calculated delivery charge ($shippingFee)
            if ($eligibility['requires_advance']) {
                $advanceAmount = $advanceAmountInput > 0 ? $advanceAmountInput : (float) $shippingFee;
            } else {
                $advanceAmount = $advanceAmountInput > 0 ? $advanceAmountInput : 0.00;
            }

            $paidAdvance = null; // alerted to admins after commit
            if ($eligibility['requires_advance'] || $advanceAmountInput > 0) {
                if ($payFromWallet) {
                    $this->orderAccountingService->payAdvanceFromWallet($order, $advanceAmount);
                    $paidAdvance = ['amount' => $advanceAmount, 'method' => 'wallet', 'trx_id' => null];
                } elseif ($request->filled('advance_trx_id')) {
                    // bKash/Nagad recharges only the part the wallet doesn't cover; the deposit
                    // is taken from the wallet once the recharge is verified.
                    $this->orderAccountingService->processOrderBooking($order, [
                        'amount' => $advanceAmount,
                        'status' => 'pending',
                        'recipient' => 'platform',
                    ]);
                    $result = $this->orderAccountingService->submitAdvanceRecharge(
                        $order,
                        $request->input('advance_payment_method', 'bkash'),
                        $request->input('advance_trx_id'),
                        $request->input('advance_sender_phone'),
                        $advanceAmount
                    );
                    $paidAdvance = $result['mode'] === 'wallet'
                        ? ['amount' => $advanceAmount, 'method' => 'wallet', 'trx_id' => null]
                        : [
                            'amount' => (float) $result['topup']->amount,
                            'method' => $request->input('advance_payment_method', 'bkash'),
                            'trx_id' => $request->input('advance_trx_id'),
                            'deposit' => $advanceAmount,
                        ];
                } else {
                    // Pay later option: Order created with advance_status = 'pending'
                    $this->orderAccountingService->processOrderBooking($order, [
                        'amount' => $advanceAmount,
                        'status' => 'pending',
                        'recipient' => 'platform',
                        'payment_method' => $request->input('advance_payment_method', null),
                        'trx_id' => null,
                        'sender_phone' => null,
                    ]);
                }
            } else {
                // No advance required
                $this->orderAccountingService->processOrderBooking($order, [
                    'amount' => 0.00,
                    'status' => 'none',
                    'recipient' => 'none',
                ]);
            }

            DB::commit();
            $transactionStarted = false;

            // Quick order: mark the "Continue to Checkout" attempt as ordered (Checkout Attempts report).
            try {
                \App\Models\CheckoutAttempt::markOrdered($request->input('checkout_attempt_uid'), $order);
            } catch (\Throwable $e) {
                Log::warning('Could not link checkout attempt to order', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }

            $order->load(['items', 'user', 'vendor.user']);
            $formattedTotal = number_format((float) $order->total, 2, '.', '');

            $this->notificationService->createNotificationSafely([
                'title'      => 'New Order Created',
                'subtitle'   => "Order {$order->order_number} created. Total {$formattedTotal} BDT.",
                'created_by' => $order->user_id,
                'send_to'    => $order->user_id,
                'is_seen'    => false,
                'type'       => 'order',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'order',
            ]);

            if ($order->vendor?->user_id) {
                $this->notificationService->createNotificationSafely([
                    'title'      => 'New Vendor Order',
                    'subtitle'   => "Order {$order->order_number} includes product(s) from your shop.",
                    'created_by' => $order->user_id,
                    'send_to'    => $order->vendor->user_id,
                    'is_seen'    => false,
                    'type'       => 'order',
                    'is_active'  => true,
                    'image'      => null,
                    'module'     => 'order',
                ]);
            }

            $this->notificationService->createAdminNotifications([
                'title'      => 'New Checkout Order',
                'subtitle'   => "Order {$order->order_number} placed. Total {$formattedTotal} BDT.",
                'created_by' => $order->user_id,
                'is_seen'    => false,
                'type'       => 'order',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'order',
            ]);

            // Push delivery happens after commit; an FCM outage must not undo checkout.
            try {
                $pushData = [
                    'type' => 'order_created',
                    'order_id' => (string) $order->id,
                    'order_number' => (string) $order->order_number,
                ];
                $pushTargets = [];

                if ($order->user) {
                    $pushTargets[] = [
                        'user' => $order->user,
                        'title' => 'Order placed',
                        'body' => "Your order {$order->order_number} was placed successfully.",
                    ];
                }

                if ($order->vendor?->user) {
                    $pushTargets[] = [
                        'user' => $order->vendor->user,
                        'title' => 'New vendor order',
                        'body' => "Order {$order->order_number} includes product(s) from your shop.",
                    ];
                }

                User::query()
                    ->where(function ($query) {
                        $query->where('role', 'admin')->orWhere('user_type', 'admin');
                    })
                    ->get()
                    ->each(function (User $admin) use (&$pushTargets, $formattedTotal, $order) {
                        $pushTargets[] = [
                            'user' => $admin,
                            'title' => 'New checkout order',
                            'body' => "Order {$order->order_number} placed. Total {$formattedTotal} BDT.",
                        ];
                    });

                $sentToUserIds = [];
                foreach ($pushTargets as $pushTarget) {
                    /** @var User $recipient */
                    $recipient = $pushTarget['user'];
                    if (isset($sentToUserIds[$recipient->id])) {
                        continue;
                    }

                    $sentToUserIds[$recipient->id] = true;
                    $this->firebasePushNotificationService->sendToUser(
                        $recipient,
                        $pushTarget['title'],
                        $pushTarget['body'],
                        $pushData
                    );
                }
            } catch (\Throwable $pushException) {
                Log::warning('Order checkout push notification processing failed.', [
                    'order_id' => $order->id,
                    'exception' => $pushException->getMessage(),
                ]);
            }

            if ($paidAdvance && $paidAdvance['amount'] > 0) {
                $this->alertAdminsAdvancePaid($order, (float) $paidAdvance['amount'], $paidAdvance['method'], $paidAdvance['trx_id'], $paidAdvance['deposit'] ?? null);
            }

            $adminNumber = config('services.muthobarta.admin_number', '01941606310');
            if ($adminNumber) {
                $this->smsService->send(
                    $adminNumber,
                    "New order {$order->order_number} placed. Total {$order->total} BDT.",
                    'order_checkout'
                );
            }

            return $this->success('Checkout successful. Order created.', $order, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            if ($transactionStarted && DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->storeOrderError($request, 'Checkout validation failed', $this->resolveCheckoutUser($request), 'warning', $e);
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            if ($transactionStarted && DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->storeOrderError($request, 'Checkout failed with server error', $this->resolveCheckoutUser($request), 'error', $e);
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/list/{userId}?per_page=20&search=...
     * List or search orders belonging to a dropshipper/customer.
     */
    public function listOrdersByUser($userId, Request $request)
    {
        try {
            if ($deny = RecordAccess::denyUnlessOwner($request, $userId, 'You can only view your own records')) {
                return $deny;
            }
            $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
            $dateFilters = $request->validate([
                'period' => ['sometimes', 'nullable', 'in:all,today,yesterday,custom'],
                'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            ]);
            if (!empty($dateFilters['date_from']) && !empty($dateFilters['date_to'])
                && $dateFilters['date_to'] < $dateFilters['date_from']) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'date_to' => 'The end date must be on or after the start date.',
                ]);
            }
            $search = trim((string) $request->get('search', ''));
            // collectable_amount feeds the COD/profit breakdown columns on My Orders.
            $query = Order::where('user_id', $userId)->with([
                'status',
                // collectable_amount: money columns; consignment_id: Live Track column
                // (also saves the per-order lookup in Order::getConsignmentId()).
                'deliveryInformation:id,order_id,collectable_amount,consignment_id',
                // Item thumbnails for the list (only the columns the image needs).
                'items:id,order_id,product_id,product_name,qty',
                'items.product:id,thumbnail_img',
                'items.product.primaryImage:id,file_name,external_link',
            ]);

            $dateTimezone = 'Asia/Dhaka';
            $period = $dateFilters['period'] ?? 'all';
            if ($period === 'today' || $period === 'yesterday') {
                $date = \Carbon\Carbon::now($dateTimezone);
                if ($period === 'yesterday') {
                    $date->subDay();
                }
                $dateFrom = $date->copy()->startOfDay()->utc();
                $dateTo = $date->copy()->endOfDay()->utc();
                $query->whereBetween('created_at', [$dateFrom, $dateTo]);
            } elseif ($period === 'custom' || !empty($dateFilters['date_from']) || !empty($dateFilters['date_to'])) {
                if (!empty($dateFilters['date_from'])) {
                    $dateFrom = \Carbon\Carbon::createFromFormat('!Y-m-d', $dateFilters['date_from'], $dateTimezone)->utc();
                    $query->where('created_at', '>=', $dateFrom);
                }
                if (!empty($dateFilters['date_to'])) {
                    $dateTo = \Carbon\Carbon::createFromFormat('!Y-m-d', $dateFilters['date_to'], $dateTimezone)->endOfDay()->utc();
                    $query->where('created_at', '<=', $dateTo);
                }
            }

            if ($search !== '') {
                $latinSearch = strtr($search, [
                    '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
                    '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
                ]);
                $phoneDigits = preg_replace('/\D+/', '', $latinSearch) ?? '';
                $phoneSearches = [];

                if (strlen($phoneDigits) >= 7) {
                    $phoneSearches[] = $phoneDigits;
                    if (str_starts_with($phoneDigits, '880')) {
                        $phoneSearches[] = '0' . substr($phoneDigits, 3);
                    } elseif (str_starts_with($phoneDigits, '0')) {
                        $phoneSearches[] = '880' . substr($phoneDigits, 1);
                    } elseif (strlen($phoneDigits) === 10 && str_starts_with($phoneDigits, '1')) {
                        $phoneSearches[] = '0' . $phoneDigits;
                        $phoneSearches[] = '880' . $phoneDigits;
                    }
                    $phoneSearches = array_values(array_unique(array_filter($phoneSearches)));
                }

                $query->where(function ($q) use ($search, $latinSearch, $phoneSearches) {
                    $like = "%{$search}%";
                    $q->where('order_number', 'like', $like)
                        ->orWhere('customer_name', 'like', $like)
                        ->orWhere('customer_phone', 'like', $like)
                        ->orWhere('shipping_address', 'like', $like)
                        ->orWhereHas('deliveryInformation', fn ($delivery) => $delivery->where('consignment_id', 'like', $like))
                        ->orWhereHas('items', function ($items) use ($like) {
                            $items->where('product_name', 'like', $like)
                                ->orWhereHas('product', fn ($product) => $product->where('name', 'like', $like));
                        });

                    if (ctype_digit($latinSearch)) {
                        $q->orWhere('orders.id', (int) $latinSearch);
                    }

                    $this->applyNormalizedPhoneSearch($q, 'customer_phone', $phoneSearches);
                });
            }

            // Separate field filters (Consignment ID / Order ID / Name / Phone / Status), combined with AND.
            $toLatin = fn (string $v) => strtr($v, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
                '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
            if (($consignment = trim((string) $request->get('consignment_id', ''))) !== '') {
                $query->whereHas('deliveryInformation', fn ($d) => $d->where('consignment_id', 'like', '%' . $toLatin($consignment) . '%'));
            }
            if (($orderNo = trim((string) $request->get('order_number', ''))) !== '') {
                $orderNo = $toLatin($orderNo);
                $query->where(function ($q) use ($orderNo) {
                    $q->where('order_number', 'like', "%{$orderNo}%");
                    if (ctype_digit($orderNo)) {
                        $q->orWhere('orders.id', (int) $orderNo);
                    }
                });
            }
            if (($name = trim((string) $request->get('customer_name', ''))) !== '') {
                $query->where('customer_name', 'like', "%{$name}%");
            }
            if (($phone = trim((string) $request->get('customer_phone', ''))) !== '') {
                $digits = preg_replace('/\D+/', '', $toLatin($phone)) ?? '';
                if ($digits === '') {
                    $query->whereRaw('1 = 0');
                } else {
                    // Drop the country code / leading 0 so 017…, 88017… and +88017… all match,
                    // and compare against the stored phone with spaces, dashes, + etc. removed
                    // (customers' phones are saved as typed, e.g. "01917-892100", "+880 1917…").
                    $core = preg_replace('/^(?:880|0)/', '', $digits) ?: $digits;
                    $normalized = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
                    $query->whereRaw("{$normalized} LIKE ?", ['%' . $core . '%']);
                }
            }
            if ($request->filled('status') && ctype_digit((string) $request->get('status'))) {
                $query->where('orders.status', (int) $request->get('status'));
            }

            // CarryBee-style sections (?section=&stage=) + their counts.
            $journeyCounts = app(\App\Service\OrderJourneyService::class)->apply($query, $request);

            $orders = $query
                ->latest()
                ->paginate($perPage);

            // invoices.dropshipper: this dropshipper's profit payout invoice (supplier invoices are admin-only).
            app(\App\Service\OrderInvoiceFlags::class)->attach($orders->getCollection(), [\App\Service\OrderInvoiceFlags::DROPSHIPPER]);

            return $this->success('Orders fetched successfully', $orders->toArray() + ['journey_counts' => $journeyCounts]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function replacementProducts(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $search = trim($validated['search'] ?? '');
        $products = Product::query()
            ->select(['id', 'name', 'sku', 'vendor_id', 'unit_price', 'admin_price', 'current_stock'])
            ->with(['vendor:id,shop_name', 'productAttributes.attribute:id,name', 'productAttributes.value:id,value'])
            ->whereHas('vendor', fn ($query) => $query->where('is_active', true))
            ->where('current_stock', '>', 0)
            ->whereNotNull('unit_price')
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($match) use ($search) {
                    $match->where('name', 'like', '%'.$search.'%')
                        ->orWhere('sku', 'like', '%'.$search.'%');
                    if (ctype_digit($search)) {
                        $match->orWhere('id', $search);
                    }
                });
            })
            ->orderBy('name')->orderBy('id')->paginate(12);

        return $this->success('Replacement products fetched successfully', $products);
    }

    private function itemReplacementBlockReason(Order $order): ?string
    {
        if ($order->items->count() !== 1) {
            return 'Product replacement is only available for single-item orders.';
        }
        if (str_starts_with((string) $order->order_number, 'ORD-P')) {
            return 'Partner orders reserve stock and cannot be replaced from this editor.';
        }
        if (!in_array((int) $order->status, [1, 2, 3], true) || $order->deliveryInformation || $order->deliveryMan()->exists() || $order->hasConsignment()) {
            return 'Only orders awaiting fulfillment with no delivery assignment can change products.';
        }
        if (in_array(strtolower((string) $order->payment_status), ['paid', 'partial', 'partially_paid', 'refunded'], true)
            || $order->is_carrybee_paid || $order->courier_cost_confirmed
            || $order->settlements()->exists()
            || $order->accountingLedgers()->where('entry_type', 'delivery_completed')->exists()
            || SettlementInvoice::whereJsonContains('order_ids', (int) $order->id)->exists()) {
            return 'Product replacement is locked because payment, delivery costs, or settlement have already been recorded.';
        }

        return null;
    }

    public function updateOrder(Request $request, $id)
    {
        DB::beginTransaction();
        try {
            /** @var Order|null $order */
            $order = Order::with(['items', 'deliveryInformation'])->where('id', $id)->lockForUpdate()->first();
            if (!$order) {
                DB::rollBack();
                return $this->failed('Order not found', null, 404);
            }

            // Lock order: reject update if consignment has already been created/linked
            if ($order->hasConsignment()) {
                DB::rollBack();
                return $this->failed(
                    'This order cannot be edited because its delivery consignment has already been created.',
                    [
                        'order_id' => $order->id,
                        'consignment_id' => $order->getConsignmentId(),
                        'locked' => true,
                    ],
                    422
                );
            }

            $validated = $request->validate([
                // Customer & Delivery Information
                'customer_name'    => ['nullable', 'string', 'max:255'],
                'customer_phone'   => ['nullable', 'string', 'max:50'],
                'shipping_address' => ['nullable', 'string', 'max:1000'],
                'zone'             => ['nullable', 'string', 'max:100'],
                'district'         => ['nullable', 'string', 'max:100'],
                'area'             => ['nullable', 'string', 'max:100'],
                'lat'              => ['nullable', 'numeric'],
                'lon'              => ['nullable', 'numeric'],
                'note'             => ['nullable', 'string'],

                // Financials & Charges
                'shipping_fee'     => ['nullable', 'numeric', 'min:0'],
                'delivery_charge'  => ['nullable', 'numeric', 'min:0'],
                'discount'         => ['nullable', 'numeric', 'min:0'],
                'subtotal'         => ['nullable', 'numeric', 'min:0'],
                'total'            => ['nullable', 'numeric', 'min:0'],

                // Payment Information
                'payment_status'   => ['nullable', 'string', 'max:50'],
                'advance_amount'   => ['nullable', 'numeric', 'min:0'],
                'advance_payment_method' => ['nullable', 'string', 'max:50'],
                'advance_trx_id'   => ['nullable', 'string', 'max:100'],
                'advance_sender_phone' => ['nullable', 'string', 'max:50'],
                'advance_status'   => ['nullable', 'string', 'in:none,pending,approved,rejected'],
                'paid_amount'      => ['nullable', 'numeric', 'min:0'],
                'due_amount'       => ['nullable', 'numeric', 'min:0'],

                // Line items
                'items'            => ['nullable', 'array', 'min:1'],
                // id: an existing line. A new line has no id and names the line it was split from
                // (same product, another variant), e.g. qty 2 → one Red + one Blue.
                'items.*.id'       => ['nullable', 'integer', 'distinct'],
                'items.*.split_from_id' => ['nullable', 'integer'],
                'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
                'items.*.expected_product_id' => ['nullable', 'integer'],
                'items.*.qty'      => ['required_with:items', 'integer', 'min:1'],
                'items.*.reseller_price' => ['required_with:items', 'numeric', 'min:0'],
                'items.*.admin_price' => ['nullable', 'numeric', 'min:0'],
                'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
                'items.*.product_name' => ['nullable', 'string', 'max:255'],
                'items.*.sku'      => ['nullable', 'string', 'max:100'],
                'items.*.attribute_id' => ['nullable', 'integer'],
                'items.*.shop_id'  => ['nullable', 'integer'],
                'items.*.note'     => ['nullable', 'string'],
            ]);

            $originalItems = $order->items->mapWithKeys(fn (OrderItem $item) => [
                $item->id => OrderItemChangeLog::snapshot($item),
            ]);

            // Process order items
            $replacement = null;
            $addedItems = collect();
            $removedItems = collect();
            if (isset($validated['items'])) {
                $orderItemIds = $order->items->pluck('id')->map(fn ($itemId) => (int) $itemId);
                $submittedIds = collect($validated['items'])->pluck('id')->filter()->map(fn ($itemId) => (int) $itemId);
                if ($submittedIds->diff($orderItemIds)->isNotEmpty()) {
                    DB::rollBack();
                    return $this->failed('Items must match the existing order lines. Reload the order and try again.', null, 422);
                }

                // New lines: a split of an existing line of the same product (another variant).
                foreach ($validated['items'] as $itemData) {
                    if (!empty($itemData['id'])) {
                        continue;
                    }
                    $source = $order->items->firstWhere('id', (int) ($itemData['split_from_id'] ?? 0));
                    if (!$source) {
                        DB::rollBack();
                        return $this->failed('A new line must be split from an existing line of this order. Reload the order and try again.', null, 422);
                    }
                    if (isset($itemData['product_id']) && (int) $itemData['product_id'] !== (int) $source->product_id) {
                        DB::rollBack();
                        return $this->failed('A split line must be the same product. To change the product, use Replace on the line.', null, 422);
                    }
                }

                // A removed line is only allowed if its product is still in the order (merging a split back).
                $removedItems = $order->items->reject(fn (OrderItem $item) => $submittedIds->contains((int) $item->id));
                $keptProductIds = collect($validated['items'])->map(function ($itemData) use ($order) {
                    if (!empty($itemData['id'])) {
                        return (int) ($itemData['product_id'] ?? $order->items->firstWhere('id', (int) $itemData['id'])->product_id);
                    }

                    return (int) $order->items->firstWhere('id', (int) $itemData['split_from_id'])->product_id;
                });
                foreach ($removedItems as $removed) {
                    if (!$keptProductIds->contains((int) $removed->product_id)) {
                        DB::rollBack();
                        return $this->failed("'{$removed->product_name}' can't be removed: every product must stay in the order. Only a split variant line can be removed.", null, 422);
                    }
                }

                // The same product + variant twice is one line with a bigger quantity.
                $variantKeys = collect($validated['items'])->map(function ($itemData) use ($order) {
                    $base = $order->items->firstWhere('id', (int) ($itemData['id'] ?? $itemData['split_from_id']));
                    $productId = (int) ($itemData['product_id'] ?? $base->product_id);
                    $attributeId = array_key_exists('attribute_id', $itemData) ? (int) ($itemData['attribute_id'] ?? 0) : (int) ($base->attribute_id ?? 0);

                    return $productId . ':' . $attributeId;
                });
                if ($variantKeys->duplicates()->isNotEmpty()) {
                    DB::rollBack();
                    return $this->failed('The same variant is on two lines. Choose a different variant for each line, or put them on one line with a bigger quantity.', null, 422);
                }

                $subtotal = 0.0;

                foreach ($validated['items'] as $itemData) {
                    if (empty($itemData['id'])) {
                        // New split line: copies product, vendor and prices from the line it was split from.
                        $source = $order->items->firstWhere('id', (int) $itemData['split_from_id']);
                        $qty = (int) $itemData['qty'];
                        $resellerPrice = round((float) $itemData['reseller_price'], 2);
                        $adminPrice = round((float) ($source->admin_price ?? $source->product?->admin_price ?? $source->unit_price ?? 0), 2);
                        $unitPrice = round((float) ($source->unit_price ?? $source->product?->unit_price ?? 0), 2);
                        if ($resellerPrice < $adminPrice) {
                            DB::rollBack();
                            return $this->failed("Reseller selling price (৳{$resellerPrice}) cannot be less than admin base price (৳{$adminPrice}) for '{$source->product_name}'.", ['product_id' => $source->product_id], 422);
                        }
                        $attributeId = !empty($itemData['attribute_id']) ? (int) $itemData['attribute_id'] : null;
                        if ($attributeId) {
                            $attribute = ProductAttribute::where('id', $attributeId)->where('product_id', $source->product_id)->first();
                            if (!$attribute) {
                                DB::rollBack();
                                return $this->failed('Selected product attribute does not belong to this product.', ['attribute_id' => $attributeId], 422);
                            }
                            if (isset($attribute->is_active) && !$attribute->is_active) {
                                DB::rollBack();
                                return $this->failed('The selected variant is not active.', ['attribute_id' => $attributeId], 422);
                            }
                        }

                        $lineTotal = round($qty * $resellerPrice, 2);
                        $subtotal += $lineTotal;
                        $addedItems->push(OrderItem::create([
                            'order_id' => $order->id,
                            'product_id' => $source->product_id,
                            'shop_id' => $source->shop_id,
                            'product_name' => $source->product_name,
                            'sku' => $source->sku,
                            'attribute_id' => $attributeId,
                            'unit_price' => $unitPrice,
                            'admin_price' => $adminPrice,
                            'reseller_price' => $resellerPrice,
                            'qty' => $qty,
                            'line_total' => $lineTotal,
                            'line_total_reseller_profit' => round($qty * ($resellerPrice - $adminPrice), 2),
                            'status' => $source->status,
                            'note' => $itemData['note'] ?? null,
                        ]));
                        continue;
                    }

                    $existingItem = $order->items->firstWhere('id', (int) $itemData['id']);
                    if (array_key_exists('expected_product_id', $itemData)
                        && (int) $itemData['expected_product_id'] !== (int) $existingItem->product_id) {
                        DB::rollBack();
                        return $this->failed('The order product has changed. Reload the order before saving.', null, 409);
                    }

                    $productId = $itemData['product_id'] ?? $existingItem->product_id;
                    $isReplacement = (int) $productId !== (int) $existingItem->product_id;
                    $product = null;
                    $qty = (int) $itemData['qty'];
                    if ($isReplacement) {
                        if ($reason = $this->itemReplacementBlockReason($order)) {
                            DB::rollBack();
                            return $this->failed($reason, null, 422);
                        }

                        $product = Product::with('vendor')->lockForUpdate()->find($productId);
                        if (!$product?->vendor?->is_active || trim((string) $product->sku) === '' || $product->unit_price === null) {
                            DB::rollBack();
                            return $this->failed('Select a replacement product with a SKU, vendor price, and active vendor.', null, 422);
                        }
                        if ($qty > (int) $product->current_stock) {
                            DB::rollBack();
                            return $this->failed('The replacement product does not have enough stock for this quantity.', null, 422);
                        }
                        $replacement = [
                            'product' => $product,
                            'previous_product_id' => $existingItem->product_id,
                            'previous_sku' => $existingItem->sku,
                        ];
                    }

                    $resellerPrice = round((float) $itemData['reseller_price'], 2);

                    $unitPrice = $isReplacement
                        ? $this->normalizePrice($product->unit_price)
                        : round((float) ($itemData['unit_price'] ?? $existingItem->unit_price ?? $existingItem->product?->unit_price ?? 0), 2);

                    $adminPrice = $isReplacement
                        ? $this->resolveAdminPrice($product, $unitPrice)
                        : round((float) ($itemData['admin_price'] ?? $existingItem->admin_price ?? $existingItem->product?->admin_price ?? $unitPrice), 2);

                    if ($resellerPrice < $adminPrice) {
                        DB::rollBack();
                        $pName = $product?->name ?? $existingItem->product_name ?? 'item';
                        return $this->failed(
                            "Reseller selling price (৳{$resellerPrice}) cannot be less than admin base price (৳{$adminPrice}) for '{$pName}'.",
                            ['product_id' => $productId],
                            422
                        );
                    }

                    $attributeId = array_key_exists('attribute_id', $itemData)
                        ? ($itemData['attribute_id'] ? (int) $itemData['attribute_id'] : null)
                        : ($isReplacement ? null : $existingItem->attribute_id);

                    if ($attributeId && $productId) {
                        $attribute = ProductAttribute::where('id', $attributeId)
                            ->where('product_id', $productId)
                            ->first();
                        if (!$attribute) {
                            DB::rollBack();
                            return $this->failed("Selected product attribute does not belong to this product.", ['attribute_id' => $attributeId], 422);
                        }
                        if ($isReplacement && (!$attribute->is_active || $attribute->stock < $qty)) {
                            DB::rollBack();
                            return $this->failed('The selected replacement variant is inactive or has insufficient stock.', null, 422);
                        }
                    }

                    $lineTotal = round($qty * $resellerPrice, 2);
                    $lineResellerProfit = round($qty * ($resellerPrice - $adminPrice), 2);

                    $subtotal += $lineTotal;
                    $existingItem->update([
                        'order_id' => $order->id,
                        'product_id' => $productId,
                        'shop_id' => $isReplacement ? $product->vendor_id : $existingItem->shop_id,
                        'product_name' => $isReplacement ? $product->name : $existingItem->product_name,
                        'sku' => $isReplacement ? $product->sku : $existingItem->sku,
                        'attribute_id' => $attributeId,
                        'unit_price' => $unitPrice,
                        'admin_price' => $adminPrice,
                        'reseller_price' => $resellerPrice,
                        'qty' => $qty,
                        'line_total' => $lineTotal,
                        'line_total_reseller_profit' => $lineResellerProfit,
                        'status' => $isReplacement ? 1 : $existingItem->status,
                        'note' => $itemData['note'] ?? $existingItem->note,
                    ]);
                }

                if ($replacement && ($addedItems->isNotEmpty() || $removedItems->isNotEmpty())) {
                    DB::rollBack();
                    return $this->failed('Replace the product and split variants in two steps: save the replacement first, then add the variant lines.', null, 422);
                }
                foreach ($removedItems as $removed) {
                    $removed->delete();
                }
            } else {
                $subtotal = (float) $order->items->sum('line_total');
            }

            // Delivery charge & Discount
            $shippingFee = isset($validated['shipping_fee'])
                ? (float) $validated['shipping_fee']
                : (isset($validated['delivery_charge']) ? (float) $validated['delivery_charge'] : (float) ($order->shipping_fee ?? 0));

            $discount = isset($validated['discount'])
                ? (float) $validated['discount']
                : (float) ($order->discount ?? 0);

            if ($discount > ($subtotal + $shippingFee)) {
                DB::rollBack();
                return $this->failed('Discount cannot exceed the subtotal plus shipping fee.', null, 422);
            }

            // Authoritative total recalculation
            $recalculatedTotal = round(($subtotal + $shippingFee) - $discount, 2);

            // Validate client-submitted total if provided
            if (isset($validated['total'])) {
                $submittedTotal = (float) $validated['total'];
                if (abs($submittedTotal - $recalculatedTotal) > 0.05) {
                    DB::rollBack();
                    return $this->failed(
                        "Total order amount mismatch: submitted ৳{$submittedTotal}, but recalculated ৳{$recalculatedTotal} (৳{$subtotal} subtotal + ৳{$shippingFee} shipping - ৳{$discount} discount).",
                        [
                            'submitted_total' => $submittedTotal,
                            'recalculated_total' => $recalculatedTotal,
                            'subtotal' => $subtotal,
                            'shipping_fee' => $shippingFee,
                            'discount' => $discount,
                        ],
                        422
                    );
                }
            }

            // Advance & Remaining COD
            $advanceAmount = !$replacement && isset($validated['advance_amount'])
                ? (float) $validated['advance_amount']
                : (float) ($order->advance_amount ?? 0);

            if ($advanceAmount > $recalculatedTotal) {
                DB::rollBack();
                return $this->failed("Advance amount (৳{$advanceAmount}) cannot exceed total order amount (৳{$recalculatedTotal}).", null, 422);
            }

            // Customer collection COD amount is the full total order amount; advance charge does not deduct from COD
            $remainingCod = round($recalculatedTotal, 2);

            // Validate paid and due amounts if submitted
            if (isset($validated['paid_amount'])) {
                $paid = (float) $validated['paid_amount'];
                if ($paid > $recalculatedTotal) {
                    DB::rollBack();
                    return $this->failed("Paid amount cannot exceed total order amount.", null, 422);
                }
            }
            if (isset($validated['due_amount'])) {
                $due = (float) $validated['due_amount'];
                if ($due < 0 || $due > $recalculatedTotal) {
                    DB::rollBack();
                    return $this->failed("Due amount is invalid.", null, 422);
                }
            }

            // Assemble order update payload
            // Note: reseller_profit is intentionally not set here - it's recalculated
            // below via the authoritative cash-flow breakdown formula (collectable amount
            // - admin base price - shipping fee - COD fee), once shipping/discount/total
            // are final, so it reacts to those changes too, not just item price edits.
            $orderPayload = [
                'subtotal' => round($subtotal, 2),
                'reseller_price' => round($subtotal, 2),
                'shipping_fee' => $shippingFee,
                'discount' => $discount,
                'total' => $recalculatedTotal,
                'remaining_cod' => $remainingCod,
            ];

            foreach (['customer_name', 'customer_phone', 'shipping_address', 'zone', 'district', 'area', 'lat', 'lon', 'note'] as $k) {
                if (array_key_exists($k, $validated)) {
                    $orderPayload[$k] = $validated[$k];
                }
            }

            $advanceFields = array_intersect_key($validated, array_flip([
                'advance_amount', 'advance_payment_method', 'advance_trx_id', 'advance_sender_phone', 'advance_status',
            ]));
            if (!$replacement && $advanceFields) {
                $proposedOrder = (clone $order)->fill($advanceFields);
                $decisionStatuses = ['approved', 'rejected'];
                if ((in_array($order->advance_status, $decisionStatuses, true) && $proposedOrder->isDirty(array_keys($advanceFields)))
                    || ($proposedOrder->isDirty('advance_status') && in_array($proposedOrder->advance_status, $decisionStatuses, true))) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'advance_status' => 'Use the Reliability Balance controls to approve, reject, or reverse an advance.',
                    ]);
                }
            }

            foreach (['payment_status', 'advance_amount', 'advance_payment_method', 'advance_trx_id', 'advance_sender_phone', 'advance_status'] as $k) {
                if (!$replacement && array_key_exists($k, $validated)) {
                    $orderPayload[$k] = $validated[$k];
                }
            }

            if ($replacement) {
                $product = $replacement['product'];
                $orderPayload += [
                    'vendor_id' => $product->vendor_id,
                    'status' => (int) $order->status === 3 ? 2 : $order->status,
                    'courier_account_owner' => $product->vendor->has_own_delivery_account ? 'vendor' : 'platform',
                    'actual_courier_fee' => null,
                    'actual_cod_fee' => null,
                    'actual_courier_cost' => null,
                    'courier_net_payout' => null,
                ];
                $order->carryBeeDraft()->delete();
                // These booking rows are projections, not customer payments or wallet movements.
                $booking = $order->accountingLedgers()->where('entry_type', 'booking');
                (clone $booking)->where('account_code', 'courier_clearing')->update(['debit' => $remainingCod]);
                (clone $booking)->where('account_code', 'order_revenue_clearing')->update(['credit' => $recalculatedTotal]);
                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status_id' => $orderPayload['status'],
                    'note' => "Product replaced: #{$replacement['previous_product_id']} ({$replacement['previous_sku']}) to #{$product->id} ({$product->sku}).",
                    'changed_by' => $request->user()->id,
                    'source' => OrderStatusHistory::SOURCE_MANUAL,
                ]);
            }

            $order->update($orderPayload);

            // Recalculate reseller_profit using the single authoritative cash-flow
            // breakdown formula now that items/shipping/discount/total are final.
            $order->load(['items', 'deliveryInformation']);
            $breakdown = $this->orderAccountingService->calculateOrderStakeBreakdown($order);
            $order->update(['reseller_profit' => $breakdown['dropshipper']['profit']]);
            $this->orderAccountingService->allocateResellerProfitToItems($order, $breakdown['dropshipper']['profit']);

            foreach ($order->items as $item) {
                $previous = $originalItems->get($item->id);
                $current = OrderItemChangeLog::snapshot($item);
                if ($previous === $current) {
                    continue;
                }

                OrderItemChangeLog::create([
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'admin_id' => $request->user()->id,
                    'action' => $previous === null ? 'item_added'
                        : ($previous['product_id'] !== $current['product_id'] ? 'product_replaced' : 'item_updated'),
                    'previous_values' => $previous ?? [],
                    'new_values' => $current,
                ]);
            }
            foreach ($removedItems as $removed) {
                OrderItemChangeLog::create([
                    'order_id' => $order->id,
                    'order_item_id' => $removed->id,
                    'admin_id' => $request->user()->id,
                    'action' => 'item_removed',
                    'previous_values' => $originalItems->get($removed->id) ?? [],
                    'new_values' => [],
                ]);
            }

            DB::commit();

            $order->load([
                'vendor',
                'items.shop',
                'items.product.productAttributes.attribute',
                'items.product.productAttributes.value',
                'items.productAttribute.attribute',
                'items.productAttribute.value',
                'deliveryInformation',
            ]);

            return $this->success('Order updated successfully', $order);
        } catch (\Illuminate\Validation\ValidationException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/vendor/{vendorId}?per_page=20
     * List orders for a vendor by shop_id in order items
     */
    public function vendorOrderList($vendorId, Request $request)
    {
        try {
            if (!RecordAccess::runsShop($request, $vendorId)) {
                return RecordAccess::denied('You can only view your own orders');
            }

            $perPage = max(1, min(100, (int) $request->get('per_page', 20)));
            $dateFilters = $request->validate([
                'period' => ['sometimes', 'nullable', 'in:all,today,yesterday,custom'],
                'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
                'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            ]);
            if (!empty($dateFilters['date_from']) && !empty($dateFilters['date_to'])
                && $dateFilters['date_to'] < $dateFilters['date_from']) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'date_to' => 'The end date must be on or after the start date.',
                ]);
            }

            // Get all order_ids that have items belonging to this vendor's shop
            $orderIds = OrderItem::where('shop_id', $vendorId)
                ->pluck('order_id')
                ->unique();

            if ($orderIds->isEmpty()) {
                return $this->failed('No orders found for this vendor', null, 404);
            }

            $ordersQuery = Order::with([
                'items' => function ($query) use ($vendorId) {
                    // Only return items that belong to this vendor's shop
                    // Product is limited to the columns the list needs: vendor_id (to decide
                    // whether the vendor panel can link to it) and the thumbnail.
                    $query->where('shop_id', $vendorId)->with([
                        'shop',
                        'product:id,vendor_id,thumbnail_img',
                        'product.primaryImage:id,file_name,external_link',
                        // The variant the customer picked (e.g. Color: Pink), via items.attribute_id.
                        'productAttribute:id,product_id,attribute_id,attribute_value_id',
                        'productAttribute.attribute:id,name',
                        'productAttribute.value:id,value,color_code',
                    ]);
                },
                'statusHistory.status',
                'deliveryInformation',
                // Saved CarryBee draft: the list shows "Ready Product For CarryBee" when present.
                'carryBeeDraft',
            ])
                ->whereIn('id', $orderIds);
            // Same rule as the vendor product history (OrderHistoryService).
            Order::applyVendorVisibility($ordersQuery);

            $dateTimezone = 'Asia/Dhaka';
            $period = $dateFilters['period'] ?? 'all';
            if ($period === 'today' || $period === 'yesterday') {
                $date = \Carbon\Carbon::now($dateTimezone);
                if ($period === 'yesterday') {
                    $date->subDay();
                }
                $ordersQuery->whereBetween('created_at', [
                    $date->copy()->startOfDay()->utc(),
                    $date->copy()->endOfDay()->utc(),
                ]);
            } elseif ($period === 'custom' || !empty($dateFilters['date_from']) || !empty($dateFilters['date_to'])) {
                if (!empty($dateFilters['date_from'])) {
                    $dateFrom = \Carbon\Carbon::createFromFormat('!Y-m-d', $dateFilters['date_from'], $dateTimezone)->utc();
                    $ordersQuery->where('created_at', '>=', $dateFrom);
                }
                if (!empty($dateFilters['date_to'])) {
                    $dateTo = \Carbon\Carbon::createFromFormat('!Y-m-d', $dateFilters['date_to'], $dateTimezone)->endOfDay()->utc();
                    $ordersQuery->where('created_at', '<=', $dateTo);
                }
            }

            // Search: order number, customer name / phone, consignment id.
            $search = trim((string) $request->get('search', ''));
            if ($search !== '') {
                $like = '%' . addcslashes($search, '%_\\') . '%';
                $ordersQuery->where(fn ($q) => $q
                    ->where('order_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like)
                    ->orWhereHas('deliveryInformation', fn ($d) => $d->where('consignment_id', 'like', $like)));
            }

            // CarryBee-style sections (?section=&stage=) + their counts.
            $journeyCounts = app(\App\Service\OrderJourneyService::class)->apply($ordersQuery, $request);

            $orders = $ordersQuery->latest()->paginate($perPage);

            // Admin note only for admins or the vendor this list belongs to; this
            // route takes any vendorId, so other users must not get it.
            if ($this->isOrdersAdmin($request) || $this->isVendor($request, (int) $vendorId)) {
                $orders->getCollection()->each->makeVisible(Order::ADMIN_NOTE_FIELDS);
            }

            return $this->success('Vendor orders fetched successfully', $orders->toArray() + ['journey_counts' => $journeyCounts]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function allOrders(Request $request)
    {
        try {
            // Admin list page offers 20 / 50 / 100 per page.
            $perPage = max(1, min(100, (int) $request->get('per_page', 20)));

            $query = Order::with([
                'status',
                'user' => fn ($user) => $user->withCount([
                    'orders as completed_order_count' => fn ($orders) => $orders
                        ->whereIn('status', Order::DROPSHIPPER_COMPLETED_STATUSES),
                ])->withCasts(['completed_order_count' => 'integer']),
                'vendor',
                'items.shop',
                // Thumbnail only: keep the product payload small on the list endpoint.
                'items.product:id,thumbnail_img',
                'items.product.primaryImage:id,file_name,external_link',
                'deliveryInformation',
                'advanceTransaction',
                'advanceRefundTransaction',
                // For payment_progress (Payment column): one query for the whole page.
                'settlements:id,order_id,settlement_type,status,direction,net_payable_amount,settled_at',
            ]);

            // Vendor filter: support vendor_id or vendor
            $vendorId = $request->get('vendor_id') ?? $request->get('vendor');
            if (!empty($vendorId) && $vendorId !== 'all') {
                $vendorId = (int) $vendorId;
                $query->where(function ($q) use ($vendorId) {
                    $q->where('vendor_id', $vendorId)
                      ->orWhereHas('items', function ($itemQuery) use ($vendorId) {
                          $itemQuery->where('shop_id', $vendorId);
                      });
                });
            }

            // Status filter
            $hasStatusFilter = $request->filled('status') && $request->get('status') !== 'all';
            if ($hasStatusFilter) {
                $query->where('status', $request->get('status'));
            }

            // Cancelled orders live on their own admin page:
            //   cancelled=only    -> only cancelled orders
            //   cancelled=include -> no cancelled filter
            //   (default)         -> exclude cancelled, unless an explicit status was asked for
            $cancelled = strtolower((string) $request->get('cancelled', ''));
            if ($cancelled === 'only') {
                $query->where('status', Order::STATUS_CANCELLED);
            } elseif ($cancelled !== 'include' && !$hasStatusFilter) {
                $query->where('status', '!=', Order::STATUS_CANCELLED);
            }

            // Dropshipper filter (the reseller who placed the order)
            $dropshipperId = $request->get('dropshipper_id') ?? $request->get('user_id');
            if (!empty($dropshipperId) && $dropshipperId !== 'all') {
                $query->where('user_id', (int) $dropshipperId);
            }

            // Order date range (YYYY-MM-DD, inclusive), counted in Bangladesh time:
            // created_at is stored in UTC, so convert the Dhaka day boundaries.
            $dateTz = 'Asia/Dhaka';
            foreach (['date_from' => 'startOfDay', 'date_to' => 'endOfDay'] as $param => $edge) {
                $value = $request->get($param);
                if (empty($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                    continue;
                }
                $boundary = \Carbon\Carbon::createFromFormat('Y-m-d', $value, $dateTz)->{$edge}()->utc();
                $query->where('created_at', $param === 'date_from' ? '>=' : '<=', $boundary);
            }

            // One search box supports order/customer/dropshipper/vendor details.
            // Normalize phone input so spaces, punctuation and the Bangladesh
            // +880 prefix do not prevent a match against the stored phone.
            if ($request->filled('search')) {
                $search = trim($request->get('search'));
                if ($search !== '') {
                    $latinSearch = strtr($search, [
                        '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
                        '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
                    ]);
                    $phoneDigits = preg_replace('/\D+/', '', $latinSearch) ?? '';
                    $phoneSearches = [];

                    if (strlen($phoneDigits) >= 7) {
                        $phoneSearches[] = $phoneDigits;

                        // Match local and international forms of a Bangladesh number.
                        if (str_starts_with($phoneDigits, '880')) {
                            $phoneSearches[] = '0' . substr($phoneDigits, 3);
                        } elseif (str_starts_with($phoneDigits, '0')) {
                            $phoneSearches[] = '880' . substr($phoneDigits, 1);
                        } elseif (strlen($phoneDigits) === 10 && str_starts_with($phoneDigits, '1')) {
                            $phoneSearches[] = '0' . $phoneDigits;
                            $phoneSearches[] = '880' . $phoneDigits;
                        }

                        $phoneSearches = array_values(array_unique(array_filter($phoneSearches)));
                    }

                    $query->where(function ($q) use ($search, $latinSearch, $phoneSearches) {
                        $like = "%{$search}%";
                        $q->where('order_number', 'like', $like)
                          ->orWhere('customer_name', 'like', $like)
                          ->orWhere('customer_phone', 'like', $like)
                          ->orWhere('shipping_address', 'like', $like)
                          ->orWhereHas('deliveryInformation', fn ($dq) => $dq->where('consignment_id', 'like', $like))
                          ->orWhereHas('items', function ($iq) use ($like) {
                              $iq->where('product_name', 'like', $like)
                                  ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', $like));
                          })
                          ->orWhereHas('user', function ($uq) use ($like, $phoneSearches) {
                              $uq->where('name', 'like', $like)
                                 ->orWhere('phone', 'like', $like)
                                 ->orWhere('email', 'like', $like);
                              $this->applyNormalizedPhoneSearch($uq, 'phone', $phoneSearches);
                          })
                          ->orWhereHas('vendor', function ($vq) use ($like, $phoneSearches) {
                              $vq->where('shop_name', 'like', $like)
                                  ->orWhere('owner_name', 'like', $like)
                                  ->orWhere('emergency_contact', 'like', $like)
                                  ->orWhere('whatsapp', 'like', $like);
                              $this->applyNormalizedPhoneSearch($vq, 'emergency_contact', $phoneSearches);
                              $this->applyNormalizedPhoneSearch($vq, 'whatsapp', $phoneSearches);
                              $vq->orWhereHas('user', function ($vuq) use ($like, $phoneSearches) {
                                  $vuq->where('name', 'like', $like)
                                      ->orWhere('phone', 'like', $like)
                                      ->orWhere('email', 'like', $like);
                                  $this->applyNormalizedPhoneSearch($vuq, 'phone', $phoneSearches);
                              });
                          });

                        if (ctype_digit($latinSearch)) {
                            $q->orWhere('orders.id', (int) $latinSearch);
                        }

                        $this->applyNormalizedPhoneSearch($q, 'customer_phone', $phoneSearches);
                    });
                }
            }

            // Payment stage filter (Payment column): cancelled, returning, not_delivered,
            // carrybee_pending, dropshipper_pending, supplier_pending, completed.
            $progress = app(\App\Service\OrderPaymentProgressService::class);
            $paymentStage = (string) $request->get('payment_stage', '');
            if ($paymentStage !== '' && $paymentStage !== 'all') {
                $progress->applyStageFilter($query, $paymentStage);
            }

            // CarryBee-style sections (?section=&stage=) + their counts.
            $journeyCounts = app(\App\Service\OrderJourneyService::class)->apply($query, $request);

            $orders = $query->latest()->paginate($perPage)->through(function (Order $order) use ($progress) {
                $order->setAttribute('payment_progress', $progress->build($order));
                // Only needed to build payment_progress; keep the list payload small.
                $order->unsetRelation('settlements');

                return $order;
            });

            // invoices.supplier + invoices.dropshipper: flags for invoiced orders.
            app(\App\Service\OrderInvoiceFlags::class)->attach($orders->getCollection());

            return $this->success('Orders fetched successfully', $orders->toArray() + ['journey_counts' => $journeyCounts]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /** Add phone comparisons after removing common separators from stored numbers. */
    private function applyNormalizedPhoneSearch($query, string $column, array $phoneSearches): void
    {
        if ($phoneSearches === []) {
            return;
        }

        $normalizedColumn = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
        $query->orWhere(function ($phoneQuery) use ($normalizedColumn, $phoneSearches) {
            foreach ($phoneSearches as $digits) {
                $phoneQuery->orWhereRaw("{$normalizedColumn} LIKE ?", ["%{$digits}%"]);
            }
        });
    }

    /**
     * GET /orders/completed
     * List all completed orders (admin)
     */
    public function completedOrders(Request $request)
    {
        try {
            $perPage = (int) $request->get('per_page', 20);

            $orders = Order::where('status', 9)
                ->with(['items', 'user'])
                ->latest()
                ->paginate($perPage);

            return $this->success('Completed orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/completed/{userId}
     * List completed orders for a specific user
     */
    public function completedOrdersByUser($userId, Request $request)
    {
        try {
            if ($deny = RecordAccess::denyUnlessOwner($request, $userId, 'You can only view your own records')) {
                return $deny;
            }
            $perPage = (int) $request->get('per_page', 20);

            $orders = Order::where('user_id', $userId)
                ->whereIn('status', Order::DROPSHIPPER_COMPLETED_STATUSES)
                ->with(['items'])
                ->latest()
                ->paginate($perPage);

            return $this->success('User completed orders fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/details/{id}
     */
    public function getOrderDetails(Request $request, $id)
    {
        try {
            $order = Order::with([
                'user',
                'vendor',
                'status',
                'items.shop',
                'items.product.productAttributes.attribute',
                'items.product.productAttributes.value',
                'items.productAttribute.attribute', 
                'items.productAttribute.value',
                'deliveryMan.deliveryMan',
                'deliveryInformation',
                'statusHistory.status',
                'carryBeeDraft', 
                'settlements.payableUser',
                'settlements.vendor',
                // Order money card: shows whether the advance was already returned to the wallet.
                'advanceRefundTransaction',
            ])->find($id);

            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            $isAdmin = $this->isOrdersAdmin($request);
            $isSupplier = !$isAdmin && $this->isOrderVendor($request, $order);
            if (!$isAdmin && !$isSupplier && !RecordAccess::owns($request, $order->user_id)) {
                return RecordAccess::denied('You are not allowed to view this order');
            }

            $order->has_consignment = $order->hasConsignment();
            $order->is_editable = $order->isEditable();
            $order->consignment_id = $order->getConsignmentId();
            $order->item_replacement_block_reason = $this->itemReplacementBlockReason($order);
            if (in_array($order->advance_status, ['pending', 'submitted', 'approved', 'rejected'], true)) {
                $order->advance_decision_block_reason = $this->orderAccountingService->advanceDecisionBlockReason($order);
            }
            // Deposit not confirmed yet: how much the wallet covers and how much is left to recharge.
            if (in_array($order->advance_status, ['pending', 'rejected'], true) && (float) $order->advance_amount > 0) {
                $order->advance_shortfall = $this->orderAccountingService->advanceShortfall($order);
            }

            // Admin note: admins and the order's own vendor see it; resellers never do.
            if ($isAdmin || $isSupplier) {
                $order->makeVisible(Order::ADMIN_NOTE_FIELDS);
            }
            if (!$isAdmin) {
                $this->hideOtherSide($order, $isSupplier, (int) RecordAccess::user($request)->id);
            }

            return $this->success('Order fetched successfully', $order);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /orders/status/{id}
     * Body: status
     */
    public function updateOrderStatus(Request $request, $id)
    {
        try {
            $order = Order::find($id);
            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            $validated = $request->validate([
                'status_id' => ['required', 'integer', 'exists:order_statuses,id'],
                'note' => ['nullable', 'string'],
                // Admin-only: reason for a change the journey rules would otherwise block.
                'override_reason' => ['nullable', 'string', 'max:500'],
                // Admin ticked "yes, everything is done" on the completion checklist.
                'completion_confirmed' => ['nullable', 'boolean'],
            ]);

            // Only admins and this order's vendor may change its status.
            $requester = $request->attributes->get('api_user') ?? $request->user();
            $isAdmin = $this->isOrdersAdmin($request);
            if (!$isAdmin && !$this->isOrderVendor($request, $order)) {
                return $this->failed('You are not allowed to change this order\'s status.', null, 403);
            }

            $previousStatusId = (int) $order->status;
            $previousPaymentStatus = $order->payment_status;
            $statusId = (int) $validated['status_id'];
            $statusName = OrderStatus::where('id', $statusId)->value('name') ?: 'Status ' . $statusId;

            $transitions = app(OrderStatusTransitionService::class);
            $overrideReason = trim((string) ($validated['override_reason'] ?? ''));

            // Completed = everything about the order is done. An admin must confirm the
            // completion checklist; unfinished items block it unless a reason is given.
            $completing = $statusId === 9 && $previousStatusId !== 9 && !$transitions->isFinal($previousStatusId);
            if ($completing) {
                if (!$isAdmin) {
                    return $this->failed('Only an admin can mark an order Completed.', ['code' => OrderStatusTransitionService::CODE_NOT_ALLOWED], 422);
                }

                $completion = app(\App\Service\OrderCompletionCheckService::class)->check($order);
                if (!$request->boolean('completion_confirmed')) {
                    return $this->failed('Confirm the completion checklist before completing this order.', ['code' => 'completion_check_required'] + $completion, 422);
                }
                if (!$completion['all_done'] && $overrideReason === '') {
                    return $this->failed('Not everything is done for this order: ' . implode('; ', $completion['pending']) . '.', ['code' => 'completion_blocked'] + $completion, 422);
                }

                $check = ['code' => OrderStatusTransitionService::CODE_OK, 'message' => 'Completion checklist confirmed'];
                $validated['note'] = trim('Completion checklist confirmed by admin'
                    . ($completion['all_done'] ? '' : ' with pending items (' . implode('; ', $completion['pending']) . '). Override: ' . $overrideReason)
                    . (!empty($validated['note']) ? ' | ' . $validated['note'] : ''));
            } else {
                $check = $transitions->checkManual($order, $statusId, $isAdmin, $overrideReason);
            }

            if ($check['code'] === OrderStatusTransitionService::CODE_UNCHANGED) {
                return $this->success('Order status unchanged', $order);
            }
            if ($check['code'] !== OrderStatusTransitionService::CODE_OK) {
                return $this->failed($check['message'], ['code' => $check['code']], 422);
            }

            $note = $validated['note'] ?? null;
            if ($overrideReason !== '' && $check['message'] === 'Allowed by admin override') {
                $note = trim('Admin override: ' . $overrideReason . ($note ? ' | ' . $note : ''));
            }
            $transitions->apply($order, $statusId, OrderStatusHistory::SOURCE_MANUAL, $requester?->id, $note);

            if ($previousStatusId !== $statusId) {
                $order->loadMissing('vendor.user');

                $this->notificationService->createNotificationSafely([
                    'title'      => 'Order Status Updated',
                    'subtitle'   => "Order {$order->order_number} status changed to {$statusName}.",
                    'created_by' => $request->input('changed_by'),
                    'send_to'    => $order->user_id,
                    'is_seen'    => false,
                    'type'       => 'order',
                    'is_active'  => true,
                    'image'      => null,
                    'module'     => 'order',
                ]);

                if ($order->vendor?->user_id) {
                    $this->notificationService->createNotificationSafely([
                        'title'      => 'Vendor Order Status Updated',
                        'subtitle'   => "Order {$order->order_number} status changed to {$statusName}.",
                        'created_by' => $request->input('changed_by'),
                        'send_to'    => $order->vendor->user_id,
                        'is_seen'    => false,
                        'type'       => 'order',
                        'is_active'  => true,
                        'image'      => null,
                        'module'     => 'order',
                    ]);
                }

                $this->notificationService->createAdminNotifications([
                    'title'      => 'Order Status Updated',
                    'subtitle'   => "Order {$order->order_number} status changed to {$statusName}.",
                    'created_by' => $request->input('changed_by'),
                    'is_seen'    => false,
                    'type'       => 'order',
                    'is_active'  => true,
                    'image'      => null,
                    'module'     => 'order',
                ]);
            }

            // Consignment orders must wait for CarryBee's own "order.paid" webhook
            // to confirm the COD was actually collected before settlement starts -
            // a manual "delivered"/"completed" status change alone isn't enough.
            // Orders with no consignment (manual/offline fulfillment) have no such
            // webhook coming, so this status change is the only signal available.
            $canConfirmPayment = !$order->hasConsignment() || $order->is_carrybee_paid;

            if (in_array($statusId, [6, 9]) && $canConfirmPayment) {
                $order->payment_status = 'paid';
                $order->save();

                $this->orderAccountingService->processOrderDelivery($order);

                if ($previousPaymentStatus !== 'paid') {
                    $formattedTotal = number_format((float) $order->total, 2, '.', '');

                    $this->notificationService->createNotificationSafely([
                        'title'      => 'Order Payment Completed',
                        'subtitle'   => "Payment collected for order {$order->order_number}. Amount {$formattedTotal} BDT.",
                        'created_by' => $request->input('changed_by'),
                        'send_to'    => $order->user_id,
                        'is_seen'    => false,
                        'type'       => 'payment',
                        'is_active'  => true,
                        'image'      => null,
                        'module'     => 'order',
                    ]);

                    $this->notificationService->createAdminNotifications([
                        'title'      => 'Order Payment Completed',
                        'subtitle'   => "Payment collected for order {$order->order_number}. Amount {$formattedTotal} BDT.",
                        'created_by' => $request->input('changed_by'),
                        'is_seen'    => false,
                        'type'       => 'payment',
                        'is_active'  => true,
                        'image'      => null,
                        'module'     => 'order',
                    ]);
                }
            } elseif (in_array($statusId, [7, 8, 11])) {
                // Status 10 ("Carrybee Paid") is NOT a reversal state - it must
                // never be grouped with cancelled/returned/lost here, or a
                // routine re-save while an order sits at "paid" would wrongly
                // undo delivery accounting that was just correctly created.
                $order->payment_status = 'unpaid';
                $order->courier_payout_status = 'pending';
                $order->save();

                $this->orderAccountingService->processOrderReversal($order, "Order status changed to {$statusName}");

                // Profit already paid for this order comes back out of the dropshipper's wallet.
                $clawedBack = $this->orderAccountingService->clawbackResellerProfit($order, "order {$statusName}");
                if ($clawedBack > 0) {
                    $amountText = number_format($clawedBack, 2);
                    $this->notificationService->createNotificationSafely([
                        'title' => 'Profit taken back', 'subtitle' => "Order {$order->order_number} was {$statusName}. ৳{$amountText} profit already paid was deducted from your balance.",
                        'created_by' => $requester?->id, 'send_to' => $order->user_id, 'is_seen' => false, 'type' => 'payment', 'is_active' => true, 'image' => null, 'module' => 'order',
                    ]);
                    $this->notificationService->createAdminNotifications([
                        'title' => 'Paid profit taken back', 'subtitle' => "Order {$order->order_number} ({$statusName}): ৳{$amountText} already-paid profit was deducted from the dropshipper's balance.",
                        'created_by' => $requester?->id, 'is_seen' => false, 'type' => 'payment', 'is_active' => true, 'image' => null, 'module' => 'order',
                    ]);
                }
            }

            return $this->success('Order status updated successfully', $order);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /orders/item/status/{id}
     * Body: status
     */
    public function updateOrderItemStatus(Request $request, $id)
    {
        try {
            $item = OrderItem::find($id);
            if (!$item) {
                return $this->failed('Order item not found', null, 404);
            }

            // Only admins and the vendor this line belongs to (old lines without a shop: the order's vendor).
            $itemVendorId = (int) ($item->shop_id ?: Order::where('id', $item->order_id)->value('vendor_id'));
            if (!$this->isOrdersAdmin($request) && !$this->isVendor($request, $itemVendorId)) {
                return $this->failed('You are not allowed to change this order item\'s status.', null, 403);
            }

            $validated = $request->validate([
                'status' => ['required', 'string', 'max:50'],
            ]);

            $item->status = $validated['status'];
            $item->save();

            return $this->success('Order item status updated successfully', $item);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/status-summary
     * Returns all order statuses with their respective order counts.
     */
    public function orderStatusSummary(Request $request)
    {
        try {
            // How many orders the whole platform has is for admins; suppliers only need the status names.
            if (!$this->isOrdersAdmin($request)) {
                return $this->success('Order statuses fetched successfully', OrderStatus::all());
            }

            $statuses = OrderStatus::withCount([
                'orders'
            ])->get();

            return $this->success('Order status summary fetched successfully', $statuses);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/check-advance-requirement
     * Checks if current dropshipper requires advance (< 5 orders) and available wallet balance.
     */
    public function checkAdvanceRequirement(Request $request)
    {
        try {
            $userId = (int) ($request->user()?->id ?: $request->input('user_id'));
            if (!$userId) {
                return $this->failed('User ID is required', null, 400);
            }

            $eligibility = $this->orderAccountingService->checkAdvanceEligibility($userId);
            $balances = $this->orderAccountingService->calculateUserBalances($userId);

            return $this->success('Advance eligibility fetched successfully', [
                'advance_exempt' => $eligibility['advance_exempt'],
                'requires_advance' => $eligibility['requires_advance'],
                'completed_orders_count' => $eligibility['completed_orders_count'],
                'min_orders_threshold' => $eligibility['min_orders_threshold'],
                'default_advance_amount' => $eligibility['default_advance_amount'],
                'available_wallet_balance' => $balances['available_balance'],
                'can_pay_from_wallet' => $balances['available_balance'] >= $eligibility['default_advance_amount'],
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /orders/{id}/pay-advance
     * Pay or submit advance payment for an existing pending order.
     */
    /**
     * In-app + push alert to admins when a dropshipper pays an order advance.
     * Wallet payments are approved at once; bKash/Nagad ones wait for admin verification.
     */
    private function alertAdminsAdvancePaid(Order $order, float $amount, ?string $method, ?string $trxId = null, ?float $depositAmount = null): void
    {
        $order->loadMissing('user:id,name');
        $isWallet = strtolower((string) $method) === 'wallet';
        $amountText = number_format($amount, 0, '.', ',');
        $via = $isWallet ? 'wallet' : strtoupper((string) ($method ?: 'MFS'));
        $who = $order->user?->name ?: 'Dropshipper';

        $subtitle = $isWallet
            ? "{$who} paid ৳{$amountText} via {$via} for {$order->order_number}."
            : "{$who} recharged ৳{$amountText} via {$via} for the reliability balance of {$order->order_number}"
                . ($depositAmount && $depositAmount > $amount ? ' (deposit ৳' . number_format($depositAmount, 0, '.', ',') . ', rest from wallet)' : '')
                . '.' . ($trxId ? " Trx {$trxId}." : '') . ' Verify it in wallet recharges.';

        app(\App\Service\AdminAlertService::class)->send(
            $isWallet ? 'Advance paid' : 'Recharge to verify',
            $subtitle,
            [
                'type' => 'advance_paid',
                'order_id' => (string) $order->id,
                'order_number' => (string) $order->order_number,
                'method' => $isWallet ? 'wallet' : (string) $method,
            ],
            $order->user_id,
            'payment',
            'order'
        );
    }

    public function payAdvance(Request $request, $id)
    {
        try {
            $order = Order::find($id);
            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            // The deposit comes out of this order's dropshipper's wallet: only they (or an admin) may pay it.
            if ($deny = \App\Service\RecordAccess::denyUnlessOwner($request, $order->user_id)) {
                return $deny;
            }

            if ($order->advance_status === 'approved') {
                return $this->failed('Advance payment for this order is already approved.', null, 400);
            }

            $payFromWallet = filter_var($request->input('pay_from_wallet', false), FILTER_VALIDATE_BOOLEAN);
            $amount = (float) $request->input('amount', 130.00);

            if ($amount <= 0) {
                return $this->failed('Advance amount must be greater than 0', null, 422);
            }

            // The order's own deposit decides the amount, not the number the app sends.
            $required = (float) $order->advance_amount > 0 ? (float) $order->advance_amount : $amount;

            if ($payFromWallet) {
                $this->orderAccountingService->payAdvanceFromWallet($order, $required);
                $order->refresh();
                $this->alertAdminsAdvancePaid($order, $required, 'wallet');

                return $this->success('Advance payment deducted from wallet successfully.', [
                    'order' => $order,
                    'advance_status' => 'approved',
                ]);
            }

            $validated = $request->validate([
                'payment_method' => ['required', 'string', 'max:50'],
                'trx_id' => ['required', 'string', 'max:100'],
                'sender_phone' => ['nullable', 'string', 'max:30'],
            ]);

            // The deposit is held from the wallet: bKash/Nagad only recharges the missing part
            // (deposit − wallet balance). If the wallet already covers it, it is taken now.
            $result = $this->orderAccountingService->submitAdvanceRecharge(
                $order,
                $validated['payment_method'],
                $validated['trx_id'],
                $validated['sender_phone'] ?? null,
                $required
            );
            $order->refresh();

            if ($result['mode'] === 'wallet') {
                $this->alertAdminsAdvancePaid($order, $required, 'wallet');

                return $this->success('Your wallet already had enough. The reliability balance was taken from your wallet.', [
                    'order' => $order,
                    'advance_status' => 'approved',
                    'shortfall' => $result['shortfall'],
                ]);
            }

            $recharge = (float) $result['topup']->amount;
            $this->alertAdminsAdvancePaid($order, $recharge, $validated['payment_method'], $validated['trx_id'], $required);

            return $this->success('Recharge submitted. After admin verification it is added to your wallet and the reliability balance is confirmed.', [
                'order' => $order,
                'advance_status' => 'pending',
                'recharge' => $result['topup'],
                'shortfall' => $result['shortfall'],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /orders/{id}/approve-advance
     * Admin Quick-Approve order advance.
     */
    /**
     * POST /orders/{id}/advance-from-wallet  {amount?, note?}  (admin:orders)
     * Admin takes the order's reliability deposit from the dropshipper's wallet balance.
     */
    public function adminAdvanceFromWallet(Request $request, $id)
    {
        try {
            $order = Order::find($id);
            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }
            $validated = $request->validate([
                'amount' => ['nullable', 'numeric', 'min:1', 'max:100000'],
                'note' => ['nullable', 'string', 'max:500'],
            ]);
            $adminId = (int) $request->user()->id;

            $order = $this->orderAccountingService->adminTakeAdvanceFromWallet(
                $order,
                $adminId,
                isset($validated['amount']) ? (float) $validated['amount'] : null,
                $validated['note'] ?? null
            );

            $this->notificationService->createNotificationSafely([
                'title'      => 'Reliability balance confirmed',
                'subtitle'   => '৳' . number_format((float) $order->advance_amount, 0) . " for Order {$order->order_number} was taken from your wallet balance by admin.",
                'created_by' => $adminId,
                'send_to'    => $order->user_id,
                'is_seen'    => false,
                'type'       => 'payment',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'order',
            ]);

            return $this->success('Reliability balance taken from the dropshipper\'s wallet.', ['order' => $order]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function approveAdvance(Request $request, $id)
    {
        try {
            $order = Order::find($id);
            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            if ($order->advance_status === 'approved') {
                return $this->failed('Advance payment is already approved.', null, 400);
            }

            $adminId = (int) $request->user()->id;
            $validated = $request->validate([
                'reapprove' => ['sometimes', 'boolean'],
                'advance_trx_id' => ['sometimes', 'nullable', 'string', 'max:100'],
                'advance_sender_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            ]);
            $note = $request->input('admin_note', 'Approved by Admin');

            // Approving on a transaction id another deposit already uses would count one payment twice.
            $approvingTrx = $validated['advance_trx_id'] ?? $order->advance_trx_id;
            if ($order->advance_payment_method !== 'wallet'
                && ($usedBy = $this->orderAccountingService->paymentTrxAlreadyUsed($approvingTrx, (int) $order->id))) {
                return $this->failed("This transaction ID was already used for {$usedBy}.", ['advance_trx_id' => ['Transaction ID already used.']], 422);
            }

            $order = $this->orderAccountingService->approveOrderAdvance(
                $order,
                $adminId,
                $note,
                $request->boolean('reapprove'),
                array_intersect_key($validated, array_flip(['advance_trx_id', 'advance_sender_phone']))
            );

            // Notify dropshipper
            $this->notificationService->createNotificationSafely([
                'title'      => 'Advance Payment Approved',
                'subtitle'   => "Advance payment for Order {$order->order_number} has been verified and approved.",
                'created_by' => $adminId,
                'send_to'    => $order->user_id,
                'is_seen'    => false,
                'type'       => 'payment',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'order',
            ]);

            return $this->success('Order advance approved successfully', $order);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed($e->getMessage(), $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /orders/{id}/reject-advance
     * Admin Reject order advance.
     */
    public function rejectAdvance(Request $request, $id)
    {
        try {
            $order = Order::find($id);
            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            $validated = $request->validate([
                'reason' => ['required', 'string', 'max:255'],
                'reverse_approval' => ['sometimes', 'boolean'],
            ]);

            $adminId = (int) $request->user()->id;
            $reverseApproval = $request->boolean('reverse_approval');
            $order = $this->orderAccountingService->rejectOrderAdvance($order, $adminId, $validated['reason'], $reverseApproval);

            // Notify dropshipper
            $this->notificationService->createNotificationSafely([
                'title'      => $reverseApproval ? 'Advance Payment Approval Reversed' : 'Advance Payment Rejected',
                'subtitle'   => $reverseApproval
                    ? "Approval of the advance for Order {$order->order_number} was reversed: {$validated['reason']}."
                    : "Advance payment for Order {$order->order_number} was rejected: {$validated['reason']}. Please submit a valid payment.",
                'created_by' => $adminId,
                'send_to'    => $order->user_id,
                'is_seen'    => false,
                'type'       => 'payment',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'order',
            ]);

            return $this->success($reverseApproval ? 'Order advance approval reversed' : 'Order advance rejected successfully', $order);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed($e->getMessage(), $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /orders/{id}/admin-note
     * Save the internal admin note. Allowed even when the order is locked,
     * since it doesn't touch items, prices or delivery info.
     */
    public function updateAdminNote(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'admin_note' => ['nullable', 'string', 'max:5000'],
            ]);

            $order = Order::find($id);
            if (!$order) {
                return $this->failed('Order not found', null, 404);
            }

            $user = $request->attributes->get('api_user') ?? $request->user();
            $note = trim((string) ($validated['admin_note'] ?? ''));

            $order->forceFill([
                'admin_note' => $note === '' ? null : $note,
                'admin_note_updated_by' => $user?->id,
                'admin_note_updated_at' => now(),
            ])->save();

            return $this->success(
                'Admin note saved',
                $order->only(Order::ADMIN_NOTE_FIELDS)
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed($e->getMessage(), $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /orders/{id}/completion-check
     * Checklist an admin confirms before marking an order Completed.
     */
    public function completionCheck($id)
    {
        $order = Order::find($id);
        if (!$order) {
            return $this->failed('Order not found', null, 404);
        }

        return $this->success('Completion checklist', [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => (int) $order->status,
        ] + app(\App\Service\OrderCompletionCheckService::class)->check($order));
    }

    /**
     * GET /orders/{id}/courier-events
     * CarryBee timeline for one order, for admins, its vendor and its dropshipper.
     */
    public function courierEvents(Request $request, $id)
    {
        $order = Order::with('deliveryInformation')->find($id);
        if (!$order) {
            return $this->failed('Order not found', null, 404);
        }

        $user = $request->attributes->get('api_user') ?? $request->user();
        $isOwner = $user && (int) $order->user_id === (int) $user->id;
        if (!$this->isOrdersAdmin($request) && !$this->isOrderVendor($request, $order) && !$isOwner) {
            return $this->failed('You are not allowed to view this order.', null, 403);
        }

        $labels = (array) config('carrybee.event_labels', []);
        $events = \App\Models\CarrybeeWebhookEvent::where('order_id', $order->id)
            ->where('signature_valid', true)
            ->whereNotIn('processing_status', ['rejected'])
            ->orderByRaw('COALESCE(event_time, created_at)')
            ->get(['id', 'event', 'event_time', 'created_at', 'payload', 'processing_status'])
            ->map(function ($event) use ($labels) {
                $payload = is_array($event->payload) ? $event->payload : [];

                return [
                    'id' => $event->id,
                    'event' => $event->event,
                    'label' => $labels[$event->event] ?? $event->event,
                    'time' => $event->event_time ?: $event->created_at?->toIso8601String(),
                    'attempt' => $payload['attempt'] ?? null,
                    'reason' => $payload['reason'] ?? null,
                    'remarks' => $payload['remarks'] ?? null,
                    'rider_name' => $payload['agent_name'] ?? null,
                    'rider_phone' => $payload['agent_phone'] ?? null,
                    'collected_amount' => $payload['collected_amount'] ?? null,
                    'source' => $payload['source'] ?? 'webhook',
                ];
            })
            ->values();

        $info = $order->deliveryInformation;

        return $this->success('Courier events fetched', [
            'consignment_id' => $info?->consignment_id,
            'tracking' => $info ? [
                'stage' => $info->courier_stage,
                'stage_label' => $info->courier_stage ? ($labels[$info->courier_stage] ?? $info->courier_stage) : null,
                'stage_at' => $info->courier_stage_at?->toIso8601String(),
                'attempt' => $info->attempt,
                'rider_name' => $info->rider_name,
                'rider_phone' => $info->rider_phone,
                'issue_flag' => $info->issue_flag,
                'issue_reason' => $info->issue_reason,
                'collected_amount' => $info->collected_amount,
                'needs_review' => (bool) $info->needs_review,
                'review_reason' => $info->review_reason,
                'checked_at' => $info->courier_checked_at?->toIso8601String(),
            ] : null,
            'events' => $events,
        ]);
    }

    /**
     * POST /orders/{id}/courier-review/approve  {note?}
     * Admin clears a partial-delivery / amount-mismatch hold; settlement starts if CarryBee already paid.
     */
    public function approveCourierReview(Request $request, $id)
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $order = Order::find($id);
        if (!$order) {
            return $this->failed('Order not found', null, 404);
        }

        $admin = $request->attributes->get('api_user') ?? $request->user();
        $result = app(\App\Service\CarrybeeWebhookService::class)->approveCourierReview($order, $admin?->id, $validated['note'] ?? null);

        return $result['ok']
            ? $this->success($result['message'], ['settlement_started' => $result['settlement_started']])
            : $this->failed($result['message'], null, 422);
    }

    /** Same role rule as the `admin:orders` middleware. */
    private function isOrdersAdmin(Request $request): bool
    {
        $user = $request->attributes->get('api_user') ?? $request->user();
        if (!$user || (int) ($user->banned ?? 0) === 1) {
            return false;
        }

        $roles = array_filter([
            strtolower((string) ($user->user_type ?? '')),
            strtolower((string) ($user->role ?? '')),
        ]);

        return (bool) array_intersect($roles, ['admin', 'superadmin']);
    }

    /** The vendor (shop) id owned by the requesting user, or null. */
    private function requesterVendorId(Request $request): ?int
    {
        $user = $request->attributes->get('api_user') ?? $request->user();
        if (!$user || (int) ($user->banned ?? 0) === 1) {
            return null;
        }

        $vendorId = \App\Models\Vendor::where('user_id', $user->id)->value('id');

        return $vendorId ? (int) $vendorId : null;
    }

    /**
     * The supplier and the dropshipper of an order each see their own payouts only, and of the other
     * one just the name: no phone, email, address or what the other side earns.
     */
    private function hideOtherSide(Order $order, bool $isSupplier, int $userId): void
    {
        $order->setRelation('settlements', $order->settlements->filter(fn ($s) => $isSupplier
            ? $s->user_type === 'vendor' && in_array((int) $s->payable_user_id, [0, $userId], true)
            : $s->user_type !== 'vendor' && (int) $s->payable_user_id === $userId)->values());

        if ($isSupplier) {
            $order->user?->setVisible(['id', 'name']);

            return;
        }
        $order->vendor?->setVisible(['id', 'shop_name']);
        $order->items->each(fn ($item) => $item->shop?->setVisible(['id', 'shop_name']));
    }

    /** True when the requester owns the given vendor (shop) id. */
    private function isVendor(Request $request, int $vendorId): bool
    {
        return $vendorId > 0 && $this->requesterVendorId($request) === $vendorId;
    }

    /** True when the requester is the vendor (shop) this order belongs to. */
    private function isOrderVendor(Request $request, Order $order): bool
    {
        $vendorId = $this->requesterVendorId($request);
        if (!$vendorId) {
            return false;
        }

        return (int) $order->vendor_id === $vendorId
            || $order->items()->where('shop_id', $vendorId)->exists();
    }
}
