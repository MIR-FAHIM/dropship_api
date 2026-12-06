<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LandingPageOrder extends Model
{
    use HasFactory;

    // Buyer browser info is only for Meta matching: never shown to resellers or in API responses.
    protected $hidden = ['marketer_client_id', 'fbp', 'fbc', 'client_ip', 'client_user_agent'];

    protected $appends = ['from_facebook_ad'];

    /** UTM sources Facebook / Instagram ads usually carry. */
    public const FACEBOOK_UTM_SOURCES = ['facebook', 'fb', 'instagram', 'ig', 'meta', 'an', 'messenger'];

    /** True when the buyer came from a Facebook / Instagram ad click (fbclid or a Meta UTM source). */
    public function getFromFacebookAdAttribute(): bool
    {
        if (!empty($this->fbclid)) {
            return true;
        }

        return in_array(strtolower(trim((string) $this->utm_source)), self::FACEBOOK_UTM_SOURCES, true);
    }

    protected static function booted(): void
    {
        static::creating(function (LandingPageOrder $order) {
            $order->marketer_client_id = MarketerClient::attributionFor($order->reseller_id);
        });
    }

    public function marketerClient()
    {
        return $this->belongsTo(MarketerClient::class);
    }

    protected $fillable = [
        'reseller_product_page_id',
        'reseller_id',
        'product_id',
        'order_id',
        'customer_name',
        'customer_phone',
        'customer_address',
        'district_id',
        'division_id',
        'upozella_id',
        'variant_id',
        'quantity',
        'selling_price',
        'delivery_charge',
        'total_amount',
        'status',
        'is_outside_dhaka',
        'source',
        'fbclid',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'fbp',
        'fbc',
        'client_ip',
        'client_user_agent',
        'event_source_url',
        'meta_purchase_sent_at',
        'meta_delivered_sent_at',
        'meta_last_error',
        'tracking_code',
        'passed_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'selling_price' => 'float',
        'delivery_charge' => 'float',
        'total_amount' => 'float',
        'is_outside_dhaka' => 'boolean',
        'passed_at' => 'datetime',
        'meta_purchase_sent_at' => 'datetime',
        'meta_delivered_sent_at' => 'datetime',
    ];

    public function resellerProductPage()
    {
        return $this->belongsTo(ResellerProductPage::class);
    }

    public function reseller()
    {
        return $this->belongsTo(User::class, 'reseller_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function district()
    {
        return $this->belongsTo(District::class);
    }

    public function division()
    {
        return $this->belongsTo(Division::class);
    }

    public function upazila()
    {
        return $this->belongsTo(Upazila::class, 'upozella_id');
    }
}
