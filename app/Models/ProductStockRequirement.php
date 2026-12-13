<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** "We need 500 pcs by 20 Dec" for a product (product command center). */
class ProductStockRequirement extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUSES = [self::STATUS_OPEN, self::STATUS_DONE, self::STATUS_CANCELLED];

    protected $fillable = ['product_id', 'target_qty', 'needed_by', 'potential_vendor_id', 'status', 'note', 'created_by', 'closed_at'];

    protected $casts = [
        'target_qty' => 'integer',
        'needed_by' => 'date:Y-m-d',
        'closed_at' => 'datetime',
        'potential_vendor_id' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function potentialVendor()
    {
        return $this->belongsTo(ProductPotentialVendor::class, 'potential_vendor_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
