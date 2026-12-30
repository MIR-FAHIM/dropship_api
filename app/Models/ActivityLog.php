<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ActivityLog extends Model
{
    /** First API request of the day for a user (from ApiTokenAuth). */
    public const APP_ACTIVE = 'app_active';
    /** User clicked WhatsApp / call / email / sent the contact form. */
    public const CONTACT_CLICK = 'contact_click';

    /**
     * Someone arrived through the Take Care link (sent on WhatsApp). subject = the step reached,
     * meta.visitor = a random id of that browser, meta.guest = was not logged in when they arrived.
     */
    public const TAKE_CARE_LINK = 'take_care_link';
    public const TAKE_CARE_STEPS = ['opened', 'logged_in', 'form_started', 'submitted', 'already_submitted'];

    /** A visitor without a login opened the website: once per browser per Dhaka day. subject = first page. */
    public const SITE_VISIT = 'site_visit';
    /** A marketer or supplier opened a page of their panel (dropshipper pages are in activity_events). */
    public const PANEL_PAGE = 'panel_page';
    /** A product went into a cart; cart_items forgets it once the order is placed. subject = product name. */
    public const CART_ADD = 'cart_add';

    /** Actions the public /activity/track endpoint accepts. */
    public const TRACKABLE = [self::CONTACT_CLICK, self::TAKE_CARE_LINK, self::SITE_VISIT, self::PANEL_PAGE];
    /** A visit with its marketing channel. Kept in marketing_visits, not in this table. */
    public const CHANNEL_VISIT = 'channel_visit';
    public const CONTACT_CHANNELS = ['whatsapp', 'call', 'email', 'contact_form', 'messenger'];

    public $timestamps = false;

    protected $fillable = ['user_id', 'user_type', 'action', 'subject', 'meta', 'ip', 'created_at'];

    protected $casts = [
        'user_id' => 'integer',
        'meta' => 'array',
        'created_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Write one activity row. Never throws: a logging problem must not break
     * the real request.
     */
    public static function record(string $action, ?User $user = null, ?Request $request = null, ?string $subject = null, array $meta = []): void
    {
        try {
            static::create([
                'user_id' => $user?->id,
                'user_type' => $user?->user_type,
                'action' => Str::limit($action, 50, ''),
                'subject' => $subject !== null ? Str::limit($subject, 100, '') : null,
                'meta' => $meta ?: null,
                'ip' => $request?->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Activity log write failed: '.$e->getMessage(), ['action' => $action]);
        }
    }
}
