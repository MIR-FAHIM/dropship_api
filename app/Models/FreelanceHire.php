<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Freelance marketplace: a dropshipper hiring a verified partner. New requests go through the admin. */
class FreelanceHire extends Model
{
    public const STATUS_REQUESTED = 'requested';
    public const STATUS_CONTACTED = 'contacted'; // the admin is talking with both sides
    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CANCELLED = 'cancelled';
    public const OPEN_STATUSES = [self::STATUS_REQUESTED, self::STATUS_CONTACTED, self::STATUS_ACTIVE];

    /** Statuses an admin can choose for a request that came to them. */
    public const ADMIN_STATUSES = [self::STATUS_REQUESTED, self::STATUS_CONTACTED, self::STATUS_ACTIVE, self::STATUS_COMPLETED, self::STATUS_DECLINED];

    /** Older direct jobs: the expert accepts, then both see each other's contact. */
    public const MODE_CONNECT = 'connect';
    /** The request goes to the admin, who arranges the work. The expert does not see it. */
    public const MODE_ADMIN = 'admin';

    /** Active hire with no progress update for this many days is flagged for admins. */
    public const QUIET_DAYS = 3;

    protected $fillable = [
        'dropshipper_id', 'freelancer_id', 'service_id', 'mode', 'skill', 'title', 'brief', 'budget_note', 'preferred_time', 'status',
        'decline_reason', 'cancel_reason', 'cancelled_by', 'accepted_at', 'completed_at', 'cancelled_at',
        'last_update_at', 'rating', 'review', 'reviewed_at', 'quote',
    ];

    /** Has the expert's base rate and our markup: only hireDetail() decides who sees what of it. */
    protected $hidden = ['quote'];

    protected $casts = [
        'accepted_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'last_update_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'rating' => 'integer',
        'quote' => 'array',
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

    public function service()
    {
        return $this->belongsTo(MarketerService::class, 'service_id');
    }

    public function isViaAdmin(): bool
    {
        return $this->mode === self::MODE_ADMIN;
    }

    public function updates()
    {
        return $this->hasMany(FreelanceHireUpdate::class, 'hire_id');
    }

    /** Active, and no progress update for QUIET_DAYS days (counted from acceptance when none yet). */
    public function getIsQuietAttribute(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE || $this->isViaAdmin()) { // only direct jobs get progress updates from the expert
            return false;
        }
        $since = $this->last_update_at ?? $this->accepted_at;

        return $since !== null && $since->lt(now()->subDays(self::QUIET_DAYS));
    }
}
