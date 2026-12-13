<?php

namespace App\Service;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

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
        $facebook = (int) ($p->rc_facebook ?? $p->socialMediaTextContents()->where('platform', 'facebook')->where('is_active', true)->count());
        $qas = (int) ($p->rc_qas ?? $p->productAssistantQas()->where('is_active', true)->count());
        $winning = (int) ($p->rc_winning ?? $p->winningProfile()->whereNotNull('hook')->where('hook', '!=', '')
            ->whereNotNull('ad_angle')->where('ad_angle', '!=', '')->count());
        $descLength = mb_strlen(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $p->description))));

        $items = [
            ['key' => 'photos', 'done' => $photos >= self::MIN_PHOTOS, 'have' => $photos, 'need' => self::MIN_PHOTOS],
            ['key' => 'video', 'done' => trim((string) $p->video_link) !== '', 'have' => null, 'need' => null],
            ['key' => 'description', 'done' => $descLength >= self::MIN_DESCRIPTION, 'have' => $descLength, 'need' => self::MIN_DESCRIPTION],
            ['key' => 'facebook_content', 'done' => $facebook > 0, 'have' => $facebook, 'need' => 1],
            ['key' => 'product_qa', 'done' => $qas >= self::MIN_QAS, 'have' => $qas, 'need' => self::MIN_QAS],
            ['key' => 'winning_profile', 'done' => $winning > 0, 'have' => null, 'need' => null],
            ['key' => 'pricing', 'done' => (float) $p->admin_price > 0 && (float) $p->max_resell_price > 0, 'have' => null, 'need' => null],
        ];
        $done = count(array_filter($items, fn ($i) => $i['done']));

        return ['items' => $items, 'pending' => count($items) - $done, 'done' => $done, 'total' => count($items)];
    }
}
