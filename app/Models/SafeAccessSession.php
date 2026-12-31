<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An admin opened a marketer's panel without a password. Read only until the admin switches to full action. */
class SafeAccessSession extends Model
{
    public const READ = 'read';
    public const FULL = 'full';
    public const HOURS = 2;
    public const TOKEN_NAME = 'safe-access';

    protected $fillable = ['admin_id', 'user_id', 'api_token_id', 'mode', 'ip', 'expires_at', 'ended_at'];

    protected $casts = ['expires_at' => 'datetime', 'ended_at' => 'datetime'];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
