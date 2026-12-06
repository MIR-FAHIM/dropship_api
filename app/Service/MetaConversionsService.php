<?php

namespace App\Service;

use App\Jobs\SendMetaOrderEvent;
use App\Models\LandingPageOrder;
use App\Models\Order;
use App\Models\ResellerStoreProfile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Facebook Pixel phase 2: server-side events through Meta's Conversions API, with the
 * reseller's own Pixel ID + access token.
 *
 *  - Purchase: when a landing page order is placed. Same event_id (lpo_<id>) as the browser
 *    Pixel's Purchase, so Meta counts the order once even when both arrive.
 *  - Delivered: when the ResellerBrain order made from that landing page order is delivered
 *    by the courier. Resellers can optimise ads for it: real buyers, not fake COD orders.
 *
 * Sending never blocks or breaks an order: it runs after the response and only records errors.
 */
class MetaConversionsService
{
    public const EVENT_PURCHASE = 'purchase';
    public const EVENT_DELIVERED = 'delivered';

    /** Delivered (incl. completed / CarryBee paid / partially delivered), as in NursingService. */
    public const DELIVERED_STATUSES = NursingService::DELIVERED_STATUSES;

    public static function storeFor(?int $resellerId): ?ResellerStoreProfile
    {
        if (!$resellerId) {
            return null;
        }
        $store = ResellerStoreProfile::where('reseller_id', $resellerId)->first();

        return $store && $store->facebook_capi_connected ? $store : null;
    }

    /** After a landing page order is created. */
    public static function orderPlaced(LandingPageOrder $order): void
    {
        if (self::storeFor($order->reseller_id)) {
            SendMetaOrderEvent::dispatchAfterResponse($order->id, self::EVENT_PURCHASE);
        }
    }

    /** From Order::updated: the courier delivered a ResellerBrain order. */
    public static function onOrderStatusChanged(Order $order): void
    {
        try {
            if (!in_array((int) $order->status, self::DELIVERED_STATUSES, true)
                || in_array((int) $order->getOriginal('status'), self::DELIVERED_STATUSES, true)) {
                return;
            }

            LandingPageOrder::where('order_id', $order->id)
                ->whereNull('meta_delivered_sent_at')
                ->get(['id', 'reseller_id'])
                ->each(function (LandingPageOrder $lpo) {
                    if (self::storeFor($lpo->reseller_id)) {
                        SendMetaOrderEvent::dispatchAfterResponse($lpo->id, self::EVENT_DELIVERED);
                    }
                });
        } catch (\Throwable $e) {
            Log::warning('Meta delivered event skipped: ' . $e->getMessage(), ['order_id' => $order->id]);
        }
    }

    /** Send one order event now (called by the job). Returns null on success, else the error. */
    public function sendOrderEvent(LandingPageOrder $order, string $kind): ?string
    {
        $sentColumn = $kind === self::EVENT_DELIVERED ? 'meta_delivered_sent_at' : 'meta_purchase_sent_at';
        if ($order->{$sentColumn}) {
            return null;
        }

        $store = self::storeFor($order->reseller_id);
        if (!$store) {
            return null;
        }

        $event = $kind === self::EVENT_DELIVERED ? $this->deliveredEvent($order) : $this->purchaseEvent($order);
        $error = $this->send($store->facebook_pixel_id, $store->facebook_capi_token, [$event]);

        $order->forceFill($error === null
            ? [$sentColumn => now(), 'meta_last_error' => null]
            : ['meta_last_error' => mb_substr(ucfirst($kind) . ': ' . $error, 0, 500)])
            ->saveQuietly();

        return $error;
    }

    /** A test PageView with the reseller's test code, shown in Events Manager → Test events. */
    public function sendTest(ResellerStoreProfile $store, string $testCode, ?string $userAgent, ?string $ip): array
    {
        $event = [
            'event_name' => 'PageView',
            'event_time' => now()->timestamp,
            'event_id' => 'rb_test_' . now()->timestamp,
            'action_source' => 'website',
            'event_source_url' => rtrim((string) config('services.facebook.store_url', 'https://resellerbrain.com'), '/') . '/store',
            'user_data' => array_filter([
                'client_user_agent' => $userAgent ?: 'ResellerBrain test',
                'client_ip_address' => $ip,
            ]),
        ];

        $received = 0;
        $error = $this->send($store->facebook_pixel_id, $store->facebook_capi_token, [$event], $testCode, $received);

        return ['ok' => $error === null, 'error' => $error, 'events_received' => $received];
    }

