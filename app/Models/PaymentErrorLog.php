<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A failed wallet recharge or order advance payment (see LogPaymentErrors middleware). */
class PaymentErrorLog extends Model
{
    public $timestamps = false;

    public const CONTEXTS = [
        'recharge_request' => 'Wallet recharge request',
        'recharge_approve' => 'Recharge approve (admin)',
        'recharge_reject' => 'Recharge reject (admin)',
        'advance_pay' => 'Reliability balance payment',
        'advance_approve' => 'Advance approve (admin)',
        'advance_reject' => 'Advance reject (admin)',
        'advance_from_wallet' => 'Deposit from wallet (admin)',
        'checkout_advance' => 'Checkout with advance',
    ];

    protected $fillable = [
        'user_id', 'context', 'level', 'status_code', 'message', 'errors', 'order_id', 'topup_id', 'trx_id',
        'amount', 'payment_method', 'url', 'method', 'ip_address', 'user_agent', 'request_data', 'created_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'status_code' => 'integer',
        'order_id' => 'integer',
        'topup_id' => 'integer',
        'amount' => 'float',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
