<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletTopup extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'order_id', // set when this recharge covers the missing part of an order's reliability deposit
        'hire_id', // set when an admin recorded it for an ad job
        'amount',
        'charge', // of the payment method, on top of the amount; never goes into the wallet (App\Service\DepositCharge)
        'charge_rule',
        'payment_method',
        'collected_outside', // paid outside the website; an admin recorded it
        'sender_phone',
        'trx_id',
        'receipt_image',
        'status',
        'approved_by',
        'approved_at',
        'admin_note',
    ];

    protected $casts = [
        'amount' => 'float',
        'charge' => 'float',
        'user_id' => 'integer',
        'order_id' => 'integer',
        'hire_id' => 'integer',
        'collected_outside' => 'boolean',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
