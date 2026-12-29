<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasFactory;

    protected $appends = ['star_rating', 'star_rating_source'];

    protected static function booted(): void
    {
        // Partner stores (AddaBuy etc.) re-sync a product when its price, stock or visibility changes.
        static::updated(function (Product $product) {
            if ($product->wasChanged(\App\Service\PartnerWebhookService::PRODUCT_FIELDS)) {
                \App\Service\PartnerWebhookService::productChanged($product);
            }
        });
    }

    // ✅ Mass assignable fields
    protected $fillable = [
        'name',
        'added_by',
        'vendor_id',
        'category_id',
        'sku',
        'brand_id',
        'photos',
        'thumbnail_img',
        'video_provider',
        'video_link',
        'tags',
        'description',
        'unit_price',
        'admin_price',
        'max_resell_price',
        'purchase_price',
        'variant_product',
        'attributes',
        'choice_options',
        'colors',
        'variations',
        'todays_deal',
        'published',
        'approved',
        'stock_visibility_state',
        'cash_on_delivery',
        'featured',
        'seller_featured',
        'current_stock',
        'unit',
        'weight',
        'min_qty',
        'low_stock_quantity',
        'discount',
        'discount_type',
        'discount_start_date',
        'discount_end_date',
        'starting_bid',
        'auction_start_date',
        'auction_end_date',
        'tax',
        'tax_type',
        'shipping_type',
        'shipping_cost',
        'is_quantity_multiplied',
        'est_shipping_days',
        'num_of_sale',
        'meta_title',
        'meta_description',
        'meta_img',
        'pdf',
        'slug',
        'refundable',
        'earn_point',
        'rating',
        'barcode',
        'show_home',
        'digital',
        'auction_product',
        'file_name',
        'file_path',
        'external_link',
        'external_link_btn',
        'wholesale_product',
        'frequently_brought_selection_type',
    ];

    protected $casts = [
        'admin_fav' => 'boolean',      // focus product pinned by an admin (top of the admin list)
        'admin_fav_at' => 'datetime',
    ];

    protected $attributes = [
        'added_by' => 'admin',
        'variant_product' => 0,
        'attributes' => '[]',
        'todays_deal' => 0,
        'published' => 1,
        'approved' => 0,
        'stock_visibility_state' => 'quantity',
        'cash_on_delivery' => 0,
        'featured' => 0,
        'seller_featured' => 0,
        'current_stock' => 0,
        'weight' => 0.00,
        'min_qty' => 1,
        'starting_bid' => 0.00,
        'shipping_type' => 'flat_rate',
        'shipping_cost' => 0.00,
        'is_quantity_multiplied' => 0,
        'num_of_sale' => 0,
        'refundable' => 0,
        'earn_point' => 0.00,
        'rating' => 0.00,
        'show_home' => 0,
        'digital' => 0,
        'auction_product' => 0,
        'external_link_btn' => 'Buy Now',
        'wholesale_product' => 0,
    ];

    public function scopeVisibleOnHome(Builder $query): Builder
    {
        return $query->where('approved', 1)->where('show_home', 1)
            ->whereHas('vendor', fn (Builder $vendor) => $vendor->where('is_active', 1));
    }

    /**
     * The one rule for "can this product be ordered now": published, approved and its vendor is active.
     * Used by the cart, checkout, landing page orders, the partner API and the dropshipper lists.
     */
    public const NOT_ORDERABLE_MESSAGE = 'এই পণ্যটি এখন পাওয়া যাচ্ছে না।';

    public function scopeOrderable(Builder $query): Builder
    {
        return $query->where('published', 1)->where('approved', 1)
            ->whereHas('vendor', fn (Builder $vendor) => $vendor->where('is_active', 1));
    }

    public function canBeOrdered(): bool
    {
        return (int) $this->published === 1 && (int) $this->approved === 1
            && ($this->relationLoaded('vendor')
                ? (bool) $this->vendor?->is_active
                : Vendor::whereKey($this->vendor_id)->where('is_active', 1)->exists());
    }

    /** Adds is_orderable to each product for the pages, with one vendor query and no vendor data loaded. */
    public static function flagOrderable(iterable $products): void
    {
        $products = collect($products)->filter();
        $active = Vendor::whereIn('id', $products->pluck('vendor_id')->filter()->unique())
            ->where('is_active', 1)->pluck('id')->flip();

        foreach ($products as $product) {
            $product->setAttribute('is_orderable', (int) $product->published === 1
                && (int) $product->approved === 1 && $active->has($product->vendor_id));
        }
    }

    // ✅ Relationships
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }
    public function related()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }
    public function primaryImage()
    {
        return $this->belongsTo(Upload::class, 'thumbnail_img');
    }
    public function shop()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }
    /** Every click row; used with withCount('clicks') for the admin product list. */
    public function clicks()
    {
        return $this->hasMany(ProductClicks::class, 'product_id');
    }

    public function productClicks()
    {
        return $this->hasOne(ProductClicks::class, 'product_id')
            ->selectRaw('product_id, COUNT(*) as clicks_count')
            ->groupBy('product_id');
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class, 'product_id');
    }
    public function productAttributes()
    {
        return $this->hasMany(ProductAttribute::class, 'product_id');
    }

    /** All videos (links and uploaded files), primary first, then by sort_order. */
    public function videos()
    {
        return $this->hasMany(ProductVideo::class, 'product_id')
            ->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Makes sure exactly one active video is primary (when any exist) and copies its URL
     * into products.video_link, which older pages and the mobile app still read.
     */
    public function syncPrimaryVideo(): void
    {
        $videos = $this->videos()->with('upload')->get();
        $active = $videos->where('status', ProductVideo::STATUS_ACTIVE);
        $primary = $active->firstWhere('is_primary', true) ?? $active->first();

        foreach ($videos as $video) {
            $shouldBe = $primary && $video->id === $primary->id;
            if ((bool) $video->is_primary !== $shouldBe) {
                $video->is_primary = $shouldBe;
                $video->saveQuietly();
            }
        }

        $link = $primary?->video_url;
        if ((string) $this->video_link !== (string) $link) {
            $this->video_link = $link;
            $this->saveQuietly();
        }
    }

    public function subCategory()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }
