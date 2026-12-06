<?php

namespace App\Jobs;

use App\Models\LandingPageOrder;
use App\Service\MetaConversionsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Sends one landing page order event (Purchase / Delivered) to the reseller's Pixel through
 * Meta's Conversions API. Dispatched after the response, so the buyer / courier webhook never waits.
 */
class SendMetaOrderEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $landingOrderId, public string $kind)
    {
    }

    public function handle(MetaConversionsService $meta): void
    {
        try {
            $order = LandingPageOrder::find($this->landingOrderId);
            if ($order) {
                $meta->sendOrderEvent($order, $this->kind);
            }
        } catch (\Throwable $e) {
            Log::warning('Meta order event failed: ' . $e->getMessage(), ['landing_order_id' => $this->landingOrderId, 'kind' => $this->kind]);
        }
    }
}
