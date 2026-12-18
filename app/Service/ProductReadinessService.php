<?php

namespace App\Service;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Product command center: which marketing content a product still needs before
 * dropshippers are pushed to run campaigns with it. Computed live from existing data.
 *
 * Use withChecklistCounts() on a query (one query for a whole page of products),
 * then checklist($product) per product.
 */
class ProductReadinessService
{
    public const MIN_PHOTOS = 3;
    public const MIN_QAS = 3;
    public const MIN_DESCRIPTION = 100; // characters of plain text

    /** Adds the counts checklist() needs, without loading the related rows. */
    public static function withChecklistCounts(Builder $query): Builder
    {
        return $query->withCount([
            'images as rc_images',
            'videos as rc_videos' => fn ($q) => $q->where('status', 'active'),
            'socialMediaTextContents as rc_facebook' => fn ($q) => $q->where('platform', 'facebook')->where('is_active', true),
            'productAssistantQas as rc_qas' => fn ($q) => $q->where('is_active', true),
            'winningProfile as rc_winning' => fn ($q) => $q->whereNotNull('hook')->where('hook', '!=', '')
                ->whereNotNull('ad_angle')->where('ad_angle', '!=', ''),
        ]);
    }

    /**
     * @return array{items: array<int, array{key: string, done: bool, have: int|null, need: int|null}>, pending: int, done: int, total: int}
     */
    public static function checklist(Product $p): array
    {
        $photos = (int) ($p->rc_images ?? $p->images()->count());
        if ($photos === 0 && !empty($p->photos)) {
            // Older products keep photo ids in the comma-separated `photos` column.
            $photos = count(array_filter(explode(',', (string) $p->photos)));
        }
        $videos = (int) ($p->rc_videos ?? $p->videos()->where('status', 'active')->count());
        $facebook = (int) ($p->rc_facebook ?? $p->socialMediaTextContents()->where('platform', 'facebook')->where('is_active', true)->count());
        $qas = (int) ($p->rc_qas ?? $p->productAssistantQas()->where('is_active', true)->count());
        $winning = (int) ($p->rc_winning ?? $p->winningProfile()->whereNotNull('hook')->where('hook', '!=', '')
            ->whereNotNull('ad_angle')->where('ad_angle', '!=', '')->count());
        $descLength = mb_strlen(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $p->description))));

        $items = [
            ['key' => 'photos', 'done' => $photos >= self::MIN_PHOTOS, 'have' => $photos, 'need' => self::MIN_PHOTOS],
            ['key' => 'video', 'done' => $videos > 0 || trim((string) $p->video_link) !== '', 'have' => $videos, 'need' => 1],
            ['key' => 'description', 'done' => $descLength >= self::MIN_DESCRIPTION, 'have' => $descLength, 'need' => self::MIN_DESCRIPTION],
            ['key' => 'facebook_content', 'done' => $facebook > 0, 'have' => $facebook, 'need' => 1],
            ['key' => 'product_qa', 'done' => $qas >= self::MIN_QAS, 'have' => $qas, 'need' => self::MIN_QAS],
            ['key' => 'winning_profile', 'done' => $winning > 0, 'have' => null, 'need' => null],
            ['key' => 'pricing', 'done' => (float) $p->admin_price > 0 && (float) $p->max_resell_price > 0, 'have' => null, 'need' => null],
        ];
        $done = count(array_filter($items, fn ($i) => $i['done']));

        return ['items' => $items, 'pending' => count($items) - $done, 'done' => $done, 'total' => count($items)];
    }

    /** Checklist items a vendor can fix themselves (pricing is set by admin). */
    public const VENDOR_KEYS = ['photos', 'video', 'description', 'facebook_content', 'product_qa', 'winning_profile'];

    /** checklist() limited to VENDOR_KEYS: pending count + which items are still missing. */
    public static function vendorChecklist(Product $p): array
    {
        $items = array_values(array_filter(self::checklist($p)['items'], fn ($i) => in_array($i['key'], self::VENDOR_KEYS, true)));
        $missing = array_values(array_filter($items, fn ($i) => !$i['done']));

        return ['items' => $items, 'pending' => count($missing), 'total' => count($items), 'missing' => array_column($missing, 'key')];
    }

    /**
     * One vendor's whole catalogue: how many products still need content, and how many lack each item.
     * @return array{products: int, products_pending: int, items_pending: int, by_item: array<string, int>}
     */
    public static function vendorSummary(int $vendorId): array
    {
        $byItem = array_fill_keys(self::VENDOR_KEYS, 0);
        $products = 0;
        $productsPending = 0;
        $itemsPending = 0;
        self::withChecklistCounts(Product::where('vendor_id', $vendorId)->select(['id', 'photos', 'video_link', 'description', 'admin_price', 'max_resell_price']))
            ->chunkById(200, function ($chunk) use (&$byItem, &$products, &$productsPending, &$itemsPending) {
                foreach ($chunk as $p) {
                    $c = self::vendorChecklist($p);
                    $products++;
                    $itemsPending += $c['pending'];
                    if ($c['pending'] > 0) {
                        $productsPending++;
                    }
                    foreach ($c['missing'] as $key) {
                        $byItem[$key]++;
                    }
                }
            });

        return ['products' => $products, 'products_pending' => $productsPending, 'items_pending' => $itemsPending, 'by_item' => $byItem];
    }

    /* ------------------------------------------------------------------
     * Phase 4: readiness score 0–100
     *   content 40 (checklist) · stock 20 · supply 10 (vendor + backup) · campaign 30
     * ------------------------------------------------------------------ */

    public const FAILED_ORDER_STATUSES = [7, 8, 11, 12]; // cancelled / returned

    /**
     * @param array|null $checklist pass checklist($p) if already built
     * @return array{score:int, level:string, parts:array, next:array<int,string>, stock:array, campaign:array}
     */
    public static function score(Product $p, ?array $checklist = null): array
    {
        $checklist ??= self::checklist($p);

        // Content: share of the checklist that is done.
        $content = (int) round(40 * $checklist['done'] / max(1, $checklist['total']));

        // Stock: enough for the biggest open stock requirement, else not low.
        $stockNow = (int) $p->current_stock;
        $target = (int) DB::table('product_stock_requirements')->where('product_id', $p->id)->where('status', 'open')->max('target_qty');
        $isLow = $p->low_stock_quantity !== null && $stockNow <= (int) $p->low_stock_quantity;
        $stock = match (true) {
            $stockNow <= 0 => 0,
            $target > 0 => $stockNow >= $target ? 20 : max(5, (int) floor(20 * $stockNow / $target)),
            $isLow => 10,
            default => 20,
        };

        // Supply: a vendor now (6) + a backup vendor / supplier lead that is not rejected (4).
        $backups = (int) DB::table('product_potential_vendors')->where('product_id', $p->id)->where('status', '!=', 'rejected')->count();
        $supply = ($p->vendor_id ? 6 : 0) + ($backups > 0 ? 4 : 0);

        // Campaign: dropshippers added (10), someone running ads (10), orders came in since they were added (10).
        $camp = self::campaignStats($p->id);
        $campaign = ($camp['dropshippers'] > 0 ? 10 : 0) + ($camp['running'] > 0 ? 10 : 0) + ($camp['orders'] > 0 ? 10 : 0);

        $parts = [
            ['key' => 'content', 'points' => $content, 'max' => 40],
            ['key' => 'stock', 'points' => $stock, 'max' => 20],
            ['key' => 'supply', 'points' => $supply, 'max' => 10],
            ['key' => 'campaign', 'points' => $campaign, 'max' => 30],
        ];
        $score = $content + $stock + $supply + $campaign;

        // What to do next, most useful first.
        $next = [];
        if ($checklist['pending'] > 0) $next[] = 'content';
        if ($stockNow <= 0) $next[] = 'stock_empty';
        elseif ($target > 0 && $stockNow < $target) $next[] = 'stock_short';
        elseif ($isLow) $next[] = 'stock_low';
        if (!$p->vendor_id) $next[] = 'no_vendor';
        elseif ($backups === 0) $next[] = 'no_backup_vendor';
        if ($camp['dropshippers'] === 0) $next[] = 'add_dropshippers';
        elseif ($camp['running'] === 0) $next[] = 'start_campaign';
        elseif ($camp['orders'] === 0) $next[] = 'no_orders_yet';

        return [
            'score' => $score,
            'level' => $score >= 80 ? 'ready' : ($score >= 50 ? 'almost' : 'needs_work'),
            'parts' => $parts,
            'next' => $next,
            'stock' => ['current' => $stockNow, 'is_low' => $isLow, 'open_target' => $target ?: null, 'shortfall' => $target > 0 ? max(0, $target - $stockNow) : 0],
            'campaign' => $camp,
            'backup_vendors' => $backups,
        ];
    }

    /** @return array{dropshippers:int, running:int, orders:int} orders = this product's orders by campaign dropshippers since they were added */
    public static function campaignStats(int $productId): array
    {
        $rows = DB::table('product_campaign_dropshippers')->where('product_id', $productId)
            ->selectRaw("COUNT(*) as n, SUM(CASE WHEN status = 'running' THEN 1 ELSE 0 END) as running")->first();
        $orders = (int) DB::table('product_campaign_dropshippers as c')
            ->join('orders as o', fn ($j) => $j->on('o.user_id', '=', 'c.user_id')->on('o.created_at', '>=', 'c.created_at'))
            ->join('order_items as oi', fn ($j) => $j->on('oi.order_id', '=', 'o.id')->on('oi.product_id', '=', 'c.product_id'))
            ->where('c.product_id', $productId)
            ->whereNotIn('o.status', self::FAILED_ORDER_STATUSES)
            ->distinct()->count('o.id');

        return ['dropshippers' => (int) ($rows->n ?? 0), 'running' => (int) ($rows->running ?? 0), 'orders' => $orders];
    }
}
