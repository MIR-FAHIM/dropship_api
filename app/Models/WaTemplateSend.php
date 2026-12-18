<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One message an admin sent (or opened in WhatsApp) for a lead / dropshipper / chat, with or without a template. */
class WaTemplateSend extends Model
{
    public $timestamps = false;

    public const TARGET_TYPES = ['lead', 'ecommerce_lead', 'user', 'wa_conversation', 'phone'];
    public const CHANNELS = ['wa_link', 'crm', 'copy'];

    protected $fillable = ['template_id', 'target_type', 'target_id', 'phone', 'channel', 'body', 'sent_by', 'created_at'];

    protected $casts = [
        'template_id' => 'integer',
        'target_id' => 'integer',
        'sent_by' => 'integer',
        'created_at' => 'datetime',
    ];

    public function template()
    {
        return $this->belongsTo(WaMessageTemplate::class, 'template_id')->withTrashed();
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
