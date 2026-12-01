<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A click on "Continue to Checkout" in the quick order modal (see CheckoutAttemptController). */
class CheckoutAttempt extends Model
{
    public const OUTCOME_CONTINUED = 'continued';
    public const OUTCOME_BLOCKED = 'blocked';

    protected $fillable = [
        'uid', 'user_id', 'source', 'outcome', 'block_reason', 'product_id', 'product_name', 'attribute_label',
        'quantity', 'collection_amount', 'delivery_charge', 'estimated_profit', 'district_name', 'thana_name',
        'requires_advance', 'order_id', 'ordered_at', 'ip_address', 'user_agent',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'product_id' => 'integer',
        'quantity' => 'integer',
        'collection_amount' => 'float',
        'delivery_charge' => 'float',
        'estimated_profit' => 'float',
        'requires_advance' => 'boolean',
        'order_id' => 'integer',
        'ordered_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** Checkout placed an order from this attempt: link it (only the same dropshipper's own attempt). */
    public static function markOrdered(?string $uid, Order $order): void
    {
        $uid = trim((string) $uid);
        if ($uid === '') {
            return;
        }
        static::where('uid', $uid)
            ->where('user_id', $order->user_id)
            ->whereNull('order_id')
            ->update(['order_id' => $order->id, 'ordered_at' => now()]);
    }
}
