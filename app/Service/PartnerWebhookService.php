<?php

namespace App\Service;

use App\Models\Order;
use App\Models\PartnerStore;
use App\Models\Product;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells partner stores (e.g. AddaBuy) when their orders or our products change.
 *
 * Body: {"event": "...", "timestamp": "...", "store_id": 1, "data": {...}}
 * Header X-RB-Signature = HMAC-SHA256 of the raw body with the store's webhook secret.
 * Sent after the response so the admin or the courier webhook is never slowed down;
 * partners should still poll as a fallback, since a failed send is not retried.
 */
class PartnerWebhookService
{
    /** Product fields a partner cares about. */
    public const PRODUCT_FIELDS = [
        'name', 'admin_price', 'unit_price', 'max_resell_price', 'current_stock',
        'published', 'approved', 'description', 'thumbnail_img', 'photos',
    ];

    public static function orderStatusChanged(Order $order): void
    {
        if (!str_contains((string) $order->note, '[ExtOrder:')) {
            return;
        }
        if (!preg_match('/\[ExtOrder:([^\]]+)\]/', (string) $order->note, $m)) {
            return;
        }

        $store = PartnerStore::where('user_id', $order->user_id)
            ->where('is_active', true)
            ->whereNotNull('webhook_url')
            ->first();
        if (!$store) {
            return;
        }

        $order->loadMissing('orderStatus');
        $data = [
            'order_number' => $order->order_number,
            'external_order_id' => $m[1],
            'status_id' => (int) $order->status,
            'status_name' => $order->orderStatus?->name,
            'status_type' => $order->orderStatus?->type,
            'payment_status' => $order->payment_status,
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];

        dispatch(fn () => self::send($store, 'order.status_changed', $data))->afterResponse();
    }

    public static function productChanged(Product $product): void
    {
        $stores = PartnerStore::where('is_active', true)->whereNotNull('webhook_url')->get();
        if ($stores->isEmpty()) {
            return;
        }

        $data = [
            'product_id' => $product->id,
            'available' => (int) $product->published === 1 && (int) $product->approved === 1 && (int) $product->current_stock > 0,
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];

        foreach ($stores as $store) {
            dispatch(fn () => self::send($store, 'product.updated', $data))->afterResponse();
        }
    }

    public static function send(PartnerStore $store, string $event, array $data): bool
    {
        $body = json_encode([
            'event' => $event,
            'timestamp' => now()->toIso8601String(),
            'store_id' => $store->id,
            'data' => $data,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signature = hash_hmac('sha256', $body, $store->webhook_secret ?: $store->api_secret);

        try {
            $response = Http::timeout(5)
                ->withHeaders([
                    'X-RB-Signature' => $signature,
                    'X-RB-Event' => $event,
                    'User-Agent' => 'ResellerBrain-Webhook/1.0',
                ])
                ->withBody($body, 'application/json')
                ->post($store->webhook_url);

            if (!$response->successful()) {
                Log::warning('Partner webhook rejected', ['store_id' => $store->id, 'event' => $event, 'status' => $response->status()]);
            }

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('Partner webhook failed', ['store_id' => $store->id, 'event' => $event, 'error' => $e->getMessage()]);
            return false;
        }
    }
}
