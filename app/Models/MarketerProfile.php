<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Partner Portal F8: a marketer's application/profile and level.
 * Level rule (demo): "pro" (Upper Level) if ad spend ≥ $10,000 or campaigns ≥ 100, else "mid".
 */
class MarketerProfile extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    public const LEVEL_PRO = 'pro';
    public const LEVEL_MID = 'mid';

    public const NICHES = ['gadgets_electronics', 'fashion_beauty', 'home_kitchen', 'health_lifestyle', 'kids_toys', 'general'];
    public const CAMPAIGN_TYPES = ['purchase_website', 'messenger', 'tiktok_shop', 'mixed'];

    /** Freelance marketplace skill types. */
    public const SKILLS = ['ad_marketer', 'graphic_designer', 'video_editor', 'page_manager', 'content_writer'];

    protected $fillable = [
        'user_id', 'avatar', 'agency_logo', 'whatsapp', 'facebook_page', 'portfolio_url',
        'ad_spend_usd', 'campaigns_run', 'niche', 'campaign_type', 'campaign_screenshot',
        'level', 'level_source', 'application_status', 'rejection_reason', 'reviewed_by', 'reviewed_at',
        'headline', 'bio', 'skills', 'services', 'freelance_listed',
        'display_name', 'experience_years', 'platforms', 'tracking', 'capabilities', 'fee_model', 'fee_flat', 'fee_slabs', 'base_dollar_rate',
        'min_daily_budget_usd', 'launch_hours_min', 'launch_hours_max', 'scaling_note',
    ]; // markup and checked ad spend are set by admins only (forceFill)

    protected $casts = [
        'ad_spend_usd' => 'float',
        'campaigns_run' => 'integer',
        'reviewed_at' => 'datetime',
        'skills' => 'array',
        'services' => 'array',
        'freelance_listed' => 'boolean',
        'freelance_verified_at' => 'datetime',
        'experience_years' => 'integer',
        'platforms' => 'array',
        'tracking' => 'array',
        'capabilities' => 'array',
        'fee_flat' => 'float',
        'fee_slabs' => 'array',
        'base_dollar_rate' => 'float',
        'dollar_markup' => 'float',
        'fee_markup_percent' => 'float',
        'min_daily_budget_usd' => 'float',
        'launch_hours_min' => 'integer',
        'launch_hours_max' => 'integer',
        'verified_spend_usd' => 'float',
        'mask_identity' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Ad experts a dropshipper may see: approved, listed, verified, not blocked, profile filled in. */
    public function scopeVisibleAdExpert($q)
    {
        return $q->where('application_status', self::STATUS_APPROVED)->where('freelance_listed', true)->whereNotNull('freelance_verified_at')
            ->whereNotNull('display_name')->whereNotNull('base_dollar_rate')->whereJsonContains('skills', 'ad_marketer')
            ->whereHas('user', fn ($u) => $u->where('user_type', 'marketer')->where('banned', 0));
    }

    public static function levelFor(float $adSpendUsd, int $campaigns): string
    {
        return $adSpendUsd >= 10000 || $campaigns >= 100 ? self::LEVEL_PRO : self::LEVEL_MID;
    }

    /** Recalculate the level from the numbers, unless an admin set it by hand. */
    public function applyAutoLevel(): void
    {
        if ($this->level_source !== 'admin') {
            $this->level = self::levelFor((float) $this->ad_spend_usd, (int) $this->campaigns_run);
        }
    }
}
