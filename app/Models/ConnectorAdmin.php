<?php

namespace App\Models;

use App\Service\Connector\Totp;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

/** An admin account that may connect Claude. Rows are added only on the server (php artisan connector:admin-add). */
class ConnectorAdmin extends Model
{
    protected $guarded = [];

    protected $hidden = ['totp_secret', 'totp_last_step'];

    protected $casts = ['totp_secret' => 'encrypted', 'totp_last_step' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** True once for each code: the same code can not be used again, also not at the same moment. */
    public function useCode(string $code): bool
    {
        try {
            $step = Totp::matchingStep($this->totp_secret, $code);
        } catch (DecryptException) {
            return false; // APP_KEY was changed: run connector:admin-add again
        }

        return $step !== null && self::whereKey($this->id)
            ->where(fn ($q) => $q->whereNull('totp_last_step')->orWhere('totp_last_step', '<', $step))
            ->update(['totp_last_step' => $step]) === 1;
    }
}
