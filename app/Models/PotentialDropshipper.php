<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What the team did with a person on the potential dropshippers list (see PotentialDropshipperService). */
class PotentialDropshipper extends Model
{
    /** hidden = not a real dropshipper (own test account): never on the list. "ordered" is worked out, not chosen. */
    public const STATUSES = ['new', 'contacted', 'follow_up', 'not_interested', 'hidden'];

    protected $fillable = ['user_id', 'status', 'note', 'follow_up_on', 'contacted_at', 'added_at', 'marketing_invited_at', 'status_at', 'updated_by'];

    protected $casts = [
        'user_id' => 'integer',
        'follow_up_on' => 'date:Y-m-d',
        'contacted_at' => 'datetime',
        'added_at' => 'datetime',
        'marketing_invited_at' => 'datetime',
        'status_at' => 'datetime',
    ];

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
