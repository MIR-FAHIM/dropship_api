<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Timeline entry of a nursing case. actor_id null = done automatically by the system. */
class NursingEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['nursing_case_id', 'actor_id', 'type', 'from_stage', 'to_stage', 'note', 'created_at'];

    protected $casts = [
        'nursing_case_id' => 'integer',
        'actor_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
