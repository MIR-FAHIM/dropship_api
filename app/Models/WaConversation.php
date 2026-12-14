<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** WhatsApp CRM: one conversation per contact phone number. */
class WaConversation extends Model
{
    public const TYPES = ['reseller', 'marketer', 'supplier', 'team', 'unknown'];
    public const STATUSES = ['open', 'closed'];

    /** WhatsApp only allows free-form replies within 24 hours of the contact's last message. */
    public const REPLY_WINDOW_HOURS = 24;

    protected $fillable = [
        'phone', 'profile_name', 'user_id', 'contact_type', 'status', 'unread_count',
        'last_message_preview', 'last_direction', 'last_message_at', 'last_inbound_at',
    ];

    protected $casts = [
        'user_link_locked' => 'boolean',
        'user_linked_at' => 'datetime',
        'unread_count' => 'integer',
        'last_message_at' => 'datetime',
        'last_inbound_at' => 'datetime',
    ];

    protected $appends = ['window_open', 'window_closes_at'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function messages()
    {
        return $this->hasMany(WaMessage::class, 'conversation_id');
    }

    public function notes()
    {
        return $this->hasMany(WaConversationNote::class, 'conversation_id');
    }

    public function getWindowClosesAtAttribute(): ?string
    {
        return $this->last_inbound_at?->copy()->addHours(self::REPLY_WINDOW_HOURS)->toIso8601String();
    }

    public function getWindowOpenAttribute(): bool
    {
        return $this->last_inbound_at !== null
            && $this->last_inbound_at->copy()->addHours(self::REPLY_WINDOW_HOURS)->isFuture();
    }
}
