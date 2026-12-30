<?php

namespace App\Service;

use App\Models\DropshipperRemoval;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Admin → Dropshippers → Remove (decided 2026-12-21).
 *
 *  - No money history (no orders, wallet entries, withdrawals, top-ups, payouts, settlements,
 *    hires) → DELETE: the users row and everything that belongs to the account is removed.
 *  - Money history → CLOSE: login blocked for good, personal data wiped, account-only data
 *    (bank accounts, KYC, store pages, Facebook links, tokens ...) removed; orders and money
 *    rows stay so the cash book, vendor invoices and CarryBee reconcile stay correct.
 *    Closing needs a settled account: ৳0 balance, nothing pending, no order still running.
 *
 * Every removal is logged in dropshipper_removals. Almost no table has a database foreign
 * key to users, so each table is cleaned here explicitly; tables/columns that do not exist
 * are skipped.
 */
class DropshipperRemovalService
{
    /** Any row here means money moved through this dropshipper: no full delete. */
    private const MONEY = [
        'orders' => ['orders', 'user_id', 'অর্ডার'],
        'landing_page_orders' => ['landing_page_orders', 'reseller_id', 'ল্যান্ডিং পেজ অর্ডার'],
        'wallet_transactions' => ['reseller_transactions', 'reseller_id', 'ওয়ালেট লেনদেন'],
        'withdraw_requests' => ['withdraw_requests', 'user_id', 'উইথড্র রিকোয়েস্ট'],
        'wallet_topups' => ['wallet_topups', 'user_id', 'ওয়ালেট টপ-আপ'],
        'payout_invoices' => ['settlement_invoices', 'dropshipper_id', 'পেআউট ইনভয়েস'],
        'settlements' => ['order_settlements', 'payable_user_id', 'সেটেলমেন্ট'],
        'freelance_hires' => ['freelance_hires', 'dropshipper_id', 'ফ্রিল্যান্স হায়ার'],
    ];

    /** Account-only data, removed on both delete and close. */
    private const ACCOUNT = [
        'api_tokens' => ['api_tokens', 'user_id', 'লগইন টোকেন'],
        'connector_grants' => ['connector_grants', 'user_id', 'Claude সংযোগ'],
        'bank_accounts' => ['user_bank_accounts', 'user_id', 'ব্যাংক / MFS অ্যাকাউন্ট'],
        'kyc_documents' => ['documents_kyc', 'user_id', 'KYC ডকুমেন্ট'],
        'delivery_addresses' => ['delivery_addresses', 'user_id', 'ঠিকানা'],
        'carts' => ['carts', 'user_id', 'কার্ট'],
        'wish_lists' => ['wish_lists', 'user_id', 'উইশলিস্ট'],
        'store_pages' => ['reseller_product_pages', 'reseller_id', 'স্টোর পেজ'],
        'store_profiles' => ['reseller_store_profiles', 'reseller_id', 'স্টোর প্রোফাইল'],
        'facebook_accounts' => ['facebook_accounts', 'user_id', 'Facebook অ্যাকাউন্ট'],
        'facebook_pages' => ['facebook_pages', 'user_id', 'Facebook পেজ'],
        'facebook_posts' => ['facebook_posts', 'user_id', 'Facebook পোস্ট'],
        'campaign_entries' => ['product_campaign_dropshippers', 'user_id', 'ক্যাম্পেইন'],
        'checkout_attempts' => ['checkout_attempts', 'user_id', 'চেকআউট চেষ্টা'],
        'password_reset_codes' => ['password_reset_codes', 'user_id', 'পাসওয়ার্ড রিসেট কোড'],
        'password_reset_otps' => ['password_reset_otps', 'user_id', 'পাসওয়ার্ড রিসেট OTP'],
    ];

    /** Activity and history, removed only on a full delete. */
    private const HISTORY = [
        'activity_events' => ['activity_events', 'user_id'],
        'activity_daily' => ['activity_daily_users', 'user_id'],
        'activity_logs' => ['activity_logs', 'user_id'],
        'login_logs' => ['login_success_logs', 'user_id'],
        'login_errors' => ['login_errors', 'user_id'],
        'product_clicks' => ['product_clicks', 'clicked_by'],
        'feed_comments' => ['feed_post_comments', 'user_id'],
        'feed_reactions' => ['feed_post_reactions', 'user_id'],
        'reviews' => ['reviews', 'user_id'],
        'support_tickets' => ['support_tickets', 'user_id'],
        'nursing_cases' => ['nursing_cases', 'user_id'],
        'potential_dropshippers' => ['potential_dropshippers', 'user_id'],
        'seller_team_logs' => ['seller_team_logs', 'user_id'],
        'user_sources' => ['user_sources', 'user_id'],
        'edit_logs' => ['user_edit_logs', 'user_id'],
        'password_change_logs' => ['password_change_logs', 'user_id'],
        'registration_errors' => ['registration_error_logs', 'user_id'],
        'order_errors' => ['order_error_logs', 'user_id'],
        'payment_errors' => ['payment_error_logs', 'user_id'],
        'marketer_clients' => ['marketer_clients', 'dropshipper_user_id'],
    ];

