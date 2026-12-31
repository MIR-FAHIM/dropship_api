<?php

namespace App\Service;

use App\Models\AppSetting;
use Illuminate\Validation\ValidationException;

/**
 * What a payment method costs on top of a wallet recharge. An admin sets it for each method: a percent or a fixed amount.
 * The recharge itself goes into the wallet, the charge never does (wallet_topups.charge).
 */
class DepositCharge
{
    public const KEY = 'deposit_charges';
    public const PERCENT = 'percent';
    public const FIXED = 'fixed';

    /** method => [name, is it a bank transfer] */
    public const METHODS = [
        'bkash' => ['bKash', false],
        'nagad' => ['Nagad', false],
        'rocket' => ['Rocket', false],
        'bank_beftn' => ['Bank transfer (BEFTN)', true],
        'bank_npsb' => ['Bank transfer (NPSB)', true],
        'bank_rtgs' => ['Bank transfer (RTGS)', true],
        'gateway' => ['Online payment gateway', true],
    ];

    /** Every method with its settings. Until an admin sets something: bKash, Nagad and Rocket without a charge, as before. */
    public static function all(): array
    {
        $saved = json_decode((string) AppSetting::getValue(self::KEY), true) ?: [];

        return collect(self::METHODS)->map(fn ($m, $key) => [
            'method' => $key, 'name' => $m[0], 'bank' => $m[1],
            'on' => (bool) ($saved[$key]['on'] ?? !$m[1]),
            'type' => ($saved[$key]['type'] ?? null) === self::FIXED ? self::FIXED : self::PERCENT,
            'value' => round((float) ($saved[$key]['value'] ?? 0), 2),
            'pay_to' => $saved[$key]['pay_to'] ?? null, // our number or bank account, as the dropshipper should read it
        ])->values()->all();
    }

    /** @throws ValidationException */
    public static function save(array $rows, ?int $adminId): array
    {
        $keep = collect(self::all())->keyBy('method');
        foreach ($rows as $i => $row) {
            $now = array_merge($keep[$row['method']], array_intersect_key($row, array_flip(['on', 'type', 'value', 'pay_to'])));
            $now['pay_to'] = trim((string) $now['pay_to']) ?: null;
            if ($now['type'] === self::PERCENT && $now['value'] > 20) {
                throw ValidationException::withMessages(["methods.{$i}.value" => ["{$now['name']}: a percent can be at most 20."]]);
            }
            if ($now['on'] && $now['bank'] && !$now['pay_to']) {
                throw ValidationException::withMessages(["methods.{$i}.pay_to" => ["{$now['name']}: write the account dropshippers should pay to."]]);
            }
            $keep[$row['method']] = $now;
        }
        AppSetting::setValue(self::KEY, json_encode($keep->map(fn ($m) => ['on' => (bool) $m['on'], 'type' => $m['type'], 'value' => round((float) $m['value'], 2), 'pay_to' => $m['pay_to']]), JSON_UNESCAPED_UNICODE), $adminId);

        return self::all();
    }

    /** @return ?array{on: bool, charge: float, rule: ?string} null: not one of our methods (an older app may send another name) */
    public static function for(string $method, float $amount): ?array
    {
        $m = collect(self::all())->firstWhere('method', strtolower(trim($method)));
        if (!$m) {
            return null;
        }
        $charge = round($m['type'] === self::FIXED ? $m['value'] : $amount * $m['value'] / 100, 2);
        $value = rtrim(rtrim(number_format($m['value'], 2, '.', ''), '0'), '.');

        return ['on' => $m['on'], 'charge' => $charge, 'rule' => $charge > 0 ? ($m['type'] === self::FIXED ? "৳{$value}" : "{$value}%") : null];
    }
}
