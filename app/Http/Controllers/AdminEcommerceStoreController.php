<?php

namespace App\Http\Controllers;

use App\Models\PartnerStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Admin → Ecommerce Domains: client domains connected to the central storefront.
 * The store list lives in the store API (dropship_store_api_for_ecom); we read it server-side
 * (so the provision secret never reaches the browser) and return only safe fields,
 * plus which ResellerBrain dropshipper owns the partner key each store uses.
 */
class AdminEcommerceStoreController extends Controller
{
    /** GET /admin/ecommerce-stores */
    public function index(): JsonResponse
    {
        $cfg = config('services.store_api');
        $headers = ['Accept' => 'application/json'];
        if (!empty($cfg['provision_secret'])) {
            $headers['X-Provision-Secret'] = $cfg['provision_secret'];
        }

        try {
            $res = Http::withHeaders($headers)->timeout(15)->get($cfg['url'] . '/provision/stores');
        } catch (Throwable $e) {
            Log::warning('Ecommerce store list failed', ['error' => $e->getMessage()]);

            return $this->failed('Could not reach the store API (' . $cfg['url'] . '). Try again in a minute.', 502);
        }
        if (!$res->successful()) {
            $msg = $res->status() === 401
                ? 'The store API refused the request: STORE_API_PROVISION_SECRET does not match its PROVISION_SECRET.'
                : 'The store API answered with an error (HTTP ' . $res->status() . ').';

            return $this->failed($msg, 502);
        }

        $rows = collect($res->json('data') ?? []);
        $owners = PartnerStore::with('user:id,name,business_name,phone')
            ->whereIn('api_key', $rows->pluck('rb_api_key')->filter()->unique()->values())
            ->get()->keyBy('api_key');

        $stores = $rows->map(function (array $s) use ($owners) {
            $owner = $owners->get($s['rb_api_key'] ?? null)?->user;

            return [
                'id' => $s['id'] ?? null,
                'domain' => $s['domain'] ?? null,
                'store_name' => $s['store_name'] ?? null,
                'store_phone' => $s['store_phone'] ?? null,
                'logo_url' => $s['logo_url'] ?? null,
                'is_active' => (bool) ($s['is_active'] ?? true),
                'products_count' => (int) ($s['products_count'] ?? 0),
                'orders_count' => (int) ($s['orders_count'] ?? 0),
                'auto_forward_orders' => (bool) ($s['auto_forward_orders'] ?? false),
                'default_markup' => isset($s['default_markup_amount'])
                    ? ['amount' => (float) $s['default_markup_amount'], 'type' => $s['default_markup_type'] ?? 'fixed'] : null,
                'last_synced_at' => $s['last_synced_at'] ?? null,
                'created_at' => $s['created_at'] ?? null,
                // Never send the key itself; the last 4 characters are enough to match it.
                'partner_key_hint' => !empty($s['rb_api_key']) ? '…' . substr((string) $s['rb_api_key'], -4) : null,
                'owner' => $owner ? [
                    'id' => $owner->id, 'name' => $owner->name, 'business_name' => $owner->business_name, 'phone' => $owner->phone,
                ] : null,
            ];
        })->values();

        return response()->json(['status' => 'success', 'message' => 'Connected ecommerce domains', 'data' => [
            'stores' => $stores,
            'store_api_url' => $cfg['url'],
            'pages_hostname' => $cfg['pages_hostname'],
            'secret_configured' => !empty($cfg['provision_secret']),
        ]]);
    }

    private function failed(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => null], $status);
    }
}
