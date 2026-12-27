<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ad spend on the marketer's card for one hire, with a screenshot. Only approved spend is charged and paid. */
class FreelanceHireSpend extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    protected $fillable = ['hire_id', 'user_id', 'usd', 'dollar_rate', 'base_rate', 'charge', 'cost', 'spent_on', 'image', 'note', 'status', 'reject_reason', 'reviewed_by', 'reviewed_at'];

    protected $casts = ['usd' => 'float', 'dollar_rate' => 'float', 'base_rate' => 'float', 'charge' => 'float', 'cost' => 'float', 'spent_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime'];
}
