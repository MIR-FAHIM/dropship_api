<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A dropshipper the team asked to run a campaign with a product (product command center, phase 3). */
class ProductCampaignDropshipper extends Model
{
    public const STATUSES = ['invited', 'agreed', 'running', 'stopped'];

    /** What the dropshipper can answer on the dashboard: will run ads, needs help, ads are on, not interested. */
    public const ANSWERS = ['run', 'help', 'running', 'no'];

    protected $fillable = ['product_id', 'user_id', 'status', 'note', 'sent_count', 'last_sent_at', 'status_changed_at', 'added_by', 'seen_at', 'answer', 'answered_at'];

    protected $casts = [
        'user_id' => 'integer',
        'sent_count' => 'integer',
        'last_sent_at' => 'datetime',
        'status_changed_at' => 'datetime',
        'seen_at' => 'datetime',
        'answered_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
