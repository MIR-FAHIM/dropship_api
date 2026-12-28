<?php

namespace App\Service;

use App\Models\AppSetting;

/**
 * How many points one activity gives, so two days can be compared with one number.
 *
 *  - key => [points for one time, most times that count per person per day (null = no limit)]
 *  - The admin can change the points on the report page (app_settings, key below); every day is
 *    counted again with the new points, so old and new days stay comparable.
 *  - Our own team (admin, product manager) never gets points: see ActivityReportService::staffSql().
 *  - An activity that is not in this list gives 0 points and is only shown.
 */
class ActivityPoints
{
    public const SETTING = 'activity_points';
    public const MAX = 100;

    public const DEFAULTS = [
        // Coming to ResellerBrain
        'site_visits' => [1, 1],
        'active_users' => [1, 1],
        'logins' => [1, 3],
        'registrations' => [2, 1],

        // Products and orders
        'product_clicks' => [1, 30],
        'product_searches' => [1, 5],
        'favourites' => [1, 10],
        'product_downloads' => [2, 10],
        'cart_adds' => [2, 10],
        'checkout_tries' => [2, 5],
        'orders_placed' => [5, null],
        'landing_pages_created' => [3, 5],
        'landing_page_orders' => [3, null],
        'reviews_written' => [1, 5],

        // Selling tools
        'claude_connected' => [3, 1],
        'claude_used' => [1, 1],
        'facebook_pages_connected' => [3, 2],
        'facebook_posts' => [2, 10],
        'websites_connected' => [4, 1],
        'take_care_forms' => [3, 1],
        'campaign_answers' => [2, 5],
        'videos_watched' => [1, 5],
        'referral_shares' => [1, 3],
        'team_joins' => [3, null],
        'feed_activity' => [1, 5],

        // Marketers, experts, suppliers
        'hire_requests' => [4, 3],
        'hire_messages' => [1, 5],
        'sourcing_requests' => [3, 5],
        'marketer_partnerships' => [3, null],
        'marketer_invites' => [1, 5],
        'marketer_services' => [2, 5],
        'products_added' => [2, 20],
        'supplier_order_updates' => [1, 20],

        // Leads and contact
        'dropshipper_leads' => [2, null],
        'supplier_leads' => [3, null],
        'ecommerce_leads' => [3, null],
        'contact_clicks' => [1, 3],
        'whatsapp_chats' => [2, 1],
        'support_tickets' => [1, 3],

        // Money and KYC
        'kyc_uploads' => [3, 1],
        'payment_accounts' => [2, 1],
        'wallet_topups' => [4, 3],
        'withdraw_requests' => [1, 2],
    ];

    /** Visitors without a login cannot be told apart, so together they have a limit per day. */
    public const GUEST_LIMITS = ['product_clicks' => 100, 'contact_clicks' => 30];

    private ?array $saved = null;

    /** Read the saved points again (they are kept in memory while one report is made). */
    public function refresh(): static
    {
        $this->saved = null;

        return $this;
    }

    /** @return array<string, int> key => points for one time */
    public function all(): array
    {
        $this->saved ??= (array) json_decode((string) AppSetting::getValue(self::SETTING, '{}'), true);
        $points = [];
        foreach (self::DEFAULTS as $key => [$default]) {
            $points[$key] = isset($this->saved[$key]) ? (int) $this->saved[$key] : $default;
        }

        return $points;
    }

    public function dailyLimit(string $key): ?int
    {
        return self::DEFAULTS[$key][1] ?? null;
    }

    /** Saves only what differs from the defaults. Unknown keys are ignored. */
    public function save(array $points, ?int $adminId): array
    {
        $this->refresh();
        $changed = [];
        foreach ($points + $this->all() as $key => $value) {
            if (isset(self::DEFAULTS[$key]) && (int) $value !== self::DEFAULTS[$key][0]) {
                $changed[$key] = max(0, min(self::MAX, (int) $value));
            }
        }
        AppSetting::setValue(self::SETTING, json_encode((object) $changed), $adminId);
        $this->saved = $changed;

        return $this->all();
    }
}
