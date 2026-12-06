<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Internal admin note on a WhatsApp CRM conversation (never sent to the contact). */
class WaConversationNote extends Model
{
    protected $fillable = ['conversation_id', 'user_id', 'body'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
