<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One dropshipper's place in the nursing funnel (see NursingService). */
class NursingCase extends Model
{
    public const STAGE_SETUP = 'setup';
    public const STAGE_REVIEW = 'review';
    public const STAGE_INITIAL = 'initial_working';
    public const STAGE_FIRST_ORDER = 'first_order';
    public const STAGE_PROFESSIONAL = 'professional';
    public const STAGE_PAUSED = 'paused';
    public const STAGE_DROPPED = 'dropped';

    /** Funnel order (paused / dropped sit outside it). */
    public const FUNNEL = ['setup', 'review', 'initial_working', 'first_order', 'professional'];
    public const STAGES = ['setup', 'review', 'initial_working', 'first_order', 'professional', 'paused', 'dropped'];

    protected $fillable = [
        'user_id', 'lead_id', 'stage', 'previous_stage', 'entered_via', 'assigned_to', 'answers', 'form_submitted_at',
        'score', 'score_band', 'flags', 'facebook_page_links', 'ecommerce_link', 'tasks', 'stage_note',
        'stage_changed_at', 'first_order_at', 'professional_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'lead_id' => 'integer',
        'assigned_to' => 'integer',
        'answers' => 'array',
        'flags' => 'array',
        'facebook_page_links' => 'array',
        'tasks' => 'array',
        'score' => 'float',
        'form_submitted_at' => 'datetime',
        'stage_changed_at' => 'datetime',
        'first_order_at' => 'datetime',
        'professional_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function events(): HasMany
    {
        return $this->hasMany(NursingEvent::class)->latest('id');
    }
}
