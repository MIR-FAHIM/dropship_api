<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone who could supply a product: an existing vendor or a supplier lead (product command center). */
class ProductPotentialVendor extends Model
{
    public const STATUSES = ['contacted', 'quoted', 'sample', 'approved', 'rejected'];

    protected $fillable = ['product_id', 'vendor_id', 'lead_id', 'quote_price', 'moq', 'status', 'note', 'added_by'];

    protected $casts = [
        'quote_price' => 'float',
        'moq' => 'integer',
        'vendor_id' => 'integer',
        'lead_id' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