    public function purchaseEvent(LandingPageOrder $order): array
    {
        return [
            'event_name' => 'Purchase',
            'event_time' => ($order->created_at ?? now())->timestamp,
            'event_id' => 'lpo_' . $order->id,
            'action_source' => 'website',
            'event_source_url' => $order->event_source_url,
            'user_data' => $this->userData($order),
            'custom_data' => $this->customData($order),
        ];
    }

    public function deliveredEvent(LandingPageOrder $order): array
    {
        // Sent as a website event (with the buyer's stored browser info) so it can be used to optimise ads.
        $website = !empty($order->client_user_agent);

        return [
            'event_name' => 'Delivered',
            'event_time' => now()->timestamp,
            'event_id' => 'lpo_delivered_' . $order->id,
            'action_source' => $website ? 'website' : 'system_generated',
            'event_source_url' => $website ? $order->event_source_url : null,
            'user_data' => $this->userData($order),
            'custom_data' => $this->customData($order),
        ];
    }

    private function customData(LandingPageOrder $order): array
    {
        return array_filter([
            'currency' => 'BDT',
            'value' => round((float) $order->total_amount, 2),
            'content_ids' => $order->product_id ? [(string) $order->product_id] : null,
            'content_type' => 'product',
            'num_items' => (int) ($order->quantity ?: 1),
            'order_id' => $order->tracking_code ?: (string) $order->id,
        ], fn ($v) => $v !== null);
    }

    /** Meta's customer matching: phone / name / country hashed (SHA-256), browser ids as they are. */
    private function userData(LandingPageOrder $order): array
    {
        $phone = self::normalizePhone($order->customer_phone);
        $first = mb_strtolower(trim(strtok((string) $order->customer_name, ' ') ?: ''));

        return array_filter([
            'ph' => $phone ? [hash('sha256', $phone)] : null,
            'fn' => $first !== '' ? [hash('sha256', $first)] : null,
            'country' => [hash('sha256', 'bd')],
            'external_id' => $phone ? [hash('sha256', 'rb-' . $phone)] : null,
            'client_ip_address' => $order->client_ip,
            'client_user_agent' => $order->client_user_agent,
            'fbp' => $order->fbp,
            'fbc' => $order->fbc,
        ]);
    }

    /** Bangladesh mobile in Meta's format: country code + number, digits only (01711… → 8801711…). */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '880')) {
            return $digits;
        }
        if (str_starts_with($digits, '0')) {
            return '880' . substr($digits, 1);
        }

        return strlen($digits) === 10 ? '880' . $digits : $digits;
    }

    /** POST the events; null on success, else Meta's (or the network's) error message. */
    private function send(string $pixelId, string $token, array $events, ?string $testCode = null, int &$received = 0): ?string
    {
        $version = config('services.facebook.graph_version', 'v21.0');

        try {
            $response = Http::timeout(10)
                // Retry only network problems / Meta outages, not a wrong token or Pixel ID.
                ->retry(2, 300, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException
                    || ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->serverError()), throw: false)
                ->asJson()
                ->post("https://graph.facebook.com/{$version}/{$pixelId}/events", array_filter([
                    'data' => array_map(fn ($e) => array_filter($e, fn ($v) => $v !== null), $events),
                    'access_token' => $token,
                    'test_event_code' => $testCode,
                ]));
        } catch (\Throwable $e) {
            return 'Could not reach Facebook: ' . $e->getMessage();
        }

        if ($response->successful()) {
            $received = (int) $response->json('events_received', 0);

            return null;
        }

        $msg = $response->json('error.error_user_msg') ?: $response->json('error.message') ?: ('HTTP ' . $response->status());

        return (string) $msg;
    }
}
