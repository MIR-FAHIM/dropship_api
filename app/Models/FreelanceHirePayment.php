<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Money ResellerBrain gave a marketer for a hire (before or after the work), or money the marketer gave back. */
class FreelanceHirePayment extends Model
{
    public const OUT = 'out';
    public const BACK = 'back';
    public const METHODS = ['bkash', 'nagad', 'rocket', 'bank', 'cash'];

    protected $fillable = ['hire_id', 'marketer_id', 'direction', 'amount', 'method', 'trx_id', 'note', 'paid_at', 'created_by', 'voided_at', 'voided_by', 'slip'];

    /** The slip is on the private disk: MarketerPayoutController opens it. */
    protected $hidden = ['slip'];

    protected $casts = ['amount' => 'float', 'paid_at' => 'datetime', 'voided_at' => 'datetime'];

    /** + given to the marketer, − given back. */
    public function signed(): float
    {
        return $this->direction === self::BACK ? -$this->amount : $this->amount;
    }
}
