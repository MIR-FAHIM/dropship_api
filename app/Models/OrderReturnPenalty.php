<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Return charges CarryBee took for a returned parcel (charges − cash collected), and who carries them.
 * payer null = not decided yet. See OrderAccountingService::calculateOrderStakeBreakdown().
 */
class OrderReturnPenalty extends Model
{
    public const PAYERS = ['vendor', 'admin', 'dropshipper'];

    protected $fillable = ['order_id', 'amount', 'received_amount', 'payer', 'note', 'decided_by', 'decided_at'];

    protected $casts = [
        'amount' => 'float',
        'received_amount' => 'float',
        'decided_at' => 'datetime',
    ];

    /** What the dropshipper still has to give (payer = dropshipper). See ReturnChargeReceiptService. */
    public function outstanding(): float
    {
        return max(0.0, round((float) $this->amount - (float) $this->received_amount, 2));
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
