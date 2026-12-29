<?php

namespace App\Service;

use App\Models\Product;
use App\Models\ResellerProductPage;
use App\Models\ResellerStoreProfile;
use App\Models\Upload;
use App\Models\User;
use App\Models\Vendor;

/**
 * What a visitor may see on the public shop pages (/store/product/..., /products-detail-home/...).
 * These are allow-lists on purpose: a new column on users, vendors or products stays private until
 * it is added here. The reseller's account and the product's base price are never part of it.
 */
class PublicShopData
{
    private const PAGE_FIELDS = [
        'id', 'reseller_id', 'product_id', 'slug', 'selling_price', 'discount_price', 'custom_title',
        'custom_description', 'delivery_charge', 'template_id', 'design_settings', 'design_version', 'published_status',
    ];

    /** The shop's own public contact details, typed by the reseller for buyers. */
    private const PROFILE_FIELDS = [
        'id', 'reseller_id', 'shop_name', 'logo', 'phone', 'whatsapp', 'address', 'details',
        'facebook_url', 'facebook_pixel_id', 'website', 'theme', 'status',
    ];

    private const PRODUCT_FIELDS = [
        'id', 'name', 'slug', 'sku', 'barcode', 'description', 'current_stock', 'meta_img',
        'star_rating', 'star_rating_source',
    ];

    /** Relations to load for card(). */
    public const CARD_RELATIONS = ['primaryImage', 'category', 'subCategory', 'brand'];

    private const VENDOR_FIELDS = ['id', 'shop_name', 'shop_type', 'logo', 'banner', 'is_active', 'total_products'];

    private const VARIANT_FIELDS = ['id', 'name', 'variant', 'sku', 'price'];

    /** The shop's owner and platform admins get the full record their panels need. */
    public static function mayManageShop(?User $viewer, $resellerId): bool
    {
        return $viewer && ((int) $viewer->id === (int) $resellerId || $viewer->canManagePlatformAccounts());
    }

    public static function page(ResellerProductPage $page): array
    {
        $data = $page->only(self::PAGE_FIELDS);
        $product = $page->product;

        // A page without a price sells at the product's normal price: send it as the page's price.
        if (!$page->selling_price && !$page->discount_price && $product) {
            $data['selling_price'] = (float) $product->admin_price > 0
                ? (float) $product->admin_price
                : round((float) $product->unit_price * 1.05, 2);
        }

        $data['reseller'] = $page->reseller ? self::storeProfile($page->reseller) : null;
        $data['product'] = $product ? self::product($product) + ['variations' => self::variations($product)] : null;

        return $data;
    }

    public static function storeProfile(ResellerStoreProfile $profile): array
    {
        return $profile->only(self::PROFILE_FIELDS);
    }

    /** A supplier without contacts, sales or courier account. */
    public static function vendor(Vendor $vendor): array
    {
        return $vendor->only(self::VENDOR_FIELDS) + [
            'district' => $vendor->getRelationValue('district')?->only(['id', 'name']),
        ];
    }

    /** A product in a list (home page, sitemap build). */
    public static function card(Product $product): array
    {
        return $product->only(self::PRODUCT_FIELDS) + [
            'category' => $product->category?->only(['id', 'name']),
            'sub_category' => $product->subCategory?->only(['id', 'name']),
            'brand' => $product->brand?->only(['id', 'name']),
            'primary_image' => self::upload($product->primaryImage),
            'updated_at' => $product->updated_at,
        ];
    }

    public static function product(Product $product): array
    {
        return self::card($product) + [
            'is_orderable' => $product->canBeOrdered(),
            'images' => $product->images->map(fn ($image) => [
                'id' => $image->id,
                'alt_text' => $image->alt_text,
                'sort_order' => $image->sort_order,
                'is_primary' => $image->is_primary,
                'image' => $image->getRelationValue('image') instanceof Upload
                    ? self::upload($image->getRelationValue('image'))
                    : null,
            ])->values()->all(),
            'product_attributes' => $product->productAttributes->map(fn ($row) => [
                'id' => $row->id,
                'attribute' => $row->attribute?->only(['id', 'name']),
                'value' => $row->value?->only(['id', 'value']),
            ])->values()->all(),
        ];
    }

    private static function upload(?Upload $file): ?array
    {
        return $file?->only(['id', 'file_original_name', 'file_name', 'external_link', 'url']);
    }

    /** Only what the variant picker shows; `price` is the buyer's price for that variant. */
    private static function variations(Product $product): array
    {
        $rows = is_string($product->variations) ? json_decode($product->variations, true) : $product->variations;

        return collect(is_array($rows) ? $rows : [])
            ->filter(fn ($row) => is_array($row))
            ->map(fn ($row) => array_intersect_key($row, array_flip(self::VARIANT_FIELDS)))
            ->values()
            ->all();
    }
}
