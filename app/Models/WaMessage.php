<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** WhatsApp CRM message: from the contact, the admin panel, or the Business app on the phone. */
class WaMessage extends Model
{
    public const MEDIA_TYPES = ['image', 'document', 'audio', 'video', 'sticker'];

    protected $fillable = [
        'conversation_id', 'wamid', 'direction', 'source', 'type', 'body',
        'media_id', 'media_mime', 'media_filename', 'media_path',
        'status', 'error', 'sent_by', 'sent_at', 'raw',
    ];

    protected $hidden = ['raw', 'media_path', 'media_id'];

    protected $casts = [
        'raw' => 'array',
        'sent_at' => 'datetime',
    ];

    protected $appends = ['has_media'];

    public function conversation()
    {
        return $this->belongsTo(WaConversation::class, 'conversation_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function getHasMediaAttribute(): bool
    {
        return in_array($this->type, self::MEDIA_TYPES, true) && ($this->media_id || $this->media_path);
    }
}