public function productDiscount()
{
    return $this->hasOne(ProductDiscount::class, 'product_id');
}

    // ✅ Accessor example for full photo URL
    public function getThumbnailUrlAttribute()
    {
        return $this->thumbnail_img ? asset('storage/' . $this->thumbnail_img) : null;
    }

    public function getPhotosArrayAttribute()
    {
        return $this->photos ? explode(',', $this->photos) : [];
    }
    /**
     * Star shown on product cards and details (1–5; 1 = low-budget product).
     * The admin's star (products.rating) wins. If the admin has not set one, the average of
     * active reviews is used when the query loaded it (review_avg), otherwise 4.
     */
    public const DEFAULT_STAR = 4;

    public function activeReviews()
    {
        return $this->hasMany(Review::class, 'product_id')->where('status', 1);
    }

    public function getStarRatingAttribute(): int
    {
        return $this->starRatingInfo()[0];
    }

    public function getStarRatingSourceAttribute(): string
    {
        return $this->starRatingInfo()[1];
    }

    private function starRatingInfo(): array
    {
        $admin = (int) round((float) ($this->attributes['rating'] ?? 0));
        if ($admin >= 1 && $admin <= 5) {
            return [$admin, 'admin'];
        }

        $avg = (float) ($this->attributes['review_avg'] ?? 0);
        if ($avg > 0) {
            return [max(1, min(5, (int) round($avg))), 'reviews'];
        }

        return [self::DEFAULT_STAR, 'default'];
    }

    public function averageReview()
    {
        return $this->hasOne(Review::class, 'product_id')
            ->selectRaw('product_id, AVG(star_count) as average_rating, COUNT(*) as review_count')
            ->groupBy('product_id');
    }

    public function socialMediaTextContents()
    {
        return $this->hasMany(SocialMediaTextContent::class, 'product_id');
    }

    public function productAssistantQas()
    {
        return $this->hasMany(ProductAssistantQa::class, 'product_id');
    }

    /** Marketing angle for marketers (Partner Portal F6); counted in the product content checklist. */
    public function winningProfile()
    {
        return $this->hasOne(ProductWinningProfile::class, 'product_id');
    }
}
