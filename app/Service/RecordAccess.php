<?php

namespace App\Service;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Is this record yours?" for actions that need only a login: a personal record (cart, address, ticket, document...)
 * is changed by the account it belongs to or an admin, an order's courier booking by the order's supplier or an admin.
 */
class RecordAccess
{
    /** The logged-in account, also on routes that work without a login. */
    public static function user(Request $request): ?User
    {
        return $request->attributes->get('api_user') ?? $request->user() ?? ApiTokenService::resolveUser($request->bearerToken());
    }

    public static function isAdmin(Request $request): bool
    {
        return (bool) self::user($request)?->canManagePlatformAccounts();
    }

    /** An admin, or the active account the record belongs to. */
    public static function owns(Request $request, $ownerId): bool
    {
        $user = self::user($request);

        return self::isAdmin($request)
            || ($user && (int) $user->banned !== 1 && (int) $ownerId > 0 && (int) $user->id === (int) $ownerId);
    }

    /** An admin, or the active supplier this order belongs to. */
    public static function suppliesOrder(Request $request, ?Order $order): bool
    {
        if (self::isAdmin($request)) {
            return true;
        }
        $vendorId = ProductEditAccess::activeVendorId(self::user($request));

        return $order && $vendorId
            && ((int) $order->vendor_id === $vendorId || $order->items()->where('shop_id', $vendorId)->exists());
    }

    public static function denyUnlessOwner(Request $request, $ownerId, string $message = 'You are not allowed to change this record'): ?JsonResponse
    {
        return self::owns($request, $ownerId) ? null : self::denied($message);
    }

    /** An admin, or the active supplier behind this shop (vendors.id). */
    public static function runsShop(Request $request, $vendorId): bool
    {
        return self::isAdmin($request)
            || ((int) $vendorId > 0 && ProductEditAccess::activeVendorId(self::user($request)) === (int) $vendorId);
    }

    public static function denied(string $message = 'You are not allowed to change this record'): JsonResponse
    {
        return response()->json(['status' => 'failed', 'success' => false, 'message' => $message, 'errors' => null], 403);
    }
}
