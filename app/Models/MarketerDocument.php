<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A private paper of a marketer. Only the marketer and accounts admins can open it; a dropshipper only sees the trust badges. */
class MarketerDocument extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    /** An account is approved only after an admin checked both. */
    public const REQUIRED = ['nid_front', 'nid_back'];

    /** type => [name, a file can be given, a text or link can be given] */
    public const TYPES = [
        'nid_front' => ['NID card, front side', true, false],
        'nid_back' => ['NID card, back side', true, false],
        'meta_certificate' => ['Meta Blueprint / Ads certificate', true, true],
        'business_manager' => ['Business Manager ID or verification screenshot', true, true],
        'trade_license' => ['Trade license or agency registration', true, false],
        'etin' => ['e-TIN certificate', true, false],
        'portfolio' => ['Portfolio or LinkedIn link', false, true],
        'account_proof' => ['Proof of an ad account you own', true, false],
    ];

    /** Badges a dropshipper sees: badge => any of these papers approved (nid: both sides). */
    private const BADGES = ['meta' => ['meta_certificate'], 'business' => ['trade_license', 'business_manager']];

    protected $fillable = ['user_id', 'type', 'file', 'mime', 'value', 'status', 'reason', 'reviewed_by', 'reviewed_at'];

    protected $casts = ['reviewed_at' => 'datetime'];

    protected $hidden = ['file'];

    /** NID papers that are not approved yet. Empty: the identity is checked. */
    public static function missingNid(int $userId): array
    {
        return array_values(array_diff(self::REQUIRED, self::where('user_id', $userId)->where('status', self::APPROVED)->pluck('type')->all()));
    }

    /** @return array<int, string[]> user id => badges (nid, meta, business) */
    public static function badges(array $userIds): array
    {
        return self::whereIn('user_id', $userIds)->where('status', self::APPROVED)->get(['user_id', 'type'])->groupBy('user_id')
            ->map(function ($rows) {
                $types = $rows->pluck('type')->all();
                $badges = array_diff(self::REQUIRED, $types) ? [] : ['nid'];
                foreach (self::BADGES as $badge => $any) {
                    if (array_intersect($any, $types)) {
                        $badges[] = $badge;
                    }
                }

                return $badges;
            })->all();
    }
}
