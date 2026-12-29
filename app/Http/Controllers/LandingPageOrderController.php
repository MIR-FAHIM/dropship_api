<?php

namespace App\Http\Controllers;

use App\Models\District;
use App\Models\Division;
use App\Models\LandingPageOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ResellerProductPage;
use App\Models\Upazila;
use App\Models\User;
use App\Service\MetaConversionsService;
use App\Service\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LandingPageOrderController extends Controller
{
    protected $notificationService;

    public function __construct(NotificationService $notificationService)
    {
        $this->notificationService = $notificationService;
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors,
        ], $code);
    }

    /**
     * These rows hold customers' names, phones and addresses: only the reseller whose shop took the
     * order, or an admin, may read or change one.
     */
    private function mayManage(?User $actor, LandingPageOrder $landingOrder): bool
    {
        return $actor && $actor->banned === 0
            && ((int) $actor->id === (int) $landingOrder->reseller_id || $actor->canManagePlatformAccounts());
    }

    private function relations(): array
    {
        return [
            'resellerProductPage',
            'reseller',
            'product.images.image',
            'product.primaryImage',
            'order.items',
            'district',
            'division',
            'upazila',
        ];
    }

    /**
     * What Meta needs to match the buyer for server-side events: IP, browser, _fbp / _fbc cookies
     * (fbc is built from fbclid when the cookie is missing) and the page link.
     */
    private function buyerBrowserInfo(Request $request, array $validated): array
    {
        $fbc = $validated['fbc'] ?? null;
        if (!$fbc && !empty($validated['fbclid'])) {
            $fbc = 'fb.1.' . (int) (microtime(true) * 1000) . '.' . $validated['fbclid'];
        }
        $url = $validated['page_url'] ?? null;
        if ($url && !preg_match('#^https?://#i', $url)) {
            $url = null;
        }
        unset($validated['page_url']);

        return array_merge($validated, [
            'fbp' => !empty($validated['fbp']) ? mb_substr($validated['fbp'], 0, 255) : null,
            'fbc' => $fbc ? mb_substr($fbc, 0, 600) : null,
            'client_ip' => $request->ip(),
            'client_user_agent' => mb_substr((string) $request->userAgent(), 0, 500) ?: null,
            'event_source_url' => $url ? mb_substr($url, 0, 500) : null,
        ]);
    }

    private function uniqueTrackingCode(): string
    {
        do {
            $code = 'LPO-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
        } while (LandingPageOrder::where('tracking_code', $code)->exists());

        return $code;
    }

    private function uniqueOrderNumber(): string
    {
        do {
            $number = 'ORD-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
        } while (Order::where('order_number', $number)->exists());

        return $number;
    }

    private function hydrateFromProductPage(array $data, bool $usePageOwner = false): array
    {
        $page = ResellerProductPage::find($data['reseller_product_page_id']);

        if (!$page) {
            return $data;
        }

        $data['reseller_id'] = $usePageOwner ? $page->reseller_id : ($data['reseller_id'] ?? $page->reseller_id);
        $data['product_id'] = $data['product_id'] ?? $page->product_id;
        $data['selling_price'] = $data['selling_price']
            ?? $page->discount_price
            ?? $page->selling_price
            ?? 0;
        $data['delivery_charge'] = $data['delivery_charge'] ?? $page->delivery_charge ?? 0;

        return $data;
    }

    private function calculateTotal(array $data): float
    {
        $quantity = (int) ($data['quantity'] ?? 1);
        $sellingPrice = (float) ($data['selling_price'] ?? 0);
        $deliveryCharge = (float) ($data['delivery_charge'] ?? 0);

        return round(($sellingPrice * $quantity) + $deliveryCharge, 2);
    }

    private function normalizePrice($value): ?float
    {
        return is_null($value) ? null : round((float) $value, 2);
    }

    private function resolveProductAdminPrice(Product $product, ?float $unitPrice): ?float
    {
        if (!is_null($product->admin_price)) {
            return $this->normalizePrice($product->admin_price);
        }

        return !is_null($unitPrice) ? (float) ceil($unitPrice * 1.05) : null;
    }

    private function sellingPriceAdminValidationError(?int $productId, $sellingPrice): ?array
    {
        if (!$productId) {
            return null;
        }

        $product = Product::find($productId);
        if (!$product) {
            return null;
        }

        $unitPrice = $this->normalizePrice($product->unit_price);
        $adminPrice = $this->resolveProductAdminPrice($product, $unitPrice);
        $sellingPrice = $this->normalizePrice($sellingPrice);

        if (!is_null($adminPrice) && !is_null($sellingPrice) && $sellingPrice < $adminPrice) {
            return [
                'product_id' => $product->id,
                'admin_price' => $adminPrice,
                'selling_price' => $sellingPrice,
            ];
        }

        return null;
    }

    private function notifyLandingOrderCreated(LandingPageOrder $landingOrder): void
    {
        $amount = number_format((float) $landingOrder->total_amount, 2, '.', '');

        if ($landingOrder->reseller_id) {
            $this->notificationService->createNotificationSafely([
                'title'      => 'New Landing Page Order',
                'subtitle'   => "Order {$landingOrder->tracking_code} received. Amount {$amount} BDT.",
                'created_by' => null,
                'send_to'    => $landingOrder->reseller_id,
                'is_seen'    => false,
                'type'       => 'order',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'landing_page_order',
            ]);
        }

        $this->notificationService->createAdminNotifications([
            'title'      => 'New Landing Page Order',
            'subtitle'   => "Order {$landingOrder->tracking_code} received. Amount {$amount} BDT.",
            'created_by' => $landingOrder->reseller_id,
            'is_seen'    => false,
            'type'       => 'order',
            'is_active'  => true,
            'image'      => null,
            'module'     => 'landing_page_order',
        ]);
    }

    private function notifyLandingOrderPassed(LandingPageOrder $landingOrder, Order $order): void
    {
        $order->loadMissing('vendor.user');
        $amount = number_format((float) $order->total, 2, '.', '');

        if ($landingOrder->reseller_id) {
            $this->notificationService->createNotificationSafely([
                'title'      => 'Landing Order Passed',
                'subtitle'   => "Landing order {$landingOrder->tracking_code} passed as {$order->order_number}. Amount {$amount} BDT.",
                'created_by' => null,
                'send_to'    => $landingOrder->reseller_id,
                'is_seen'    => false,
                'type'       => 'order',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'landing_page_order',
            ]);
        }

        if ($order->vendor?->user_id) {
            $this->notificationService->createNotificationSafely([
                'title'      => 'New Vendor Order',
                'subtitle'   => "Landing order {$landingOrder->tracking_code} passed as {$order->order_number}.",
                'created_by' => $landingOrder->reseller_id,
                'send_to'    => $order->vendor->user_id,
                'is_seen'    => false,
                'type'       => 'order',
                'is_active'  => true,
                'image'      => null,
                'module'     => 'landing_page_order',
            ]);
        }

        $this->notificationService->createAdminNotifications([
            'title'      => 'Landing Order Passed',
            'subtitle'   => "Landing order {$landingOrder->tracking_code} passed as {$order->order_number}. Amount {$amount} BDT.",
            'created_by' => $landingOrder->reseller_id,
            'is_seen'    => false,
            'type'       => 'order',
            'is_active'  => true,
            'image'      => null,
            'module'     => 'landing_page_order',
        ]);
    }

    public function list(Request $request)
    {
        try {
            $query = LandingPageOrder::with($this->relations());
            $actor = $request->user();

            if (!$actor?->canManagePlatformAccounts()) {
                // A reseller always gets their own shop's orders, whatever reseller_id was asked for.
                $query->where('reseller_id', (int) $actor?->id);
            } elseif ($request->filled('reseller_id')) {
                $query->where('reseller_id', $request->reseller_id);
            }

            if ($request->filled('product_id')) {
                $query->where('product_id', $request->product_id);
            }

            if ($request->filled('reseller_product_page_id')) {
                $query->where('reseller_product_page_id', $request->reseller_product_page_id);
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('tracking_code')) {
                $query->where('tracking_code', $request->tracking_code);
            }

            if ($request->filled('all') && (int) $request->get('all') === 1) {
                return $this->success('Landing page orders fetched successfully', $query->latest()->get());
            }

            $perPage = (int) $request->get('per_page', 20);

            return $this->success('Landing page orders fetched successfully', $query->latest()->paginate($perPage));
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function add(Request $request)
    {
        try {
            $validated = $request->validate([
                'reseller_product_page_id' => ['required', 'integer', 'exists:reseller_product_pages,id'],
                'reseller_id' => ['nullable', 'integer', 'exists:users,id'],
                'product_id' => ['nullable', 'integer', 'exists:products,id'],
                'customer_name' => ['required', 'string', 'max:255'],
                'customer_phone' => ['required', 'string', 'max:50'],
                'customer_address' => ['required', 'string'],
                'district_id' => ['nullable', 'integer', 'exists:districts,id'],
                'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
                'upozella_id' => ['nullable', 'integer', 'exists:upazilas,id'],
                'variant_id' => ['nullable', 'integer', 'exists:product_attributes,id'],
                'quantity' => ['nullable', 'integer', 'min:1'],
                'selling_price' => ['nullable', 'numeric', 'min:0'],
                'delivery_charge' => ['nullable', 'numeric', 'min:0'],
                'total_amount' => ['nullable', 'numeric', 'min:0'],
                'status' => ['nullable', 'string', 'max:50'],
                'is_outside_dhaka' => ['nullable', 'boolean'],
                'source' => ['nullable', 'string', 'max:100'],
                'tracking_code' => ['nullable', 'string', 'max:100', 'unique:landing_page_orders,tracking_code'],
                // Ad click info from the page URL; long values are cut, never a reason to lose the order.
                'fbclid' => ['nullable', 'string', 'max:5000'],
                'utm_source' => ['nullable', 'string', 'max:5000'],
                'utm_medium' => ['nullable', 'string', 'max:5000'],
                'utm_campaign' => ['nullable', 'string', 'max:5000'],
                'utm_content' => ['nullable', 'string', 'max:5000'],
                // Meta browser cookies (_fbp / _fbc) and the page link, for server-side events.
                'fbp' => ['nullable', 'string', 'max:5000'],
                'fbc' => ['nullable', 'string', 'max:5000'],
                'page_url' => ['nullable', 'string', 'max:5000'],
            ]);

            foreach (['fbclid' => 500, 'utm_source' => 150, 'utm_medium' => 150, 'utm_campaign' => 150, 'utm_content' => 150] as $key => $max) {
                if (isset($validated[$key])) {
                    $validated[$key] = mb_substr(trim($validated[$key]), 0, $max) ?: null;
                }
            }

            $validated = $this->buyerBrowserInfo($request, $validated);

            $validated = $this->hydrateFromProductPage($validated, usePageOwner: true);
            $validated['quantity'] = $validated['quantity'] ?? 1;
            $validated['status'] = $validated['status'] ?? 'pending';
            $validated['source'] = $validated['source'] ?? 'landing_page';
            $validated['tracking_code'] = $validated['tracking_code'] ?? $this->uniqueTrackingCode();
            $validated['total_amount'] = $validated['total_amount'] ?? $this->calculateTotal($validated);

            $priceError = $this->sellingPriceAdminValidationError(
                $validated['product_id'] ?? null,
                $validated['selling_price'] ?? null
            );
            if ($priceError) {
                return $this->failed('Selling price can not be less than admin price', $priceError, 422);
            }

            if (!Product::find($validated['product_id'] ?? null)?->canBeOrdered()) {
                return $this->failed(Product::NOT_ORDERABLE_MESSAGE, ['product_id' => $validated['product_id'] ?? null], 422);
            }

            $landingOrder = LandingPageOrder::create($validated);
            $this->notifyLandingOrderCreated($landingOrder);
            // Facebook Pixel phase 2: server-side Purchase (after the response; never blocks the order).
            MetaConversionsService::orderPlaced($landingOrder);

            // The customer gets back their own order only, not the reseller's account or the base price.
            return $this->success('Landing page order created successfully', $landingOrder->withoutRelations(), 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function details(Request $request, $id)
    {
        try {
            $landingOrder = LandingPageOrder::with($this->relations())->find($id);

            if (!$landingOrder) {
                return $this->failed('Landing page order not found', null, 404);
            }

            if (!$this->mayManage($request->user(), $landingOrder)) {
                return $this->failed('Not allowed to view this landing page order', null, 403);
            }

            return $this->success('Landing page order fetched successfully', $landingOrder);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $landingOrder = LandingPageOrder::find($id);

            if (!$landingOrder) {
                return $this->failed('Landing page order not found', null, 404);
            }

            if (!$this->mayManage($request->user(), $landingOrder)) {
                return $this->failed('Not allowed to change this landing page order', null, 403);
            }

            $validated = $request->validate([
                'reseller_product_page_id' => ['sometimes', 'integer', 'exists:reseller_product_pages,id'],
                'reseller_id' => ['sometimes', 'integer', 'exists:users,id'],
                'product_id' => ['sometimes', 'integer', 'exists:products,id'],
                'customer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'customer_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
                'customer_address' => ['sometimes', 'nullable', 'string'],
                'district_id' => ['sometimes', 'nullable', 'integer', 'exists:districts,id'],
                'division_id' => ['sometimes', 'nullable', 'integer', 'exists:divisions,id'],
                'upozella_id' => ['sometimes', 'nullable', 'integer', 'exists:upazilas,id'],
                'variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_attributes,id'],
                'quantity' => ['sometimes', 'integer', 'min:1'],
                'selling_price' => ['sometimes', 'numeric', 'min:0'],
                'delivery_charge' => ['sometimes', 'numeric', 'min:0'],
                'total_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'status' => ['sometimes', 'nullable', 'string', 'max:50'],
                'is_outside_dhaka' => ['sometimes', 'nullable', 'boolean'],
                'source' => ['sometimes', 'nullable', 'string', 'max:100'],
                'tracking_code' => ['sometimes', 'nullable', 'string', 'max:100', 'unique:landing_page_orders,tracking_code,' . $landingOrder->id],
            ]);

            if (!$request->user()->canManagePlatformAccounts()) {
                // An order stays with the shop that took it.
                unset($validated['reseller_id']);
                if (isset($validated['reseller_product_page_id'])
                    && !ResellerProductPage::whereKey($validated['reseller_product_page_id'])->where('reseller_id', $landingOrder->reseller_id)->exists()) {
                    return $this->failed('This product page belongs to another shop', null, 403);
                }
            }

            if (isset($validated['reseller_product_page_id'])) {
                $validated = $this->hydrateFromProductPage($validated + $landingOrder->toArray());
            }

            if (
                array_key_exists('quantity', $validated)
                || array_key_exists('selling_price', $validated)
                || array_key_exists('delivery_charge', $validated)
                || array_key_exists('total_amount', $validated)
            ) {
                $merged = array_merge($landingOrder->toArray(), $validated);
                $validated['total_amount'] = $validated['total_amount'] ?? $this->calculateTotal($merged);
            }

            $shouldValidatePrice = array_key_exists('reseller_product_page_id', $validated)
                || array_key_exists('product_id', $validated)
                || array_key_exists('selling_price', $validated);

            if ($shouldValidatePrice) {
                $priceCheckData = array_merge($landingOrder->toArray(), $validated);
                $priceError = $this->sellingPriceAdminValidationError(
                    $priceCheckData['product_id'] ?? null,
                    $priceCheckData['selling_price'] ?? null
                );
                if ($priceError) {
                    return $this->failed('Selling price can not be less than admin price', $priceError, 422);
                }
            }

            $landingOrder->update($validated);

            return $this->success('Landing page order updated successfully', $landingOrder->load($this->relations()));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function delete(Request $request, $id)
    {
        try {
            $landingOrder = LandingPageOrder::find($id);

            if (!$landingOrder) {
                return $this->failed('Landing page order not found', null, 404);
            }

            if (!$this->mayManage($request->user(), $landingOrder)) {
                return $this->failed('Not allowed to delete this landing page order', null, 403);
            }

            $landingOrder->delete();

            return $this->success('Landing page order deleted successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function passOrderToResellerBrain(Request $request, $id)
    {
        try {
            $landingOrder = LandingPageOrder::with(['product', 'order.items'])->find($id);

            if (!$landingOrder) {
                return $this->failed('Landing page order not found', null, 404);
            }

            if (!$this->mayManage($request->user(), $landingOrder)) {
                return $this->failed('Not allowed to convert this landing page order', null, 403);
            }

            if ($landingOrder->order_id && $landingOrder->order) {
                return $this->success('Landing page order already passed to ResellerBrain', [
                    'landing_page_order' => $landingOrder->load($this->relations()),
                    'order' => $landingOrder->order,
                ]);
            }

            $product = $landingOrder->product ?: Product::find($landingOrder->product_id);
            if (!$product) {
                return $this->failed('Product not found for this landing page order', null, 404);
            }
            if (!$product->canBeOrdered()) {
                return $this->failed(Product::NOT_ORDERABLE_MESSAGE, ['product_id' => $product->id], 422);
            }

            $quantity = max(1, (int) $landingOrder->quantity);
            $sellingPrice = $this->normalizePrice($landingOrder->selling_price) ?? 0;
            $unitPrice = $this->normalizePrice($product->unit_price) ?? 0;
            $adminPrice = $this->resolveProductAdminPrice($product, $unitPrice) ?? $unitPrice;
            $deliveryCharge = $this->normalizePrice($landingOrder->delivery_charge) ?? 0;

            if ($sellingPrice < $adminPrice) {
                return $this->failed('Selling price can not be less than admin price', [
                    'product_id' => $product->id,
                    'admin_price' => $adminPrice,
                    'selling_price' => $sellingPrice,
                ], 422);
            }

            $order = DB::transaction(function () use ($landingOrder, $product, $quantity, $sellingPrice, $unitPrice, $adminPrice, $deliveryCharge) {
                $existingOrderId = LandingPageOrder::whereKey($landingOrder->id)->lockForUpdate()->firstOrFail()->order_id;
                if ($existingOrderId && ($existingOrder = Order::with('items')->find($existingOrderId))) {
                    return $existingOrder;
                }

                $subtotal = round($sellingPrice * $quantity, 2);
                $resellerProfit = round(($sellingPrice - $adminPrice) * $quantity, 2);
                $total = round($subtotal + $deliveryCharge, 2);

                $districtName = $landingOrder->district_id
                    ? District::where('id', $landingOrder->district_id)->value('name')
                    : null;
                $divisionName = $landingOrder->division_id
                    ? Division::where('id', $landingOrder->division_id)->value('name')
                    : null;
                $upazilaName = $landingOrder->upozella_id
                    ? Upazila::where('id', $landingOrder->upozella_id)->value('name')
                    : null;

                $order = new Order([
                    'user_id' => $landingOrder->reseller_id,
                    'order_number' => $this->uniqueOrderNumber(),
                    'status' => 1,
                    'payment_status' => 'unpaid',
                    'customer_name' => $landingOrder->customer_name,
                    'customer_phone' => $landingOrder->customer_phone,
                    'shipping_address' => $landingOrder->customer_address,
                    'zone' => $divisionName ?: $landingOrder->division_id,
                    'district' => $districtName ?: $landingOrder->district_id,
                    'area' => $upazilaName ?: $landingOrder->upozella_id,
                    'subtotal' => $subtotal,
                    'reseller_price' => $subtotal,
                    'shipping_fee' => $deliveryCharge,
                    'discount' => 0,
                    'total' => $total,
                    'reseller_profit' => $resellerProfit,
                    'vendor_id' => $product->vendor_id,
                    'note' => 'Created from landing page order #' . $landingOrder->id . ' tracking ' . $landingOrder->tracking_code,
                ]);
                // Preserve the original attribution, including an unattributed lead.
                $order->marketer_client_id = $landingOrder->marketerClient()
                    ->where('dropshipper_user_id', $landingOrder->reseller_id)->value('id');
                $order->save();

                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'shop_id' => $product->vendor_id,
                    'attribute_id' => $landingOrder->variant_id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'unit_price' => $unitPrice,
                    'admin_price' => $adminPrice,
                    'reseller_price' => $sellingPrice,
                    'qty' => $quantity,
                    'line_total' => $subtotal,
                    'line_total_reseller_profit' => $resellerProfit,
                    'status' => 1,
                    'note' => 'Created from landing page order #' . $landingOrder->id,
                ]);

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status_id' => 1,
                    'note' => 'Order created from landing page order #' . $landingOrder->id,
                    'changed_by' => $landingOrder->reseller_id,
                    'source' => \App\Models\OrderStatusHistory::SOURCE_SYSTEM,
                ]);

                $landingOrder->update([
                    'order_id' => $order->id,
                    'status' => 'passed_to_reseller_brain',
                    'passed_at' => now(),
                ]);

                app(\App\Service\OrderAccountingService::class)->processOrderBooking($order);

                return $order->load(['items', 'user', 'vendor']);
            });

            if ($order->wasRecentlyCreated) {
                $this->notifyLandingOrderPassed($landingOrder->fresh(), $order);
            }
            $message = $order->wasRecentlyCreated
                ? 'Landing page order passed to ResellerBrain successfully'
                : 'Landing page order already passed to ResellerBrain';

            return $this->success($message, [
                'landing_page_order' => $landingOrder->fresh()->load($this->relations()),
                'order' => $order,
            ], $order->wasRecentlyCreated ? 201 : 200);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
