<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    // 12 Return in Transit is also non-payable; see CarrybeeWebhookService (order.paid).
    public const CARRYBEE_NON_PAYABLE_STATUSES = [7, 8, 11];
    public const DROPSHIPPER_COMPLETED_STATUSES = [9, 10];
    public const STATUS_CANCELLED = 7;
    public const STATUS_PENDING = 1;

    /**
     * Which orders a vendor may see (vendor order list and vendor product history use the same rule):
     * - never Pending: the admin has not confirmed and assigned it to the vendor yet;
     * - Cancelled only if it had already reached the courier (has a consignment).
     * Works on Eloquent and plain query builders; $table is the orders table name or alias.
     */
    public static function applyVendorVisibility(
        \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query,
        string $table = 'orders'
    ): void {
        $query->where("{$table}.status", '!=', self::STATUS_PENDING)
            ->where(function ($q) use ($table) {
                $q->where("{$table}.status", '!=', self::STATUS_CANCELLED)
                    ->orWhereExists(fn ($d) => $d->selectRaw('1')
                        ->from('delivery_assigned_infos')
                        ->whereColumn('delivery_assigned_infos.order_id', "{$table}.id")
                        ->whereRaw("TRIM(delivery_assigned_infos.consignment_id) <> ''"))
                    ->orWhereExists(fn ($w) => $w->selectRaw('1')
                        ->from('carrybee_webhook_events')
                        ->whereColumn('carrybee_webhook_events.order_id', "{$table}.id")
                        ->whereRaw("TRIM(carrybee_webhook_events.consignment_id) <> ''"));
            });
    }

    // Internal admin note fields: hidden by default, made visible only for admins.
    public const ADMIN_NOTE_FIELDS = ['admin_note', 'admin_note_updated_by', 'admin_note_updated_at'];

    protected $hidden = ['marketer_client_id', 'admin_note', 'admin_note_updated_by', 'admin_note_updated_at'];

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (!array_key_exists('marketer_client_id', $order->getAttributes())) {
                $order->marketer_client_id = MarketerClient::attributionFor($order->user_id);
            }
        });

        // Partner stores (AddaBuy etc.) hear about their orders' status changes.
        static::updated(function (Order $order) {
            if ($order->wasChanged('status') || $order->wasChanged('payment_status')) {
                \App\Service\PartnerWebhookService::orderStatusChanged($order);
            }
            // Nursing funnel: first delivered order / 5 completed orders move the dropshipper on.
            if ($order->wasChanged('status')) {
                \App\Service\NursingService::onOrderStatusChanged($order);
                // Facebook Pixel phase 2: tell the reseller's Pixel a landing page order was delivered.
                \App\Service\MetaConversionsService::onOrderStatusChanged($order);
            }
        });
    }

    protected $fillable = [
        'user_id',
        'order_number',

        'status',
        'payment_status',

        'customer_name',
        'customer_phone',
        'shipping_address',

        'zone',
        'district',
        'area',
        'lat',
        'lon',

        'subtotal',
        'reseller_price',
        'shipping_fee',
        'discount',
        'total',
        'reseller_profit',
        'vendor_id',

        'advance_amount',
        'advance_status',
        'advance_recipient',
        'advance_payment_method',
        'advance_trx_id',
        'advance_sender_phone',
        'advance_verified_at',
        'advance_verified_by',
        'advance_admin_note',
        'remaining_cod',
        'courier_account_owner',
        'actual_courier_fee',
        'actual_cod_fee',
        'actual_courier_cost',
        'courier_cost_confirmed',
        'courier_net_payout',
        'courier_payout_status',
        'carrybee_invoice_id',
        'carrybee_paid_at',
        'carrybee_disbursed_to',
        'carrybee_reconciled_at',

        'note',
        'admin_note',
        'admin_note_updated_by',
        'admin_note_updated_at',
    ];

    protected $casts = [
        'subtotal' => 'float',
        'shipping_fee' => 'float',
        'discount' => 'float',
        'total' => 'float',
        'reseller_profit' => 'float',
        'advance_amount' => 'float',
        'advance_verified_at' => 'datetime',
        'remaining_cod' => 'float',
        'actual_courier_fee' => 'float',
        'actual_cod_fee' => 'float',
        'actual_courier_cost' => 'float',
        'courier_cost_confirmed' => 'boolean',
        'courier_net_payout' => 'float',
        'carrybee_paid_at' => 'datetime',
        'carrybee_reconciled_at' => 'datetime',
        'admin_note_updated_at' => 'datetime',
        'lat' => 'float',
        'lon' => 'float',
    ];

    protected $appends = [
        'has_consignment',
        'is_editable',
        'consignment_id',
        'is_carrybee_paid',
    ];

    /**
     * Orders loaded with a few columns (e.g. `order:id,order_number`) are summaries
     * inside another record. The computed fields above need `status` and run a query
     * per order, so they are left out for those rows instead of crashing.
     */
    public function toArray()
    {
        if ($this->exists && !array_key_exists('status', $this->attributes)) {
            return (clone $this)->setAppends([])->toArrayWithoutAppendGuard();
        }

        return parent::toArray();
    }

    private function toArrayWithoutAppendGuard(): array
    {
        return parent::toArray();
    }

    /**
     * Order belongs to a customer
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }
    
    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id', 'id');
    }
    
    public function status()
    {
        return $this->belongsTo(OrderStatus::class, 'status', 'id');
    }

    public function orderStatus()
    {
        return $this->belongsTo(OrderStatus::class, 'status', 'id');
    }
    
    public function deliveryMan()
    {
        return $this->hasOne(AssignDeliveryMan::class, 'order_id')
            ->where('status', 'assigned');
    }
    public function deliveryInformation()
    {
        return $this->hasOne(DeliveryAssignedInfo::class, 'order_id');
    
    }

    /**
     * Order has many order items (the truth)
     */
    public function items()
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }
    public function statusHistory()
    {
        return $this->hasMany(OrderStatusHistory::class, 'order_id')
        ->orderBy('created_at', 'desc');
    }
    public function carryBeeDraft()
    {
        return $this->hasOne(CarryBeeOrderCreateForm::class, 'order_id');
        
    }

    public function settlements()
    {
        return $this->hasMany(OrderSettlement::class, 'order_id');
    }

    public function accountingLedgers()
    {
        return $this->hasMany(OrderAccountingLedger::class, 'order_id');
    }

    /**
     * The order's advance payment wallet record (reseller_transactions.type = 'order_advance').
     *
     * An order can hold up to two such rows (the unique index is order_id + type + trx_type):
     * an MFS submission (credit) and a wallet payment (debit). When a wallet payment
     * supersedes a pending MFS one, the MFS row is marked rejected and the debit row is
     * newer, so the latest row by id is always the current one.
     */
    public function advanceTransaction()
    {
        return $this->hasOne(ResellerTransaction::class, 'order_id')
            ->ofMany(['id' => 'max'], function ($query) {
                $query->where('type', 'order_advance');
            });
    }

    /**
     * The advance release/refund wallet record (reseller_transactions.type = 'advance_refund').
     * Created once by OrderAccountingService::refundOrderAdvance() when the order is delivered
     * (advance released) or cancelled (advance refunded). advance_status stays 'approved'
     * afterwards, so this row is the only signal that the advance is no longer held.
     */
    public function advanceRefundTransaction()
    {
        return $this->hasOne(ResellerTransaction::class, 'order_id')
            ->ofMany(['id' => 'max'], function ($query) {
                $query->where('type', 'advance_refund');
            });
    }

    /**
     * Determines whether an actual delivery consignment has been created or linked to this order.
     */
    public function hasConsignment(): bool
    {
        if (!empty($this->attributes['consignment_id'])) {
            return true;
        }

        if ($this->relationLoaded('deliveryInformation') && !empty($this->deliveryInformation?->consignment_id)) {
            return true;
        }

        $assignedExists = DeliveryAssignedInfo::where('order_id', $this->id)
            ->whereNotNull('consignment_id')
            ->where('consignment_id', '!=', '')
            ->exists();

        if ($assignedExists) {
            return true;
        }

        if (class_exists(CarrybeeWebhookEvent::class)) {
            $webhookExists = CarrybeeWebhookEvent::where('order_id', $this->id)
                ->whereNotNull('consignment_id')
                ->where('consignment_id', '!=', '')
                ->exists();

            if ($webhookExists) {
                return true;
            }
        }

        return false;
    }

    /**
     * An order is editable only if no consignment has actually been created or linked to it.
     */
    public function isEditable(): bool
    {
        return !$this->hasConsignment();
    }

    /**
     * Resolves the linked consignment ID if present.
     */
    public function getConsignmentId(): ?string
    {
        if (!empty($this->attributes['consignment_id'])) {
            return (string) $this->attributes['consignment_id'];
        }

        if ($this->relationLoaded('deliveryInformation') && !empty($this->deliveryInformation?->consignment_id)) {
            return (string) $this->deliveryInformation->consignment_id;
        }

        $consignmentId = DeliveryAssignedInfo::where('order_id', $this->id)
            ->whereNotNull('consignment_id')
            ->where('consignment_id', '!=', '')
            ->value('consignment_id');

        if ($consignmentId) {
            return (string) $consignmentId;
        }

        if (class_exists(CarrybeeWebhookEvent::class)) {
            $eventConsignment = CarrybeeWebhookEvent::where('order_id', $this->id)
                ->whereNotNull('consignment_id')
                ->where('consignment_id', '!=', '')
                ->value('consignment_id');

            if ($eventConsignment) {
                return (string) $eventConsignment;
            }
        }

        return null;
    }

    public function getHasConsignmentAttribute(): bool
    {
        return $this->hasConsignment();
    }

    public function getIsEditableAttribute(): bool
    {
        return $this->isEditable();
    }

    public function getConsignmentIdAttribute(): ?string
    {
        return $this->getConsignmentId();
    }

    public function getIsCarrybeePaidAttribute(): bool
    {
        // Cancelled or returned orders can never be CarryBee paid. Status 10
        // ("Carrybee Paid") must NOT be in this list - it's the status this
        // very flag is about, and excluding it here permanently forced this
        // accessor false (and blocked checkAndMarkOrderCompleted()) the moment
        // an order actually became CarryBee-paid.
        if (in_array((int) $this->status, self::CARRYBEE_NON_PAYABLE_STATUSES, true)) {
            return false;
        }

        // Must have an actual CarryBee consignment / delivery assignment
        if (!$this->hasConsignment()) {
            return false;
        }

        // Must have an actual CarryBee invoice ID or webhook paid_at timestamp
        $hasCarrybeeInvoice = !empty($this->attributes['carrybee_invoice_id'])
            || ($this->relationLoaded('deliveryInformation') && !empty($this->deliveryInformation?->carrybee_invoice_id));

        $hasCarrybeePaidAt = !empty($this->carrybee_paid_at)
            || ($this->relationLoaded('deliveryInformation') && !empty($this->deliveryInformation?->carrybee_paid_at));

        return $hasCarrybeeInvoice || $hasCarrybeePaidAt;
    }

    public function getCarrybeeInvoiceIdAttribute(): ?string
    {
        if (!empty($this->attributes['carrybee_invoice_id'])) {
            return (string) $this->attributes['carrybee_invoice_id'];
        }

        if ($this->relationLoaded('deliveryInformation') && !empty($this->deliveryInformation?->carrybee_invoice_id)) {
            return (string) $this->deliveryInformation->carrybee_invoice_id;
        }

        return null;
    }
}
