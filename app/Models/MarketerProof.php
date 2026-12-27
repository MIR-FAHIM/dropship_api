<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A screenshot an ad expert uploads as proof. Dropshippers see it only after an admin approved it. */
class MarketerProof extends Model
{
    public const KINDS = ['spend', 'result', 'running'];
    public const CAMPAIGN_TYPES = ['purchase', 'message'];
    public const METRICS = ['spend_usd', 'roas', 'cpa', 'ctr', 'results'];

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    /** Most screenshots one expert can have. */
    public const MAX_PER_PARTNER = 40;

    protected $fillable = ['user_id', 'kind', 'account_no', 'image', 'niche', 'campaign_type', 'metrics', 'caption',
        'status', 'reject_reason', 'reviewed_by', 'reviewed_at'];

    protected $casts = ['metrics' => 'array', 'account_no' => 'integer', 'reviewed_at' => 'datetime'];

    public function partner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
