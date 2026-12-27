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
    /** The request goes to the admin. An expert sees it only while the admin has given them the job. */
    public const MODE_ADMIN = 'admin';

    /** Active hire with no progress update for this many days is flagged for admins. */
    public const QUIET_DAYS = 3;

    /** Who does the work (mode = admin). null: no one yet. */
    public const ASSIGN_PRICE = 'price';                 // another expert has another price: the dropshipper must agree first
    public const ASSIGN_PRICE_REFUSED = 'price_refused';
    public const ASSIGN_OFFERED = 'offered';             // the expert can accept or decline
    public const ASSIGN_ACCEPTED = 'accepted';
    public const ASSIGN_DECLINED = 'declined';
    public const WITH_EXPERT = [self::ASSIGN_OFFERED, self::ASSIGN_ACCEPTED];

    protected $fillable = [
        'dropshipper_id', 'freelancer_id', 'service_id', 'mode', 'skill', 'title', 'brief', 'budget_note', 'preferred_time', 'status',
        'decline_reason', 'cancel_reason', 'cancelled_by', 'accepted_at', 'completed_at', 'cancelled_at',
        'last_update_at', 'rating', 'review', 'reviewed_at', 'quote',
        'details', 'assign_status', 'assign_note', 'requested_expert_id', 'offer',
    ];

    /** Base rates, our markup, page links and who has the job: only hireDetail() and the lists decide who sees what of it. */
    protected $hidden = ['quote', 'offer', 'details', 'assign_status', 'assign_note', 'requested_expert_id'];

    protected $casts = [
        'accepted_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'last_update_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'rating' => 'integer',
        'quote' => 'array',
        'offer' => 'array',
        'details' => 'array',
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

    /** The expert has this job from the admin now (offered or accepted). */
    public function isWithExpert(): bool
    {
        return $this->isViaAdmin() && in_array($this->assign_status, self::WITH_EXPERT, true);
    }

    /** The expert the dropshipper asked for, also when someone else does the work. */
    public function askedExpertId(): int
    {
        return (int) ($this->requested_expert_id ?? $this->freelancer_id);
    }

    /** Requests where the dropshipper asked for this expert. */
    public function scopeAskedFor($q, array $expertIds)
    {
        return $q->where(fn ($w) => $w->whereIn('requested_expert_id', $expertIds)
            ->orWhere(fn ($n) => $n->whereNull('requested_expert_id')->whereIn('freelancer_id', $expertIds)));
    }

    public function logs()
    {
        return $this->hasMany(FreelanceHireLog::class, 'hire_id');
    }

    public function updates()
    {
        return $this->hasMany(FreelanceHireUpdate::class, 'hire_id');
    }

    /** Active, and no progress update for QUIET_DAYS days (counted from acceptance when none yet). */
    public function getIsQuietAttribute(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE || ($this->isViaAdmin() && $this->assign_status !== self::ASSIGN_ACCEPTED)) { // no expert in the system who could post one
            return false;
        }
        $since = $this->last_update_at ?? $this->accepted_at;

        return $since !== null && $since->lt(now()->subDays(self::QUIET_DAYS));
    }
}