    /** Links from other records (CRM leads, chats, referrals): cleared on a full delete. */
    private const UNLINK = [
        ['leads', 'user_id'],
        ['ecommerce_website_leads', 'user_id'],
        ['wa_conversations', 'user_id'],
        ['marketer_clients', 'active_dropshipper_user_id'],
        ['users', 'referred_by'],
    ];

    /** Personal columns wiped on close (only those that exist). */
    private const PERSONAL_NULL = [
        'business_name', 'email', 'email_verified_at', 'phone', 'avatar', 'avatar_original', 'address', 'country',
        'division_id', 'district_id', 'upazila_id', 'division', 'district', 'upazila', 'state', 'city', 'postal_code',
        'provider', 'provider_id', 'refresh_token', 'access_token', 'device_token', 'verification_code',
        'new_email_verificiation_code', 'remember_token', 'referral_code', 'marketer_ref_code', 'seller_code',
        'support_phone', 'whatsapp_number', 'whatsapp_consent_source', 'whatsapp_consented_at',
        'facebook_pixel_id', 'facebook_capi_token', 'facebook_page', 'facebook_url', 'mobile', 'optional_phone',
    ];

    private array $columnCache = [];

    public function __construct(private readonly OrderAccountingService $accounting)
    {
    }

    /** What the dropshipper has, and which action is allowed. */
    public function check(User $user): array
    {
        $this->assertDropshipper($user);
        $id = (int) $user->id;

        $money = $this->counts(self::MONEY, $id);
        $account = $this->counts(self::ACCOUNT, $id);
        $balance = $this->accounting->calculateUserBalances($id);
        $hasMoney = collect($money)->sum('count') > 0 || abs($balance['net_balance']) >= 0.01;

        // Closing is only safe once nothing is left to pay in either direction.
        $blockers = [];
        if (abs($balance['net_balance']) >= 0.01) {
            $blockers[] = 'ওয়ালেট ব্যালেন্স ৳' . number_format($balance['net_balance'], 2) . ' — আগে ৳0 করুন (পেআউট বা সমন্বয়)।';
        }
        $pendingWithdraws = $this->countWhere('withdraw_requests', 'user_id', $id, fn ($q) => $q->whereIn('status', ['pending', 'approved']));
        if ($pendingWithdraws > 0) {
            $blockers[] = "{$pendingWithdraws}টি উইথড্র রিকোয়েস্ট এখনো পেমেন্ট হয়নি।";
        }
        $pendingTopups = $this->countWhere('wallet_topups', 'user_id', $id, fn ($q) => $q->where('status', 'pending'));
        if ($pendingTopups > 0) {
            $blockers[] = "{$pendingTopups}টি ওয়ালেট টপ-আপ যাচাই বাকি।";
        }
        $openOrders = $this->countWhere('orders', 'user_id', $id, fn ($q) => $q->whereNotIn('status', [7, 8, 9, 10, 11]));
        if ($openOrders > 0) {
            $blockers[] = "{$openOrders}টি অর্ডার এখনো চলছে (ডেলিভারি / CarryBee পেমেন্ট বাকি)।";
        }
        $pendingProfit = $this->countWhere('order_settlements', 'payable_user_id', $id, fn ($q) => $q->where('settlement_type', 'reseller_profit')->where('status', 'pending'));
        if ($pendingProfit > 0) {
            $blockers[] = "{$pendingProfit}টি অর্ডারের লাভ এখনো দেওয়া হয়নি।";
        }

        return [
            'user' => [
                'id' => $id,
                'name' => $user->name,
                'business_name' => $user->business_name,
                'phone' => $user->phone,
                'email' => $user->email,
                'closed_at' => $user->account_closed_at,
            ],
            // What the admin must type to confirm.
            'confirm_text' => $this->confirmText($user),
            'mode' => $hasMoney ? DropshipperRemoval::MODE_CLOSED : DropshipperRemoval::MODE_DELETED,
            'can_remove' => !$user->account_closed_at && (!$hasMoney || empty($blockers)),
            'already_closed' => (bool) $user->account_closed_at,
            'balance' => $balance,
            'money' => $money,
            'account' => $account,
            'blockers' => $hasMoney ? $blockers : [],
        ];
    }

