<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit row for Admin → Dropshippers → Remove (see DropshipperRemovalService). */
class DropshipperRemoval extends Model
{
    public const MODE_DELETED = 'deleted';
    public const MODE_CLOSED = 'closed';

    protected $fillable = ['user_id', 'mode', 'name', 'phone', 'email', 'reason', 'summary', 'removed_by'];

    protected $casts = ['summary' => 'array'];

    public function remover()
    {
        return $this->belongsTo(User::class, 'removed_by');
    }
}
