<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Everything that happens on the admin's Claude connection: sign-ins, failures, every look-up. */
class ConnectorAdminLog extends Model
{
    public const UPDATED_AT = null;
    private const KEEP_DAYS = 180;

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function note(?int $userId, string $event, ?string $detail = null, ?string $ip = null): void
    {
        self::create(['user_id' => $userId, 'event' => $event, 'detail' => $detail === null ? null : mb_substr($detail, 0, 500), 'ip_address' => $ip]);
        if ($event === 'connected') {
            self::where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        }
    }
}
