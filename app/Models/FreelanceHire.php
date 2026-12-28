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

    /** Money of an ad job, see App\Service\HireMoney. null: nothing locked. */
    public const MONEY_LOCKED = 'locked';
    public const MONEY_SETTLED = 'settled';

    protected $fillable = [
        'dropshipper_id', 'freelancer_id', 'service_id', 'mode', 'skill', 'title', 'brief', 'budget_note', 'preferred_time', 'status',
        'decline_reason', 'cancel_reason', 'cancelled_by', 'accepted_at', 'completed_at', 'cancelled_at',
        'last_update_at', 'rating', 'review', 'reviewed_at', 'quote',
        'details', 'assign_status', 'assign_note', 'requested_expert_id', 'offer',
        'money_status', 'locked_ads', 'locked_fee', 'charged_ads', 'charged_fee', 'money', 'settled_at', 'stop_requested_at', 'stop_reason', 'work_done_at',
    ];

    /** Base rates, our markup, page links and who has the job: only hireDetail() and the lists decide who sees what of it. */
    protected $hidden = ['quote', 'offer', 'details', 'assign_status', 'assign_note', 'requested_expert_id',
        'money_status', 'locked_ads', 'locked_fee', 'charged_ads', 'charged_fee', 'money', 'settled_at', 'stop_requested_at', 'stop_reason'];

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
        'money' => 'array',
        'locked_ads' => 'float',
        'locked_fee' => 'float',
        'charged_ads' => 'float',
        'charged_fee' => 'float',
        'settled_at' => 'datetime',
        'stop_requested_at' => 'datetime',
        'work_done_at' => 'datetime',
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

    /** Requests the admin still has to give to an expert. */
    public function scopeToAssign($q)
    {
        return $q->where('mode', self::MODE_ADMIN)->whereIn('status', self::OPEN_STATUSES)
            ->where(fn ($w) => $w->whereNull('assign_status')->orWhereIn('assign_status', [self::ASSIGN_DECLINED, self::ASSIGN_PRICE_REFUSED]));
    }

    /** Ad jobs whose money waits for the admin: a stop request or ad spend to check. */
    public function scopeMoneyWork($q)
    {
        return $q->where('money_status', self::MONEY_LOCKED)->where(fn ($w) => $w->whereNotNull('stop_requested_at')
            ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('freelance_hire_spends')->whereColumn('freelance_hire_spends.hire_id', 'freelance_hires.id')->where('freelance_hire_spends.status', FreelanceHireSpend::PENDING)));
    }

    public function isViaAdmin(): bool
    {
        return $this->mode === self::MODE_ADMIN;
    }

    public function lockedTotal(): float
    {
        return round($this->locked_ads + $this->locked_fee, 2);
    }

    /** Rows with money that is locked in a dropshipper's wallet. Empty until the migration has run, so wallets keep working during a deploy. */
    public static function lockedMoney(): \Illuminate\Database\Eloquent\Builder
    {
        static $ready = false;
        $ready = $ready || \Illuminate\Support\Facades\Schema::hasColumn('freelance_hires', 'money_status');

        return $ready ? self::where('money_status', self::MONEY_LOCKED) : self::whereRaw('1 = 0');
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

    public function spends()
    {
        return $this->hasMany(FreelanceHireSpend::class, 'hire_id');
    }

    public function payments()
    {
        return $this->hasMany(FreelanceHirePayment::class, 'hire_id');
    }

    public function updates()
    {
        return $this->hasMany(FreelanceHireUpdate::class, 'hire_id');
    }

    /** Active, and no progress update for QUIET_DAYS days (counted from acceptance when none yet). */
    public function getIsQuietAttribute(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE || $this->work_done_at || ($this->isViaAdmin() && $this->assign_status !== self::ASSIGN_ACCEPTED)) { // no expert in the system who could post one
            return false;
        }
        $since = $this->last_update_at ?? $this->accepted_at;

        return $since !== null && $since->lt(now()->subDays(self::QUIET_DAYS));
    }
}
