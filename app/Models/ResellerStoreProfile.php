<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ResellerStoreProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'reseller_id',
        'shop_name',
        'logo',
        'phone',
        'whatsapp',
        'address',
        'details',
        'facebook_url',
        'facebook_pixel_id',
        'facebook_capi_token',
        'website',
        'theme',
        'status',
    ];

    /** The Conversions API token never leaves the server (this profile is also shown on public pages). */
    protected $hidden = ['facebook_capi_token'];

    protected $casts = [
        'facebook_capi_token' => 'encrypted',
    ];

    protected $appends = ['facebook_capi_connected'];

    public function getFacebookCapiConnectedAttribute(): bool
    {
        return !empty($this->facebook_pixel_id) && !empty($this->facebook_capi_token);
    }

    public function reseller()
    {
        return $this->belongsTo(User::class, 'reseller_id');
    }
}
