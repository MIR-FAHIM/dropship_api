<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Daily ad results of one job: screenshots and numbers. The dropshipper sees it after an admin checked that no contact is in the picture. */
class FreelanceHireReport extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const METRICS = ['spend_usd', 'reach', 'clicks', 'results', 'cost_per_result', 'roas'];
    public const MAX_IMAGES = 5;

    protected $fillable = ['hire_id', 'user_id', 'report_date', 'images', 'note', 'spend_usd', 'reach', 'clicks', 'results', 'cost_per_result', 'roas',
        'status', 'reject_reason', 'reviewed_by', 'reviewed_at'];

    protected $casts = ['images' => 'array', 'report_date' => 'date:Y-m-d', 'spend_usd' => 'float', 'reach' => 'integer', 'clicks' => 'integer',
        'results' => 'integer', 'cost_per_result' => 'float', 'roas' => 'float', 'reviewed_at' => 'datetime'];

    public function hire()
    {
        return $this->belongsTo(FreelanceHire::class, 'hire_id');
    }
}
