<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Freelance marketplace: a dropshipper hiring a verified partner (phase 1: connect + monitor). */
class FreelanceHire extends Model
{
    public const STATUS_REQUESTED = 'requested';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CANCELLED = 'cancelled';
    public const OPEN_STATUSES = [self::STATUS_REQUESTED, self::STATUS_ACTIVE];

    public const MODE_CONNECT = 'connect';

    /** Active hire with no progress update for this many days is flagged for admins. */
    public const QUIET_DAYS = 3;

    protected $fillable = [
        'dropshipper_id', 'freelancer_id', 'service_id', 'mode', 'skill', 'title', 'brief', 'budget_note', 'status',
        'decline_reason', 'cancel_reason', 'cancelled_by', 'accepted_at', 'completed_at', 'cancelled_at',
        'last_update_at', 'rating', 'review', 'reviewed_at',
    ];

    protected $casts = [
        'accepted_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'last_update_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'rating' => 'integer',
    ];

    protected $appends = ['is_quiet'];

    public function dropshipper()
    {
        return $this->belongsTo(User::class, 'dropshipper_id');
    }

    public function freelancer()
    {
        return $this->belongsTo(User::class, 'freelancer_id');
    }

    public function updates()
    {
        return $this->hasMany(FreelanceHireUpdate::class, 'hire_id');
    }

    /** Active, and no progress update for QUIET_DAYS days (counted from acceptance when none yet). */
    public function getIsQuietAttribute(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }
        $since = $this->last_update_at ?? $this->accepted_at;

        return $since !== null && $since->lt(now()->subDays(self::QUIET_DAYS));
    }
}
