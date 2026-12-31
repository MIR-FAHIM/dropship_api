<?php

namespace App\Service;

use App\Models\CarrybeeInvoiceLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturnPenalty;
use App\Models\OrderSettlement;
use App\Models\OrderAccountingLedger;
use App\Models\ResellerTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WithdrawRequest;
use App\Models\WalletTopup;
use App\Models\SettlementInvoice;
use App\Models\OrderStatusHistory;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderAccountingService
{
    /**
     * Process financial booking for an order.
     */
    public function processOrderBooking(Order $order, array $advanceData = []): void
    {
        $advanceAmount = isset($advanceData['amount']) ? round((float) $advanceData['amount'], 2) : 0.00;
        $advanceStatus = $advanceData['status'] ?? ($advanceAmount > 0 ? 'approved' : 'none');
        $advanceRecipient = $advanceData['recipient'] ?? ($advanceAmount > 0 ? 'platform' : 'none');
        $advancePaymentMethod = $advanceData['payment_method'] ?? null;
        $advanceTrxId = $advanceData['trx_id'] ?? null;
        $advanceSenderPhone = $advanceData['sender_phone'] ?? null;

        $totalOrderAmount = round((float) $order->total, 2);
        // In dropshipping, the courier collectable amount (remaining_cod) is the full customer collection amount ($order->total).
        // The dropshipper's reliability balance / advance charge does NOT deduct from customer COD.
        $deductFromCod = (bool) ($advanceData['deduct_from_cod'] ?? false);
        $remainingCod = isset($advanceData['remaining_cod'])
            ? round((float) $advanceData['remaining_cod'], 2)
            : ($deductFromCod ? max(0.00, round($totalOrderAmount - $advanceAmount, 2)) : $totalOrderAmount);

        // Determine if vendor has own delivery account
        $courierOwner = 'platform';
        $order->loadMissing('items.product.vendor');
        foreach ($order->items as $item) {
            $vendor = $item->product?->vendor;
            if ($vendor && $vendor->has_own_delivery_account) {
                $courierOwner = 'vendor';
                break;
            }
        }

        $order->update([
            'advance_amount' => $advanceAmount,
            'advance_status' => $advanceStatus,
            'advance_recipient' => $advanceRecipient,
            'advance_payment_method' => $advancePaymentMethod,
            'advance_trx_id' => $advanceTrxId,
            'advance_sender_phone' => $advanceSenderPhone,
            'remaining_cod' => $remainingCod,
            'courier_account_owner' => $courierOwner,
        ]);

        // Post Booking Ledger
        DB::transaction(function () use ($order, $totalOrderAmount, $advanceAmount, $remainingCod, $advanceRecipient, $advanceStatus) {
            if ($advanceAmount > 0 && $advanceStatus === 'approved') {
                // Platform holds advance taken from reseller/customer
                OrderAccountingLedger::create([
                    'order_id' => $order->id,
                    'entry_type' => 'booking',
                    'account_code' => 'cash_platform',
                    'party_type' => 'platform',
                    'party_id' => null,
                    'debit' => $advanceAmount,
                    'credit' => 0.00,
                    'currency' => 'BDT',
                    'reference_id' => $order->advance_trx_id,
                    'description' => "Customer advance received for order #{$order->id} via {$order->advance_payment_method}",
                ]);
            }

            if ($remainingCod > 0) {
                // Expected COD collection by courier
                OrderAccountingLedger::create([
                    'order_id' => $order->id,
                    'entry_type' => 'booking',
                    'account_code' => 'courier_clearing',
                    'party_type' => 'courier',
                    'party_id' => null,
                    'debit' => $remainingCod,
                    'credit' => 0.00,
                    'currency' => 'BDT',
                    'description' => "Expected COD collection by courier for order #{$order->id}",
                ]);
            }

            // Total Order Booking Value
            OrderAccountingLedger::create([
                'order_id' => $order->id,
                'entry_type' => 'booking',
                'account_code' => 'order_revenue_clearing',
                'party_type' => 'customer',
                'party_id' => $order->user_id,
                'debit' => 0.00,
                'credit' => $totalOrderAmount,
                'currency' => 'BDT',
                'description' => "Order booking value for order #{$order->id}",
            ]);
        });
    }

    /**
     * Unified, transactional processing when an order is completed/delivered.
     */
    public function processOrderDelivery(Order $order, ?array $courierFeeData = null): array
    {
        return DB::transaction(function () use ($order, $courierFeeData) {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::lockForUpdate()->find($order->id);

            // Guard against duplicate execution. A reversal (reset / return) undoes the last
            // run, so delivery may be processed again once it is newer than every run.
            $lastDeliveryRun = (int) OrderAccountingLedger::where('order_id', $lockedOrder->id)
                ->where('entry_type', 'delivery_completed')
                ->max('id');
            $lastReversal = (int) OrderAccountingLedger::where('order_id', $lockedOrder->id)
                ->where('entry_type', 'reversal')
                ->max('id');
            $alreadyProcessed = $lastDeliveryRun > 0 && $lastDeliveryRun > $lastReversal;

            if ($alreadyProcessed) {
                return [
                    'success' => true,
                    'message' => 'Order delivery accounting already processed.',
                    'settlements' => OrderSettlement::where('order_id', $lockedOrder->id)->get(),
                ];
            }

            $lockedOrder->loadMissing(['items.product.vendor', 'user']);

            // 1. Courier Fees Resolution
            $customerShippingCharge = round((float) ($lockedOrder->shipping_fee ?? 0.00), 2);
            $actualDeliveryFee = isset($courierFeeData['actual_courier_fee']) 
                ? round((float) $courierFeeData['actual_courier_fee'], 2) 
                : ($lockedOrder->actual_courier_fee ?: $customerShippingCharge);
            $actualCodFee = isset($courierFeeData['actual_cod_fee']) 
                ? round((float) $courierFeeData['actual_cod_fee'], 2) 
                : ($lockedOrder->actual_cod_fee ?: 0.00);

            $actualCourierCost = round($actualDeliveryFee + $actualCodFee, 2);
            $isConfirmedCost = isset($courierFeeData['confirmed']) ? (bool) $courierFeeData['confirmed'] : true;

            $remainingCod = round((float) ($lockedOrder->remaining_cod ?? $lockedOrder->total), 2);
            $courierNetPayout = max(0.00, round($remainingCod - $actualCourierCost, 2));

            // Courier account owner
            $courierOwner = $lockedOrder->courier_account_owner ?: 'platform';
            foreach ($lockedOrder->items as $item) {
                if ($item->product?->vendor?->has_own_delivery_account) {
                    $courierOwner = 'vendor';
                    break;
                }
            }

            $lockedOrder->update([
                'actual_courier_fee' => $actualDeliveryFee,
                'actual_cod_fee' => $actualCodFee,
                'actual_courier_cost' => $actualCourierCost,
                'courier_cost_confirmed' => $isConfirmedCost,
                'courier_net_payout' => $courierNetPayout,
                'courier_account_owner' => $courierOwner,
                'courier_payout_status' => $courierFeeData['payout_status'] ?? 'received',
            ]);

            // 2. Platform Delivery Margin (customer shipping - actual courier cost belongs to ResellerBrain)
            $platformShippingMargin = round($customerShippingCharge - $actualCourierCost, 2);

            // 3. Entitlements Calculation per vendor / reseller / platform
            $vendorEntitlements = [];
            $totalVendorEntitlement = 0.00;
            $totalAdminBasePrice = 0.00;
            $totalPlatformProductMargin = 0.00;

            foreach ($lockedOrder->items as $item) {
                $qty = (int) ($item->qty ?? $item->quantity ?? 1);
                $product = $item->product;

                $vendorPrice = round((float) ($item->unit_price ?? $product?->unit_price ?? 0), 2);
                $adminPrice = round((float) ($item->admin_price ?? $product?->admin_price ?? $vendorPrice), 2);

                $itemVendorTotal = round($vendorPrice * $qty, 2);
                $itemAdminTotal = round($adminPrice * $qty, 2);
                $itemPlatformMargin = round(($adminPrice - $vendorPrice) * $qty, 2);

                $vendorId = $product?->vendor_id ?: $lockedOrder->vendor_id;
                $vendorUserId = $product?->vendor?->user_id;

                if (!isset($vendorEntitlements[$vendorId])) {
                    $vendorEntitlements[$vendorId] = [
                        'vendor_id' => $vendorId,
                        'user_id' => $vendorUserId,
                        'gross_amount' => 0.00,
                    ];
                }
                $vendorEntitlements[$vendorId]['gross_amount'] += $itemVendorTotal;

                $totalVendorEntitlement += $itemVendorTotal;
                $totalAdminBasePrice += $itemAdminTotal;
                $totalPlatformProductMargin += $itemPlatformMargin;
            }

            $totalVendorEntitlement = round($totalVendorEntitlement, 2);
            $totalAdminBasePrice = round($totalAdminBasePrice, 2);
            $totalPlatformProductMargin = round($totalPlatformProductMargin, 2);

            // Dropshipper profit at delivery: same cash-flow formula used everywhere else
            // (customer collected - admin base price - customer shipping charge - COD fee),
            // resolved here with the ACTUAL confirmed courier fees rather than estimates.
            $totalResellerProfit = max(0.00, round($remainingCod - $totalAdminBasePrice - $customerShippingCharge - $actualCodFee, 2));

            // Keep the order row and its items' per-line figures in step with the final,
            // actual-fee-based profit that's about to be settled below.
            $lockedOrder->update(['reseller_profit' => $totalResellerProfit]);
            $this->allocateResellerProfitToItems($lockedOrder, $totalResellerProfit);

            // 4. Handle Vendor Courier Net Payout vs Platform Remittance
            // If vendor-owned courier: courier remits $courierNetPayout directly to vendor.
            // Platform remittance to vendor is ONLY the remaining shortage!
            $createdSettlements = [];

            $isSingleVendorOrder = count($vendorEntitlements) === 1;

            foreach ($vendorEntitlements as $vId => $vData) {
                $grossEntitlement = round($vData['gross_amount'], 2);
                $deductedByCourier = 0.00;
                $netPayable = $grossEntitlement;
                $direction = OrderSettlement::DIRECTION_PLATFORM_OWES_PAYEE;
                $adminNote = "Platform delivery: Gross payable {$grossEntitlement} BDT.";

                if ($courierOwner === 'vendor' && $isSingleVendorOrder) {
                    // Single vendor, vendor's own CarryBee account: the courier
                    // paid the vendor directly. If that payout covers (or
                    // exceeds) the vendor's product cost, the vendor owes the
                    // SURPLUS to the platform - not the other way around. This
                    // mirrors calculateOrderStakeBreakdown()'s supplier_owes_platform,
                    // which is the single authoritative formula for this case.
                    $deductedByCourier = min($grossEntitlement, $courierNetPayout);
                    if ($courierNetPayout >= $grossEntitlement) {
                        $direction = OrderSettlement::DIRECTION_PAYEE_OWES_PLATFORM;
                        $netPayable = round($courierNetPayout - $grossEntitlement, 2);
                        $adminNote = "Vendor-owned delivery: received {$courierNetPayout} BDT net from courier, "
                            . "product cost {$grossEntitlement} BDT. Vendor will give admin the {$netPayable} BDT surplus.";
                    } else {
                        $netPayable = round($grossEntitlement - $deductedByCourier, 2);
                        $adminNote = "Vendor-owned delivery: {$deductedByCourier} BDT paid by courier. "
                            . "Shortage payable to vendor: {$netPayable} BDT.";
                    }
                } elseif ($courierOwner === 'vendor') {
                    // Multiple vendors sharing one courier payout on the same
                    // order is not a case the consignment model (one
                    // consignment_id per order) or this direction-aware
                    // calculation currently resolves correctly - preserve the
                    // prior approximate behaviour rather than guess a split.
                    // See docs/cashflow-report-plan.md issue #1/#4.
                    $deductedByCourier = min($grossEntitlement, $courierNetPayout);
                    $netPayable = max(0.00, round($grossEntitlement - $deductedByCourier, 2));
                    $adminNote = "Vendor-owned delivery (multi-vendor order - unresolved split): "
                        . "{$deductedByCourier} BDT paid by courier. Shortage payable: {$netPayable} BDT.";
                }

                // Reused below to build the per-vendor ledger entries instead
                // of one combined line wrongly attributed to order.vendor_id.
                $vendorEntitlements[$vId]['deducted_by_courier'] = $deductedByCourier;

                $settlement = OrderSettlement::updateOrCreate(
                    [
                        'order_id' => $lockedOrder->id,
                        'settlement_type' => OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE,
                        'vendor_id' => $vId,
                    ],
                    [
                        'payable_user_id' => $vData['user_id'],
                        'user_type' => 'vendor',
                        'gross_entitlement' => $grossEntitlement,
                        'deducted_by_courier' => $deductedByCourier,
                        'advance_deduction' => 0.00,
                        'settleable_amount' => $netPayable,
                        'net_payable_amount' => $netPayable,
                        'direction' => $direction,
                        'status' => $netPayable <= 0.00 ? OrderSettlement::STATUS_SETTLED : OrderSettlement::STATUS_PENDING,
                        'settled_at' => $netPayable <= 0.00 ? now() : null,
                        'admin_note' => $adminNote,
                        'trx_id' => 'SETTLE-V-' . $lockedOrder->id . '-' . $vId . '-' . time(),
                    ]
                );
                $createdSettlements[] = $settlement;
            }

            // 5. Reseller Profit Settlement
            $resellerSettlement = OrderSettlement::updateOrCreate(
                [
                    'order_id' => $lockedOrder->id,
                    'settlement_type' => OrderSettlement::TYPE_RESELLER_PROFIT,
                ],
                [
                    'payable_user_id' => $lockedOrder->user_id,
                    'user_type' => 'dropshipper',
                    'gross_entitlement' => $totalResellerProfit,
                    'settleable_amount' => $totalResellerProfit,
                    'net_payable_amount' => $totalResellerProfit,
                    'status' => OrderSettlement::STATUS_PENDING,
                    'admin_note' => "Reseller profit for order #{$lockedOrder->id}",
                    'trx_id' => 'SETTLE-R-' . $lockedOrder->id . '-' . time(),
                ]
            );
            $createdSettlements[] = $resellerSettlement;

            // If reseller had an approved reliability balance / advance for this order,
            // release it back to their wallet balance since full COD was collected from customer.
            if ($lockedOrder->advance_status === 'approved' && (float) $lockedOrder->advance_amount > 0) {
                $this->refundOrderAdvance($lockedOrder, 'delivered');
            }

            // 6. Platform Logistic Earning (Shipping Margin)
            $createdSettlements[] = OrderSettlement::updateOrCreate(
                [
                    'order_id' => $lockedOrder->id,
                    'settlement_type' => OrderSettlement::TYPE_COMPANY_LOGISTIC_EARNING,
                ],
                [
                    'payable_user_id' => null,
                    'user_type' => 'admin',
                    'gross_entitlement' => $platformShippingMargin,
                    'settleable_amount' => $platformShippingMargin,
                    'net_payable_amount' => $platformShippingMargin,
                    'status' => OrderSettlement::STATUS_SETTLED,
                    'settled_at' => now(),
                    'admin_note' => "Platform shipping margin: ৳{$customerShippingCharge} customer charge - ৳{$actualCourierCost} courier cost = ৳{$platformShippingMargin}",
                    'trx_id' => 'SETTLE-ADM-SHIP-' . $lockedOrder->id . '-' . time(),
                ]
            );

            // 7. Platform Product Commission
            if ($totalPlatformProductMargin > 0) {
                $createdSettlements[] = OrderSettlement::updateOrCreate(
                    [
                        'order_id' => $lockedOrder->id,
                        'settlement_type' => OrderSettlement::TYPE_COMPANY_PRODUCT_COMMISSION,
                    ],
                    [
                        'payable_user_id' => null,
                        'user_type' => 'admin',
                        'gross_entitlement' => $totalPlatformProductMargin,
                        'settleable_amount' => $totalPlatformProductMargin,
                        'net_payable_amount' => $totalPlatformProductMargin,
                        'status' => OrderSettlement::STATUS_SETTLED,
                        'settled_at' => now(),
                        'admin_note' => "Platform product commission for order #{$lockedOrder->id}",
                        'trx_id' => 'SETTLE-ADM-PROD-' . $lockedOrder->id . '-' . time(),
                    ]
                );
            }

            // 7b. Partner Portal: the client's marketer earns rate% of this platform profit
            // (product markup + delivery margin). Only for orders tagged to a marketer's client.
            app(\App\Service\MarketerCommissionService::class)
                ->earnForOrder($lockedOrder, (float) $totalPlatformProductMargin, (float) $platformShippingMargin);

            // 7c. Passive Income: 10 delivered orders → verified seller.
            if ($seller = \App\Models\User::find($lockedOrder->user_id)) {
                app(\App\Service\SellerTeamService::class)->checkVerification($seller);
            }

            // 8. Balanced Ledger Entries (Debits == Credits)
            // Dr Courier Clearing (COD received)
            // Release booking revenue clearing upon delivery
            OrderAccountingLedger::create([
                'order_id' => $lockedOrder->id,
                'entry_type' => 'delivery_completed',
                'account_code' => 'order_revenue_clearing',
                'party_type' => 'customer',
                'party_id' => $lockedOrder->user_id,
                'debit' => (float) $lockedOrder->total,
                'credit' => 0.00,
                'currency' => 'BDT',
                'description' => "Release booking clearing upon delivery for order #{$lockedOrder->id}",
            ]);

            // Deduct actual courier cost from courier clearing
            if ($actualCourierCost > 0) {
                OrderAccountingLedger::create([
                    'order_id' => $lockedOrder->id,
                    'entry_type' => 'delivery_completed',
                    'account_code' => 'courier_clearing',
                    'party_type' => 'courier',
                    'party_id' => null,
                    'debit' => 0.00,
                    'credit' => $actualCourierCost,
                    'currency' => 'BDT',
                    'description' => "Deduct actual courier cost from clearing for order #{$lockedOrder->id}",
                ]);
            }

            // Vendor Payable - one entry per vendor (an order can have items
            // from more than one), not a single line wrongly combining every
            // vendor's entitlement under order.vendor_id.
            foreach ($vendorEntitlements as $vId => $vData) {
                OrderAccountingLedger::create([
                    'order_id' => $lockedOrder->id,
                    'entry_type' => 'delivery_completed',
                    'account_code' => 'vendor_payable',
                    'party_type' => 'vendor',
                    'party_id' => $vId,
                    'debit' => 0.00,
                    'credit' => round($vData['gross_amount'], 2),
                    'currency' => 'BDT',
                    'description' => "Vendor gross entitlement for order #{$lockedOrder->id}",
                ]);

                $vendorDeducted = (float) ($vData['deducted_by_courier'] ?? 0.00);
                if ($courierOwner === 'vendor' && $vendorDeducted > 0) {
                    // Deduct this vendor's share of the courier payout they
                    // received directly.
                    OrderAccountingLedger::create([
                        'order_id' => $lockedOrder->id,
                        'entry_type' => 'courier_payout',
                        'account_code' => 'vendor_payable',
                        'party_type' => 'vendor',
                        'party_id' => $vId,
                        'debit' => $vendorDeducted,
                        'credit' => 0.00,
                        'currency' => 'BDT',
                        'description' => "Direct courier payout of {$vendorDeducted} BDT received by vendor",
                    ]);
                }
            }

            if ($courierOwner === 'vendor' && $courierNetPayout > 0) {
                // Clear the courier's own account of the full net payout
                // (the per-vendor debit entries above already distributed
                // where that payout actually landed).
                OrderAccountingLedger::create([
                    'order_id' => $lockedOrder->id,
                    'entry_type' => 'courier_payout',
                    'account_code' => 'courier_clearing',
                    'party_type' => 'courier',
                    'party_id' => null,
                    'debit' => 0.00,
                    'credit' => $courierNetPayout,
                    'currency' => 'BDT',
                    'description' => "Direct courier payout of ৳{$courierNetPayout} cleared from courier",
                ]);
            } elseif ($courierOwner === 'platform' && $courierNetPayout > 0) {
                // Courier pays net payout to platform
                OrderAccountingLedger::create([
                    'order_id' => $lockedOrder->id,
                    'entry_type' => 'courier_payout',
                    'account_code' => 'cash_platform',
                    'party_type' => 'platform',
                    'party_id' => null,
                    'debit' => $courierNetPayout,
                    'credit' => 0.00,
                    'currency' => 'BDT',
                    'description' => "Net courier payout of ৳{$courierNetPayout} received by platform",
                ]);

                OrderAccountingLedger::create([
                    'order_id' => $lockedOrder->id,
                    'entry_type' => 'courier_payout',
                    'account_code' => 'courier_clearing',
                    'party_type' => 'courier',
                    'party_id' => null,
                    'debit' => 0.00,
                    'credit' => $courierNetPayout,
                    'currency' => 'BDT',
                    'description' => "Net courier payout of ৳{$courierNetPayout} cleared from courier",
                ]);
            }

            // Reseller Payable
            if ($totalResellerProfit > 0) {
                OrderAccountingLedger::create([
                    'order_id' => $lockedOrder->id,
                    'entry_type' => 'delivery_completed',
                    'account_code' => 'reseller_payable',
                    'party_type' => 'reseller',
                    'party_id' => $lockedOrder->user_id,
                    'debit' => 0.00,
                    'credit' => $totalResellerProfit,
                    'currency' => 'BDT',
                    'description' => "Reseller profit entitlement for order #{$lockedOrder->id}",
                ]);
            }

            // Platform Revenue (Product margin + Shipping margin)
            if ($totalPlatformProductMargin > 0) {
                OrderAccountingLedger::create([
                    'order_id' => $lockedOrder->id,
                    'entry_type' => 'delivery_completed',
                    'account_code' => 'platform_margin_product',
                    'party_type' => 'platform',
                    'party_id' => null,
                    'debit' => 0.00,
                    'credit' => $totalPlatformProductMargin,
                    'currency' => 'BDT',
                    'description' => "Platform product margin for order #{$lockedOrder->id}",
                ]);
            }

            OrderAccountingLedger::create([
                'order_id' => $lockedOrder->id,
                'entry_type' => 'delivery_completed',
                'account_code' => 'platform_margin_shipping',
                'party_type' => 'platform',
                'party_id' => null,
                'debit' => 0.00,
                'credit' => $platformShippingMargin,
                'currency' => 'BDT',
                'description' => "Platform shipping margin for order #{$lockedOrder->id}",
            ]);

            // 9. Update Company Transaction (authoritative platform earnings)
            $totalPlatformEarnings = round($totalPlatformProductMargin + $platformShippingMargin, 2);
            if ($totalPlatformEarnings > 0) {
                Transaction::updateOrCreate(
                    [
                        'order_id' => $lockedOrder->id,
                        'type' => 'platform_order_margin',
                    ],
                    [
                        'amount' => $totalPlatformEarnings,
                        'trx_id' => 'PL-MRG-' . $lockedOrder->id . '-' . time(),
                        'trx_type' => 'credit',
                        'source' => 'order_margin',
                        'status' => 'completed',
                        'note' => "Platform margin (Product: ৳{$totalPlatformProductMargin}, Shipping: ৳{$platformShippingMargin}) for order #{$lockedOrder->id}",
                    ]
                );
            }

            return [
                'success' => true,
                'message' => 'Order delivery accounting processed successfully.',
                'settlements' => $createdSettlements,
                'platform_shipping_margin' => $platformShippingMargin,
                'total_vendor_entitlement' => $totalVendorEntitlement,
                'courier_net_payout' => $courierNetPayout,
            ];
        });
    }

    /**
     * Reverse delivery accounting if an order moves back from delivered.
     */
    public function processOrderReversal(Order $order, string $reason = 'Status reversal'): void
    {
        DB::transaction(function () use ($order, $reason) {
            // Only the latest delivery run that has not been reversed yet (a reset and a
            // second "paid" create a new run; reversing the old rows twice would double it).
            $lastReversal = (int) OrderAccountingLedger::where('order_id', $order->id)
                ->where('entry_type', 'reversal')
                ->max('id');
            $deliveryLedgers = OrderAccountingLedger::where('order_id', $order->id)
                ->where('entry_type', 'delivery_completed')
                ->where('id', '>', $lastReversal)
                ->get();

            if ($deliveryLedgers->isEmpty()) {
                return;
            }

            foreach ($deliveryLedgers as $ledger) {
                OrderAccountingLedger::create([
                    'order_id' => $order->id,
                    'entry_type' => 'reversal',
                    'account_code' => $ledger->account_code,
                    'party_type' => $ledger->party_type,
                    'party_id' => $ledger->party_id,
                    'debit' => $ledger->credit, // Flip debit and credit
                    'credit' => $ledger->debit,
                    'currency' => $ledger->currency,
                    'description' => "Reversal: {$reason} (Original ledger #{$ledger->id})",
                ]);
            }

            // Mark settlements as cancelled. Appending to admin_note per-row in
            // PHP (rather than a raw SQL CONCAT) keeps this portable across
            // database drivers (MySQL in production, sqlite in tests).
            foreach (OrderSettlement::where('order_id', $order->id)->get() as $settlement) {
                $settlement->update([
                    'status' => OrderSettlement::STATUS_CANCELLED,
                    'admin_note' => trim(($settlement->admin_note ?? '') . " [Reversed: {$reason}]"),
                ]);
            }

            // Partner Portal: undo the marketer's commission (or claw it back if already on a payout).
            app(\App\Service\MarketerCommissionService::class)->reverseForOrder($order, $reason);

            // Revert company transaction
            Transaction::where('order_id', $order->id)->where('type', 'platform_order_margin')->update([
                'status' => 'reversed',
            ]);

            // Reset order payment and courier payout status on reversal
            Order::where('id', $order->id)->update([
                'payment_status' => 'unpaid',
                'courier_payout_status' => 'pending',
            ]);
        });
    }

    /**
     * When an order is cancelled or returned after its profit was already paid to
     * the dropshipper, take that profit back out of their wallet (once). The balance
     * may go negative; it is recovered from later payouts and blocks withdrawals.
     * Returns the amount taken back (0 when nothing had been paid).
     */
    public function clawbackResellerProfit(Order $order, string $reason): float
    {
        return DB::transaction(function () use ($order, $reason) {
            $paid = ResellerTransaction::where('order_id', $order->id)
                ->where('type', 'order_settlement')
                ->where('trx_type', 'credit')
                ->where('status', 'completed')
                ->first();
            if (!$paid || (float) $paid->amount <= 0) {
                return 0.0;
            }
            if (ResellerTransaction::where('order_id', $order->id)->where('type', 'profit_clawback')->exists()) {
                return 0.0;
            }

            ResellerTransaction::create([
                'reseller_id' => $paid->reseller_id,
                'order_id' => $order->id,
                'amount' => $paid->amount,
                'trx_id' => 'CLAWBACK-' . $order->id . '-' . time(),
                'trx_type' => 'debit',
                'type' => 'profit_clawback',
                'source' => 'wallet',
                'ref_id' => $paid->id,
                'status' => 'completed',
                'note' => "Profit of order #{$order->order_number} taken back: {$reason}",
            ]);

            return round((float) $paid->amount, 2);
        });
    }

    /**
     * Calculate comprehensive, real-time balances for a reseller.
     */
    public function calculateUserBalances(int $userId): array
    {
        $credit = (float) ResellerTransaction::where('reseller_id', $userId)
            ->where('status', 'completed')
            ->where('trx_type', 'credit')
            ->sum('amount');

        $debit = (float) ResellerTransaction::where('reseller_id', $userId)
            ->where('status', 'completed')
            ->where('trx_type', 'debit')
            ->sum('amount');

        // Money held by withdraw requests that are not paid out yet. "approved" counts
        // too: it is promised but not transferred, so it must not be requested again.
        $pendingReserved = (float) WithdrawRequest::where('user_id', $userId)
            ->whereIn('status', ['pending', 'approved'])
            ->sum('amount');

        // Locked for running ad jobs (Hire Experts): still in the wallet, but promised.
        $hireLocked = $this->hireLocked($userId);

        $netBalance = $credit - $debit;
        $availableBalance = max(0.00, round($netBalance - $pendingReserved - $hireLocked, 2));

        return [
            'total_credit' => round($credit, 2),
            'total_debit' => round($debit, 2),
            'net_balance' => round($netBalance, 2),
            'pending_reserved' => round($pendingReserved, 2),
            'hire_locked' => $hireLocked,
            'available_balance' => $availableBalance,
        ];
    }

    private function hireLocked(int $userId): float
    {
        $row = \App\Models\FreelanceHire::lockedMoney()->where('dropshipper_id', $userId)->get();

        return round((float) $row->sum(fn ($h) => $h->lockedTotal()), 2);
    }

    /**
     * Reserve balance for a new withdraw request.
     */
    public function reserveWithdrawal(int $userId, float $amount, ?string $type = null, ?int $bankId = null, ?string $note = null): WithdrawRequest
    {
        return DB::transaction(function () use ($userId, $amount, $type, $bankId, $note) {
            User::lockForUpdate()->findOrFail($userId);

            $balances = $this->calculateUserBalances($userId);

            if ($amount > $balances['available_balance']) {
                throw ValidationException::withMessages([
                    'amount' => ["Insufficient available balance. You have ৳{$balances['available_balance']} available (৳{$balances['pending_reserved']} is currently pending in other requests, ৳{$balances['hire_locked']} is locked for ad jobs)."],
                ]);
            }

            $paymentMethod = 'bank';
            if ($bankId) {
                // Only the user's own, active payout account.
                $bank = \App\Models\UserBankAccount::where('id', $bankId)->where('user_id', $userId)->where('is_active', true)->first();
                if (!$bank) {
                    throw ValidationException::withMessages(['bank_id' => ['Choose one of your own active payment accounts.']]);
                }
                $paymentMethod = (string) ($bank->payment_method_id ?: 'bank');
            }

            return WithdrawRequest::create([
                'user_id' => $userId,
                'amount' => $amount,
                'reserved_amount' => $amount,
                'status' => 'pending',
                'payment_method' => $paymentMethod,
                'bank_id' => $bankId,
                'note' => $note,
                'type' => $type,
            ]);
        });
    }

    /**
     * Complete a withdrawal transfer with bank transaction reference.
     */
    public function transferWithdrawal(WithdrawRequest $withdraw, string $bankReference): WithdrawRequest
    {
        return DB::transaction(function () use ($withdraw, $bankReference) {
            $withdraw = WithdrawRequest::lockForUpdate()->findOrFail($withdraw->id);

            if ($withdraw->status === 'transferred') {
                return $withdraw;
            }
            if (!in_array($withdraw->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages([
                    'status' => ["This withdraw request is {$withdraw->status} and cannot be transferred. Ask the dropshipper to submit a new request."],
                ]);
            }

            // The balance may have dropped since the request was made (advance paid
            // from wallet, clawback, another payout). Never send more than is there.
            User::lockForUpdate()->findOrFail($withdraw->user_id);
            $balances = $this->calculateUserBalances((int) $withdraw->user_id);
            $free = round($balances['net_balance'] - $balances['hire_locked'], 2);
            if ((float) $withdraw->amount > $free + 0.001) {
                throw ValidationException::withMessages([
                    'amount' => ["The dropshipper's balance is now ৳{$free}, less than this ৳{$withdraw->amount} request. Reject it and ask for a new request."],
                ]);
            }

            $withdraw->update([
                'status' => 'transferred',
                'bank_reference' => $bankReference,
                'transferred_at' => now(),
            ]);

            $trxId = 'WD-' . $withdraw->id . '-' . time();

            // Record completed debit in ResellerTransaction
            ResellerTransaction::updateOrCreate(
                [
                    'reseller_id' => $withdraw->user_id,
                    'ref_id' => $withdraw->id,
                    'type' => 'withdraw',
                ],
                [
                    'amount' => $withdraw->amount,
                    'trx_id' => $trxId,
                    'trx_type' => 'debit',
                    'note' => "Withdraw transferred via bank/MFS (Ref: {$bankReference})",
                    'status' => 'completed',
                    'source' => 'withdraw',
                ]
            );

            // Record Company Transaction debit
            Transaction::updateOrCreate(
                [
                    'ref_id' => $withdraw->id,
                    'type' => 'reseller_withdraw',
                ],
                [
                    'amount' => $withdraw->amount,
                    'trx_id' => $trxId,
                    'trx_type' => 'debit',
                    'source' => 'withdraw',
                    'status' => 'completed',
                    'note' => "Payout for withdraw #{$withdraw->id} (Ref: {$bankReference})",
                ]
            );

            return $withdraw;
        });
    }

    /**
     * Admin records a payout of wallet balance made by hand (bKash, bank, cash),
     * so the balance drops and the same money can't be withdrawn again.
     */
    public function adminWalletPayout(int $userId, float $amount, string $method, ?string $reference, ?string $note, ?int $adminId): WithdrawRequest
    {
        return DB::transaction(function () use ($userId, $amount, $method, $reference, $note, $adminId) {
            User::lockForUpdate()->findOrFail($userId);
            $amount = round($amount, 2);
            $balances = $this->calculateUserBalances($userId);
            if ($amount > $balances['available_balance'] + 0.001) {
                throw ValidationException::withMessages([
                    'amount' => ["Only ৳{$balances['available_balance']} is available in this wallet (৳{$balances['pending_reserved']} is held by open withdraw requests, ৳{$balances['hire_locked']} is locked for ad jobs)."],
                ]);
            }

            $reference = trim((string) $reference) ?: ('ADMIN-PAYOUT-' . $userId . '-' . time());
            $withdraw = WithdrawRequest::create([
                'user_id' => $userId,
                'amount' => $amount,
                'reserved_amount' => 0.00,
                'status' => 'transferred',
                'payment_method' => $method,
                'bank_reference' => $reference,
                'transferred_at' => now(),
                'note' => trim("Wallet payout recorded by admin #{$adminId}. " . ($note ?? '')),
                'type' => 'admin_wallet_payout',
            ]);

            ResellerTransaction::create([
                'reseller_id' => $userId,
                'amount' => $amount,
                'trx_id' => 'WD-' . $withdraw->id . '-' . time(),
                'trx_type' => 'debit',
                'type' => 'withdraw',
                'source' => $method,
                'ref_id' => $withdraw->id,
                'status' => 'completed',
                'note' => "Wallet payout by admin via {$method} (Ref: {$reference})",
            ]);

            Transaction::create([
                'ref_id' => $withdraw->id,
                'type' => 'reseller_withdraw',
                'amount' => $amount,
                'trx_id' => $reference,
                'trx_type' => 'debit',
                'source' => $method,
                'status' => 'completed',
                'note' => "Wallet payout to dropshipper #{$userId} via {$method} (Ref: {$reference})",
            ]);

            return $withdraw;
        });
    }

    /**
     * Reject a withdrawal request, releasing reserved funds.
     */
    public function rejectWithdrawal(WithdrawRequest $withdraw, ?string $reason = null): WithdrawRequest
    {
        return DB::transaction(function () use ($withdraw, $reason) {
            $withdraw = WithdrawRequest::lockForUpdate()->findOrFail($withdraw->id);
            if ($withdraw->status === 'transferred') {
                throw ValidationException::withMessages([
                    'status' => ['This withdraw was already transferred and cannot be rejected.'],
                ]);
            }

            $withdraw->update([
                'status' => 'rejected',
                'reserved_amount' => 0.00,
                'note' => $reason ? ($withdraw->note . " [Rejected: {$reason}]") : $withdraw->note,
            ]);

            return $withdraw;
        });
    }

    /**
     * Check if a dropshipper requires advance payment (< 5 completed orders).
     */
    public function checkAdvanceEligibility(int $userId): array
    {
        $completedCount = Order::where('user_id', $userId)
            ->where(function ($q) {
                $q->where('status', 9) // delivered/completed
                  ->orWhereHas('orderStatus', function ($sub) {
                      $sub->whereIn('type', ['delivered', 'completed']);
                  });
            })
            ->count();

        // The admin can switch the deposit off for a dropshipper (Dropshipper details → advance exempt).
        $exempt = (bool) User::where('id', $userId)->value('advance_exempt');
        $requiresAdvance = !$exempt && ($completedCount < 5);
        $defaultAdvanceAmount = 130.00;

        return [
            'advance_exempt' => $exempt,
            'requires_advance' => $requiresAdvance,
            'completed_orders_count' => $completedCount,
            'min_orders_threshold' => 5,
            'default_advance_amount' => $defaultAdvanceAmount,
        ];
    }

    /**
     * Pay advance directly from dropshipper wallet balance.
     */
    public function payAdvanceFromWallet(Order $order, float $amount): bool
    {
        return DB::transaction(function () use ($order, $amount) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->advance_status === 'approved') {
                throw ValidationException::withMessages(['advance_status' => 'Advance payment is already approved.']);
            }
            User::lockForUpdate()->findOrFail($order->user_id);
            $balances = $this->calculateUserBalances($order->user_id);

            if ($amount > $balances['available_balance']) {
                throw ValidationException::withMessages([
                    'amount' => ["Insufficient available balance. You have ৳{$balances['available_balance']} available."],
                ]);
            }

            $totalOrderAmount = round((float) $order->total, 2);
            // Reliability balance paid by reseller does not deduct from customer collection amount (COD)
            $remainingCod = $totalOrderAmount;

            $trxId = 'WLT-ADV-' . $order->id . '-' . Str::uuid();

            $order->update([
                'advance_amount' => $amount,
                'advance_status' => 'approved',
                'advance_recipient' => 'platform',
                'advance_payment_method' => 'wallet',
                'advance_trx_id' => $trxId,
                'advance_sender_phone' => null,
                'advance_verified_at' => now(),
                'advance_verified_by' => null,
                'advance_admin_note' => null,
                'remaining_cod' => $remainingCod,
            ]);

            $advanceTransactions = ResellerTransaction::where('order_id', $order->id)->where('type', 'order_advance');
            (clone $advanceTransactions)->where('trx_type', 'credit')->where('status', 'pending')->update([
                'status' => 'rejected',
                'note' => 'Superseded by a wallet payment.',
            ]);

            // The wallet table has one row per order, type and direction.
            ResellerTransaction::updateOrCreate([
                'order_id' => $order->id,
                'type' => 'order_advance',
                'trx_type' => 'debit',
            ], [
                'reseller_id' => $order->user_id,
                'amount' => $amount,
                'source' => 'wallet',
                'trx_id' => $trxId,
                'status' => 'completed',
                'note' => "Advance delivery fee for order #{$order->order_number} paid from wallet",
            ]);

            // Post to platform ledger
            OrderAccountingLedger::create([
                'order_id' => $order->id,
                'entry_type' => 'booking',
                'account_code' => 'cash_platform',
                'party_type' => 'platform',
                'party_id' => null,
                'debit' => $amount,
                'credit' => 0.00,
                'currency' => 'BDT',
                'reference_id' => $trxId,
                'description' => "Advance received from reseller wallet for order #{$order->id}",
            ]);

            return true;
        });
    }

    /**
     * How much of an order's reliability deposit the wallet covers and how much the
     * dropshipper still has to recharge. The deposit is always held from the wallet,
     * so money already in the wallet counts and only the missing part is paid.
     */
    public function advanceShortfall(Order $order, ?float $requiredAmount = null): array
    {
        $required = round((float) ($requiredAmount ?: $order->advance_amount ?: 0), 2);
        $available = round($this->calculateUserBalances((int) $order->user_id)['available_balance'], 2);
        $pendingRecharge = WalletTopup::where('order_id', $order->id)->where('status', 'pending')->latest('id')->first();

        return [
            'required' => $required,
            'available_wallet_balance' => $available,
            'covered_by_wallet' => round(min($available, $required), 2),
            'recharge_needed' => round(max(0.0, $required - $available), 2),
            'pending_recharge' => $pendingRecharge ? [
                'id' => $pendingRecharge->id,
                'amount' => (float) $pendingRecharge->amount,
                'payment_method' => $pendingRecharge->payment_method,
                'trx_id' => $pendingRecharge->trx_id,
                'created_at' => $pendingRecharge->created_at?->toIso8601String(),
            ] : null,
        ];
    }

    /**
     * Dropshipper pays an order's reliability deposit by bKash/Nagad. It is a wallet
     * recharge of only the missing amount (deposit − available wallet balance), linked to
     * the order. When the admin approves the recharge the full deposit is taken from the
     * wallet (see approveWalletTopup). If the wallet already covers it, it is taken now.
     *
     * @return array{mode: string, topup: ?WalletTopup, shortfall: array}
     */
    public function submitAdvanceRecharge(Order $order, string $method, string $trxId, ?string $senderPhone = null, ?float $requiredAmount = null): array
    {
        return DB::transaction(function () use ($order, $method, $trxId, $senderPhone, $requiredAmount) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->advance_status === 'approved') {
                throw ValidationException::withMessages(['advance_status' => 'The reliability balance for this order is already confirmed.']);
            }
            User::lockForUpdate()->findOrFail($order->user_id);

            $required = round((float) ($requiredAmount ?: $order->advance_amount ?: 0), 2);
            if ($required <= 0) {
                throw ValidationException::withMessages(['amount' => 'This order needs no reliability balance.']);
            }
            if ((float) $order->advance_amount <= 0) {
                $order->update(['advance_amount' => $required]);
            }

            $shortfall = $this->advanceShortfall($order, $required);
            if ($shortfall['recharge_needed'] <= 0) {
                $this->payAdvanceFromWallet($order, $required);

                return ['mode' => 'wallet', 'topup' => null, 'shortfall' => $shortfall];
            }

            if ($shortfall['pending_recharge'] && $shortfall['pending_recharge']['trx_id'] === $trxId) {
                // The same recharge sent again (e.g. a double click): nothing new to record.
                return ['mode' => 'recharge', 'topup' => WalletTopup::find($shortfall['pending_recharge']['id']), 'shortfall' => $shortfall];
            }
            if ($shortfall['pending_recharge']) {
                throw ValidationException::withMessages([
                    'trx_id' => "A recharge of ৳{$shortfall['pending_recharge']['amount']} for this order (Trx {$shortfall['pending_recharge']['trx_id']}) is already waiting for admin verification.",
                ]);
            }
            if (WalletTopup::where('trx_id', $trxId)->where('status', '!=', 'rejected')->exists() || ($usedBy = $this->paymentTrxAlreadyUsed($trxId, (int) $order->id))) {
                throw ValidationException::withMessages(['trx_id' => 'This transaction ID was already used' . (isset($usedBy) && $usedBy ? " for {$usedBy}." : '.')]);
            }

            $topup = WalletTopup::create([
                'user_id' => $order->user_id,
                'order_id' => $order->id,
                'amount' => $shortfall['recharge_needed'],
                'payment_method' => $method,
                'sender_phone' => $senderPhone,
                'trx_id' => $trxId,
                'status' => 'pending',
            ]);

            return ['mode' => 'recharge', 'topup' => $topup, 'shortfall' => $shortfall];
        });
    }

    /**
     * Admin takes an order's reliability deposit from the dropshipper's wallet balance
     * (same hold as the dropshipper's own "pay from wallet"), recording who did it.
     */
    public function adminTakeAdvanceFromWallet(Order $order, int $adminId, ?float $amount = null, ?string $note = null): Order
    {
        return DB::transaction(function () use ($order, $adminId, $amount, $note) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->advance_status === 'approved') {
                throw ValidationException::withMessages(['advance_status' => 'The reliability balance for this order is already confirmed.']);
            }
            if ($reason = $this->advanceDecisionBlockReason($order)) {
                throw ValidationException::withMessages(['advance_status' => $reason]);
            }

            $required = round((float) ($amount ?: $order->advance_amount ?: 0), 2);
            if ($required <= 0) {
                throw ValidationException::withMessages(['amount' => 'Set the deposit amount first: this order has no reliability balance amount.']);
            }

            User::lockForUpdate()->findOrFail($order->user_id);
            $available = round($this->calculateUserBalances((int) $order->user_id)['available_balance'], 2);
            if ($required > $available + 0.001) {
                throw ValidationException::withMessages([
                    'amount' => ["The dropshipper's wallet has only ৳{$available} available; the deposit is ৳{$required}. They need to recharge ৳" . round($required - $available, 2) . ' first.'],
                ]);
            }

            $this->payAdvanceFromWallet($order, $required);

            $order->refresh()->forceFill([
                'advance_verified_by' => $adminId,
                'advance_admin_note' => trim('Taken from the dropshipper\'s wallet by admin #' . $adminId . '. ' . ($note ?? '')),
            ])->save();

            ResellerTransaction::where('order_id', $order->id)->where('type', 'order_advance')->where('trx_type', 'debit')
                ->update(['note' => "Reliability balance for order #{$order->order_number} taken from wallet by admin #{$adminId}"]);

            return $order->refresh();
        });
    }

    /**
     * After an order-linked recharge is approved: take the order's deposit from the wallet.
     * Skipped (the order keeps waiting) when the deposit was settled another way meanwhile
     * or the wallet no longer has enough.
     */
    private function holdAdvanceAfterRecharge(WalletTopup $topup): void
    {
        if (!$topup->order_id) {
            return;
        }
        $order = Order::find($topup->order_id);
        if (!$order || $order->advance_status !== 'pending' || (float) $order->advance_amount <= 0
            || (filled($order->advance_trx_id) && $order->advance_payment_method !== 'wallet')) {
            return;
        }

        try {
            $this->payAdvanceFromWallet($order, round((float) $order->advance_amount, 2));
        } catch (ValidationException $e) {
            Log::info('Order-linked recharge approved but the deposit could not be taken from the wallet.', [
                'order_id' => $order->id,
                'topup_id' => $topup->id,
                'errors' => $e->errors(),
            ]);
        }
    }

    /**
     * Submit advance via MFS (bKash/Nagad) pending Admin verification.
     */
    public function submitMfsAdvance(Order $order, float $amount, string $method, string $trxId, ?string $senderPhone = null): Order
    {
        return DB::transaction(function () use ($order, $amount, $method, $trxId, $senderPhone) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->advance_status === 'approved') {
                throw ValidationException::withMessages(['advance_status' => 'Advance payment is already approved.']);
            }
            $totalOrderAmount = round((float) $order->total, 2);
            // Reliability balance submitted by reseller does not deduct from customer collection amount (COD)
            $remainingCod = $totalOrderAmount;

            $order->update([
                'advance_amount' => $amount,
                'advance_status' => 'pending',
                'advance_recipient' => 'platform',
                'advance_payment_method' => $method,
                'advance_trx_id' => $trxId,
                'advance_sender_phone' => $senderPhone,
                'advance_verified_at' => null,
                'advance_verified_by' => null,
                'advance_admin_note' => null,
                'remaining_cod' => $remainingCod,
            ]);

            ResellerTransaction::updateOrCreate(
                [
                    'order_id' => $order->id,
                    'type' => 'order_advance',
                    'trx_type' => 'credit',
                ],
                [
                    'reseller_id' => $order->user_id,
                    'amount' => $amount,
                    'source' => $method,
                    'trx_id' => $trxId,
                    'status' => 'pending',
                    'note' => "Advance payment via {$method} for order #{$order->order_number} (Awaiting Admin Verification)",
                ]
            );

            return $order;
        });
    }

    /**
     * Admin Quick-Approve order advance payment.
     */
    public function approveOrderAdvance(
        Order $order,
        int $adminId,
        ?string $note = null,
        bool $reapprove = false,
        array $paymentDetails = []
    ): Order {
        return DB::transaction(function () use ($order, $adminId, $note, $reapprove, $paymentDetails) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $advanceAmount = round((float) $order->advance_amount, 2);
            $statuses = $reapprove ? ['rejected'] : ['pending', 'submitted'];
            if (!in_array($order->advance_status, $statuses, true) || $advanceAmount <= 0) {
                throw ValidationException::withMessages(['advance_status' => 'The advance is no longer eligible for this approval. Reload the order and try again.']);
            }
            if ($order->advance_payment_method === 'wallet') {
                throw ValidationException::withMessages(['advance_status' => 'Wallet advances must be paid again by the reseller.']);
            }
            if ($reason = $this->advanceDecisionBlockReason($order)) {
                throw ValidationException::withMessages(['advance_status' => $reason]);
            }

            // An admin approval must point to a verifiable payment. A sender phone
            // alone is not enough to establish that the reliability advance was paid.
            $submittedTrxId = trim((string) ($paymentDetails['advance_trx_id'] ?? ''));
            $existingTrxId = trim((string) ($order->advance_trx_id ?? ''));
            $verifiedTrxId = $submittedTrxId !== '' ? $submittedTrxId : $existingTrxId;
            if ($verifiedTrxId === '') {
                throw ValidationException::withMessages([
                    'advance_trx_id' => 'A transaction ID is required to approve this advance.',
                ]);
            }

            if ($usedBy = $this->paymentTrxAlreadyUsed($verifiedTrxId, (int) $order->id)) {
                throw ValidationException::withMessages([
                    'advance_trx_id' => "This transaction ID was already used for {$usedBy}.",
                ]);
            }

            // Blank optional form fields must not erase a transaction reference
            // that was already submitted with the advance.
            $paymentDetails['advance_trx_id'] = $verifiedTrxId;
            $senderPhone = trim((string) ($paymentDetails['advance_sender_phone'] ?? ''));
            if ($senderPhone !== '') {
                $paymentDetails['advance_sender_phone'] = $senderPhone;
            } else {
                unset($paymentDetails['advance_sender_phone']);
            }

            $advanceTransactions = ResellerTransaction::where('order_id', $order->id)->where('type', 'order_advance');
            $transactionStatus = $order->advance_status === 'rejected' ? 'rejected' : 'pending';
            $transaction = (clone $advanceTransactions)
                ->where('reseller_id', $order->user_id)
                ->where('trx_id', $order->advance_trx_id)
                ->where('trx_type', 'credit')
                ->where('amount', $advanceAmount)
                ->where('status', $transactionStatus)
                ->latest('id')
                ->first();
            if ((clone $advanceTransactions)->where('status', 'completed')->exists()
                || (!$transaction && (clone $advanceTransactions)->where('status', $transactionStatus)->exists())) {
                throw ValidationException::withMessages(['advance_status' => 'The advance and wallet records do not match. Reconcile them before approving.']);
            }
            $totalOrderAmount = round((float) $order->total, 2);
            // Reliability balance verified does not deduct from customer collection amount (COD)
            $remainingCod = $totalOrderAmount;

            $order->fill($paymentDetails)->update([
                'advance_status' => 'approved',
                'advance_verified_at' => now(),
                'advance_verified_by' => $adminId,
                'advance_admin_note' => $note,
                'remaining_cod' => $remainingCod,
            ]);

            // Update ResellerTransaction to completed
            $transaction?->update([
                'trx_id' => $order->advance_trx_id,
                'status' => 'completed',
                'note' => "Advance payment via {$order->advance_payment_method} verified by Admin for order #{$order->order_number}",
            ]);

            // Post to platform ledger
            if ($advanceAmount > 0) {
                OrderAccountingLedger::create([
                    'order_id' => $order->id,
                    'entry_type' => 'booking',
                    'account_code' => 'cash_platform',
                    'party_type' => 'platform',
                    'party_id' => null,
                    'debit' => $advanceAmount,
                    'credit' => 0.00,
                    'currency' => 'BDT',
                    'reference_id' => $order->advance_trx_id,
                    'description' => "Customer advance verified via {$order->advance_payment_method} for order #{$order->id}",
                ]);
            }

            return $order;
        });
    }

    /**
     * Admin Reject order advance payment.
     */
    public function rejectOrderAdvance(Order $order, int $adminId, string $reason, bool $reverseApproval = false): Order
    {
        return DB::transaction(function () use ($order, $adminId, $reason, $reverseApproval) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $statuses = $reverseApproval ? ['approved'] : ['pending', 'submitted'];
            if (!in_array($order->advance_status, $statuses, true)) {
                throw ValidationException::withMessages(['advance_status' => 'Advance status has changed. Reload the order and try again.']);
            }

            $advanceTransactions = ResellerTransaction::where('order_id', $order->id)
                ->where('type', 'order_advance')
                ->where('status', $reverseApproval ? 'completed' : 'pending');
            $transactions = (clone $advanceTransactions)
                ->where('reseller_id', $order->user_id)
                ->where('trx_id', $order->advance_trx_id);

            if ($reverseApproval) {
                if ($blockReason = $this->advanceDecisionBlockReason($order)) {
                    throw ValidationException::withMessages(['advance_status' => $blockReason]);
                }

                $amount = round((float) $order->advance_amount, 2);
                $walletEntries = $transactions->lockForUpdate()->get();
                $walletPayment = $order->advance_payment_method === 'wallet';
                $expectedDirection = $walletPayment ? 'debit' : 'credit';
                if ($amount <= 0 || $walletEntries->count() > 1
                    || $walletEntries->count() !== $advanceTransactions->count()
                    || ($walletPayment && $walletEntries->isEmpty())
                    || $walletEntries->contains(fn ($entry) => round($entry->amount, 2) !== $amount || $entry->trx_type !== $expectedDirection)) {
                    throw ValidationException::withMessages(['advance_status' => 'The advance and wallet records do not match. Reconcile them before reversing approval.']);
                }

                $ledger = $order->accountingLedgers()
                    ->where('account_code', 'cash_platform')
                    ->where('reference_id', $order->advance_trx_id)
                    ->whereIn('entry_type', ['booking', 'advance_reversal']);
                $netAdvance = round((float) (clone $ledger)->sum('debit') - (float) (clone $ledger)->sum('credit'), 2);
                if ($netAdvance !== $amount) {
                    throw ValidationException::withMessages(['advance_status' => 'The advance and accounting ledger do not match. Reconcile them before reversing approval.']);
                }

                if (!$walletPayment && $walletEntries->isNotEmpty()) {
                    User::lockForUpdate()->findOrFail($order->user_id);
                    if ($this->calculateUserBalances($order->user_id)['available_balance'] < $amount) {
                        throw ValidationException::withMessages(['advance_status' => 'The reseller has insufficient available balance to reverse this credit.']);
                    }
                }

                $order->accountingLedgers()->create([
                    'entry_type' => 'advance_reversal',
                    'account_code' => 'cash_platform',
                    'party_type' => 'platform',
                    'debit' => 0,
                    'credit' => $amount,
                    'currency' => 'BDT',
                    'reference_id' => $order->advance_trx_id,
                    'description' => "Advance approval reversed by admin #{$adminId}: {$reason}",
                ]);
            }

            $order->update([
                'advance_status' => 'rejected',
                'advance_verified_at' => now(),
                'advance_verified_by' => $adminId,
                'advance_admin_note' => $reason,
                'remaining_cod' => $order->total,
            ]);

            $transactions->update([
                'status' => 'rejected',
                'note' => $reverseApproval ? "Advance approval reversed: {$reason}" : "Advance payment rejected: {$reason}",
            ]);

            return $order;
        });
    }

    public function advanceDecisionBlockReason(Order $order): ?string
    {
        if (ResellerTransaction::where('order_id', $order->id)->where('type', 'advance_refund')->exists()) {
            return 'The advance has already been refunded or released.';
        }

        if ($order->hasConsignment()
            || in_array((int) $order->status, [7, 8, 9, 10, 11], true)
            || in_array($order->orderStatus?->type, ['delivered', 'completed', 'cancelled', 'returned'], true)
            || $order->settlements()->exists()
            || $order->accountingLedgers()->where('entry_type', 'delivery_completed')->exists()) {
            return 'The advance is locked because the order has reached delivery or settlement.';
        }

        return null;
    }

    /**
     * One bKash/Nagad/bank transaction can back only one deposit. Returns where a
     * transaction id is already used (another order's advance or a wallet top-up),
     * or null when it is free.
     */
    public function paymentTrxAlreadyUsed(?string $trxId, ?int $exceptOrderId = null, ?int $exceptTopupId = null): ?string
    {
        $trxId = trim((string) $trxId);
        if ($trxId === '') {
            return null;
        }

        $order = Order::where('advance_trx_id', $trxId)
            ->when($exceptOrderId, fn ($q) => $q->where('id', '!=', $exceptOrderId))
            ->where('advance_payment_method', '!=', 'wallet')
            ->whereNotIn('advance_status', ['rejected', 'none'])
            ->first(['id', 'order_number']);
        if ($order) {
            return "the advance of order {$order->order_number}";
        }

        $topup = WalletTopup::where('trx_id', $trxId)
            ->when($exceptTopupId, fn ($q) => $q->where('id', '!=', $exceptTopupId))
            ->where('status', '!=', 'rejected')
            ->first(['id']);
        if ($topup) {
            return "wallet top-up #{$topup->id}";
        }

        return null;
    }

    /**
     * Refund/Release order advance to dropshipper wallet if cancelled or delivered.
     */
    public function refundOrderAdvance(Order $order, string $reason = 'cancelled'): void
    {
        DB::transaction(function () use ($order, $reason) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->advance_status !== 'approved' || (float) $order->advance_amount <= 0) {
                return;
            }

            $alreadyRefunded = ResellerTransaction::where('order_id', $order->id)
                ->where('type', 'advance_refund')
                ->exists();

            if ($alreadyRefunded) {
                return;
            }

            $isWalletPayment = $order->advance_payment_method === 'wallet';
            $advanceTrxId = trim((string) $order->advance_trx_id);
            $hasRecordedWalletDebit = $isWalletPayment && ResellerTransaction::where('order_id', $order->id)
                ->where('reseller_id', $order->user_id)
                ->where('type', 'order_advance')
                ->where('trx_type', 'debit')
                ->where('status', 'completed')
                ->where('amount', round((float) $order->advance_amount, 2))
                ->exists();

            $adminApprovedWithoutTrxId = !$isWalletPayment
                && $advanceTrxId === ''
                && $order->advance_verified_by !== null;

            if ($adminApprovedWithoutTrxId || ($isWalletPayment && !$hasRecordedWalletDebit)) {
                Log::warning('Skipping advance refund because no verified advance payment record exists.', [
                    'order_id' => $order->id,
                    'reseller_id' => $order->user_id,
                    'payment_method' => $order->advance_payment_method,
                ]);

                return;
            }

            $note = $reason === 'delivered'
                ? "Release of reliability balance for completed order #{$order->order_number}"
                : "Refund of advance payment for cancelled order #{$order->order_number}";

            // A bKash/Nagad advance was already added to the wallet when the admin
            // approved it (order_advance credit). Crediting it again here paid the
            // same deposit twice, so it is only marked as released (status "released"
            // is not counted in the balance). Wallet-paid advances were debited, so
            // those are credited back as before.
            $alreadyInWallet = !$isWalletPayment
                && ResellerTransaction::where('order_id', $order->id)
                    ->where('reseller_id', $order->user_id)
                    ->where('type', 'order_advance')
                    ->where('trx_type', 'credit')
                    ->where('status', 'completed')
                    ->where('amount', round((float) $order->advance_amount, 2))
                    ->exists();
            if ($alreadyInWallet) {
                $note .= ' (already in wallet since the advance was approved; no second credit)';
            }

            ResellerTransaction::create([
                'reseller_id' => $order->user_id,
                'order_id' => $order->id,
                'amount' => $order->advance_amount,
                'trx_type' => 'credit',
                'type' => 'advance_refund',
                'source' => 'wallet',
                'status' => $alreadyInWallet ? 'released' : 'completed',
                'trx_id' => 'REF-ADV-' . $order->id . '-' . time(),
                'note' => $note,
            ]);
        });
    }

    /**
     * Admin approve wallet topup request.
     */
    public function approveWalletTopup(WalletTopup $topup, int $adminId, ?string $note = null): WalletTopup
    {
        return DB::transaction(function () use ($topup, $adminId, $note) {
            $topup = WalletTopup::lockForUpdate()->findOrFail($topup->id);
            if ($topup->status === 'approved') {
                return $topup;
            }

            // A rejected recharge's trx can be submitted again; then only one of them may be approved.
            if (filled($topup->trx_id)) {
                $other = WalletTopup::where('trx_id', $topup->trx_id)->where('id', '!=', $topup->id)
                    ->whereIn('status', ['pending', 'approved'])->first();
                if ($other) {
                    throw ValidationException::withMessages([
                        'status' => ["Transaction {$topup->trx_id} is also on recharge #{$other->id} ({$other->status}). Approve only one of them."],
                    ]);
                }
            }

            $topup->update([
                'status' => 'approved',
                'approved_by' => $adminId,
                'approved_at' => now(),
                'admin_note' => $note,
            ]);

            $outside = $topup->collected_outside ? "Paid outside the website via {$topup->payment_method} (Trx: {$topup->trx_id}), recorded by ResellerBrain" . ($topup->hire_id ? " for ad job #{$topup->hire_id}" : '') : null;

            // Credit reseller wallet balance. One credit row per top-up: approving a
            // top-up that was approved, rejected and approved again reuses its row
            // instead of adding a second credit.
            ResellerTransaction::updateOrCreate(
                [
                    'type' => 'wallet_topup',
                    'ref_id' => $topup->id,
                    'reseller_id' => $topup->user_id,
                ],
                [
                    'amount' => $topup->amount,
                    'trx_type' => 'credit',
                    'source' => $topup->payment_method,
                    'trx_id' => $topup->trx_id,
                    'status' => 'completed',
                    'note' => $outside ?? "Wallet balance recharge approved via {$topup->payment_method} (Trx: {$topup->trx_id})",
                ]
            );

            // Record company cashbook credit (inflow)
            Transaction::updateOrCreate(
                [
                    'ref_id' => $topup->id,
                    'type' => 'wallet_topup',
                ],
                [
                    'amount' => $topup->amount,
                    'trx_id' => $topup->trx_id,
                    'trx_type' => 'credit',
                    'source' => $topup->payment_method,
                    'status' => 'completed',
                    'note' => $outside ?? "Credit transaction for wallet recharge #{$topup->id} via {$topup->payment_method} (Trx: {$topup->trx_id})",
                ]
            );

            // The charge of the payment method: its own row, ResellerBrain's money, never in the wallet.
            if ((float) $topup->charge > 0) {
                Transaction::updateOrCreate(['ref_id' => $topup->id, 'type' => 'topup_charge'], [
                    'amount' => $topup->charge, 'trx_id' => $topup->trx_id, 'trx_type' => 'credit', 'source' => $topup->payment_method, 'status' => 'completed',
                    'note' => "Payment method charge ({$topup->charge_rule}) of wallet recharge #{$topup->id}",
                ]);
            }

            // A recharge made for an order's reliability deposit: hold the deposit now.
            $this->holdAdvanceAfterRecharge($topup);

            return $topup;
        });
    }

    /**
     * Admin reject wallet topup request.
     */
    public function rejectWalletTopup(WalletTopup $topup, int $adminId, string $reason): WalletTopup
    {
        return DB::transaction(function () use ($topup, $adminId, $reason) {
            $topup = WalletTopup::lockForUpdate()->findOrFail($topup->id);

            // Rejecting an approved top-up takes its credit back out of the wallet.
            if ($topup->status === 'approved') {
                User::lockForUpdate()->findOrFail($topup->user_id);
                $available = $this->calculateUserBalances((int) $topup->user_id)['available_balance'];
                if ((float) $topup->amount > $available + 0.001) {
                    throw ValidationException::withMessages([
                        'status' => ["This top-up was approved and ৳{$topup->amount} can't be taken back: the wallet has only ৳{$available} available."],
                    ]);
                }
                ResellerTransaction::where('type', 'wallet_topup')->where('ref_id', $topup->id)->where('reseller_id', $topup->user_id)
                    ->update(['status' => 'rejected', 'note' => "Wallet recharge approval reversed: {$reason}"]);
                Transaction::whereIn('type', ['wallet_topup', 'topup_charge'])->where('ref_id', $topup->id)->update(['status' => 'reversed']);
            }

            $topup->update([
                'status' => 'rejected',
                'approved_by' => $adminId,
                'approved_at' => now(),
                'admin_note' => $reason,
            ]);
            return $topup;
        });
    }

    /**
     * Calculate comprehensive financial stake breakdown for an order.
     */
    /**
     * The order's own CarryBee parcel among its invoice lines. An exchange adds a second
     * "delivery" line (E-parcel, usually ৳0 collected) and a return line, so "the newest
     * delivery line" is wrong: prefer the order's consignment, else the delivery line that
     * collected the most cash (earliest first on a tie).
     */
    public static function mainCarrybeeLine(\Illuminate\Support\Collection $lines, ?string $consignmentId): ?CarrybeeInvoiceLine
    {
        $deliveries = $lines->where('line_type', CarrybeeInvoiceLine::TYPE_DELIVERY);
        if ($consignmentId) {
            $own = $deliveries->first(fn ($l) => strcasecmp((string) $l->consignment_id, $consignmentId) === 0);
            if ($own) {
                return $own;
            }
        }

        return $deliveries->sort(function ($a, $b) {
            $byCash = (float) $b->collected <=> (float) $a->collected;

            return $byCash !== 0 ? $byCash : strcmp((string) $a->invoiced_date, (string) $b->invoiced_date);
        })->first();
    }

    public function calculateOrderStakeBreakdown(Order $order): array
    {
        $order->loadMissing([
            'items.shop',
            'items.product.vendor',
            'items.product.primaryImage',
            'deliveryInformation',
            'orderStatus',
            'user'
        ]);

        $cancelledOrReturned = $this->isCancelledOrReturned($order);
        $orderTotal = $cancelledOrReturned ? 0.00 : round((float) ($order->total ?? 0), 2);
        $customerShippingCharge = $cancelledOrReturned ? 0.00 : round((float) ($order->shipping_fee ?? 0), 2);
        $advanceAmount = $cancelledOrReturned ? 0.00 : round((float) ($order->advance_amount ?? 0), 2);
        $advanceStatus = $order->advance_status ?: 'none';
        $advanceRecipient = $order->advance_recipient ?: 'platform';

        // Delivery info resolution (CarryBee)
        $deliveryInfo = $order->deliveryInformation;
        $consignmentId = $order->consignment_id ?: $deliveryInfo?->consignment_id;

        // Courier collectable (Customer COD / Collectable Amount)
        // Priority 1: If remaining_cod is explicitly set on the order (authoritative COD amount)
        // Priority 2: Delivery assigned info collectable_amount (e.g. from Carrybee / courier sync)
        // Priority 3: Order total as fallback
        if ($order->remaining_cod !== null) {
            $courierCollectable = round((float) $order->remaining_cod, 2);
        } elseif ($deliveryInfo?->collectable_amount !== null) {
            $courierCollectable = round((float) $deliveryInfo->collectable_amount, 2);
        } elseif ($orderTotal > 0) {
            $courierCollectable = $orderTotal;
        } else {
            $courierCollectable = 0.00;
        }
        if ($cancelledOrReturned) {
            $courierCollectable = 0.00;
        }

        // Courier Delivery Fee and COD Fee resolution
        // Highest priority: CarryBee Delivery Information from Consignment ID
        if ($deliveryInfo?->delivery_fee !== null && (float) $deliveryInfo->delivery_fee > 0) {
            $courierDeliveryFee = round((float) $deliveryInfo->delivery_fee, 2);
        } elseif ($order->courier_cost_confirmed && $order->actual_courier_fee !== null) {
            $courierDeliveryFee = round((float) $order->actual_courier_fee, 2);
        } elseif ($order->actual_courier_fee !== null) {
            $courierDeliveryFee = round((float) $order->actual_courier_fee, 2);
        } else {
            $courierDeliveryFee = $customerShippingCharge;
        }

        if ($deliveryInfo?->total_fee !== null && (float) $deliveryInfo->total_fee > $courierDeliveryFee) {
            $courierCodFee = round((float) $deliveryInfo->total_fee - $courierDeliveryFee, 2);
        } elseif ($order->courier_cost_confirmed && $order->actual_cod_fee !== null) {
            $courierCodFee = round((float) $order->actual_cod_fee, 2);
        } elseif ($order->actual_cod_fee !== null) {
            $courierCodFee = round((float) $order->actual_cod_fee, 2);
        } else {
            // Default 1% COD fee on collectable
            $courierCodFee = $courierCollectable > 0 ? round($courierCollectable * 0.01, 2) : 0.00;
        }
        if ($cancelledOrReturned) {
            $courierCodFee = 0.00;
        }

        // Once synced, CarryBee's final invoice line is the truth for cash and fees
        // (booking quotes and webhook estimates above can be wrong). See CarrybeeReconcileService.
        $cbLines = CarrybeeInvoiceLine::where('order_id', $order->id)->orderByDesc('invoiced_date')->get();
        $cbDelivery = self::mainCarrybeeLine($cbLines, $consignmentId);
        // Exchange parcels and their return trip: CarryBee bills them on top of the original
        // delivery. The platform carries that extra cost (any cash they collected offsets it).
        $extraLines = $cbDelivery ? $cbLines->reject(fn ($l) => $l->is($cbDelivery)) : collect();
        $extraParcelFee = 0.00;
        $extraParcelCollected = 0.00;
        if ($cbDelivery && !$cancelledOrReturned) {
            $courierCollectable = round((float) $cbDelivery->collected, 2);
            $courierDeliveryFee = round((float) $cbDelivery->delivery_fee, 2);
            $courierCodFee = round((float) $cbDelivery->cod_fee, 2);
            $extraParcelFee = round((float) $extraLines->sum(fn ($l) => (float) $l->total_fee ?: (float) $l->delivery_fee + (float) $l->cod_fee), 2);
            $extraParcelCollected = round((float) $extraLines->sum('collected'), 2);
        }
        $extraParcelCost = round($extraParcelFee - $extraParcelCollected, 2);

        $totalCourierCost = round($courierDeliveryFee + $courierCodFee + $extraParcelFee, 2);
        $courierNetToSupplier = round($courierCollectable + $extraParcelCollected - $totalCourierCost, 2);
        if ($cancelledOrReturned) {
            $courierNetToSupplier = 0.00;
        }

        // Identify primary shop / vendor
        $primaryItem = $order->items->first();
        $vendor = $primaryItem?->shop ?: $primaryItem?->product?->vendor;
        $hasOwnDeliveryAccount = (bool) ($vendor?->has_own_delivery_account || $order->courier_account_owner === 'vendor');

        // Entitlements
        $supplierVendorPrice = 0.00;
        $adminBasePrice = 0.00;
        $resellerSellingPrice = 0.00;

        $itemsData = [];
        foreach ($order->items as $item) {
            $qty = (int) ($item->qty ?? $item->quantity ?? 1);
            $vPrice = round((float) ($item->unit_price ?? $item->product?->unit_price ?? 0), 2);
            $aPrice = round((float) ($item->admin_price ?? $item->product?->admin_price ?? $vPrice), 2);
            $sPrice = round((float) ($item->reseller_price ?? $item->price ?? $aPrice), 2);

            $supplierVendorPrice += round($vPrice * $qty, 2);
            $adminBasePrice += round($aPrice * $qty, 2);
            $resellerSellingPrice += round($sPrice * $qty, 2);

            $product = $item->product;
            $thumbnail = $product?->primaryImage?->file_name
                ?: ($product?->primaryImage?->url
                ?: $product?->thumbnail_img);

            $itemsData[] = [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product_name ?: ($product?->name ?? ('Product #' . $item->product_id)),
                'qty' => $qty,
                'unit_price' => $cancelledOrReturned ? 0.00 : $vPrice,
                'sku' => $item->sku ?: $product?->sku,
                'product_thumbnail' => $thumbnail,
            ];
        }

        $supplierVendorPrice = round($supplierVendorPrice, 2);
        $adminBasePrice = round($adminBasePrice, 2);
        $resellerSellingPrice = round($resellerSellingPrice, 2);

        if ($cancelledOrReturned) {
            $supplierVendorPrice = 0.00;
            $adminBasePrice = 0.00;
            $resellerSellingPrice = 0.00;
        }

        // Platform settlement breakdown
        // When vendor has own delivery account: courier delivers all funds to vendor.
        // Vendor owes Platform = Courier Net to Supplier - Supplier Vendor Price
        if ($hasOwnDeliveryAccount) {
            if ($courierCollectable <= 0 && $supplierVendorPrice <= 0) {
                $supplierOwesPlatform = 0.00;
                $platformOwesSupplier = 0.00;
            } else {
                $supplierOwesPlatform = round($courierNetToSupplier - $supplierVendorPrice, 2);
                $platformOwesSupplier = 0.00;
            }
        } else {
            $supplierOwesPlatform = 0.00;
            $platformOwesSupplier = $supplierVendorPrice;
        }

        // Dropshipper profit calculation:
        // Formula: Customer collected ($orderTotal) - Admin Base Price - Customer Delivery Charge - Courier COD Fee
        $customerCollected = $courierCollectable;
        if ($courierCollectable <= 0 && ($advanceStatus !== 'approved' || $advanceAmount <= 0)) {
            $dropshipperProfit = 0.00;
        } else {
            $dropshipperProfit = max(0.00, round($customerCollected - $adminBasePrice - $customerShippingCharge - $courierCodFee, 2));
        }

        // Platform Net Profit calculation:
        $platformProductCommission = round($adminBasePrice - $supplierVendorPrice, 2);
        $platformDeliveryMargin = round($customerShippingCharge - $courierDeliveryFee, 2);
        $platformNetProfit = round($platformProductCommission + $platformDeliveryMargin - $extraParcelCost, 2);
        if ($cancelledOrReturned) {
            $supplierOwesPlatform = 0.00;
            $platformOwesSupplier = 0.00;
            $dropshipperProfit = 0.00;
            $platformProductCommission = 0.00;
            $platformDeliveryMargin = 0.00;
            $platformNetProfit = 0.00;
        }

        // Returned parcel: CarryBee still charges the return trip. Who carries it is the admin's
        // decision (order_return_penalties.payer). The charge landed on the CarryBee account that
        // shipped it: for a vendor's own account a non-vendor payer means the platform credits the
        // vendor; on the platform account a vendor payer means the vendor owes it.
        $penalty = $cancelledOrReturned ? OrderReturnPenalty::where('order_id', $order->id)->first() : null;
        $penaltyAmount = round((float) ($penalty?->amount ?? 0), 2);
        if ($penaltyAmount > 0 && $penalty->payer) {
            if ($hasOwnDeliveryAccount) {
                $supplierOwesPlatform = $penalty->payer === 'vendor' ? 0.00 : -$penaltyAmount;
            } else {
                $supplierOwesPlatform = $penalty->payer === 'vendor' ? $penaltyAmount : 0.00;
            }
        }

        // Balance check: Supplier Owes Platform == Dropshipper Profit + Platform Net Profit (for has_own_delivery_account)
        $isBalanced = ($courierCollectable <= 0)
            ? true
            : ($hasOwnDeliveryAccount
                ? (abs($supplierOwesPlatform - ($dropshipperProfit + $platformNetProfit)) < 0.05)
                : true);

        // Existing settlements check
        $settlements = OrderSettlement::where('order_id', $order->id)->get();
        $supplierSettlement = $settlements->firstWhere('settlement_type', OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE);
        $resellerSettlement = $settlements->firstWhere('settlement_type', OrderSettlement::TYPE_RESELLER_PROFIT);

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'admin_base_price' => round((float) $adminBasePrice, 2),
            'customer_shipping_fee' => round((float) $customerShippingCharge, 2),
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'vendor_id' => $vendor?->id,
            'vendor_name' => $vendor?->shop_name ?: $vendor?->owner_name,
            'vendor_phone' => $vendor?->emergency_contact ?: $vendor?->whatsapp,
            'has_own_delivery_account' => $hasOwnDeliveryAccount,
            'courier_account_owner' => $hasOwnDeliveryAccount ? 'vendor' : 'platform',
            'consignment_id' => $consignmentId,
            'courier' => [
                'collectable_amount' => round((float) $courierCollectable, 2),
                'delivery_fee' => round((float) $courierDeliveryFee, 2),
                'cod_fee' => round((float) $courierCodFee, 2),
                'total_courier_fee' => round((float) $totalCourierCost, 2),
                // Exchange parcel / return trip charges beyond the original delivery (platform carries them).
                'extra_parcel_fee' => $extraParcelFee,
                'extra_parcel_collected' => $extraParcelCollected,
                'fee_settlement_status' => 'settled_at_source',
                'fee_settlement_note' => 'Delivery fee and COD fee automatically deducted and settled at source by delivery company prior to disbursement',
                'net_received_by_supplier' => round((float) $courierNetToSupplier, 2),
                'net_disbursed' => round((float) $courierNetToSupplier, 2),
            ],
            'supplier' => [
                'vendor_price' => round((float) $supplierVendorPrice, 2),
                'supplier_owes_platform' => round((float) $supplierOwesPlatform, 2),
                'platform_owes_supplier' => round((float) $platformOwesSupplier, 2),
                'is_settled' => $supplierSettlement?->status === OrderSettlement::STATUS_SETTLED,
                'settled_trx_id' => $supplierSettlement?->settled_trx_id,
                'settled_at' => $supplierSettlement?->settled_at?->toIso8601String(),
            ],
            'dropshipper' => [
                'user_id' => $order->user_id,
                'user_name' => $order->user?->name,
                'user_phone' => $order->user?->phone,
                'customer_collected' => round((float) $customerCollected, 2),
                'admin_base_price' => round((float) $adminBasePrice, 2),
                'customer_shipping_fee' => round((float) $customerShippingCharge, 2),
                'customer_delivery_charge' => round((float) $customerShippingCharge, 2),
                'cod_charge' => round((float) $courierCodFee, 2),
                'profit' => round((float) $dropshipperProfit, 2),
                'is_settled' => $resellerSettlement?->status === OrderSettlement::STATUS_SETTLED,
                'settled_trx_id' => $resellerSettlement?->settled_trx_id,
                'settled_at' => $resellerSettlement?->settled_at?->toIso8601String(),
            ],
            'platform' => [
                'product_commission' => round((float) $platformProductCommission, 2),
                'delivery_margin' => round((float) $platformDeliveryMargin, 2),
                'extra_parcel_cost' => $extraParcelCost,
                'net_profit' => round((float) $platformNetProfit, 2),
            ],
            'advance' => [
                'amount' => $advanceAmount,
                'status' => $advanceStatus,
                'recipient' => $advanceRecipient,
                'payment_method' => $order->advance_payment_method,
                'trx_id' => $order->advance_trx_id,
                'sender_phone' => $order->advance_sender_phone,
            ],
            'balance' => [
                'is_balanced' => $isBalanced,
                'sum_difference' => ($courierCollectable <= 0) ? 0.00 : round($supplierOwesPlatform - ($dropshipperProfit + $platformNetProfit), 2),
            ],
            'is_editable' => !($supplierSettlement?->status === OrderSettlement::STATUS_SETTLED && $resellerSettlement?->status === OrderSettlement::STATUS_SETTLED),
            'items' => $itemsData,
            'carrybee' => [
                'reconciled' => $cbLines->isNotEmpty(),
                'main_consignment_id' => $cbDelivery?->consignment_id,
                'reconciled_at' => $order->carrybee_reconciled_at?->toIso8601String(),
                'invoice_id' => $cbDelivery?->invoice_id ?? $cbLines->first()?->invoice_id,
                'lines' => $cbLines->map(fn ($l) => $l->only(['invoice_id', 'invoiced_date', 'consignment_id', 'line_type', 'collected', 'delivery_fee', 'cod_fee', 'total_fee', 'delivery_status']))->values()->all(),
            ],
            'return_penalty' => $penalty ? [
                'amount' => $penaltyAmount,
                'payer' => $penalty->payer,
                'decided' => (bool) $penalty->payer,
            ] : null,
        ];
    }

    /**
     * Apply a price update to an order item, keeping line_total and
     * line_total_reseller_profit consistent with the new unit/admin/reseller price
     * so order-level sums derived from items stay accurate.
     */
    private function applyItemPriceUpdate(OrderItem $item, array $itemUpdates): void
    {
        $qty = (int) ($item->qty ?? 1);
        if ($qty <= 0) {
            $qty = 1;
        }

        $resellerPrice = $itemUpdates['reseller_price'] ?? (float) $item->reseller_price;
        $adminPrice = $itemUpdates['admin_price'] ?? (float) $item->admin_price;

        $itemUpdates['line_total'] = round($qty * $resellerPrice, 2);
        $itemUpdates['line_total_reseller_profit'] = round($qty * ($resellerPrice - $adminPrice), 2);

        $item->update($itemUpdates);
    }

    /**
     * Allocate the order's authoritative cash-flow dropshipper profit (which factors in
     * shipping fee, COD fee and the collectable amount - things no single item "owns")
     * across its items' line_total_reseller_profit, proportional to each item's share of
     * pure product margin. This keeps the per-item figures shown in reports (e.g. the
     * Sale & Profit page) moving in step with the authoritative order-level total
     * whenever total/shipping/discount/collectable amount changes - not just item prices.
     *
     * The split is a presentational allocation only; it always sums back to exactly
     * $totalProfit (the last item absorbs any rounding remainder).
     */
    public function allocateResellerProfitToItems(Order $order, float $totalProfit): void
    {
        $items = $order->items->values();
        $count = $items->count();
        if ($count === 0) {
            return;
        }

        $totalProfit = round($totalProfit, 2);

        $margins = [];
        foreach ($items as $item) {
            $qty = (int) ($item->qty ?? 1);
            if ($qty <= 0) {
                $qty = 1;
            }
            $margins[] = round($qty * ((float) $item->reseller_price - (float) $item->admin_price), 2);
        }

        $totalMargin = round(array_sum($margins), 2);

        $allocated = 0.00;
        foreach ($items as $index => $item) {
            $isLast = $index === $count - 1;

            if ($isLast) {
                $share = round($totalProfit - $allocated, 2);
            } else {
                $ratio = $totalMargin != 0.00 ? ($margins[$index] / $totalMargin) : (1 / $count);
                $share = round($totalProfit * $ratio, 2);
                $allocated = round($allocated + $share, 2);
            }

            $item->update(['line_total_reseller_profit' => $share]);
        }
    }

    /**
     * Save admin breakdown adjustments prior to settlement.
     */
    public function saveBreakdownAdjustments(Order $order, array $adjusted, ?int $adminUserId = null): array
    {
        return DB::transaction(function () use ($order, $adjusted, $adminUserId) {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);
            if ($this->isCancelledOrReturned($lockedOrder)) {
                // Cancelled orders have no transaction; returned orders only incur
                // the courier delivery charge. Do not allow edits to recreate margin.
                $adjusted = array_merge($adjusted, [
                    'collectable_amount' => 0.00,
                    'remaining_cod' => 0.00,
                    'courier_cod_fee' => 0.00,
                    'supplier_vendor_price' => 0.00,
                    'admin_base_price' => 0.00,
                    'customer_shipping_fee' => 0.00,
                    'reseller_price' => 0.00,
                    'dropshipper_profit' => 0.00,
                ]);
                $adjusted['items'] = [];
            }

            // Update order courier fee attributes if provided
            $updates = [];
            if (array_key_exists('courier_delivery_fee', $adjusted)) {
                $updates['actual_courier_fee'] = round((float) $adjusted['courier_delivery_fee'], 2);
            }
            if (array_key_exists('courier_cod_fee', $adjusted)) {
                $updates['actual_cod_fee'] = round((float) $adjusted['courier_cod_fee'], 2);
            }
            if (array_key_exists('customer_shipping_fee', $adjusted)) {
                $updates['shipping_fee'] = round((float) $adjusted['customer_shipping_fee'], 2);
            }
            if (isset($updates['actual_courier_fee']) || isset($updates['actual_cod_fee'])) {
                $delFee = $updates['actual_courier_fee'] ?? (float) ($lockedOrder->actual_courier_fee ?? 0);
                $codFee = $updates['actual_cod_fee'] ?? (float) ($lockedOrder->actual_cod_fee ?? 0);
                $updates['actual_courier_cost'] = round($delFee + $codFee, 2);
                $updates['courier_cost_confirmed'] = true;
            }
            if (array_key_exists('collectable_amount', $adjusted)) {
                $collectableVal = round((float) $adjusted['collectable_amount'], 2);
                $updates['remaining_cod'] = $collectableVal;
                $updates['total'] = $collectableVal;
            } elseif (array_key_exists('remaining_cod', $adjusted)) {
                $remainingVal = round((float) $adjusted['remaining_cod'], 2);
                $updates['remaining_cod'] = $remainingVal;
                $updates['total'] = $remainingVal;
            }
            // Note: 'reseller_price' / 'subtotal' / 'reseller_profit' are intentionally NOT
            // set here from top-level request fields. They are always re-derived from the
            // order's item rows further below, after item prices are applied, so they stay
            // authoritative and can't drift from (or get silently reverted by) later edits.

            if (!empty($updates)) {
                $lockedOrder->update($updates);
            }

            // Also update DeliveryAssignedInfo if exists
            $deliveryInfo = $lockedOrder->deliveryInformation;
            if ($deliveryInfo) {
                $dUpdates = [];
                if (array_key_exists('collectable_amount', $adjusted)) {
                    $dUpdates['collectable_amount'] = round((float) $adjusted['collectable_amount'], 2);
                }
                if (array_key_exists('courier_delivery_fee', $adjusted)) {
                    $dUpdates['delivery_fee'] = round((float) $adjusted['courier_delivery_fee'], 2);
                }
                if (isset($dUpdates['delivery_fee']) || array_key_exists('courier_cod_fee', $adjusted) || (isset($dUpdates['collectable_amount']) && $dUpdates['collectable_amount'] <= 0)) {
                    $delFee = $dUpdates['delivery_fee'] ?? (float) ($deliveryInfo->delivery_fee ?? 0);
                    if (array_key_exists('courier_cod_fee', $adjusted)) {
                        $codFee = (float) $adjusted['courier_cod_fee'];
                    } elseif (isset($dUpdates['collectable_amount']) && $dUpdates['collectable_amount'] <= 0) {
                        $codFee = 0.0;
                    } else {
                        $codFee = max(0, (float) (($deliveryInfo->total_fee ?? 0) - $delFee));
                    }
                    $dUpdates['total_fee'] = round($delFee + $codFee, 2);
                }
                if (!empty($dUpdates)) {
                    $deliveryInfo->update($dUpdates);
                }
            }

            // If item prices were adjusted via items array
            if (!empty($adjusted['items']) && is_array($adjusted['items'])) {
                foreach ($adjusted['items'] as $itemData) {
                    if (!empty($itemData['id'])) {
                        $item = OrderItem::where('id', $itemData['id'])->where('order_id', $lockedOrder->id)->first();
                        if ($item) {
                            $itemUpdates = [];
                            if (isset($itemData['unit_price'])) $itemUpdates['unit_price'] = (float) $itemData['unit_price'];
                            if (isset($itemData['admin_price'])) $itemUpdates['admin_price'] = (float) $itemData['admin_price'];
                            if (isset($itemData['reseller_price'])) $itemUpdates['reseller_price'] = (float) $itemData['reseller_price'];
                            if (!empty($itemUpdates)) {
                                $this->applyItemPriceUpdate($item, $itemUpdates);
                            }
                        }
                    }
                }
            } elseif (!$this->isCancelledOrReturned($lockedOrder) && (array_key_exists('supplier_vendor_price', $adjusted) || array_key_exists('admin_base_price', $adjusted) || array_key_exists('reseller_price', $adjusted))) {
                // If top-level stake prices are sent directly from the breakdown modal
                $firstItem = $lockedOrder->items()->first();
                if ($firstItem) {
                    $qty = (int) ($firstItem->qty ?? 1);
                    if ($qty <= 0) $qty = 1;
                    $itemUpdates = [];
                    if (array_key_exists('supplier_vendor_price', $adjusted)) {
                        $itemUpdates['unit_price'] = round((float) $adjusted['supplier_vendor_price'] / $qty, 2);
                    }
                    if (array_key_exists('admin_base_price', $adjusted)) {
                        $itemUpdates['admin_price'] = round((float) $adjusted['admin_base_price'] / $qty, 2);
                    }
                    if (array_key_exists('reseller_price', $adjusted)) {
                        $itemUpdates['reseller_price'] = round((float) $adjusted['reseller_price'] / $qty, 2);
                    }
                    if (!empty($itemUpdates)) {
                        $this->applyItemPriceUpdate($firstItem, $itemUpdates);
                    }
                }
            }

            // Reload relationships
            $lockedOrder->load(['items', 'deliveryInformation']);

            // Authoritative re-sync: subtotal/reseller_price are derived from the current
            // item rows so they can never drift out of sync with the items.
            $itemsSubtotal = $this->isCancelledOrReturned($lockedOrder)
                ? 0.00
                : round((float) $lockedOrder->items->sum('line_total'), 2);
            $lockedOrder->update([
                'subtotal' => $itemsSubtotal,
                'reseller_price' => $itemsSubtotal,
            ]);

            // Recalculate fresh breakdown (this is the single authoritative dropshipper-profit
            // formula: collectable amount - admin base price - shipping charge - COD fee).
            $breakdown = $this->calculateOrderStakeBreakdown($lockedOrder);

            // reseller_profit always reflects this breakdown, so ANY adjustment here
            // (price, shipping/COD fee, collectable amount) is reflected immediately and
            // can't be silently reverted by a later, unrelated order edit.
            $lockedOrder->update([
                'reseller_profit' => $breakdown['dropshipper']['profit'],
            ]);
            $this->allocateResellerProfitToItems($lockedOrder, $breakdown['dropshipper']['profit']);

            // Update OrderSettlement rows
            $supplierSettlement = OrderSettlement::where('order_id', $lockedOrder->id)
                ->where('settlement_type', OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE)
                ->first();
            if ($supplierSettlement && $supplierSettlement->status !== OrderSettlement::STATUS_SETTLED) {
                $vendorPrice = $breakdown['supplier']['vendor_price'];
                $courierNet = $breakdown['courier']['net_received_by_supplier'];
                $supplierOwes = $breakdown['supplier']['supplier_owes_platform'];

                if (isset($adjusted['collectable_amount']) && (float)$adjusted['collectable_amount'] <= 0 && $vendorPrice <= 0) {
                    $supplierOwes = 0.00;
                }

                $adminNote = !empty($adjusted['admin_note'])
                    ? $adjusted['admin_note']
                    : "Supplier settlement adjusted by admin #{$adminUserId}. Vendor will give admin: ৳{$supplierOwes}";

                $supplierSettlement->update([
                    'gross_entitlement' => $vendorPrice,
                    'deducted_by_courier' => $courierNet,
                    'settleable_amount' => $supplierOwes,
                    'net_payable_amount' => $supplierOwes,
                    'admin_note' => $adminNote,
                ]);
            }

            $resellerSettlement = OrderSettlement::where('order_id', $lockedOrder->id)
                ->where('settlement_type', OrderSettlement::TYPE_RESELLER_PROFIT)
                ->first();
            if ($resellerSettlement && $resellerSettlement->status !== OrderSettlement::STATUS_SETTLED) {
                $dropshipperProfit = array_key_exists('dropshipper_profit', $adjusted)
                    ? round((float) $adjusted['dropshipper_profit'], 2)
                    : $breakdown['dropshipper']['profit'];

                $adminNote = !empty($adjusted['admin_note'])
                    ? $adjusted['admin_note']
                    : "Dropshipper profit adjusted by admin #{$adminUserId}: ৳{$dropshipperProfit}";

                $resellerSettlement->update([
                    'gross_entitlement' => $dropshipperProfit,
                    'settleable_amount' => $dropshipperProfit,
                    'net_payable_amount' => $dropshipperProfit,
                    'admin_note' => $adminNote,
                ]);
            }

            return $breakdown;
        });
    }

    public function isCancelledOrReturned(Order $order): bool
    {
        $statusText = mb_strtolower(trim(
            (string) $order->status . ' '
            . (string) ($order->orderStatus?->type ?? '') . ' '
            . (string) ($order->orderStatus?->name ?? '')
        ));

        return str_contains($statusText, 'cancel')
            || str_contains($statusText, 'return')
            || str_contains($statusText, 'বাতিল')
            || str_contains($statusText, 'ফেরত');
    }

    /**
     * Create multi-order vendor settlement transaction invoice.
     */
    public function createVendorSettlementInvoice(array $data, ?int $adminUserId = null): SettlementInvoice
    {
        return DB::transaction(function () use ($data, $adminUserId) {
            $vendorId = (int) $data['vendor_id'];
            $orderIds = array_map('intval', $data['order_ids'] ?? []);
            if (empty($orderIds)) {
                throw new \InvalidArgumentException("No order IDs provided for settlement invoice.");
            }

            $orders = Order::whereIn('id', $orderIds)->get();
            $invoiceNumber = $data['invoice_number'] ?? ('INV-V' . $vendorId . '-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4)));
            $paymentMethod = $data['payment_method'] ?? 'bank';
            $trxId = $data['trx_id'] ?? null;
            $note = $data['note'] ?? null;
            $status = $data['status'] ?? SettlementInvoice::STATUS_PENDING;
            $adminPaymentDetails = $data['admin_payment_details'] ?? null;

            $totalCollectable = 0.00;
            $totalDeliveryFee = 0.00;
            $totalCodFee = 0.00;
            $totalCourierNet = 0.00;
            $totalSupplierPrice = 0.00;
            $totalAmountOwed = 0.00;
            $totalDropshipperPayout = 0.00;
            $totalPlatformNetProfit = 0.00;

            $breakdownList = [];

            $isDirectlyPaid = in_array($status, [SettlementInvoice::STATUS_PAID, SettlementInvoice::STATUS_APPROVED, 'settled']);

            foreach ($orders as $order) {
                $b = $this->calculateOrderStakeBreakdown($order);
                $breakdownList[] = $b;

                $totalCollectable += $b['courier']['collectable_amount'];
                $totalDeliveryFee += $b['courier']['delivery_fee'];
                $totalCodFee += $b['courier']['cod_fee'];
                $totalCourierNet += $b['courier']['net_received_by_supplier'];
                $totalSupplierPrice += $b['supplier']['vendor_price'];
                $totalAmountOwed += $b['supplier']['supplier_owes_platform'];
                $totalDropshipperPayout += $b['dropshipper']['profit'];
                $totalPlatformNetProfit += $b['platform']['net_profit'];

                // Update or create order settlement for supplier
                OrderSettlement::updateOrCreate(
                    [
                        'order_id' => $order->id,
                        'settlement_type' => OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE,
                    ],
                    [
                        'vendor_id' => $vendorId,
                        'user_type' => 'vendor',
                        'status' => $isDirectlyPaid ? OrderSettlement::STATUS_SETTLED : OrderSettlement::STATUS_PENDING,
                        'settleable_amount' => $b['supplier']['supplier_owes_platform'],
                        'gross_entitlement' => $b['supplier']['vendor_price'],
                        'deducted_by_courier' => $b['courier']['net_received_by_supplier'],
                        // settled_trx_id is unique per settlement: one per order, the real trx is on the invoice.
                        'settled_trx_id' => $isDirectlyPaid ? $invoiceNumber . '-' . $order->id : null,
                        'settled_at' => $isDirectlyPaid ? now() : null,
                        'admin_note' => $isDirectlyPaid
                            ? "Settled via Vendor Invoice {$invoiceNumber}. Trx ID: {$trxId}"
                            : "Invoice {$invoiceNumber} issued (Pending Payment). Vendor will give admin: ৳{$b['supplier']['supplier_owes_platform']}",
                    ]
                );

                if ($isDirectlyPaid) {
                    $this->checkAndMarkOrderCompleted($order);
                }
            }

            $courierSettledTotal = round($totalDeliveryFee + $totalCodFee, 2);
            $settlementAuditNote = "CarryBee delivery fee (৳{$totalDeliveryFee}) & COD fee (৳{$totalCodFee}) totaling ৳{$courierSettledTotal} were automatically deducted and settled at source by the delivery company. Net disbursed: ৳{$totalCourierNet}.";
            $finalNote = $note ? ($note . " | " . $settlementAuditNote) : $settlementAuditNote;

            // Admin may set the real final amount; the calculated sum and the difference are kept.
            $amount = SettlementInvoice::resolveFinalAmount($totalAmountOwed, $data['final_amount'] ?? null, $data['adjustment_reason'] ?? null);
            $totalAmountOwed = $amount['final'];

            // Create SettlementInvoice record
            $invoice = SettlementInvoice::create([
                'invoice_number' => $invoiceNumber,
                'vendor_id' => $vendorId,
                'user_id' => $adminUserId,
                'type' => 'vendor_settlement',
                'orders_count' => count($orders),
                'total_collectable' => round($totalCollectable, 2),
                'total_delivery_fee' => round($totalDeliveryFee, 2),
                'total_cod_fee' => round($totalCodFee, 2),
                'total_courier_net' => round($totalCourierNet, 2),
                'total_supplier_price' => round($totalSupplierPrice, 2),
                'total_amount_owed' => round($totalAmountOwed, 2),
                'calculated_amount' => $amount['calculated'],
                'adjustment_amount' => $amount['adjustment'],
                'adjustment_reason' => $amount['reason'],
                'adjusted_by' => $amount['adjustment'] != 0 ? $adminUserId : null,
                'adjusted_at' => $amount['adjustment'] != 0 ? now() : null,
                'total_dropshipper_payout' => round($totalDropshipperPayout, 2),
                'total_platform_net_profit' => round($totalPlatformNetProfit, 2),
                'payment_method' => $paymentMethod,
                'trx_id' => $trxId,
                'status' => $status,
                'order_ids' => $orderIds,
                'orders_breakdown' => $breakdownList,
                'admin_payment_details' => $adminPaymentDetails,
                'note' => $finalNote,
                'settled_at' => $isDirectlyPaid ? now() : null,
                'paid_at' => $isDirectlyPaid ? now() : null,
                'approved_at' => $isDirectlyPaid ? now() : null,
                'approved_by' => $isDirectlyPaid ? $adminUserId : null,
            ]);

            // Record Company cash/bank transaction if paid directly
            if ($isDirectlyPaid && $totalAmountOwed > 0) {
                Transaction::create([
                    'ref_id' => $invoice->id,
                    'type' => 'vendor_settlement_collection',
                    'amount' => round($totalAmountOwed, 2),
                    'trx_id' => $trxId ?: $invoiceNumber,
                    'trx_type' => 'credit',
                    'source' => $paymentMethod,
                    'status' => 'completed',
                    'note' => "Collected settlement of ৳{$totalAmountOwed} from Vendor #{$vendorId} via Invoice {$invoiceNumber} (Trx: {$trxId})",
                ]);
            }

            return $invoice;
        });
    }

    /**
     * Vendor submits payment for an invoice with payment_method, trx_id, and sender account.
     */
    public function submitVendorInvoicePayment(int $invoiceId, array $data, int $userId): SettlementInvoice
    {
        return DB::transaction(function () use ($invoiceId, $data, $userId) {
            $invoice = SettlementInvoice::where('type', '!=', SettlementInvoice::TYPE_DROPSHIPPER_PAYOUT)->lockForUpdate()->findOrFail($invoiceId);

            if ($invoice->status === SettlementInvoice::STATUS_PAID || $invoice->status === SettlementInvoice::STATUS_APPROVED) {
                throw new \InvalidArgumentException("This invoice is already paid and settled.");
            }

            $paymentMethod = $data['payment_method'] ?? $invoice->payment_method ?? 'bkash';
            $trxId = $data['trx_id'] ?? null;
            if (empty($trxId)) {
                throw new \InvalidArgumentException("Transaction ID (Trx ID) is required.");
            }
            $senderAccount = $data['sender_account'] ?? null;
            $paidAmount = isset($data['paid_amount']) ? round((float) $data['paid_amount'], 2) : $invoice->total_amount_owed;
            $vendorNote = $data['note'] ?? null;

            $updatedNote = $invoice->note;
            if ($vendorNote) {
                $updatedNote .= " | Vendor Note: {$vendorNote}";
            }

            $invoice->update([
                'status' => SettlementInvoice::STATUS_PAID,
                'payment_method' => $paymentMethod,
                'trx_id' => $trxId,
                'sender_account' => $senderAccount,
                'paid_amount' => $paidAmount,
                'paid_by' => $userId,
                'paid_at' => now(),
                'settled_at' => now(),
                'note' => $updatedNote,
            ]);

            // Mark order settlements as settled
            if (!empty($invoice->order_ids)) {
                foreach ($invoice->order_ids as $orderId) {
                    OrderSettlement::updateOrCreate(
                        [
                            'order_id' => $orderId,
                            'settlement_type' => OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE,
                        ],
                        [
                            'vendor_id' => $invoice->vendor_id,
                            'user_type' => 'vendor',
                            'status' => OrderSettlement::STATUS_SETTLED,
                            'settled_trx_id' => $invoice->invoice_number . '-' . $orderId,
                            'settled_at' => now(),
                            'admin_note' => "Settled via Vendor Invoice {$invoice->invoice_number}. Trx: {$trxId}",
                        ]
                    );
                }
            }

            // Record transaction credit
            if ($paidAmount > 0) {
                Transaction::create([
                    'ref_id' => $invoice->id,
                    'type' => 'vendor_settlement_collection',
                    'amount' => $paidAmount,
                    'trx_id' => $trxId,
                    'trx_type' => 'credit',
                    'source' => $paymentMethod,
                    'status' => 'completed',
                    'note' => "Collected settlement of ৳{$paidAmount} from Vendor #{$invoice->vendor_id} via Invoice {$invoice->invoice_number} (Trx: {$trxId})",
                ]);
            }

            return $invoice;
        });
    }

    /**
     * Admin approves a vendor invoice.
     */
    public function approveVendorInvoice(int $invoiceId, ?string $adminTrxId = null, ?int $adminUserId = null): SettlementInvoice
    {
        return DB::transaction(function () use ($invoiceId, $adminTrxId, $adminUserId) {
            $invoice = SettlementInvoice::where('type', '!=', SettlementInvoice::TYPE_DROPSHIPPER_PAYOUT)->lockForUpdate()->findOrFail($invoiceId);

            $trxId = $adminTrxId ?: ($invoice->trx_id ?: $invoice->invoice_number);

            $invoice->update([
                'status' => SettlementInvoice::STATUS_APPROVED,
                'trx_id' => $trxId,
                'approved_by' => $adminUserId,
                'approved_at' => now(),
                'settled_at' => now(),
            ]);

            if (!empty($invoice->order_ids)) {
                foreach ($invoice->order_ids as $orderId) {
                    OrderSettlement::updateOrCreate(
                        [
                            'order_id' => $orderId,
                            'settlement_type' => OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE,
                        ],
                        [
                            'vendor_id' => $invoice->vendor_id,
                            'user_type' => 'vendor',
                            'status' => OrderSettlement::STATUS_SETTLED,
                            'settled_trx_id' => $invoice->invoice_number . '-' . $orderId,
                            'settled_at' => now(),
                            'admin_note' => "Approved via Vendor Invoice {$invoice->invoice_number}. Trx: {$trxId}",
                        ]
                    );

                    $order = Order::find($orderId);
                    if ($order) {
                        $this->checkAndMarkOrderCompleted($order);
                    }
                }
            }

            return $invoice;
        });
    }

    /**
     * Admin changes the final amount of an unpaid vendor invoice (reason required
     * when it differs from the calculated sum). Per-order settlements are untouched.
     */
    public function adjustVendorInvoiceAmount(int $invoiceId, $finalAmount, ?string $reason, ?int $adminUserId = null): SettlementInvoice
    {
        return DB::transaction(function () use ($invoiceId, $finalAmount, $reason, $adminUserId) {
            $invoice = SettlementInvoice::where('type', '!=', SettlementInvoice::TYPE_DROPSHIPPER_PAYOUT)->lockForUpdate()->findOrFail($invoiceId);
            if (!in_array($invoice->status, [SettlementInvoice::STATUS_PENDING, SettlementInvoice::STATUS_REJECTED], true)) {
                throw new \InvalidArgumentException("Invoice {$invoice->invoice_number} is {$invoice->status}; only an unpaid invoice can be adjusted.");
            }

            // Older invoices have no calculated_amount: their current total was the calculation.
            $calculated = $invoice->calculated_amount ?? (float) $invoice->total_amount_owed;
            $amount = SettlementInvoice::resolveFinalAmount((float) $calculated, $finalAmount, $reason);

            $invoice->update([
                'total_amount_owed' => $amount['final'],
                'calculated_amount' => $amount['calculated'],
                'adjustment_amount' => $amount['adjustment'],
                'adjustment_reason' => $amount['reason'],
                'adjusted_by' => $amount['adjustment'] != 0 ? $adminUserId : null,
                'adjusted_at' => $amount['adjustment'] != 0 ? now() : null,
            ]);

            return $invoice->fresh();
        });
    }

    /**
     * Reject a vendor invoice.
     */
    public function rejectVendorInvoice(int $invoiceId, string $reason, ?int $adminUserId = null): SettlementInvoice
    {
        return DB::transaction(function () use ($invoiceId, $reason, $adminUserId) {
            $invoice = SettlementInvoice::where('type', '!=', SettlementInvoice::TYPE_DROPSHIPPER_PAYOUT)->lockForUpdate()->findOrFail($invoiceId);

            $invoice->update([
                'status' => SettlementInvoice::STATUS_REJECTED,
                'rejected_by' => $adminUserId,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $invoice;
        });
    }

    /**
     * Get Admin Payment Accounts (Bank, bKash, Nagad) to show on invoices.
     */
    public function getAdminPaymentAccounts(): array
    {
        $adminUserIds = User::where('role', 'admin')->orWhere('user_type', 'admin')->pluck('id');
        $bankAccounts = UserBankAccount::whereIn('user_id', $adminUserIds)
            ->where('is_active', 1)
            ->get();

        $accounts = [];
        foreach ($bankAccounts as $acc) {
            $accounts[] = [
                'id' => $acc->id,
                'type' => $acc->type,
                'provider' => $acc->bank_name,
                'account_number' => $acc->account_no,
                'account_name' => $acc->acc_name,
                'branch' => $acc->branch,
                'routing' => $acc->route,
            ];
        }

        if (empty($accounts)) {
            $accounts = [
                [
                    'id' => 1,
                    'type' => 'MFS',
                    'provider' => 'bKash (Merchant / Personal)',
                    'account_number' => '01782084390',
                    'account_name' => 'ResellerBrain Admin (Mir Fahim)',
                    'branch' => null,
                    'routing' => null,
                ],
                [
                    'id' => 2,
                    'type' => 'MFS',
                    'provider' => 'Nagad (Personal)',
                    'account_number' => '01782084390',
                    'account_name' => 'ResellerBrain Admin (Mir Fahim)',
                    'branch' => null,
                    'routing' => null,
                ],
                [
                    'id' => 3,
                    'type' => 'Bank',
                    'provider' => 'UCB (United Commercial Bank)',
                    'account_number' => '4534563001',
                    'account_name' => 'ResellerBrain Technologies Ltd.',
                    'branch' => 'Bongshal Branch, Dhaka',
                    'routing' => '5636501',
                ],
            ];
        }

        return $accounts;
    }

    /**
     * Admin direct disbursement to dropshipper without withdraw request.
     */
    public function disburseDropshipperProfitDirectly(Order $order, array $data, ?int $adminUserId = null): array
    {
        return DB::transaction(function () use ($order, $data, $adminUserId) {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);
            $breakdown = $this->calculateOrderStakeBreakdown($lockedOrder);

            $payoutAmount = isset($data['amount']) ? round((float) $data['amount'], 2) : $breakdown['dropshipper']['profit'];

            // Same rules as a payout invoice: only pay profit that is really earned.
            $statusId = (int) $lockedOrder->status;
            if (in_array($statusId, [7, 8, 11, 12], true)) {
                throw new \InvalidArgumentException("Order #{$lockedOrder->order_number} is cancelled or returned; its profit can't be paid.");
            }
            if ($lockedOrder->hasConsignment() && !$lockedOrder->is_carrybee_paid) {
                throw new \InvalidArgumentException("CarryBee has not paid order #{$lockedOrder->order_number} yet; pay the profit after CarryBee's payment arrives.");
            }
            if (\App\Models\DeliveryAssignedInfo::where('order_id', $lockedOrder->id)->where('needs_review', true)->exists()) {
                throw new \InvalidArgumentException("Order #{$lockedOrder->order_number} is on hold for courier review; approve the review first.");
            }
            // One profit credit per order: a second payout would pay the same profit twice.
            if (ResellerTransaction::where('order_id', $lockedOrder->id)->where('type', 'order_settlement')->where('trx_type', 'credit')->exists()) {
                throw new \InvalidArgumentException("Profit for order #{$lockedOrder->order_number} was already paid to the dropshipper.");
            }
            // More than the calculated profit needs a written reason.
            $calculatedProfit = round((float) ($breakdown['dropshipper']['profit'] ?? 0), 2);
            $amountReason = trim((string) ($data['amount_reason'] ?? ''));
            if ($payoutAmount > $calculatedProfit + 0.01 && $amountReason === '') {
                throw new \InvalidArgumentException("৳{$payoutAmount} is more than the calculated profit of ৳{$calculatedProfit}. Give a reason to pay a higher amount.");
            }

            $paymentMethod = $data['payment_method'] ?? 'wallet'; // 'wallet', 'bank', 'bkash', 'nagad', 'cash'
            $trxId = $data['trx_id'] ?? ('DIR-DISB-' . $lockedOrder->id . '-' . time());
            $note = $data['note'] ?? "Direct disbursement by Admin #{$adminUserId} for order #{$lockedOrder->order_number}";
            if ($amountReason !== '' && $payoutAmount > $calculatedProfit + 0.01) {
                $note .= " | Paid above calculated profit ৳{$calculatedProfit}: {$amountReason}";
            }

            // Find or create reseller settlement
            $resellerSettlement = OrderSettlement::firstOrCreate(
                [
                    'order_id' => $lockedOrder->id,
                    'settlement_type' => OrderSettlement::TYPE_RESELLER_PROFIT,
                ],
                [
                    'payable_user_id' => $lockedOrder->user_id,
                    'user_type' => 'dropshipper',
                    'gross_entitlement' => $payoutAmount,
                    'settleable_amount' => $payoutAmount,
                    'net_payable_amount' => $payoutAmount,
                    'currency' => 'BDT',
                    'status' => OrderSettlement::STATUS_PENDING,
                    'trx_id' => 'SETTLE-R-' . $lockedOrder->id . '-' . time(),
                ]
            );

            // Guard against double disbursement (e.g. a double-click, or a
            // retried request): if this settlement was already settled
            // before this call, refuse rather than crediting the wallet again.
            if ($resellerSettlement->status === OrderSettlement::STATUS_SETTLED) {
                throw new \InvalidArgumentException(
                    "Reseller profit for order #{$lockedOrder->order_number} was already disbursed "
                    . "(settled at {$resellerSettlement->settled_at}, trx {$resellerSettlement->settled_trx_id})."
                );
            }

            // Mark settlement settled
            $resellerSettlement->update([
                'settleable_amount' => $payoutAmount,
                'net_payable_amount' => $payoutAmount,
                'status' => OrderSettlement::STATUS_SETTLED,
                'settled_trx_id' => $trxId,
                'settled_at' => now(),
                'admin_note' => $note,
            ]);

            if ($paymentMethod === 'wallet') {
                // Credit to reseller wallet balance
                ResellerTransaction::create([
                    'reseller_id' => $lockedOrder->user_id,
                    'amount' => $payoutAmount,
                    'trx_id' => $trxId,
                    'trx_type' => 'credit',
                    'type' => 'order_settlement',
                    'source' => 'wallet',
                    'order_id' => $lockedOrder->id,
                    'ref_id' => $resellerSettlement->id,
                    'status' => 'completed',
                    'note' => "Dropshipper profit credited to wallet for order #{$lockedOrder->order_number} (Trx: {$trxId})",
                ]);
            } else {
                // Direct bank/MFS payout: create credit (earning) then direct transferred debit (payout)
                ResellerTransaction::create([
                    'reseller_id' => $lockedOrder->user_id,
                    'amount' => $payoutAmount,
                    'trx_id' => 'EARN-' . $trxId,
                    'trx_type' => 'credit',
                    'type' => 'order_settlement',
                    'source' => 'order',
                    'order_id' => $lockedOrder->id,
                    'ref_id' => $resellerSettlement->id,
                    'status' => 'completed',
                    'note' => "Dropshipper profit entitlement for order #{$lockedOrder->order_number}",
                ]);

                // Create transferred withdraw request
                $withdraw = WithdrawRequest::create([
                    'user_id' => $lockedOrder->user_id,
                    'amount' => $payoutAmount,
                    'reserved_amount' => 0.00,
                    'status' => 'transferred',
                    'payment_method' => $paymentMethod,
                    'bank_reference' => $trxId,
                    'transferred_at' => now(),
                    'note' => "Direct disbursement by Admin: {$note}",
                    'type' => 'direct_disbursement',
                ]);

                // Record debit in reseller transactions
                ResellerTransaction::create([
                    'reseller_id' => $lockedOrder->user_id,
                    'amount' => $payoutAmount,
                    'trx_id' => $trxId,
                    'trx_type' => 'debit',
                    'type' => 'withdraw',
                    'source' => $paymentMethod,
                    'order_id' => $lockedOrder->id,
                    'ref_id' => $withdraw->id,
                    'status' => 'completed',
                    'note' => "Direct payout transferred via {$paymentMethod} (Ref: {$trxId})",
                ]);

                // Record company cashbook debit
                Transaction::create([
                    'ref_id' => $withdraw->id,
                    'type' => 'reseller_withdraw',
                    'amount' => $payoutAmount,
                    'trx_id' => $trxId,
                    'trx_type' => 'debit',
                    'source' => $paymentMethod,
                    'status' => 'completed',
                    'note' => "Direct payout for dropshipper profit on order #{$lockedOrder->order_number} via {$paymentMethod} (Ref: {$trxId})",
                ]);
            }

            $result = [
                'success' => true,
                'message' => "Dropshipper profit of ৳{$payoutAmount} disbursed successfully via {$paymentMethod}.",
                'settlement' => $resellerSettlement,
                'breakdown' => $this->calculateOrderStakeBreakdown($lockedOrder),
            ];

            // Check if order can now transition to Completed (Status 9)
            $this->checkAndMarkOrderCompleted($lockedOrder);

            return $result;
        });
    }

    /**
     * Checks if all stakeholder settlements (CarryBee Courier, Dropshipper Profit, Supplier Product Price)
     * are completely settled, and if so, automatically transitions the order to Completed (Status 9).
     */
    public function checkAndMarkOrderCompleted(Order $order): bool
    {
        $currentStatus = (int) $order->status;
        // Only orders that are Delivered (6) or Carrybee Paid (10) can transition to Completed (9)
        if (!in_array($currentStatus, [6, 10])) {
            return false;
        }

        // Must be CarryBee paid if consignment exists
        $hasConsignment = (bool) ($order->has_consignment || !empty($order->consignment_id));
        if ($hasConsignment && !$order->is_carrybee_paid) {
            return false;
        }

        // Check Dropshipper settlement (if dropshipper is attached, settlement must exist and be settled)
        $hasReseller = !empty($order->user_id);
        $resellerSettlement = OrderSettlement::where('order_id', $order->id)
            ->where('settlement_type', OrderSettlement::TYPE_RESELLER_PROFIT)
            ->first();
        if ($hasReseller && (!$resellerSettlement || $resellerSettlement->status !== OrderSettlement::STATUS_SETTLED)) {
            return false;
        }

        // Check Supplier settlement (if vendor is attached, settlement must exist and be settled)
        $hasVendor = !empty($order->vendor_id);
        $supplierSettlement = OrderSettlement::where('order_id', $order->id)
            ->where('settlement_type', OrderSettlement::TYPE_SUPPLIER_PRODUCT_PRICE)
            ->first();
        if ($hasVendor && (!$supplierSettlement || $supplierSettlement->status !== OrderSettlement::STATUS_SETTLED)) {
            return false;
        }

        // All 3 stakeholder settlements are cleared! Transition to Completed (9)
        $order->status = 9;
        $order->save();

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status_id' => 9,
            'note' => 'All stakeholder settlements completed (CarryBee Courier, Dropshipper & Supplier). Order marked as Completed.',
            'changed_by' => null,
            'source' => OrderStatusHistory::SOURCE_SYSTEM,
        ]);

        return true;
    }

}
