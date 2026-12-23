<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A dropshipper's connection from Claude. Its keys work only on /api/mcp (see ConnectorAuthService). */
class ConnectorGrant extends Model
{
    protected $guarded = [];

    protected $hidden = ['password_mark', 'code_challenge', 'code_hash', 'access_hash', 'refresh_hash', 'previous_refresh_hash'];

    protected $casts = [
        'code_expires_at' => 'datetime',
        'code_used_at' => 'datetime',
        'access_expires_at' => 'datetime',
        'refreshed_at' => 'datetime',
        'refresh_expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
