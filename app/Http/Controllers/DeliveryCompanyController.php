<?php

namespace App\Http\Controllers;

use App\Models\CarrybeeWebhookEvent;
use App\Models\DeliveryAssignedInfo;
use App\Models\DeliveryCompany;
use App\Models\CarryBeeOrderCreateForm;
use App\Models\Order;
use App\Models\Vendor;
use App\Models\VendorCarryBeeCredintial;
use App\Service\ProductEditAccess;
use App\Service\RecordAccess;
use App\Service\CarrybeeService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeliveryCompanyController extends Controller
{
    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status'  => 'success',
            'message' => $message,
            'data'    => $data,
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status'  => 'failed',
            'message' => $message,
            'errors'  => $errors,
        ], $code);
    }

    /**
     * POST /delivery-companies/add
     */
    public function addDeliveryCompany(Request $request)
    {
        try {
            $validated = $request->validate([
                'company_name'        => ['required', 'string', 'max:255'],
                'balance'             => ['nullable', 'numeric', 'min:0'],
                'support_number'      => ['nullable', 'string', 'max:50'],
                'contact_person_name' => ['nullable', 'string', 'max:255'],
                'email'               => ['nullable', 'email', 'max:255'],
                'secondary_number'    => ['nullable', 'string', 'max:50'],
                'is_active'           => ['nullable', 'boolean'],
                'secret_key'          => ['nullable', 'string', 'max:500'],
                'api_key'             => ['nullable', 'string', 'max:500'],
                'client_context'      => ['nullable', 'string', 'max:500'],
            ]);

            $company = DeliveryCompany::create($validated);

            return $this->success('Delivery company added successfully', $company->makeVisible(DeliveryCompany::KEYS), 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/list
     */
    public function getDeliveryCompany(Request $request)
    {
        try {
            $query = DeliveryCompany::query();

            if ($request->filled('is_active')) {
                $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
            }

            if ($request->filled('all') && (int) $request->get('all') === 1) {
                return $this->success('Delivery companies fetched successfully', $query->latest()->get()->makeVisible(DeliveryCompany::KEYS));
            }

            $perPage = (int) $request->get('per_page', 20);
            $companies = $query->latest()->paginate($perPage);
            $companies->getCollection()->makeVisible(DeliveryCompany::KEYS);

            return $this->success('Delivery companies fetched successfully', $companies);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PUT /delivery-companies/update/{id}
     */
    public function updateDeliveryCompany(Request $request, $id)
    {
        try {
            $company = DeliveryCompany::find($id);

            if (!$company) {
                return $this->failed('Delivery company not found', null, 404);
            }

            $validated = $request->validate([
                'company_name'        => ['nullable', 'string', 'max:255'],
                'balance'             => ['nullable', 'numeric', 'min:0'],
                'support_number'      => ['nullable', 'string', 'max:50'],
                'contact_person_name' => ['nullable', 'string', 'max:255'],
                'email'               => ['nullable', 'email', 'max:255'],
                'secondary_number'    => ['nullable', 'string', 'max:50'],
                'is_active'           => ['nullable', 'boolean'],
                'secret_key'          => ['nullable', 'string', 'max:500'],
                'api_key'             => ['nullable', 'string', 'max:500'],
                'client_context'      => ['nullable', 'string', 'max:500'],
            ]);

            $company->fill($validated);
            $company->save();

            return $this->success('Delivery company updated successfully', $company->makeVisible(DeliveryCompany::KEYS));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    // -------------------------------------------------------------------------
    // Carrybee third-party API proxy methods
    // -------------------------------------------------------------------------

    /** Admins, or the order's supplier using its own shop's courier account. */
    private function mayBook(Request $request, $vendorId, ?Order $order): bool
    {
        return RecordAccess::isAdmin($request)
            || (RecordAccess::suppliesOrder($request, $order)
                && ProductEditAccess::activeVendorId(RecordAccess::user($request)) === (int) $vendorId);
    }

    /**
     * Resolve Carrybee credentials (Vendor specific or Global DeliveryCompany) and build CarrybeeService.
     * Returns the CarrybeeService instance or a failed JSON response.
     */
    private function carrybeeService($vendorId = null)
    {
        $resolved = app(\App\Service\CarrybeeCredentialResolver::class)->forVendor($vendorId);

        return $resolved['service'] ?? $this->failed($resolved['error'], null, $resolved['http_code']);
    }

    /**
     * GET /delivery-companies/carrybee/cities
     * No credentials required.
     */
    public function carrybeeCities()
    {
        try {
            $result = CarrybeeService::getCities();

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Cities fetched successfully', $result['body']);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/cities/{cityId}/zones
     */
    public function carrybeeZones($vendorId, int $cityId)
    {
        try {
            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service; // error response
            }

            $result = $service->getZones($cityId);

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Zones fetched successfully', $result['body']);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/cities/{cityId}/zones/{zoneId}/areas
     */
    public function carrybeeAreas($vendorId, int $cityId, int $zoneId)
    {
        try {
            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->getAreas($cityId, $zoneId);

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Areas fetched successfully', $result['body']);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/area-suggestion?search=
     */
    public function carrybeeAreaSuggestion(Request $request, $vendorId)
    {
        try {
            $request->validate([
                'search' => ['required', 'string', 'max:255'],
            ]);

            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->areaSuggestion($request->search);

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Area suggestions fetched successfully', $result['body']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/stores
     */
    public function carrybeeGetStores($vendorId)
    {
        try {
            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->getStores();

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Stores fetched successfully', $result['body']);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /delivery-companies/carrybee/{vendorId}/stores
     */
    public function carrybeeCreateStore(Request $request, $vendorId)
    {
        try {
            $validated = $request->validate([
                'name'                            => ['required', 'string', 'max:255'],
                'contact_person_name'             => ['required', 'string', 'max:255'],
                'contact_person_number'           => ['required', 'string', 'max:50'],
                'contact_person_secondary_number' => ['nullable', 'string', 'max:50'],
                'address'                         => ['required', 'string', 'max:500'],
                'city_id'                         => ['required', 'integer'],
                'zone_id'                         => ['required', 'integer'],
                'area_id'                         => ['required', 'integer'],
            ]);

            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->createStore($validated);

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            $carrybeeStoreId = data_get($result['body'], 'data.id')
                ?? data_get($result['body'], 'data.data.id')
                ?? data_get($result['body'], 'id');

            if ($carrybeeStoreId) {
                Vendor::where('id', $vendorId)->orWhere('user_id', $vendorId)->update([
                    'carryb_store_id' => $carrybeeStoreId,
                ]);
            }

            return $this->success('Store created successfully', $result['body'], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/orders
     */

    public function carrybeeGetOrders($vendorId)
    {
        try {
            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->getOrders();

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Orders fetched successfully', $result['body']);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /delivery-companies/carrybee/{vendorId}/orders
     */
    public function carrybeeCreateOrder(Request $request, $vendorId)
    {
        try {
            if (!$this->mayBook($request, $vendorId, Order::find($request->input('order_id')))) {
                return RecordAccess::denied('You are not allowed to book a courier for this order');
            }

            $validated = $request->validate([
                'order_id'                    => ['required', 'integer', 'exists:orders,id'],
                'expected_product_id'         => ['nullable', 'integer', 'min:1'],
                'store_id'                    => ['required'],
                'merchant_order_id'           => ['required', 'string', 'max:255'],
                'delivery_type'               => ['required', 'integer'],
                'product_type'                => ['required', 'integer'],
                'recipient_phone'             => ['required', 'string', 'max:50'],
                'recipient_secendary_phone'   => ['nullable', 'string', 'max:50'],
                'recipient_name'              => ['required', 'string', 'max:255'],
                'recipient_address'           => ['required', 'string', 'max:500'],
                'city_id'                     => ['required', 'integer'],
                'zone_id'                     => ['required', 'integer'],
                'area_id'                     => ['nullable', 'integer'],
                'special_instruction'         => ['nullable', 'string'],
                'product_description'         => ['nullable', 'string'],
                'item_weight'                 => ['required', 'numeric', 'min:0'],
                'item_quantity'               => ['required', 'integer', 'min:1'],
                'collectable_amount'          => ['required', 'numeric', 'min:0'],
                'is_closed_box'               => ['nullable', 'boolean'],
                'is_exchange'                 => ['nullable', 'boolean'],
                // Own fields
                'own_vendor_id'               => ['nullable', 'integer', 'exists:users,id'],
                'own_created_by'              => ['nullable', 'integer', 'exists:users,id'],
                'own_admin_status'            => ['nullable', 'string', 'max:100'],
                'own_is_vendor_ready'         => ['nullable', 'boolean'],
                'own_note'                    => ['nullable', 'string'],
            ]);

            return DB::transaction(function () use ($validated, $vendorId) {
                $orderId = $validated['order_id'];
                $expectedProduct = $validated['expected_product_id'] ?? null;
                unset($validated['order_id'], $validated['expected_product_id']);

                $orderModel = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
                if ($orderModel->hasConsignment()) {
                    return $this->failed('A delivery order has already been created for this order', null, 409);
                }

                if (DeliveryAssignedInfo::where('order_id', $orderId)->exists()) {
                    return $this->failed('A delivery order has already been created for this order', null, 409);
                }

                if (($orderModel->vendor_id && (int) $orderModel->vendor_id !== (int) $vendorId)
                    || ($expectedProduct !== null && !$orderModel->items()->where('product_id', $expectedProduct)->exists())) {
                    return $this->failed('The order product or vendor has changed. Reload the order before assigning delivery.', null, 409);
                }

                $service = $this->carrybeeService($vendorId);

                if (!$service instanceof CarrybeeService) {
                    return $service;
                }

                // Save full form data as a draft record
                CarryBeeOrderCreateForm::updateOrCreate(
                    ['order_id' => $orderId],
                    array_merge(['order_id' => $orderId], $validated)
                );

                // Strip own_* fields before forwarding to Carrybee API
                $carrybeePayload = array_filter(
                    $validated,
                    fn($key) => !str_starts_with($key, 'own_'),
                    ARRAY_FILTER_USE_KEY
                );

                $result = $service->createOrder($carrybeePayload);

                if ($result['status'] >= 400) {
                    return $this->failed('Carrybee API error', $result['body'], $result['status']);
                }

                $order = $result['body']['data']['order'] ?? null;

                if ($order) {
                    DeliveryAssignedInfo::updateOrCreate(
                        ['order_id' => $orderId],
                        [
                            'consignment_id'     => $order['consignment_id'],
                            'merchant_order_id'  => $order['merchant_order_id'] ?? null,
                            'delivery_company_id'  => $vendorId,
                            'recipient_name'     => $order['recipient_name'],
                            'recipient_phone'    => $order['recipient_phone'],
                            'recipient_address'  => $order['recipient_address'],
                            'collectable_amount' => $order['collectable_amount'] ?? 0,
                            'delivery_fee'       => $order['delivery_fee'] ?? 0,
                            'total_fee'          => $order['total_fee'] ?? 0,
                            'transfer_status_id' => $order['transfer_status_id'] ?? 1,
                        ]
                    );
                }

                return $this->success('Order created successfully', $result['body'], 201);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /delivery-companies/carrybee/{vendorId}/orders/{consignmentId}/cancel
     */
    public function carrybeeCancelOrder(Request $request, $vendorId, string $consignmentId)
    {
        try {
            $orderId = DeliveryAssignedInfo::where('consignment_id', $consignmentId)->value('order_id');
            if (!$this->mayBook($request, $vendorId, $orderId ? Order::find($orderId) : null)) {
                return RecordAccess::denied('You are not allowed to cancel this parcel');
            }

            $validated = $request->validate([
                'cancellation_reason' => ['required', 'string', 'max:500'],
            ]);

            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->cancelOrder($consignmentId, $validated['cancellation_reason']);

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Order cancelled successfully', $result['body']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/orders/{consignmentId}/details
     */
    public function carrybeeOrderDetails($vendorId, string $consignmentId)
    {
        try {
            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->getOrderDetails($consignmentId);

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            $responseBody = $result['body'] ?? [];
            if (is_array($responseBody)) {
                $responseBody = $this->enrichWithCarrybeePaymentInfo($responseBody, $consignmentId);
            }

            return $this->success('Order details fetched successfully', $responseBody);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/invoices/{invoiceId}
     * CarryBee settlement invoice details (admin only).
     */
    public function carrybeeInvoiceDetails($vendorId, string $invoiceId)
    {
        try {
            $invoiceId = trim($invoiceId);

            // "MANUAL-…" ids are generated locally when an admin marks an order paid by hand.
            if ($invoiceId === '' || str_starts_with(strtoupper($invoiceId), 'MANUAL-')) {
                return $this->failed('This invoice was recorded manually and does not exist at CarryBee', null, 422);
            }

            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->getInvoiceDetails($invoiceId);

            // Not on the current account: the vendor may have moved CarryBee accounts. Try its old
            // (inactive) accounts, which keep the history.
            if ($result['status'] >= 400 && is_numeric($vendorId) && (int) $vendorId > 0) {
                $report = app(\App\Service\CarrybeeInvoiceReportService::class);
                foreach ($report->vendorAccounts((int) $vendorId) as $acc) {
                    if (empty($acc['old']) || !($old = $report->serviceFor($acc))) {
                        continue;
                    }
                    $try = $old->getInvoiceDetails($invoiceId);
                    if ($try['status'] < 400) {
                        $result = $try;
                        break;
                    }
                }
            }

            if ($result['status'] >= 400) {
                return $this->carrybeeInvoiceError('CarryBee invoice details failed', $result, ['vendor_id' => $vendorId, 'invoice_id' => $invoiceId]);
            }

            return $this->success('Invoice details fetched successfully', $result['body']);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/carrybee/{vendorId}/invoices?page=&limit=&all=1
     * CarryBee settlement invoices of the account this vendor ships with (admin only).
     * all=1 walks every page (capped) and returns the combined list.
     */
    public function carrybeeInvoiceList(Request $request, $vendorId)
    {
        try {
            $validated = $request->validate([
                'page'  => ['nullable', 'integer', 'min:1'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
                'all'   => ['nullable', 'boolean'],
            ]);

            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $page     = (int) ($validated['page'] ?? 1);
            $limit    = (int) ($validated['limit'] ?? 20);
            $fetchAll = (bool) ($validated['all'] ?? false);
            $maxPages = 50;

            $invoices   = [];
            $pagination = null;
            $pagesRead  = 0;

            do {
                $result = $service->listInvoices($page, $limit);

                if ($result['status'] >= 400) {
                    return $this->carrybeeInvoiceError('CarryBee invoice list failed', $result, ['vendor_id' => $vendorId, 'page' => $page]);
                }

                $body       = is_array($result['body']) ? $result['body'] : [];
                $pageItems  = $body['data']['invoices'] ?? [];
                $invoices   = array_merge($invoices, is_array($pageItems) ? $pageItems : []);
                $pagination = $body['pagination'] ?? null;
                $pagesRead++;

                // CarryBee sends page numbers as strings; stop when there is no later page.
                $nextPage = (int) ($pagination['nextPage'] ?? 0);
                $hasMore  = $fetchAll && $nextPage > $page && !empty($pageItems) && $pagesRead < $maxPages;
                $page     = $nextPage;
            } while ($hasMore);

            return $this->success('Invoices fetched successfully', [
                'invoices'   => $invoices,
                'count'      => count($invoices),
                'pagination' => $pagination,
                'pages_read' => $pagesRead,
                'truncated'  => $fetchAll && $pagesRead >= $maxPages && (int) ($pagination['nextPage'] ?? 0) > 0,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Error response that carries CarryBee's own reason (its JSON message, else its raw reply).
     */
    private function carrybeeInvoiceError(string $logMessage, array $result, array $context)
    {
        $reason = is_array($result['body']) ? ($result['body']['message'] ?? null) : null;
        $reason = $reason ?: ($result['raw'] !== '' ? strip_tags($result['raw']) : 'empty response');

        \Illuminate\Support\Facades\Log::warning($logMessage, $context + [
            'status' => $result['status'],
            'body'   => $result['raw'],
        ]);

        return $this->failed(
            "Carrybee API error ({$result['status']}): {$reason}",
            $result['body'] ?? ['raw' => $result['raw']],
            $result['status']
        );
    }

    /**
     * GET /delivery-companies/carrybee/track/{consignmentId}
     * Track an order with only consignmentId by resolving vendor / credentials from database.
     */
    public function carrybeeTrackOrder(Request $request, string $consignmentId)
    {
        try {
            $deliveryInfo = DeliveryAssignedInfo::with(['order.vendor', 'order.items.product.vendor'])
                ->where('consignment_id', $consignmentId)
                ->first();

            $vendorId = null;
            if ($deliveryInfo) {
                $vendorId = $deliveryInfo->delivery_company_id ?: $deliveryInfo->order?->vendor_id;
            }

            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->getOrderDetails($consignmentId);

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            $responseBody = $result['body'] ?? [];
            if (is_array($responseBody)) {
                $responseBody = $this->enrichWithCarrybeePaymentInfo($responseBody, $consignmentId, $deliveryInfo);
            }

            return $this->success('Order tracking details fetched successfully', $responseBody);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Enrich Carrybee API response body with local CarryBee payment, settlement, and webhook event status.
     */
    private function enrichWithCarrybeePaymentInfo(array $responseBody, string $consignmentId, ?DeliveryAssignedInfo $deliveryInfo = null): array
    {
        if (!$deliveryInfo) {
            $deliveryInfo = DeliveryAssignedInfo::with(['order.vendor', 'order.items.product.vendor'])
                ->where('consignment_id', $consignmentId)
                ->first();
        }

        $details = $responseBody['data']['data'] ?? $responseBody['data'] ?? [];
        $merchantOrderId = $details['merchant_order_id'] ?? $responseBody['merchant_order_id'] ?? null;

        if (!$deliveryInfo && !empty($merchantOrderId)) {
            $deliveryInfo = DeliveryAssignedInfo::with(['order.vendor', 'order.items.product.vendor'])
                ->where('merchant_order_id', $merchantOrderId)
                ->first();
        }

        $order = $deliveryInfo?->order;
        if (!$order && !empty($merchantOrderId)) {
            $order = Order::with(['vendor', 'items.product.vendor'])->where('order_number', $merchantOrderId)->first();
        }
        if (!$order) {
            $order = Order::with(['vendor', 'items.product.vendor'])->where('consignment_id', $consignmentId)->first();
        }

        // Keep delivery tracking in sync without changing financial settlement.
        if ($deliveryInfo && !empty($details['transfer_status_id'])) {
            $deliveryInfo->update(['transfer_status_id' => $details['transfer_status_id']]);
        }

        // Report persisted settlement facts. A GET must not repair or reapply a payout.
        // A logged event (even an order.paid event) is not itself proof of settlement.
        $latestPaidEvent = CarrybeeWebhookEvent::where('consignment_id', $consignmentId)
            ->where('event', 'order.paid')
            ->when($order, fn ($query) => $query->where('order_id', $order->id))
            ->where('signature_valid', true)
            ->whereIn('processing_status', ['processed', 'duplicate'])
            ->whereNotNull('processed_at')
            ->latest('id')
            ->first();

        $isNonPayable = $order && in_array((int) $order->status, Order::CARRYBEE_NON_PAYABLE_STATUSES, true);
        $carrybeeInvoiceId = $isNonPayable ? null : ($order?->carrybee_invoice_id ?: $deliveryInfo?->carrybee_invoice_id);
        $carrybeePaidAt = $isNonPayable ? null : ($order?->carrybee_paid_at ?: $deliveryInfo?->carrybee_paid_at);
        $isCarrybeePaid = !$isNonPayable && (bool) ($carrybeeInvoiceId || $carrybeePaidAt);
        $carrybeeDisbursedTo = $isCarrybeePaid ? $order?->carrybee_disbursed_to : null;
        $carrybeeDisbursedAmount = $isCarrybeePaid ? $order?->courier_net_payout : null;

        $vendor = $order?->vendor ?: $order?->items?->first()?->product?->vendor;
        $hasOwnDeliveryAccount = (bool) ($vendor?->has_own_delivery_account ?? false);

        $paymentMeta = [
            'is_carrybee_paid'          => (bool) $isCarrybeePaid,
            'carrybee_paid_status'      => $isCarrybeePaid ? 'paid' : 'pending',
            'carrybee_invoice_id'       => $carrybeeInvoiceId,
            'carrybee_paid_at'          => $carrybeePaidAt ? Carbon::parse($carrybeePaidAt)->toIso8601String() : null,
            'carrybee_disbursed_to'     => $carrybeeDisbursedTo ?: ($hasOwnDeliveryAccount ? 'vendor' : 'platform'),
            'carrybee_disbursed_amount' => $carrybeeDisbursedAmount !== null ? (float) $carrybeeDisbursedAmount : null,
            'webhook_event_found'       => !is_null($latestPaidEvent),
            'local_order_id'            => $order?->id,
            'local_order_number'        => $order?->order_number,
            'local_payment_status'      => $order?->payment_status,
        ];

        // Merge into nested structures so callers accessing at any level get the fields
        if (isset($responseBody['data']['data']) && is_array($responseBody['data']['data'])) {
            $responseBody['data']['data'] = array_merge($responseBody['data']['data'], $paymentMeta);
        }
        if (isset($responseBody['data']) && is_array($responseBody['data'])) {
            $responseBody['data'] = array_merge($responseBody['data'], $paymentMeta);
        }
        $responseBody = array_merge($responseBody, $paymentMeta);

        if ($deliveryInfo && !isset($responseBody['local_delivery_info'])) {
            $responseBody['local_delivery_info'] = [
                'order_id'           => $deliveryInfo->order_id,
                'order_number'       => $deliveryInfo->order?->order_number,
                'merchant_order_id'  => $deliveryInfo->merchant_order_id,
                'recipient_name'     => $deliveryInfo->recipient_name,
                'recipient_phone'    => $deliveryInfo->recipient_phone,
                'recipient_address'  => $deliveryInfo->recipient_address,
                'collectable_amount' => $deliveryInfo->collectable_amount,
                'delivery_fee'       => $deliveryInfo->delivery_fee,
                'total_fee'          => $deliveryInfo->total_fee,
                'transfer_status_id' => $deliveryInfo->transfer_status_id,
                'created_at'         => $deliveryInfo->created_at,
            ];
        }

        if (!array_key_exists('local_delivery_info', $responseBody)) {
            $responseBody['local_delivery_info'] = null;
        }

        return $responseBody;
    }

    /**
     * POST /delivery-companies/carrybee/{vendorId}/address-details
     * Body: { "query": "Baridhara Jame Masjid, baridhara, Dhaka" }
     * Returns city_id and zone_id.
     */
    public function carrybeeAddressDetails(Request $request, $vendorId)
    {
        try {
            $request->validate([
                'query' => ['required', 'string', 'max:500'],
            ]);

            $service = $this->carrybeeService($vendorId);

            if (!$service instanceof CarrybeeService) {
                return $service;
            }

            $result = $service->getAddressDetails($request->query('query') ?? $request->input('query'));

            if ($result['status'] >= 400) {
                return $this->failed('Carrybee API error', $result['body'], $result['status']);
            }

            return $this->success('Address details', $result['body']['data'] ?? $result['body']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function getAssinedDeliveryOrderList($companyId)
    {
        try {
           $orders = DeliveryAssignedInfo::where('delivery_company_id', $companyId)->get();

            return $this->success('Assingned Delivery order fetched successfully', $orders);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    // -------------------------------------------------------------------------
    // CarryBee Order Draft (CarryBeeOrderCreateForm)
    // -------------------------------------------------------------------------

    /**
     * POST /delivery-companies/order-drafts
     * Save or update a draft without submitting to Carrybee.
     */
    public function orderDraftSave(Request $request)
    {
        try {
            if (!RecordAccess::suppliesOrder($request, Order::find($request->input('order_id')))) {
                return RecordAccess::denied('You are not allowed to change this order');
            }

            $validated = $request->validate([
                'order_id'                    => ['required', 'integer', 'exists:orders,id'],
                'store_id'                    => ['nullable'],
                'merchant_order_id'           => ['nullable', 'string', 'max:255'],
                'delivery_type'               => ['nullable', 'integer'],
                'product_type'                => ['nullable', 'integer'],
                'recipient_phone'             => ['nullable', 'string', 'max:50'],
                'recipient_secendary_phone'   => ['nullable', 'string', 'max:50'],
                'recipient_name'              => ['nullable', 'string', 'max:255'],
                'recipient_address'           => ['nullable', 'string', 'max:500'],
                'city_id'                     => ['nullable', 'integer'],
                'zone_id'                     => ['nullable', 'integer'],
                'area_id'                     => ['nullable', 'integer'],
                'special_instruction'         => ['nullable', 'string'],
                'product_description'         => ['nullable', 'string'],
                'item_weight'                 => ['nullable', 'numeric', 'min:0'],
                'item_quantity'               => ['nullable', 'integer', 'min:1'],
                'collectable_amount'          => ['nullable', 'numeric', 'min:0'],
                'is_closed_box'               => ['nullable', 'boolean'],
                'is_exchange'                 => ['nullable', 'boolean'],
                'own_vendor_id'               => ['nullable', 'integer', 'exists:users,id'],
                'own_created_by'              => ['nullable', 'integer', 'exists:users,id'],
                'own_admin_status'            => ['nullable', 'string', 'max:100'],
                'own_is_vendor_ready'         => ['nullable', 'boolean'],
                'own_note'                    => ['nullable', 'string'],
            ]);

            $draft = CarryBeeOrderCreateForm::updateOrCreate(
                ['order_id' => $validated['order_id']],
                $validated
            );

            return $this->success('Order draft saved successfully', $draft->load('order', 'vendor', 'createdBy'), 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/order-drafts
     */
    public function orderDraftList(Request $request)
    {
        try {
            $query = CarryBeeOrderCreateForm::with('order', 'vendor', 'createdBy');

            if ($request->filled('own_vendor_id')) {
                $query->where('own_vendor_id', $request->own_vendor_id);
            }
            if ($request->filled('own_admin_status')) {
                $query->where('own_admin_status', $request->own_admin_status);
            }
            if ($request->filled('own_is_vendor_ready')) {
                $query->where('own_is_vendor_ready', filter_var($request->own_is_vendor_ready, FILTER_VALIDATE_BOOLEAN));
            }

            $perPage = (int) $request->get('per_page', 20);

            return $this->success('Order drafts fetched successfully', $query->latest()->paginate($perPage));
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /delivery-companies/order-drafts/{id}
     */
    public function orderDraftDetails($id)
    {
        try {
            $draft = CarryBeeOrderCreateForm::with('order', 'vendor', 'createdBy')->find($id);

            if (!$draft) {
                return $this->failed('Order draft not found', null, 404);
            }

            return $this->success('Order draft fetched successfully', $draft);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PUT /delivery-companies/order-drafts/{id}
     */
    public function orderDraftUpdate(Request $request, $id)
    {
        try {
            $draft = CarryBeeOrderCreateForm::find($id);

            if (!$draft) {
                return $this->failed('Order draft not found', null, 404);
            }

            $validated = $request->validate([
                'store_id'                    => ['sometimes', 'nullable'],
                'merchant_order_id'           => ['sometimes', 'nullable', 'string', 'max:255'],
                'delivery_type'               => ['sometimes', 'nullable', 'integer'],
                'product_type'                => ['sometimes', 'nullable', 'integer'],
                'recipient_phone'             => ['sometimes', 'nullable', 'string', 'max:50'],
                'recipient_secendary_phone'   => ['sometimes', 'nullable', 'string', 'max:50'],
                'recipient_name'              => ['sometimes', 'nullable', 'string', 'max:255'],
                'recipient_address'           => ['sometimes', 'nullable', 'string', 'max:500'],
                'city_id'                     => ['sometimes', 'nullable', 'integer'],
                'zone_id'                     => ['sometimes', 'nullable', 'integer'],
                'area_id'                     => ['sometimes', 'nullable', 'integer'],
                'special_instruction'         => ['sometimes', 'nullable', 'string'],
                'product_description'         => ['sometimes', 'nullable', 'string'],
                'item_weight'                 => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'item_quantity'               => ['sometimes', 'nullable', 'integer', 'min:1'],
                'collectable_amount'          => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'is_closed_box'               => ['sometimes', 'nullable', 'boolean'],
                'is_exchange'                 => ['sometimes', 'nullable', 'boolean'],
                'own_vendor_id'               => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
                'own_created_by'              => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
                'own_admin_status'            => ['sometimes', 'nullable', 'string', 'max:100'],
                'own_is_vendor_ready'         => ['sometimes', 'nullable', 'boolean'],
                'own_note'                    => ['sometimes', 'nullable', 'string'],
            ]);

            $draft->fill($validated)->save();

            return $this->success('Order draft updated successfully', $draft->load('order', 'vendor', 'createdBy'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * DELETE /delivery-companies/order-drafts/{id}
     */
    public function orderDraftDelete($id)
    {
        try {
            $draft = CarryBeeOrderCreateForm::find($id);

            if (!$draft) {
                return $this->failed('Order draft not found', null, 404);
            }

            $draft->delete();

            return $this->success('Order draft deleted successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
