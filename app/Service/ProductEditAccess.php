<?php

namespace App\Service;

use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;

/**
 * Who may change a product (its data, photos, videos, Social Content, Product Q&A, Winning Product):
 * admins / product managers for every product, a vendor only for their own products.
 */
class ProductEditAccess
{
    public const ADMIN_ROLES = ['admin', 'superadmin', 'product manager'];

    public static function isAdmin(?User $user): bool
    {
        if (!$user || (int) ($user->banned ?? 0) === 1) {
            return false;
        }
        $roles = array_filter([strtolower((string) $user->user_type), strtolower((string) $user->role)]);

        return (bool) array_intersect($roles, self::ADMIN_ROLES);
    }

    /** The vendors.id behind a vendor login (null for everyone else). */
    public static function vendorId(?User $user): ?int
    {
        if (!$user) {
            return null;
        }
        $id = Vendor::where('user_id', $user->id)->value('id');

        return $id ? (int) $id : null;
    }

    /** The shop an active (not switched off) vendor login works for, or null. */
    public static function activeVendorId(?User $user): ?int
    {
        return $user && (int) ($user->banned ?? 0) !== 1 ? self::vendorId($user) : null;
    }

    public static function canEdit(?User $user, $productId): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }
        if (!$productId || !($vendorId = self::activeVendorId($user))) {
            return false;
        }

        return Product::whereKey((int) $productId)->where('vendor_id', $vendorId)->exists();
    }
}
