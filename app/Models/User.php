<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'users';

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'marketer_commission_rate',
        'marketer_ref_code',
        'marketer_dollar_rate',
        'provider',
        'provider_id',
        'refresh_token',
        'access_token',
        'user_type',
        'name',
        'business_name',
        'email',
        'email_verified_at',
        'verification_code',
        'new_email_verificiation_code',
        'password',
        'remember_token',
        'device_token',
        'avatar',
        'avatar_original',
        'address',
        'country',
        'division_id',
        'district_id',
        'upazila_id',
        'division',
        'district',
        'upazila',
        'state',
        'city',
        'postal_code',
        'phone',
        'banned',
        'role',
        'referral_code',
        'customer_package_id',
        'remaining_uploads',
        'whatsapp_consent',
        'whatsapp_consent_source',
        'whatsapp_consented_at',
        'whatsapp_opted_out_at',
    ];

    /**
     * Attributes hidden from arrays / JSON.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'refresh_token',
        'access_token',
        'verification_code',
        'new_email_verificiation_code',
    ];

    /**
     * Attribute casting.
     */
    /**
     * Once an account is activated (by an admin or by auto approval) it is no longer
     * "waiting for approval", so a later deactivation is never undone automatically.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->isDirty('banned') && (int) $user->banned === 0 && $user->awaiting_approval) {
                $user->awaiting_approval = false;
            }
        });
    }

    protected $casts = [
        'awaiting_approval' => 'boolean',
        'email_verified_at' => 'datetime',
        'banned' => 'integer',
        'remaining_uploads' => 'integer',
        'customer_package_id' => 'integer',
        'referred_by' => 'integer',
        'seller_verified_at' => 'datetime',
        'referred_at' => 'datetime',
        'division_id' => 'integer',
        'district_id' => 'integer',
        'upazila_id' => 'integer',
        'whatsapp_consent' => 'boolean',
        'whatsapp_consented_at' => 'datetime',
        'whatsapp_opted_out_at' => 'datetime',
        // Admin switches (not mass-assignable; set only through UserController::setDropshipperFlags).
        'verified_at' => 'datetime',
        'verified_by' => 'integer',
        'advance_exempt' => 'boolean',
        'show_support_on_invoice' => 'boolean',
        'advance_exempt_at' => 'datetime',
        'advance_exempt_by' => 'integer',
    ];

    /** Verified badge (admin ticked). Not the seller-team verification (seller_verified_at). */
    protected $appends = ['is_verified'];

    public function getIsVerifiedAttribute(): bool
    {
        return !empty($this->attributes['verified_at']);
    }

    public function divisionRelation()
    {
        return $this->belongsTo(Division::class, 'division_id');
    }

    public function districtRelation()
    {
        return $this->belongsTo(District::class, 'district_id');
    }

    public function upazilaRelation()
    {
        return $this->belongsTo(Upazila::class, 'upazila_id');
    }

    /**
     * Self reference: who referred this user.
     */
    public function referrer()
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    /**
     * Users referred by this user.
     */
    public function referrals()
    {
        return $this->hasMany(User::class, 'referred_by');
    }
    public function apiTokens()
    {
        return $this->hasMany(ApiToken::class);
    }

    /** The same roles the `admin` middleware lets in. */
    public function isAdminTeam(): bool
    {
        return (int) $this->banned === 0 && (bool) array_intersect(
            [strtolower((string) $this->user_type), strtolower((string) $this->role)],
            ['admin', 'superadmin', 'product manager'],
        );
    }

    public function canManagePlatformAccounts(): bool
    {
        return $this->banned === 0 && (bool) array_intersect(
            [strtolower((string) $this->user_type), strtolower((string) $this->role)],
            ['admin', 'superadmin'],
        );
    }

    public function vendor()
    {
        return $this->hasOne(Vendor::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /** Partner Portal F8: marketer application / profile (null for admin-created marketers). */
    public function marketerProfile()
    {
        return $this->hasOne(MarketerProfile::class, 'user_id');
    }

    public function bankAccounts()
    {
        return $this->hasMany(UserBankAccount::class, 'user_id');
    }

    public function kycDocuments()
    {
        return $this->hasMany(DocumentKyc::class);
    }

    public function whatsAppLogs()
    {
        return $this->hasMany(WhatsAppMessageLog::class);
    }
}
