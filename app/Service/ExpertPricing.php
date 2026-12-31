<?php

namespace App\Service;

use App\Models\AppSetting;
use App\Models\MarketerProfile;

/**
 * What a dropshipper pays for an ad expert: the expert's own rate + ResellerBrain's markup.
 * General markup: Admin → Freelance marketplace → Prices. One expert can have their own markup.
 */
class ExpertPricing
{
    public const DOLLAR_KEY = 'expert_dollar_markup';
    public const FEE_KEY = 'expert_fee_markup_percent';
    public const DEFAULT_DOLLAR_MARKUP = 10.0; // ৳ on each dollar
    public const DEFAULT_FEE_PERCENT = 5.0;    // % on the service charge, like products

    /** @return array{dollar_markup: float, fee_markup_percent: float} */
    public static function general(): array
    {
        return [
            'dollar_markup' => (float) AppSetting::getValue(self::DOLLAR_KEY, (string) self::DEFAULT_DOLLAR_MARKUP),
            'fee_markup_percent' => (float) AppSetting::getValue(self::FEE_KEY, (string) self::DEFAULT_FEE_PERCENT),
        ];
    }

    /** Has the expert set a dollar rate and a service charge? */
    public static function isSet(?MarketerProfile $p): bool
    {
        return $p && $p->base_dollar_rate > 0
            && ($p->fee_model === 'flat' ? $p->fee_flat !== null : ($p->fee_model === 'slab' && !empty($p->fee_slabs)));
    }

    /** Everything, for admins and to keep with a hire: base, markup and what the dropshipper sees. */
    public static function full(MarketerProfile $p, ?array $general = null): ?array
    {
        if (!self::isSet($p)) {
            return null;
        }
        $general ??= self::general();
        $dollarMarkup = $p->dollar_markup ?? $general['dollar_markup'];
        $percent = $p->fee_markup_percent ?? $general['fee_markup_percent'];
        // Service charges are shown in whole taka, rounded up like product prices.
        $fee = fn ($base) => (float) ceil(round((float) $base * (1 + $percent / 100), 2));

        return [
            'base_dollar_rate' => (float) $p->base_dollar_rate,
            'dollar_markup' => (float) $dollarMarkup,
            'dollar_rate' => round((float) $p->base_dollar_rate + $dollarMarkup, 2),
            'fee_model' => $p->fee_model,
            'fee_markup_percent' => (float) $percent,
            'base_fee' => $p->fee_model === 'flat' ? (float) $p->fee_flat : null,
            'fee' => $p->fee_model === 'flat' ? $fee($p->fee_flat) : null,
            'slabs' => $p->fee_model === 'slab' ? array_map(fn ($s) => [
                'up_to_usd' => $s['up_to_usd'], 'base_fee' => (float) $s['fee'], 'fee' => $fee($s['fee']),
            ], $p->fee_slabs) : [],
        ];
    }

    /**
     * The same price with another dollar rate for one job (set by an admin: what the dropshipper gives per dollar).
     * The expert's own rate stays, so only ResellerBrain's part changes. list_dollar_rate keeps the normal rate, for null: back to it.
     */
    public static function withRate(?array $full, ?float $rate): ?array
    {
        if ($full === null) {
            return null;
        }
        $normal = (float) ($full['list_dollar_rate'] ?? $full['dollar_rate']);
        unset($full['list_dollar_rate']);
        $full['dollar_rate'] = $rate ?? $normal;
        $full['dollar_markup'] = round($full['dollar_rate'] - $full['base_dollar_rate'], 2);

        return $rate === null ? $full : $full + ['list_dollar_rate' => $normal];
    }

    /**
     * The price of one job: with the dollar rate and the service charge an admin set for it (HireForm: dollar_rate, service_charge or service_charge_percent).
     * The charge is what the dropshipper gives. The expert gets their own charge from it, but never more than the dropshipper gives.
     * list_fee keeps the normal charge, to go back to it.
     */
    public static function forJob(?array $full, ?array $details): ?array
    {
        $full = self::withRate($full, HireForm::rate($details));
        if ($full === null) {
            return null;
        }
        $full = ($full['list_fee'] ?? []) + $full;
        unset($full['list_fee']);
        $usd = HireForm::totalUsd($details);
        $percent = HireForm::percent($details);
        // A percent is of the ad cost the dropshipper gives, in whole taka, rounded up like the other charges.
        $charge = $percent === null ? HireForm::charge($details)
            : (float) ceil(round(ceil(round($usd * $full['dollar_rate'], 2)) * $percent / 100, 2));
        if ($charge === null) {
            return $full;
        }
        $own = self::estimate(self::forExpert($full), $usd)['fee'] ?? 0.0;
        $list = array_intersect_key($full, ['fee_model' => 1, 'base_fee' => 1, 'fee' => 1, 'slabs' => 1]);

        return ['fee_model' => 'flat', 'base_fee' => min($own, $charge), 'fee' => $charge, 'slabs' => [], 'list_fee' => $list] + $full;
    }

    /** Only the prices a dropshipper may see: no base rate, no markup. */
    public static function forDropshipper(?array $full): ?array
    {
        return $full === null ? null : [
            'dollar_rate' => $full['dollar_rate'],
            'fee_model' => $full['fee_model'],
            'fee' => $full['fee'],
            'slabs' => array_map(fn ($s) => ['up_to_usd' => $s['up_to_usd'], 'fee' => $s['fee']], $full['slabs']),
        ];
    }

    /** What the expert gets, in the same shape as the dropshipper's price: own rate and charge, without our markup. */
    public static function forExpert(?array $full): ?array
    {
        return $full === null ? null : [
            'dollar_rate' => $full['base_dollar_rate'],
            'fee_model' => $full['fee_model'],
            'fee' => $full['base_fee'],
            'slabs' => array_map(fn ($s) => ['up_to_usd' => $s['up_to_usd'], 'fee' => $s['base_fee']], $full['slabs']),
        ];
    }

    /** Ad cost + service charge for this ad spend. $price: from forDropshipper() or forExpert(). An estimate, nothing is charged by it. */
    public static function estimate(?array $price, ?float $usd): ?array
    {
        if (!$price || !$usd) {
            return null;
        }
        $fee = $price['fee'];
        foreach ($price['slabs'] as $s) {
            $fee = $s['fee']; // above the last step: the last step's charge
            if ($s['up_to_usd'] === null || $usd <= $s['up_to_usd']) {
                break;
            }
        }
        $ads = (float) ceil(round($usd * $price['dollar_rate'], 2));

        return ['usd' => $usd, 'ad_cost' => $ads, 'fee' => (float) $fee, 'total' => $ads + $fee];
    }

    /** $135,000 → "$100K+". Null under $1,000. */
    public static function spendBadge(?float $usd): ?string
    {
        foreach ([1000000 => '$1M+', 500000 => '$500K+', 250000 => '$250K+', 100000 => '$100K+', 50000 => '$50K+', 25000 => '$25K+',
            10000 => '$10K+', 5000 => '$5K+', 1000 => '$1K+'] as $min => $label) {
            if ((float) $usd >= $min) {
                return $label;
            }
        }

        return null;
    }
}
