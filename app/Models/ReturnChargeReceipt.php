<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Return charges a dropshipper has given to the admin. See ReturnChargeReceiptService. */
class ReturnChargeReceipt extends Model
{
    public const STATUS_RECEIVED = 'received';
    public const STATUS_UNDONE = 'undone';

    /** "wallet" is taken from the dropshipper's ResellerBrain balance; the others are real money coming in. */
    public const METHODS = ['bkash', 'nagad', 'rocket', 'bank_transfer', 'cash', 'wallet'];

    protected $fillable = [
        'dropshipper_id', 'amount', 'payment_method', 'trx_id', 'note', 'orders', 'status',
        'received_at', 'received_by', 'undone_at', 'undone_by', 'undo_reason',
    ];

    protected $casts = [
        'amount' => 'float',
        'orders' => 'array',
        'received_at' => 'datetime',
        'undone_at' => 'datetime',
    ];

    public function dropshipper()
    {
        return $this->belongsTo(User::class, 'dropshipper_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function undoer()
    {
        return $this->belongsTo(User::class, 'undone_by');
    }
}
