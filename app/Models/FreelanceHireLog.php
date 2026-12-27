<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What happened to a hire request: form edits, who got the job, price answers. Only admins see it. */
class FreelanceHireLog extends Model
{
    protected $fillable = ['hire_id', 'user_id', 'action', 'data'];

    protected $casts = ['data' => 'array'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