    /** Delete or close, after the admin typed the confirm text. Returns the audit row. */
    public function remove(User $user, string $confirmText, ?string $reason, ?int $adminId): DropshipperRemoval
    {
        $check = $this->check($user);
        if ($adminId !== null && (int) $adminId === (int) $user->id) {
            throw new InvalidArgumentException('You cannot remove your own account.');
        }
        if ($check['already_closed']) {
            throw new InvalidArgumentException('This account is already closed.');
        }
        if (trim($confirmText) !== $check['confirm_text']) {
            throw new InvalidArgumentException('Confirmation text does not match.');
        }
        if (!$check['can_remove']) {
            throw new InvalidArgumentException('Settle this dropshipper first: ' . implode(' ', $check['blockers']));
        }

        return DB::transaction(function () use ($user, $check, $reason, $adminId) {
            $id = (int) $user->id;
            $removed = $this->deleteRows(self::ACCOUNT, $id);
            $mode = $check['mode'];

            if ($mode === DropshipperRemoval::MODE_DELETED) {
                $removed += $this->deleteRows(self::HISTORY, $id);
                foreach (self::UNLINK as [$table, $column]) {
                    if ($this->hasColumn($table, $column)) {
                        DB::table($table)->where($column, $id)->update([$column => null]);
                    }
                }
                DB::table('users')->where('id', $id)->delete();
            } else {
                $wipe = [];
                foreach (self::PERSONAL_NULL as $column) {
                    if ($this->hasColumn('users', $column)) {
                        $wipe[$column] = null;
                    }
                }
                $wipe += [
                    'name' => "Closed dropshipper #{$id}",
                    'password' => Hash::make(Str::random(40)),
                    'banned' => 1,
                    'account_closed_at' => now(),
                    'account_closed_by' => $adminId,
                ];
                foreach (['awaiting_approval' => false, 'whatsapp_consent' => false, 'whatsapp_opted_out_at' => now()] as $column => $value) {
                    if ($this->hasColumn('users', $column)) {
                        $wipe[$column] = $value;
                    }
                }
                DB::table('users')->where('id', $id)->update($wipe);
            }

            return DropshipperRemoval::create([
                'user_id' => $id,
                'mode' => $mode,
                'name' => $check['user']['name'],
                'phone' => $check['user']['phone'],
                'email' => $check['user']['email'],
                'reason' => $reason,
                'summary' => [
                    'removed' => $removed,
                    'kept' => $mode === DropshipperRemoval::MODE_CLOSED
                        ? collect($check['money'])->mapWithKeys(fn ($m, $k) => [$k => $m['count']])->filter()->all()
                        : [],
                ],
                'removed_by' => $adminId,
            ]);
        });
    }

    public function confirmText(User $user): string
    {
        return trim((string) $user->phone) !== '' ? trim((string) $user->phone) : (string) $user->id;
    }

    private function assertDropshipper(User $user): void
    {
        if ($user->user_type !== 'dropshipper') {
            throw new InvalidArgumentException('Only dropshipper accounts can be removed here.');
        }
    }

    private function counts(array $map, int $id): array
    {
        $out = [];
        foreach ($map as $key => [$table, $column, $label]) {
            $out[$key] = ['label' => $label, 'count' => $this->countWhere($table, $column, $id)];
        }

        return $out;
    }

    private function countWhere(string $table, string $column, int $id, ?callable $scope = null): int
    {
        if (!$this->hasColumn($table, $column)) {
            return 0;
        }
        $q = DB::table($table)->where($column, $id);
        if ($scope) {
            $scope($q);
        }

        return (int) $q->count();
    }

    /** @return array<string,int> rows deleted per key */
    private function deleteRows(array $map, int $id): array
    {
        $out = [];
        foreach ($map as $key => $def) {
            [$table, $column] = $def;
            if ($this->hasColumn($table, $column)) {
                $n = DB::table($table)->where($column, $id)->delete();
                if ($n > 0) {
                    $out[$key] = $n;
                }
            }
        }

        return $out;
    }

    private function hasColumn(string $table, string $column): bool
    {
        if (!array_key_exists($table, $this->columnCache)) {
            $this->columnCache[$table] = Schema::hasTable($table) ? Schema::getColumnListing($table) : [];
        }

        return in_array($column, $this->columnCache[$table], true);
    }
}
